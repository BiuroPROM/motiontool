<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{Amendment, AmendmentSection, Consultation, IMotion, IVotingItem, Motion, User, VotingBlock};
use app\models\exceptions\FormError;
use app\models\sectionTypes\TextSimple;

class Protocol
{
    private const BLANK = '..............................';

    private const ANSWERS = ['yes' => 'za', 'no' => 'przeciw', 'abstention' => 'wstrzymuję się', 'present' => 'obecna/obecny'];

    private static function openedAt(VotingBlock $voting): ?int
    {
        return $voting->getSettings()->openedTs;
    }

    private static function closedAt(VotingBlock $voting): ?int
    {
        return Votings::meta($voting)['closedAt'] ?? null;
    }

    private static function date(?int $timestamp): string
    {
        return $timestamp ? Circulation::format($timestamp) : self::BLANK;
    }

    private static function plain(string $html): string
    {
        $text = (string)preg_replace(['/<li[^>]*>/i', '/<(br|\/p|\/li|\/h\d|\/div)[^>]*>/i'], ['– ', "\n"], $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string)preg_replace(['/[ \t]+/', '/\n\s*\n+/'], [' ', "\n"], $text));
    }

    /** Also if the document has been deleted since; getMyMotion() returns nothing in that case */
    private static function motionOf(Amendment $amendment): Motion
    {
        /** @var Motion $motion */
        $motion = Motion::find()->where(['id' => $amendment->motionId])->one();
        return $motion;
    }

    private static function itemTitle(IVotingItem $item): string
    {
        return match (true) {
            $item instanceof Motion => $item->getTitleWithPrefix(),
            $item instanceof Amendment => 'Poprawka ' . $item->getFormattedTitlePrefix() . ' do: ' . self::motionOf($item)->getTitleWithPrefix(),
            default => (string)$item->title,
        };
    }

    private static function addMotionText(Docx $doc, Motion $motion): void
    {
        $texts = [];
        foreach ($motion->getSortedSections(true) as $section) {
            $text = self::plain((string)$section->getData());
            if ($text !== '') {
                $texts[] = [(string)$section->getSettings()->title, $text];
            }
        }
        foreach ($texts as [$title, $text]) {
            $doc->field(count($texts) > 1 ? $title : 'Tekst', "\n" . $text);
        }
    }

    /** Additions in [+ … +], deletions in [– … –] */
    private static function addAmendmentText(Docx $doc, Amendment $amendment): void
    {
        foreach ($amendment->getSortedSections(true) as $section) {
            /** @var AmendmentSection $section */
            $type = $section->getSectionType();
            if ($type instanceof TextSimple) {
                $html = $type->getAmendmentPlainHtml();
                $label = 'Zmiana';
                $text = self::plain((string)preg_replace(['/<ins[^>]*>/i', '/<\\/ins>/i', '/<del[^>]*>/i', '/<\\/del>/i'], ['[+', '+]', '[–', '–]'], $html));
            } else {
                $label = 'Zmiana: ' . $section->getSettings()->title;
                $new = self::plain($section->getData());
                $text = $new === self::plain((string)$section->getOriginalMotionSection()?->getData()) ? '' : $new;
            }
            if ($text !== '') {
                $doc->field($label, "\n" . $text);
            }
        }
        foreach (['Treść opisowa' => (string)$amendment->changeEditorial, 'Uzasadnienie' => (string)$amendment->changeExplanation] as $label => $html) {
            if (($text = self::plain($html)) !== '') {
                $doc->field($label, "\n" . $text);
            }
        }
    }

    /**
     * Everything the platform knows about the documents, before they are removed from it
     *
     * @param Motion[][] $documents lists of versions, newest first
     */
    public static function documents(Consultation $consultation, array $documents, User $author): string
    {
        $statuses = $consultation->getStatuses()->getStatusNames(true);
        $describe = function (Docx $doc, IMotion $item) use ($statuses): void {
            $doc->field('Zgłosili', $item->getInitiatorsStr() ?: '–');
            $doc->field('Data zgłoszenia', self::date((int)strtotime((string)$item->dateCreation)));
            $doc->field('Stan', $statuses[$item->status] ?? '–');
        };

        $doc = new Docx();
        $doc->title(count($documents) === 1 ? 'Protokół dokumentu' : 'Protokół dokumentów');
        $doc->text("Polska Rada Organizacji Młodzieżowych\n" . $consultation->title);
        $doc->text('Sporządzono ' . self::date(time()) . ', ' . $author->name . '. W poprawkach [+ … +] oznacza tekst dodany, a [– … –] tekst skreślony.');
        foreach ($documents as $versions) {
            $newest = $versions[0];
            $doc->heading($newest->getTitleWithPrefix());
            $describe($doc, $newest);
            $doc->field('Poprawek', (string)array_sum(array_map(fn (Motion $motion): int => count($motion->amendments), $versions)));
            self::addMotionText($doc, $newest);
            foreach (array_slice($versions, 1) as $older) {
                $doc->heading('Wcześniejsza wersja: ' . $older->getTitleWithPrefix() . ' (wersja ' . $older->version . ')');
                $describe($doc, $older);
                self::addMotionText($doc, $older);
            }
            foreach (array_reverse($versions) as $motion) {
                foreach ($motion->amendments as $amendment) {
                    $doc->heading('Poprawka ' . $amendment->getFormattedTitlePrefix() . ' do: ' . $motion->getTitleWithPrefix());
                    $describe($doc, $amendment);
                    self::addAmendmentText($doc, $amendment);
                }
            }

            $votings = [];
            foreach (array_reverse(Documents::items($versions)) as $item) {
                $voting = $item->votingBlockId ? $consultation->getVotingBlock($item->votingBlockId) : null;
                if ($voting?->isClosed() && isset(Votings::meta($voting)['results'][Votings::itemKey($item)])) {
                    $votings[$voting->id][] = $item;
                }
            }
            ksort($votings);
            foreach ($votings as $votingId => $items) {
                /** @var VotingBlock $voting */
                $voting = $consultation->getVotingBlock($votingId);
                $type = VoteTypes::describe(Votings::meta($voting)['type'], Groups::settings($consultation)->promMode);
                $doc->heading('Głosowanie: ' . $voting->title);
                $doc->field('Rodzaj', $type['name'] . ($type['basis'] !== '' ? ' (' . $type['basis'] . ')' : ''));
                $doc->field('Rozpoczęcie i zakończenie', self::date(self::openedAt($voting)) . ' – ' . self::date(self::closedAt($voting)));
                $doc->field('Wymagana większość', VoteTypes::majorityName($voting));
                self::addResults($doc, $voting, $items);
                self::addVoteList($doc, $voting, $items, 'Lista głosów');
            }
        }
        return $doc->build();
    }

    /** Everything about a Zjazd in one file, before it is deleted */
    public static function archive(Consultation $consultation, User $author): string
    {
        $files = ['Projekt protokolu Zjazdu.docx' => self::summary($consultation, $author)];
        $documents = Documents::all($consultation);
        if ($documents) {
            $files['Dokumenty i poprawki.docx'] = self::documents($consultation, $documents, $author);
        }
        foreach (Votings::all($consultation) as $voting) {
            if ($voting->isClosed() && self::items($voting) !== []) {
                $files['Glosowania/' . self::filename($voting)] = self::forVoting($voting, $author);
            }
        }
        return Docx::zip($files);
    }

    /** @return IVotingItem[] */
    private static function items(VotingBlock $voting): array
    {
        return Votings::items($voting);
    }

    public static function decision(VotingBlock $voting, IVotingItem $item): string
    {
        return match (Votings::outcome($voting, $item)) {
            IMotion::STATUS_ACCEPTED => 'przyjęto',
            IMotion::STATUS_REJECTED => 'nie przyjęto',
            IMotion::STATUS_QUORUM_MISSED => Module::isPresenceCheck($voting) ? 'brak kworum' : 'nie podjęto – brak kworum',
            IMotion::STATUS_QUORUM_REACHED => 'kworum stwierdzone',
            default => '–',
        };
    }

    public static function filename(VotingBlock $voting): string
    {
        return 'Protokol glosowania ' . $voting->id . '.docx';
    }

    public static function forVoting(VotingBlock $voting, User $author): string
    {
        if (!$voting->isClosed()) {
            throw new FormError('Protokół powstaje po zakończeniu głosowania.');
        }
        return in_array(Votings::meta($voting)['type'], [VoteTypes::CIRCULATION, VoteTypes::CIRCULATION_AMENDMENT], true)
            ? self::circulation($voting, $author)
            : self::meeting($voting, $author);
    }

    /** Załącznik nr 3 do Regulaminu Rady Reprezentantów, część B, points 1 to 11 in the same order */
    private static function circulation(VotingBlock $voting, User $author): string
    {
        $consultation = $voting->getMyConsultation();
        $meta = Votings::meta($voting);
        $data = Groups::settings($consultation)->promCirculations[$meta['circulation']];
        $final = $meta['type'] === VoteTypes::CIRCULATION;
        $stage = $final ? Circulation::FINAL : Circulation::AMEND_VOTE;
        $items = self::items($voting);
        $sent = $data['sent'][$final ? 'final' : 'amend_vote'] ?? null;
        $entitled = Votings::entitled($voting, $items[0]);
        $voters = count($voting->getVoterUserIds());

        $doc = new Docx();
        $doc->title('Protokół z głosowania obiegowego');
        $doc->text("Polska Rada Organizacji Młodzieżowych – Rada Reprezentantów\nZałącznik nr 3 do Regulaminu Rady Reprezentantów, część B");
        $doc->field('1. Oznaczenie głosowania oraz treść projektu', 'Głosowanie obiegowe nr ' . ($meta['circulation'] + 1) . ($final ? '' : ' (poprawki)') . ', ' . $data['title']);
        if ($final && $items[0] instanceof Motion) {
            self::addMotionText($doc, $items[0]);
        }
        $doc->field('2. Data rozpoczęcia i zakończenia głosowania', self::date(self::openedAt($voting)) . ' – ' . self::date($data['until'][$stage]));
        $doc->field('3. Sposób i data powiadomienia Delegatów uprawnionych do głosu', $sent
            ? 'poczta elektroniczna, ' . self::date($sent['at']) . ', liczba adresatów: ' . $sent['count'] . ($sent['failed'] ? '. Nie wysłano do: ' . implode(', ', $sent['failed']) : '')
            : self::BLANK);
        $doc->field('4. Liczba Delegatów uprawnionych do głosu wg stanu na dzień rozpoczęcia głosowania', (string)$entitled);
        $doc->field('5. Liczba Delegatów, którzy oddali głos', (string)$voters);

        if (count($items) === 1) {
            $result = Votings::result($voting, $items[0]);
            $cast = (int)$result->votesYes + (int)$result->votesNo + (int)$result->votesAbstention;
            $doc->field('6. Stwierdzenie ważności głosowania (udział co najmniej połowy uprawnionych)', $cast * 2 >= $entitled && $entitled > 0 ? 'tak' : 'nie');
            $doc->field('7. Liczba głosów za, przeciw i wstrzymujących się', 'za: ' . (int)$result->votesYes . ', przeciw: ' . (int)$result->votesNo . ', wstrzymujących się: ' . (int)$result->votesAbstention);
        } else {
            $doc->field('6–7. Ważność głosowania i liczba głosów', 'osobno dla każdej poprawki');
            $doc->table(['Poprawka', 'Ważne', 'Za', 'Przeciw', 'Wstrz.', 'Wynik'], array_map(function (IVotingItem $item) use ($entitled, $voting): array {
                $result = Votings::result($voting, $item);
                $cast = (int)$result->votesYes + (int)$result->votesNo + (int)$result->votesAbstention;
                return [self::itemTitle($item), $cast * 2 >= $entitled ? 'tak' : 'nie', (int)$result->votesYes, (int)$result->votesNo, (int)$result->votesAbstention, self::decision($voting, $item)];
            }, $items), [42, 10, 9, 11, 10, 18]);
        }
        $late = $data['late'][$stage] ?? [];
        $doc->field('8. Głosy nieuwzględnione wraz ze wskazaniem przyczyny', $late ? implode('; ', $late) : 'brak');
        if ($final) {
            $doc->field('9. Rozstrzygnięcie', Votings::outcome($voting, $items[0]) === IMotion::STATUS_ACCEPTED ? 'stanowisko przyjęte' : 'stanowisko nieprzyjęte');
        } else {
            $doc->field('9. Rozstrzygnięcie', implode('; ', array_map(fn (IVotingItem $item): string => self::itemTitle($item) . ' – ' . self::decision($voting, $item), $items)));
        }
        $doc->field('10. Imię i nazwisko osoby sporządzającej protokół', (string)$author->name);
        $doc->field('11. Data przekazania protokołu uczestnikom', self::BLANK . ' (nie później niż 7 dni od zakończenia głosowania)');
        self::addVoteList($doc, $voting, $items);

        return $doc->build();
    }

    /** @param IVotingItem[] $items */
    private static function addVoteList(Docx $doc, VotingBlock $voting, array $items, string $heading = 'Załącznik: lista głosów'): void
    {
        $doc->heading($heading);
        foreach ($items as $item) {
            if (count($items) > 1) {
                $doc->field('Dotyczy', self::itemTitle($item));
            }
            $rows = [];
            foreach ($voting->getVotesForVotingItem($item) as $vote) {
                $user = $vote->getUser();
                $rows[] = [$user->organization ?? '–', $user->name ?? '–', self::ANSWERS[$vote->getVoteForApi($voting->getAnswers())] ?? '–'];
            }
            sort($rows);
            $doc->table(['Organizacja', 'Delegat', 'Głos'], $rows, [45, 33, 22]);
        }
    }

    /** @return array{string[], array<array<string|int>>} */
    private static function izbyTable(PromVotingData $data): array
    {
        $rows = [];
        foreach ($data->izbyEligible ?? [] as $izba => $eligible) {
            $counts = $data->izby[$izba] ?? null;
            $rows[] = [$izba, $eligible, $data->izbyPresent[$izba] ?? 0, $counts['yes'] ?? '–', $counts['no'] ?? '–', $counts['abstention'] ?? '–'];
        }
        return [['Izba', 'Uprawnionych', 'Obecnych', 'Za', 'Przeciw', 'Wstrzymujących się'], $rows];
    }

    private static function addResult(Docx $doc, VotingBlock $voting, IVotingItem $item): void
    {
        $data = Votings::result($voting, $item);
        if ($data instanceof PromVotingData) {
            [$header, $rows] = self::izbyTable($data);
            if ($data->izby) {
                $doc->table($header, $rows, [24, 16, 14, 12, 14, 20]);
            } elseif ($rows) {
                $doc->table(array_slice($header, 0, 3), array_map(fn (array $row): array => array_slice($row, 0, 3), $rows), [40, 30, 30]);
            }
        }
        if (!Module::isPresenceCheck($voting)) {
            $doc->field('Łącznie', 'za: ' . (int)$data->votesYes . ', przeciw: ' . (int)$data->votesNo . ', wstrzymujących się: ' . (int)$data->votesAbstention);
        }
        if ($data->quorumReached !== null) {
            $doc->field('Kworum w każdej Izbie', $data->quorumReached ? 'tak' : 'nie');
        }
        $doc->field('Rozstrzygnięcie', self::decision($voting, $item));
    }

    /** @param IVotingItem[] $items */
    private static function addResults(Docx $doc, VotingBlock $voting, array $items): void
    {
        foreach ($items as $item) {
            if (count($items) > 1) {
                $doc->field('Dotyczy', self::itemTitle($item));
            }
            self::addResult($doc, $voting, $item);
        }
    }

    /** @param IVotingItem[] $items */
    private static function votedTogether(array $items): bool
    {
        return count($items) > 1 && $items[0]->getVotingData()->itemGroupSameVote !== null;
    }

    private static function meeting(VotingBlock $voting, User $author): string
    {
        $consultation = $voting->getMyConsultation();
        $mode = Groups::settings($consultation)->promMode;
        $type = VoteTypes::describe(Votings::meta($voting)['type'], $mode);
        $items = self::items($voting);

        $doc = new Docx();
        $doc->title(Module::isPresenceCheck($voting) ? 'Protokół sprawdzenia obecności' : 'Protokół głosowania');
        $doc->text("Polska Rada Organizacji Młodzieżowych\n" . $consultation->title);
        $doc->field('Oznaczenie', $voting->title);
        $doc->field('Rodzaj', $type['name']);
        if ($type['basis'] !== '') {
            $doc->field('Podstawa', $type['basis']);
        }
        $doc->field('Rozpoczęcie i zakończenie', self::date(self::openedAt($voting)) . ' – ' . self::date(self::closedAt($voting)));
        if (!Module::isPresenceCheck($voting)) {
            foreach ($items as $number => $item) {
                $doc->field('Treść' . (count($items) > 1 ? ', pozycja ' . ($number + 1) : ''), self::itemTitle($item));
                if ($item instanceof Motion) {
                    self::addMotionText($doc, $item);
                } elseif ($item instanceof Amendment) {
                    self::addAmendmentText($doc, $item);
                }
            }
            if (self::votedTogether($items)) {
                $doc->field('Sposób głosowania', 'jeden głos na wszystkie pozycje razem');
            }
            $doc->field('Wymagana większość', VoteTypes::majorityName($voting));
        }
        $doc->heading('Wynik');
        self::addResults($doc, $voting, $items);
        self::addVoteList($doc, $voting, $items);
        $doc->heading('Podpisy');
        $doc->field('Protokół sporządził(a)', $author->name . '    ' . self::BLANK);
        $doc->field($mode === Settings::MODE_RADA ? 'Prowadzący posiedzenie' : 'Przewodniczący obrad', self::BLANK);

        return $doc->build();
    }

    /** The parts of the protocol of a whole meeting the platform knows (§ 12 Regulaminu Zjazdu, § 8 Regulaminu Rady) */
    public static function summary(Consultation $consultation, User $author): string
    {
        $settings = Groups::settings($consultation);
        $zjazd = $settings->promMode !== Settings::MODE_RADA;
        $eligible = Groups::eligible($consultation);

        $doc = new Docx();
        $doc->title($zjazd ? 'Projekt protokołu Zjazdu Członków' : 'Projekt protokołu posiedzenia Rady Reprezentantów');
        $doc->text("Polska Rada Organizacji Młodzieżowych\n" . $consultation->title);
        $doc->text('Kropkami oznaczono miejsca do uzupełnienia.');
        $doc->field('Data, forma i miejsce', self::BLANK);
        $doc->field($zjazd ? 'Przewodniczący obrad i Sekretarz' : 'Prowadzący', self::BLANK);
        $doc->field('Prawidłowość zwołania', self::BLANK);
        $doc->field('Porządek obrad', self::BLANK);
        foreach ($eligible as $izba => $ids) {
            $doc->field('Uprawnionych do głosowania, ' . $izba, (string)count($ids));
        }

        $confirmed = [];
        $votings = array_filter(Votings::all($consultation), fn (VotingBlock $voting): bool => $voting->isClosed());
        usort($votings, fn (VotingBlock $a, VotingBlock $b): int => [self::openedAt($a), $a->id] <=> [self::openedAt($b), $b->id]);
        foreach ($votings as $voting) {
            if (Module::isPresenceCheck($voting)) {
                $confirmed = array_merge($confirmed, $voting->getVoterUserIds());
            }
        }
        $present = array_merge(...array_values(Groups::present($consultation)));
        $doc->heading('Uczestnicy');
        foreach (Groups::CATEGORIES as $category) {
            $rows = [];
            foreach (Votings::people($consultation) as $user) {
                if (!in_array($user->id, Groups::ids($consultation, $category), true)) {
                    continue;
                }
                $canVote = in_array($user->id, array_merge(...array_values($eligible)), true);
                $wasThere = in_array($user->id, $confirmed, true) || in_array($user->id, $present, true);
                $rows[] = [$user->organization ?: '–', $user->name, $canVote ? 'tak' : 'nie', $canVote ? ($wasThere ? 'tak' : 'nie') : self::BLANK];
            }
            if ($rows) {
                $doc->field($category, (string)count($rows));
                $doc->table(['Organizacja', 'Imię i nazwisko', 'Prawo głosu', 'Obecność'], $rows, [38, 32, 15, 15]);
            }
        }

        $doc->heading('Przebieg głosowań');
        $number = 0;
        foreach ($votings as $voting) {
            $meta = Votings::meta($voting);
            if (in_array($meta['type'], [VoteTypes::CIRCULATION, VoteTypes::CIRCULATION_AMENDMENT], true)) {
                continue; // they have a protocol of their own
            }
            $number++;
            $items = self::items($voting);
            if ($items === []) {
                continue;
            }
            $doc->field($number . '. ' . $voting->title, VoteTypes::describe($meta['type'], $settings->promMode)['name'] . ', ' . self::date(self::closedAt($voting)));
            self::addResults($doc, $voting, $items);
            foreach ($items as $item) {
                if ($item instanceof Motion && Votings::outcome($voting, $item) === IMotion::STATUS_ACCEPTED) {
                    self::addMotionText($doc, $item);
                }
            }
        }
        if ($settings->promLog) {
            $doc->heading('Zmiany obecności i przerwy');
            foreach ($settings->promLog as $entry) {
                $doc->text(Circulation::format($entry['at']) . ' – ' . $entry['text']);
            }
        }
        if ($zjazd) {
            $doc->field('Wyniki wyborów', self::BLANK . ' (sprawozdanie Komisji Skrutacyjno-Wyborczej)');
        }
        $doc->field('Zgłoszone odrębne stanowiska', self::BLANK);
        $doc->heading('Podpisy');
        $doc->field('Protokół sporządził(a)', $author->name . '    ' . self::BLANK);
        $doc->field($zjazd ? 'Przewodniczący obrad' : 'Prowadzący posiedzenie', self::BLANK);

        return $doc->build();
    }
}
