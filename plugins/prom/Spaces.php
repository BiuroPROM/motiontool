<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\components\mail\Tools as MailTools;
use app\models\db\{Consultation, ConsultationAgendaItem, EMailLog, Site, User};
use app\models\exceptions\FormError;
use app\models\forms\ConsultationCreateForm;
use app\models\policies\IPolicy;
use app\models\settings\{AntragsgruenApp, Consultation as ConsultationSettings, Privileges};

/**
 * The Rada is the main space and stays. A Zjazd is opened within it for a while: two months before its first day until
 * the day after its last one. Two weeks later it is deleted, provided that the administration has downloaded its archive.
 */
class Spaces
{
    public const WAITING = 'waiting';
    public const OPEN = 'open';
    public const CLOSED = 'closed';

    public const DELETE_AFTER_DAYS = 14;

    public const RADA_TITLE = 'Rada Reprezentantów';

    /** Not a decision of the Rada, just a common starting point that can be edited */
    private const AGENDA = ['Otwarcie i sprawdzenie obecności', 'Przyjęcie porządku obrad', 'Projekty uchwał', 'Wolne wnioski', 'Zamknięcie'];

    /** @return Consultation[] */
    public static function all(Site $site): array
    {
        return array_values(array_filter($site->consultations, fn (Consultation $space): bool => $space->urlPath !== null && !$space->dateDeletion));
    }

    public static function rada(Site $site): ?Consultation
    {
        foreach (self::all($site) as $space) {
            if (Groups::isPrepared($space) && Groups::settings($space)->promMode === Settings::MODE_RADA) {
                return $space;
            }
        }
        return null;
    }

    /** @return Consultation[] the one that comes last first */
    public static function zjazdy(Site $site): array
    {
        $spaces = array_filter(self::all($site), fn (Consultation $space): bool => Groups::isPrepared($space) && Groups::settings($space)->promMode === Settings::MODE_ZJAZD);
        usort($spaces, fn (Consultation $a, Consultation $b): int => [Groups::settings($b)->promFirstDay, $b->id] <=> [Groups::settings($a)->promFirstDay, $a->id]);
        return $spaces;
    }

    public static function find(Site $site, int $id): Consultation
    {
        foreach (self::all($site) as $space) {
            if ($space->id === $id) {
                return $space;
            }
        }
        throw new FormError('Nie znaleziono tej przestrzeni.');
    }

    public static function mayManage(Consultation $space): bool
    {
        return User::havePrivilege($space, Privileges::PRIVILEGE_CONSULTATION_SETTINGS, null);
    }

    /** @return Consultation[] what the current user may enter: the Rada first, then the Zjazdy */
    public static function visible(Site $site): array
    {
        $user = User::getCurrentUser();
        if (!$user) {
            return [];
        }
        return array_values(array_filter(
            array_filter([self::rada($site), ...self::zjazdy($site)]),
            fn (Consultation $space): bool => self::mayManage($space)
                || (count($user->getUserGroupsForConsultation($space)) > 0 && self::state($space) !== self::WAITING)
        ));
    }

