<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\components\mail\Tools as MailTools;
use app\models\db\{Consultation, ConsultationUserGroup, EMailLog, IMotion, Motion, User, VotingBlock};
use app\models\exceptions\FormError;
use app\models\quorumType\IQuorumType;
use app\models\settings\{AntragsgruenApp, Privileges};

/**
 * A position adopted by the Rada Reprezentantów outside of a meeting (§ 40 ust. 5 Statutu):
 *
 *   amend -> amend_vote -> text -> final -> done
 *
 * Every stage has a deadline. prom/tick, run once a minute, moves a circulation on and sends the e-mails.
 */
class Circulation
{
    public const AMEND = 'amend';
    public const AMEND_VOTE = 'amend_vote';
    public const TEXT = 'text';
    public const FINAL = 'final';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';

    public const STAGES = [
        self::AMEND => 'Zgłaszanie poprawek i uwag',
        self::AMEND_VOTE => 'Głosowanie nad poprawkami',
        self::TEXT => 'Przygotowanie tekstu końcowego',
        self::FINAL => 'Głosowanie nad stanowiskiem',
        self::DONE => 'Zakończone',
        self::CANCELLED => 'Przerwane',
    ];

    public const MIN_FINAL_DAYS = 5;
    private const REMIND_BEFORE = 48 * 3600;

    public static function timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Europe/Warsaw');
    }

    /** The last second of a day */
    public static function endOfDay(string $date): int
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, self::timezone());
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new FormError('Podaj wszystkie daty w poprawnym formacie.');
        }
        return $parsed->setTime(23, 59, 59)->getTimestamp();
    }

    /** § 40 ust. 5: no less than five days from the day of the notification, which is not counted itself */
    public static function earliestFinalEnd(int $notifiedAt): int
    {
        return (new \DateTimeImmutable('@' . $notifiedAt))->setTimezone(self::timezone())
            ->modify('+' . self::MIN_FINAL_DAYS . ' days')->setTime(23, 59, 59)->getTimestamp();
    }

    public static function format(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(self::timezone())->format('d.m.Y, H:i');
    }

    public static function create(Consultation $consultation, int $motionId, string $amendUntil, string $amendVoteUntil, string $textUntil, string $finalUntil, int $now): int
    {
        $settings = Groups::settings($consultation);
        if ($settings->promMode !== Settings::MODE_RADA) {
            throw new FormError('Głosowanie obiegowe jest możliwe tylko w przestrzeni Rady Reprezentantów.');
        }
        $motion = $consultation->getMotion($motionId);
        if (!$motion || !$motion->isVisible()) {
            throw new FormError('Wybierz opublikowany projekt stanowiska.');
        }
        foreach ($settings->promCirculations as $existing) {
            if ($existing['motionId'] === $motion->id && !in_array($existing['stage'], [self::DONE, self::CANCELLED], true)) {
                throw new FormError('Ten projekt jest już w głosowaniu obiegowym.');
            }
        }
        if (array_sum(array_map('count', Groups::eligible($consultation))) === 0) {
            throw new FormError('Nikt nie ma jeszcze zatwierdzonego prawa głosu.');
        }

        $until = [
            self::AMEND => self::endOfDay($amendUntil),
            self::AMEND_VOTE => self::endOfDay($amendVoteUntil),
            self::TEXT => self::endOfDay($textUntil),
            self::FINAL => self::endOfDay($finalUntil),
        ];
        if ($until[self::AMEND] <= $now) {
            throw new FormError('Termin zgłaszania poprawek musi być w przyszłości.');
        }
        if ($until[self::AMEND_VOTE] <= $until[self::AMEND]) {
            throw new FormError('Głosowanie nad poprawkami musi kończyć się co najmniej dzień po terminie ich zgłaszania.');
        }
        if ($until[self::TEXT] < $until[self::AMEND_VOTE]) {
            throw new FormError('Tekst końcowy nie może być gotowy przed końcem głosowania nad poprawkami.');
        }
        if ($until[self::FINAL] < self::earliestFinalEnd($until[self::TEXT])) {
            throw new FormError('Głosowanie końcowe musi trwać co najmniej 5 dni od powiadomienia (§ 40 ust. 5 Statutu). Najwcześniejszy koniec: ' . self::format(self::earliestFinalEnd($until[self::TEXT])) . '.');
        }

        $motion->nonAmendable = 0;
        $motion->save();

        $settings->promCirculations[] = [
            'motionId' => $motion->id, 'finalMotionId' => null, 'title' => $motion->getTitleWithPrefix(),
            'stage' => self::AMEND, 'until' => $until, 'votings' => [], 'startedAt' => $now, 'sent' => [], 'late' => [],
        ];
        $number = array_key_last($settings->promCirculations);
        Groups::saveSettings($consultation, $settings);

        self::notify($consultation, $number, 'start', self::participants($consultation),
            'nowy projekt stanowiska – poprawki do ' . self::format($until[self::AMEND]),
            "Zarząd PROM poddaje projekt stanowiska głosowaniu obiegowemu.\n\nPoprawki i uwagi: do " . self::format($until[self::AMEND])
            . "\nGłosowanie nad poprawkami: do " . self::format($until[self::AMEND_VOTE])
            . "\nTekst końcowy: do " . self::format($until[self::TEXT])
            . "\nGłosowanie nad stanowiskiem: do " . self::format($until[self::FINAL])
            . "\n\nGłosują Delegaci członków zwyczajnych z zatwierdzonym prawem głosu. Pozostali mogą zgłaszać uwagi.", $motion);

        return $number;
    }

    /**
     * Several documents on the same dates. Each of them has votings and a protocol of its own.
     *
     * @param int[] $motionIds
     */
    public static function createAll(Consultation $consultation, array $motionIds, string $amendUntil, string $amendVoteUntil, string $textUntil, string $finalUntil, int $now): void
    {
        if ($motionIds === []) {
            throw new FormError('Zaznacz co najmniej jeden projekt.');
        }
        foreach ($motionIds as $motionId) {
            self::create($consultation, $motionId, $amendUntil, $amendVoteUntil, $textUntil, $finalUntil, $now);
        }
    }

    public static function tick(Consultation $consultation, int $now): void
    {
        foreach (array_keys(Groups::settings($consultation)->promCirculations) as $number) {
            // Read again on every step: each of them may save the settings
            for ($step = 0; $step < 5; $step++) {
                $before = Groups::settings($consultation)->promCirculations[$number]['stage'];
                self::advance($consultation, $number, $now);
                if (Groups::settings($consultation)->promCirculations[$number]['stage'] === $before) {
                    break;
                }
            }
            self::remind($consultation, $number, $now);
        }
    }

    private static function advance(Consultation $consultation, int $number, int $now): void
    {
        $data = Groups::settings($consultation)->promCirculations[$number];
        $motion = Motion::findOne($data['motionId']);
        if (!$motion || $now <= ($data['until'][$data['stage']] ?? PHP_INT_MAX)) {
            return;
        }

        switch ($data['stage']) {
            case self::AMEND:
                if (!$motion->nonAmendable) {
                    $motion->nonAmendable = 1;
                    $motion->save();
                }
                if (self::unscreened($motion) > 0) {
                    // Publishing them is a decision of the administration; going on would leave them out silently
                    self::notify($consultation, $number, 'unscreened', self::admins($consultation), 'poprawki czekają na publikację',
                        'Minął termin zgłaszania poprawek, a część z nich nie została opublikowana. Opublikuj je albo odrzuć. Głosowanie nad poprawkami rozpocznie się zaraz potem.', $motion);
                    return;
                }
                $amendments = array_values(array_filter($motion->getVisibleAmendmentsSorted(false), fn ($amendment): bool => $amendment->votingBlockId === null));
                if ($amendments === []) {
                    self::update($consultation, $number, ['stage' => self::TEXT]);
                    return;
                }
                // At least a full day, even if the publication of the amendments has delayed the start
                $end = max($data['until'][self::AMEND_VOTE], $now + 24 * 3600);
                $voting = self::openVoting($consultation, $number, VoteTypes::CIRCULATION_AMENDMENT, 'Poprawki: ' . $data['title'], $amendments, $now);
                self::update($consultation, $number, ['stage' => self::AMEND_VOTE], [self::AMEND_VOTE => $end], [self::AMEND_VOTE => $voting->id]);
                self::notify($consultation, $number, 'amend_vote', self::voters($consultation, $voting), 'głosowanie nad poprawkami do ' . self::format($end),
                    'Rozpoczęło się głosowanie nad poprawkami (' . count($amendments) . "). Głos można oddać i zmienić do " . self::format($end) . '.', $motion);
                return;

            case self::AMEND_VOTE:
                self::closeVoting($consultation, $number, self::AMEND_VOTE);
                self::update($consultation, $number, ['stage' => self::TEXT]);
                return;

            case self::TEXT:
                if (self::acceptedAmendments($motion) > 0) {
                    self::notify($consultation, $number, 'text_missing', self::admins($consultation), 'potrzebny tekst końcowy',
                        'Minął termin przygotowania tekstu końcowego. Połącz przyjęte poprawki z projektem i rozpocznij głosowanie w panelu PROM. Termin głosowania przesunie się tak, żeby trwało co najmniej 5 dni.', $motion);
                    return;
                }
                self::startFinal($consultation, $number, $motion->id, $now);
                return;

            case self::FINAL:
                self::closeVoting($consultation, $number, self::FINAL);
                self::update($consultation, $number, ['stage' => self::DONE]);
                self::notify($consultation, $number, 'done_admin', self::admins($consultation), 'głosowanie zakończone, pobierz protokół',
                    'Głosowanie obiegowe zakończyło się. Protokół trzeba przekazać uczestnikom w ciągu 7 dni.', $motion);
                return;
        }
    }

    public static function startFinal(Consultation $consultation, int $number, int $finalMotionId, int $now): void
    {
        $data = Groups::settings($consultation)->promCirculations[$number] ?? null;
        if (!$data || $data['stage'] !== self::TEXT) {
            throw new FormError('Głosowanie końcowe można rozpocząć dopiero po etapie poprawek.');
        }
        if (!isset(self::versions($consultation, $data['motionId'])[$finalMotionId])) {
            throw new FormError('Wybierz projekt albo jego nowszą wersję.');
        }
        $motion = $consultation->getMotion($finalMotionId);
        $motion->nonAmendable = 1;
        $motion->save();

        $end = max($data['until'][self::FINAL], self::earliestFinalEnd($now));
        $voting = self::openVoting($consultation, $number, VoteTypes::CIRCULATION, 'Stanowisko: ' . $motion->getTitleWithPrefix(), [$motion], $now);
        self::update($consultation, $number, ['stage' => self::FINAL, 'finalMotionId' => $motion->id], [self::FINAL => $end], [self::FINAL => $voting->id]);
        self::notify($consultation, $number, 'final', self::voters($consultation, $voting), 'głosowanie nad stanowiskiem do ' . self::format($end),
            "Rozpoczęło się głosowanie nad stanowiskiem. Możesz zagłosować: za, przeciw albo wstrzymać się.\n\nTermin: " . self::format($end)
            . "\nSposób: na platformie, po zalogowaniu na swoje konto.\n\nGłosowanie jest jawne, a lista głosów trafia do protokołu. Głosowanie jest ważne, gdy weźmie w nim udział co najmniej połowa uprawnionych.", $motion);
    }

    public static function cancel(Consultation $consultation, int $number): void
    {
        $data = Groups::settings($consultation)->promCirculations[$number] ?? null;
        if (!$data || in_array($data['stage'], [self::DONE, self::CANCELLED], true)) {
            throw new FormError('To głosowanie obiegowe już się zakończyło.');
        }
        foreach ($data['votings'] as $votingId) {
            $voting = $consultation->getVotingBlock($votingId);
            if ($voting?->votingStatus === VotingBlock::STATUS_OPEN) {
                $voting->closeVoting(publish: false);
            }
        }
        self::update($consultation, $number, ['stage' => self::CANCELLED]);
    }

    /** @return array<int, string> the draft and everything that has replaced it, newest first */
    public static function versions(Consultation $consultation, int $motionId): array
    {
        $versions = [];
        $queue = [$motionId];
        while ($queue) {
            $id = array_shift($queue);
            $motion = $consultation->getMotion($id);
            if ($motion && !isset($versions[$id])) {
                if ($id === $motionId || $motion->isVisible()) {
                    $versions[$id] = $motion->getTitleWithPrefix() . ' (wersja ' . $motion->version . ')';
                }
                foreach ($motion->replacedByMotions as $newer) {
                    $queue[] = $newer->id;
                }
            }
        }
        return array_reverse($versions, true);
    }

    public static function unscreened(Motion $motion): int
    {
        return count(array_filter($motion->amendments, fn ($amendment): bool => $amendment->isInScreeningProcess()));
    }

    private static function acceptedAmendments(Motion $motion): int
    {
        return count(array_filter($motion->amendments, fn ($amendment): bool => $amendment->votingStatus === IMotion::STATUS_ACCEPTED));
    }

    /** @return array<string, string> the lists of voters */
    public static function groupTitles(int $number): array
    {
        return [
            VoteTypes::CIRCULATION => 'Obieg ' . ($number + 1) . ' – stanowisko',
            VoteTypes::CIRCULATION_AMENDMENT => 'Obieg ' . ($number + 1) . ' – poprawki',
        ];
    }

    /** @param \app\models\db\IVotingItem[] $items */
    private static function openVoting(Consultation $consultation, int $number, string $type, string $title, array $items, int $now): VotingBlock
    {
        // The number of those entitled is the one of the day the voting starts (Regulamin Rady, § 2),
        // so the voting gets a list of its own that later approvals do not change
        $group = new ConsultationUserGroup();
        $group->siteId = $consultation->siteId;
        $group->consultationId = $consultation->id;
        $group->title = self::groupTitles($number)[$type];
        $group->position = 100;
        $group->selectable = 0;
        $group->save();
        $consultation->getAllAvailableUserGroups(); // without the cache, to find the new one
        Groups::setMembers($consultation, $group->title, array_merge(...array_values(Groups::eligible($consultation))));

        $voting = Votings::create($consultation, $title, ['type' => $type, 'rule' => 'razem', 'circulation' => $number], $group->title,
            VoteTypes::majority('razem'), IQuorumType::QUORUM_TYPE_HALF, $items);
        $voting->openVoting();
        return $voting;
    }

    private static function closeVoting(Consultation $consultation, int $number, string $stage): void
    {
        $data = Groups::settings($consultation)->promCirculations[$number];
        $voting = $consultation->getVotingBlock($data['votings'][$stage]);
        if (!$voting || $voting->votingStatus !== VotingBlock::STATUS_OPEN) {
            return;
        }
        // § 7 Regulaminu Rady: a vote cast after the deadline is not counted, but has to be named in the protocol
        $late = [];
        foreach ($voting->votes as $vote) {
            if (strtotime($vote->dateVote) > $data['until'][$stage]) {
                $late[] = ($vote->getUser()?->organization ?: $vote->getUser()?->name) . ' – głos po terminie';
                $vote->delete();
            }
        }
        $voting->refresh();
        Votings::close($voting);
        $settings = Groups::settings($consultation);
        $settings->promCirculations[$number]['late'][$stage] = array_values(array_unique($late));
        Groups::saveSettings($consultation, $settings);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, int> $until
     * @param array<string, int> $votings
     */
    private static function update(Consultation $consultation, int $number, array $values, array $until = [], array $votings = []): void
    {
        $settings = Groups::settings($consultation);
        $data = $values + $settings->promCirculations[$number];
        $data['until'] = $until + $data['until'];
        $data['votings'] = $votings + $data['votings'];
        $settings->promCirculations[$number] = $data;
        Groups::saveSettings($consultation, $settings);
    }

    private static function remind(Consultation $consultation, int $number, int $now): void
    {
        $data = Groups::settings($consultation)->promCirculations[$number];
        $stage = $data['stage'];
        $until = $data['until'][$stage] ?? null;
        if (!$until || $now > $until || $until - $now > self::REMIND_BEFORE) {
            return;
        }
        $motion = Motion::findOne($data['finalMotionId'] ?? $data['motionId']);
        if (!$motion) {
            return;
        }
        if ($stage === self::AMEND) {
            self::notify($consultation, $number, 'remind_amend', self::participants($consultation), 'przypomnienie: poprawki do ' . self::format($until),
                'Zbliża się termin zgłaszania poprawek i uwag: ' . self::format($until) . '.', $motion);
        } elseif ($stage === self::TEXT) {
            self::notify($consultation, $number, 'remind_text', self::admins($consultation), 'przypomnienie: tekst końcowy do ' . self::format($until),
                'Zbliża się termin przygotowania tekstu końcowego: ' . self::format($until) . '.', $motion);
        } elseif (isset($data['votings'][$stage])) {
            $voting = $consultation->getVotingBlock($data['votings'][$stage]);
            if (!$voting) {
                return;
            }
            $missing = array_filter(self::voters($consultation, $voting), function (User $user) use ($voting): bool {
                return count($voting->getAllVotesOfUser($user)) < count($voting->motions) + count($voting->amendments);
            });
            self::notify($consultation, $number, 'remind_' . $stage, $missing, 'przypomnienie: głosowanie do ' . self::format($until),
                'Nie mamy jeszcze Twojego głosu. Termin: ' . self::format($until) . '.', $motion);
        }
    }

    /** @return User[] */
    private static function participants(Consultation $consultation): array
    {
        $ids = [];
        foreach ([...Groups::DELEGATES, Groups::YOUTH] as $title) {
            $ids = array_merge($ids, Groups::ids($consultation, $title));
        }
        return self::users($ids);
    }

    /** @return User[] */
    public static function voters(Consultation $consultation, VotingBlock $voting): array
    {
        return self::users($voting->getVotingPolicy()->getAdmittedUserIds() ?? []);
    }

    /** @return User[] */
    public static function admins(Consultation $consultation): array
    {
        return array_values(array_filter(
            Votings::people($consultation),
            fn (User $user): bool => $user->hasPrivilege($consultation, Privileges::PRIVILEGE_CONSULTATION_SETTINGS, null)
        ));
    }

    /** @param int[] $ids @return User[] */
    private static function users(array $ids): array
    {
        return array_values(array_filter(array_map(fn (int $id): ?User => User::getCachedUser($id), array_unique($ids))));
    }

    /** Sends an e-mail once per circulation and occasion. @param User[] $users */
    private static function notify(Consultation $consultation, int $number, string $occasion, array $users, string $subject, string $text, Motion $motion): void
    {
        $settings = Groups::settings($consultation);
        if (isset($settings->promCirculations[$number]['sent'][$occasion])) {
            return;
        }
        // Noted before sending: a failure half way must not mail everybody again every minute
        $settings->promCirculations[$number]['sent'][$occasion] = ['at' => time(), 'count' => count($users), 'failed' => []];
        Groups::saveSettings($consultation, $settings);

        $title = $settings->promCirculations[$number]['title'];
        $link = rtrim(AntragsgruenApp::getInstance()->domainPlain, '/') . '/' . $consultation->urlPath;
        $failed = [];
        foreach ($users as $user) {
            try {
                MailTools::sendWithLog(EMailLog::TYPE_OTHER, $consultation, (string)$user->email, $user->id, '[PROM] ' . $subject,
                    "Cześć,\n\n" . $text . "\n\nProjekt: " . $title . "\nPlatforma: " . $link . "\n\nRada Reprezentantów PROM");
                // Addresses on the blocklist are skipped without an error
                $log = EMailLog::find()->where(['toUserId' => $user->id])->orderBy(['id' => SORT_DESC])->one();
                if ($log && $log->status !== EMailLog::STATUS_SENT) {
                    $failed[] = $user->name;
                }
            } catch (\Throwable $e) {
                \Yii::error('PROM: e-mail to user ' . $user->id . ' failed: ' . $e->getMessage());
                $failed[] = $user->name;
            }
        }
        if ($failed) {
            $settings = Groups::settings($consultation);
            $settings->promCirculations[$number]['sent'][$occasion]['failed'] = $failed;
            Groups::saveSettings($consultation, $settings);
        }
    }
}