    private static function day(string $date): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, Circulation::timezone());
        if (!$day || $day->format('Y-m-d') !== $date) {
            throw new FormError('Podaj poprawną datę.');
        }
        return $day;
    }

    /** Two months before the first day, 0:00. The 30th of April leads to the last day of February */
    public static function opensAt(string $firstDay): int
    {
        $day = self::day($firstDay);
        $month = $day->modify('first day of this month')->modify('-2 months');
        $number = min((int)$day->format('j'), (int)$month->format('t'));
        return $month->setDate((int)$month->format('Y'), (int)$month->format('n'), $number)->getTimestamp();
    }

    /** At the end of the day after the last one, as a Zjazd may go on beyond midnight */
    public static function closesAt(string $lastDay): int
    {
        return self::day($lastDay)->modify('+2 days')->getTimestamp() - 1;
    }

    /** What the dates and the decisions of the administration lead to */
    public static function expectedState(Settings $settings, int $now): string
    {
        if ($settings->promMode !== Settings::MODE_ZJAZD) {
            return self::OPEN;
        }
        if ($settings->promForced !== null) {
            return $settings->promForced;
        }
        if ($settings->promFirstDay === null || $settings->promLastDay === null) {
            return self::OPEN;
        }
        if ($now < self::opensAt($settings->promFirstDay)) {
            return self::WAITING;
        }
        return $now > self::closesAt($settings->promLastDay) ? self::CLOSED : self::OPEN;
    }

    /** What is in force; changed by apply() */
    public static function state(Consultation $space): string
    {
        return Groups::settings($space)->promState ?? self::OPEN;
    }

    public static function assertOpen(Consultation $space): void
    {
        if (self::state($space) === self::CLOSED) {
            throw new FormError('Ten Zjazd jest zamknięty. Można go tylko czytać. Otworzysz go w zakładce „Rada i Zjazdy”.');
        }
    }

    /**
     * Opens or closes the space if it is time to. Nothing is closed while a voting is open.
     *
     * @return bool true if something has changed
     */
    public static function apply(Consultation $space, int $now): bool
    {
        if (!Groups::isPrepared($space)) {
            return false;
        }
        $settings = Groups::settings($space);

        // Opened ahead of time: from the regular date on, the dates apply again, so that it will be closed after the Zjazd
        if ($settings->promForced === self::OPEN && $settings->promFirstDay && $settings->promLastDay
            && $now >= self::opensAt($settings->promFirstDay) && $now <= self::closesAt($settings->promLastDay)) {
            $settings->promForced = null;
            Groups::saveSettings($space, $settings);
        }

        $state = self::expectedState($settings, $now);
        if ($state === $settings->promState) {
            if ($state === self::CLOSED && $settings->promClosedAt === null) {
                $settings->promClosedAt = $now; // closed by an earlier version
                Groups::saveSettings($space, $settings);
            }
            return false;
        }
        if ($state !== self::OPEN) {
            Votings::assertNothingOpen($space);
        }

        if ($state === self::CLOSED) {
            foreach ($space->motionTypes as $type) {
                $nobody = fn (): IPolicy => IPolicy::getInstanceFromDb((string)IPolicy::POLICY_NOBODY, $space, $type);
                $type->setMotionPolicy($nobody());
                $type->setAmendmentPolicy($nobody());
                $type->setCommentPolicy($nobody());
                $type->save();
            }
        } else {
            Groups::allowDelegates($space);
        }

        $settings->promClosedAt = $state === self::CLOSED ? $now : null;
        $settings->promArchivedAt = null;
        $settings->promMails = [];
        $settings->maintenanceMode = $state === self::WAITING; // only the administration has access
        $settings->hasSpeechLists = $state !== self::CLOSED;
        $settings->speechPage = $state !== self::CLOSED;
        $settings->hasCurrentlyDebated = $state !== self::CLOSED && $settings->promMode === Settings::MODE_ZJAZD; // needs a room and a projector
        $first = $settings->promState === null;
        if ($first && $settings->promMode === Settings::MODE_RADA) {
            $settings->startLayoutType = ConsultationSettings::START_LAYOUT_STD; // an agenda belongs to a Zjazd
            if ($space->title === $space->site->title) {
                $space->title = self::RADA_TITLE;
                $space->titleShort = 'Rada';
            }
            self::endOfTestVersion($space->site);
        }
        $settings->promState = $state;
        if (!$first) {
            $settings->promLog[] = ['at' => $now, 'text' => ['waiting' => 'Przestrzeń Zjazdu czeka na otwarcie.', 'open' => 'Otwarto przestrzeń.', 'closed' => 'Zamknięto przestrzeń Zjazdu.'][$state]];
        }
        Groups::saveSettings($space, $settings);
        $space->flushCacheWithChildren(null);
        return true;
    }

    /** A space with everything of another one but its documents and votings */
    private static function copy(Consultation $template, string $title, string $path): Consultation
    {
        $taken = array_map(fn (Consultation $space): string => mb_strtolower((string)$space->urlPath), $template->site->consultations);
        $base = $path;
        for ($i = 2; in_array($path, $taken, true); $i++) {
            $path = $base . '-' . $i;
        }
        $form = new ConsultationCreateForm($template->site);
        $form->settingsType = ConsultationCreateForm::SETTINGS_TYPE_TEMPLATE;
        $form->template = $template;
        $form->templateSubselection = [
            ConsultationCreateForm::SUBSELECTION_MOTION_TYPES, ConsultationCreateForm::SUBSELECTION_USERS,
            ConsultationCreateForm::SUBSELECTION_TAGS, ConsultationCreateForm::SUBSELECTION_TEXTS,
        ];
        $form->setAsDefault = false;
        $form->title = $title;
        $form->titleShort = mb_substr($title, 0, Consultation::TITLE_SHORT_MAX_LEN);
        $form->urlPath = $path;
        $form->createConsultation();

        /** @var Consultation $space */
        $space = Consultation::findOne(['siteId' => $template->siteId, 'urlPath' => $path]);
        return $space;
    }

    /**
     * The space people get to first. There is only one Rada and it stays.
     *
     * @return Consultation the Rada: the given space, or a new one if a Zjazd has already voted in it
     */
    public static function makeRada(Consultation $space): Consultation
    {
        $other = self::rada($space->site);
        if ($other && $other->id !== $space->id) {
            throw new FormError('Rada Reprezentantów ma już swoją przestrzeń: ' . $other->title . '.');
        }
        if (Groups::isPrepared($space)) {
            $settings = Groups::settings($space);
            if ($settings->promVotings !== [] || $settings->promCirculations !== []) {
                $transaction = Consultation::getDb()->beginTransaction();
                try {
                    $rada = self::copy($space, self::RADA_TITLE, 'rada');
                    self::makeRada($rada);
                    $transaction->commit();
                } catch (\Throwable $e) {
                    $transaction->rollBack();
                    throw $e;
                }
                $space->site->refresh();
                return $rada;
            }
            $settings->promMode = Settings::MODE_RADA;
            $settings->promFirstDay = null;
            $settings->promLastDay = null;
            $settings->promForced = null;
            $settings->promSecondDate = false;
        } else {
            Groups::prepare($space, Settings::MODE_RADA);
            $settings = Groups::settings($space);
        }
        $settings->startLayoutType = ConsultationSettings::START_LAYOUT_STD; // an agenda belongs to a Zjazd
        $space->title = self::RADA_TITLE;
        $space->titleShort = 'Rada';
        Groups::saveSettings($space, $settings);
        self::apply($space, time());

        $site = $space->site;
        self::endOfTestVersion($site);
        $site->currentConsultationId = $space->id;
        $site->status = Site::STATUS_ACTIVE;
        $site->save();
        return $space;
    }

    /** The name given by prom/azure/azuredeploy.json */
    private static function endOfTestVersion(Site $site): void
    {
        if (str_contains($site->title, 'wersja testowa')) {
            $site->title = 'Platforma PROM';
            $site->titleShort = 'PROM';
            $site->save();
        }
    }

    /** @return array{string, string} */
    private static function checkedDates(string $firstDay, string $lastDay): array
    {
        $lastDay = $lastDay === '' ? $firstDay : $lastDay;
        if (self::day($lastDay) < self::day($firstDay)) {
            throw new FormError('Ostatni dzień Zjazdu nie może być przed pierwszym.');
        }
        if (self::day($lastDay) > self::day($firstDay)->modify('+14 days')) {
            throw new FormError('Zjazd nie może trwać dłużej niż dwa tygodnie. Sprawdź daty.');
        }
        return [$firstDay, $lastDay];
    }

    /** Takes over the participants and document types of the Rada, but no right to vote */
    public static function createZjazd(Site $site, string $title, string $firstDay, string $lastDay): Consultation
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 150) {
            throw new FormError('Podaj nazwę Zjazdu (do 150 znaków).');
        }
        [$firstDay, $lastDay] = self::checkedDates($firstDay, $lastDay);
        if (self::day($lastDay)->getTimestamp() < time() - 86400) {
            throw new FormError('Ta data już minęła.');
        }
        $rada = self::rada($site);
        if (!$rada) {
            throw new FormError('Najpierw przygotuj przestrzeń Rady Reprezentantów.');
        }

        $transaction = Consultation::getDb()->beginTransaction();
        try {
            $space = self::copy($rada, $title, 'zjazd-' . substr($firstDay, 0, 7));
            Groups::prepare($space, Settings::MODE_ZJAZD);
            $settings = Groups::settings($space);
            $settings->promFirstDay = $firstDay;
            $settings->promLastDay = $lastDay;
            $settings->startLayoutType = ConsultationSettings::START_LAYOUT_AGENDA_LONG;
            Groups::saveSettings($space, $settings);

            foreach (self::AGENDA as $position => $name) {
                $item = new ConsultationAgendaItem();
                $item->consultationId = $space->id;
                $item->parentItemId = null;
                $item->position = $position;
                $item->code = '#';
                $item->title = $name;
                $item->save();
            }
            self::apply($space, time());
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $site->refresh();
        return $space;
    }

    public static function changeZjazd(Consultation $space, string $title, string $firstDay, string $lastDay): void
    {
        self::assertZjazd($space);
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 150) {
            throw new FormError('Podaj nazwę Zjazdu (do 150 znaków).');
        }
        [$firstDay, $lastDay] = self::checkedDates($firstDay, $lastDay);
        $settings = Groups::settings($space);
        if (self::expectedState(self::with($settings, $firstDay, $lastDay), time()) !== self::OPEN) {
            Votings::assertNothingOpen($space);
        }
        $settings->promFirstDay = $firstDay;
        $settings->promLastDay = $lastDay;
        $settings->promForced = null;
        $space->title = $title;
        $space->titleShort = mb_substr($title, 0, Consultation::TITLE_SHORT_MAX_LEN);
        Groups::saveSettings($space, $settings);
        self::apply($space, time());
    }

    private static function with(Settings $settings, string $firstDay, string $lastDay): Settings
    {
        $copy = clone $settings;
        $copy->promFirstDay = $firstDay;
        $copy->promLastDay = $lastDay;
        $copy->promForced = null;
        return $copy;
    }

    /** @param string $state self::OPEN or self::CLOSED */
    public static function force(Consultation $space, string $state): void
    {
        self::assertZjazd($space);
        if ($state === self::CLOSED) {
            Votings::assertNothingOpen($space);
        }
        $settings = Groups::settings($space);
        $settings->promForced = $state;
        Groups::saveSettings($space, $settings);
        self::apply($space, time());
    }

    public static function isEmpty(Consultation $space): bool
    {
        return $space->motions === [] && Groups::settings($space)->promVotings === [];
    }

    /** Null if the Zjazd may be deleted, otherwise what has to be done before */
    public static function deletionProblem(Consultation $space): ?string
    {
        $settings = Groups::settings($space);
        if (self::isEmpty($space)) {
            return null;
        }
        if (self::state($space) !== self::CLOSED) {
            return 'Najpierw zamknij Zjazd.';
        }
        return $settings->promArchivedAt === null ? 'Najpierw pobierz archiwum.' : null;
    }

    public static function deletesAt(Consultation $space): ?int
    {
        $closedAt = Groups::settings($space)->promClosedAt;
        return $closedAt === null ? null : $closedAt + self::DELETE_AFTER_DAYS * 86400;
    }

    public static function archive(Consultation $space, User $author): string
    {
        self::assertZjazd($space);
        Votings::completeResults($space);
        $content = Protocol::archive($space, $author);
        if (self::state($space) === self::CLOSED) {
            $settings = Groups::settings($space);
            $settings->promArchivedAt = time();
            Groups::saveSettings($space, $settings);
        }
        return $content;
    }

    /** For good. The accounts of the participants stay, as they are needed in the Rada */
    public static function delete(Consultation $space): void
    {
        self::assertZjazd($space);
        if ($problem = self::deletionProblem($space)) {
            throw new FormError($problem);
        }
        $rada = self::rada($space->site);
        if (!$rada) {
            throw new FormError('Najpierw utwórz przestrzeń Rady Reprezentantów.');
        }
        $transaction = Consultation::getDb()->beginTransaction();
        try {
            Purge::space($space);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $space->site->refresh();
    }

    /**
     * Deletes a closed Zjazd when its time has come, and reminds the administration of the archive before
     *
     * @return bool true if it has been deleted
     */
    public static function cleanUp(Consultation $space, int $now): bool
    {
        if (!Groups::isPrepared($space) || Groups::settings($space)->promMode !== Settings::MODE_ZJAZD || self::state($space) !== self::CLOSED || !self::rada($space->site)) {
            return false;
        }
        $deletesAt = self::deletesAt($space);
        if ($deletesAt === null) {
            return false;
        }
        $problem = self::deletionProblem($space);
        if ($now >= $deletesAt && $problem === null) {
            self::delete($space);
            return true;
        }
        if ($problem !== null) {
            $how = "\n\nArchiwum pobierzesz w Panelu PROM, w zakładce „Rada i Zjazdy”. Są w nim projekt protokołu, protokoły głosowań oraz wszystkie dokumenty i poprawki.";
            if ($now >= $deletesAt) {
                self::mail($space, 'overdue', 'Zjazd czeka na usunięcie – pobierz archiwum', 'Minął termin usunięcia Zjazdu „' . $space->title . '”, ale nikt nie pobrał jego archiwum. Bez tego platforma niczego nie usunie.' . $how);
            } elseif ($now >= $deletesAt - 3 * 86400) {
                self::mail($space, 'soon', 'Pobierz archiwum Zjazdu', 'Zjazd „' . $space->title . '” ma zostać usunięty z platformy ' . Circulation::format($deletesAt) . ', a nikt nie pobrał jeszcze jego archiwum.' . $how);
            } else {
                self::mail($space, 'closed', 'Zjazd zamknięty – pobierz archiwum', 'Zjazd „' . $space->title . '” jest zamknięty. Pobierz jego archiwum. Po pobraniu Zjazd zostanie usunięty z platformy ' . Circulation::format($deletesAt) . ', razem z dokumentami i głosowaniami.' . $how);
            }
        }
        return false;
    }

    private static function mail(Consultation $space, string $occasion, string $subject, string $text): void
    {
        $settings = Groups::settings($space);
        if (isset($settings->promMails[$occasion])) {
            return;
        }
        // Noted before sending: a failure must not mail everybody again every minute
        $settings->promMails[$occasion] = time();
        Groups::saveSettings($space, $settings);
        $link = rtrim(AntragsgruenApp::getInstance()->domainPlain, '/') . '/' . self::rada($space->site)?->urlPath;
        foreach (Circulation::admins($space) as $user) {
            try {
                MailTools::sendWithLog(EMailLog::TYPE_OTHER, $space, (string)$user->email, $user->id, '[PROM] ' . $subject, "Cześć,\n\n" . $text . "\n\nPlatforma: " . $link . "\n\nPROM");
            } catch (\Throwable $e) {
                \Yii::error('PROM: e-mail to user ' . $user->id . ' failed: ' . $e->getMessage());
            }
        }
    }

    private static function assertZjazd(Consultation $space): void
    {
        if (!Groups::isPrepared($space) || Groups::settings($space)->promMode !== Settings::MODE_ZJAZD) {
            throw new FormError('To nie jest przestrzeń Zjazdu.');
        }
    }
}
