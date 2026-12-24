<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\components\{LiveTools, ResourceLock};
use app\models\db\{Amendment, Consultation, IMotion, IVotingItem, Motion, User, VotingBlock, VotingQuestion};
use app\models\exceptions\FormError;
use app\models\quorumType\IQuorumType;
use app\models\settings\VotingBlock as VotingBlockSettings;
use app\models\votings\AnswerTemplates;

class Votings
{
    public static function item(VotingBlock $voting): ?IVotingItem
    {
        return self::items($voting)[0] ?? null;
    }

    /**
     * Includes documents that have been deleted after the voting: its protocol has to remain complete.
     *
     * @return IVotingItem[]
     */
    public static function items(VotingBlock $voting): array
    {
        return [
            ...array_filter($voting->questions, fn ($question): bool => !$question->isGeneralAbstention()),
            ...Motion::find()->where(['votingBlockId' => $voting->id])->orderBy('id')->all(),
            ...Amendment::find()->where(['votingBlockId' => $voting->id])->orderBy('id')->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function meta(VotingBlock $voting): array
    {
        return Groups::settings($voting->getMyConsultation())->promVotings[$voting->id] ?? [];
    }

    public static function find(Consultation $consultation, int $votingId): VotingBlock
    {
        $voting = $consultation->getVotingBlock($votingId);
        if (!$voting || !self::meta($voting)) {
            throw new FormError('Nie znaleziono głosowania.');
        }
        return $voting;
    }

    /** @return VotingBlock[] newest first */
    public static function all(Consultation $consultation): array
    {
        $votings = array_filter($consultation->votingBlocks, fn (VotingBlock $voting): bool => self::meta($voting) !== []);
        usort($votings, fn (VotingBlock $a, VotingBlock $b): int => $b->id <=> $a->id);
        return $votings;
    }

    public static function openPresenceCheck(Consultation $consultation): ?VotingBlock
    {
        foreach (self::all($consultation) as $voting) {
            if ($voting->votingStatus === VotingBlock::STATUS_OPEN && self::meta($voting)['type'] === VoteTypes::PRESENCE) {
                return $voting;
            }
        }
        return null;
    }

    /** Presence and rights must not change while people are voting on the basis of them */
    public static function assertNothingOpen(Consultation $consultation, bool $includePresence = true): void
    {
        foreach (self::all($consultation) as $voting) {
            $type = self::meta($voting)['type'];
            if ($voting->votingStatus !== VotingBlock::STATUS_OPEN || in_array($type, [VoteTypes::CIRCULATION, VoteTypes::CIRCULATION_AMENDMENT], true)) {
                continue; // circulation votings have a list of voters of their own
            }
            if ($includePresence || $type !== VoteTypes::PRESENCE) {
                throw new FormError('Najpierw zakończ otwarte głosowanie: „' . $voting->title . '”.');
            }
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param IVotingItem[] $items
     */
    public static function create(Consultation $consultation, string $title, array $meta, string $voters, int $majority, int $quorum, array $items = [], bool $presence = false, bool $together = false): VotingBlock
    {
        Groups::assertSpaceLeft($consultation);
        $settings = Groups::settings($consultation);

        $voting = new VotingBlock();
        $voting->consultationId = $consultation->id;
        $voting->position = VotingBlock::getNextAvailablePosition($consultation);
        $voting->setTitle($title);
        $voting->majorityType = $majority;
        $voting->quorumType = $quorum;
        $voting->votesPublic = $presence ? VotingBlock::VOTES_PUBLIC_ADMIN : $settings->promVotesPublic;
        $voting->resultsPublic = VotingBlock::RESULTS_PUBLIC_YES;
        $voting->setAnswerTemplate($presence ? AnswerTemplates::TEMPLATE_PRESENT : AnswerTemplates::TEMPLATE_YES_NO_ABSTENTION);
        $voting->setVotingPolicy(Groups::policy($consultation, $voting, [$voters]));
        $voting->votingStatus = VotingBlock::STATUS_PREPARING;
        $blockSettings = $voting->getSettings();
        $blockSettings->votesNames = VotingBlockSettings::VOTES_NAMES_ORGANIZATION;
        $voting->setSettings($blockSettings);
        if (!$voting->save()) {
            throw new FormError($voting->getErrors());
        }

        if ($items === []) {
            $question = new VotingQuestion();
            $question->consultationId = $consultation->id;
            $question->title = $meta['question'] ?? $title;
            $question->votingBlockId = $voting->id;
            $question->save();
        }
        $groupId = $together && count($items) > 1 ? uniqid() : null;
        foreach ($items as $item) {
            $item->addToVotingBlock($voting, true);
            if ($groupId) {
                // One vote that counts for all of them
                $data = $item->getVotingData();
                $data->itemGroupSameVote = $groupId;
                $data->itemGroupName = $title;
                $item->setVotingData($data);
                $item->save();
            }
        }

        $settings->promVotings[$voting->id] = $meta;
        Groups::saveSettings($consultation, $settings);
        $consultation->refresh();
        $voting->refresh();

        return $voting;
    }

    /** What may be voted on: everything published that is not part of another voting yet. @return array<string, string> */
    public static function selectableItems(Consultation $consultation): array
    {
        $items = [];
        foreach ($consultation->motions as $motion) {
            if (!$motion->isVisible() || in_array($motion->status, [IMotion::STATUS_WITHDRAWN, IMotion::STATUS_MODIFIED], true)) {
                continue;
            }
            if ($motion->votingBlockId === null && !$motion->getMyMotionType()->amendmentsOnly) {
                $items['motion-' . $motion->id] = $motion->getTitleWithPrefix();
            }
            foreach ($motion->getVisibleAmendmentsSorted(false) as $amendment) {
                if ($amendment->votingBlockId === null) {
                    $items['amendment-' . $amendment->id] = 'Poprawka ' . $amendment->getFormattedTitlePrefix() . ' do: ' . $motion->getTitleWithPrefix();
                }
            }
        }
        return $items;
    }

    /** @param string[] $itemKeys keys of selectableItems() */
    public static function createFromPanel(Consultation $consultation, string $type, string $title, array $itemKeys, bool $together): VotingBlock
    {
        $settings = Groups::settings($consultation);
        $definition = VoteTypes::forMode($settings->promMode)[$type] ?? null;
        if (!$definition) {
            throw new FormError('Wybierz rodzaj głosowania.');
        }

        $selectable = self::selectableItems($consultation);
        $items = [];
        foreach (array_unique($itemKeys) as $itemKey) {
            if (!isset($selectable[$itemKey])) {
                throw new FormError('Tego dokumentu nie można teraz poddać pod głosowanie.');
            }
            [$kind, $id] = explode('-', $itemKey);
            /** @var Motion|Amendment $item */
            $item = $kind === 'motion' ? $consultation->getMotion($id) : $consultation->getAmendment((int)$id);
            // A change of the Statut is itself technically an amendment to it, so it may be either of the two
            if (is_a($item, Amendment::class) !== !empty($definition['amendment']) && $type !== 'statut' && empty($definition['mixed'])) {
                throw new FormError(is_a($item, Amendment::class)
                    ? 'Wybrano poprawkę. Rodzajem głosowania musi być „poprawka” albo „zmiana Statutu”.'
                    : 'Do tego rodzaju głosowania wybierz poprawkę, a nie cały dokument.');
            }
            $items[] = $item;
        }
        if ($items === [] && !empty($definition['mixed'])) {
            throw new FormError('Zaznacz dokumenty lub poprawki, nad którymi będzie głosowanie.');
        }

        $title = trim($title);
        if ($title === '') {
            $title = match (count($items)) {
                0 => $definition['name'],
                1 => $definition['name'] . ': ' . $selectable[reset($itemKeys)],
                default => $definition['name'] . ' (pozycji: ' . count($items) . ')',
            };
        }
        $rule = $definition['rule'];
        $quorum = IQuorumType::QUORUM_TYPE_NONE;
        if (VoteTypes::needsQuorum($rule)) {
            $quorum = $settings->promSecondDate && empty($definition['strict']) ? VoteTypes::QUORUM_IZBY_THIRD : VoteTypes::QUORUM_IZBY_HALF;
        }
        $meta = ['type' => $type, 'rule' => $rule, 'question' => trim(($definition['question'] ?? '') !== '' ? $definition['question'] . ($title !== $definition['name'] ? ' (' . $title . ')' : '') : $title)];

        return self::create($consultation, $title, $meta, Groups::PRESENT, VoteTypes::majority($rule), $quorum, $items, together: $together);
    }

    /** Null if the voting may be opened right away, otherwise what is missing */
    public static function openingProblem(VotingBlock $voting): ?string
    {
        $consultation = $voting->getMyConsultation();
        $settings = Groups::settings($consultation);
        if (Groups::ids($consultation, Groups::PRESENT) === []) {
            return 'Najpierw sprawdź obecność. Głosują tylko obecni.';
        }
        if (VoteTypes::needsFreshPresence(self::meta($voting)['rule'])) {
            foreach (self::all($consultation) as $other) {
                $meta = self::meta($other);
                if (($meta['closedAt'] ?? 0) > ($settings->promPresenceAt ?? 0) && VoteTypes::needsFreshPresence($meta['rule'])) {
                    return 'Od ostatniej uchwały nie sprawdzono obecności.';
                }
            }
        }
        return null;
    }

    public static function open(VotingBlock $voting, bool $despiteOldPresence = false): void
    {
        $consultation = $voting->getMyConsultation();
        if ($voting->votingStatus !== VotingBlock::STATUS_PREPARING) {
            throw new FormError('To głosowanie zostało już otwarte.');
        }
        self::assertNothingOpen($consultation);
        $problem = self::openingProblem($voting);
        if ($problem && (!$despiteOldPresence || Groups::ids($consultation, Groups::PRESENT) === [])) {
            throw new FormError($problem);
        }
        $voting->openVoting();
        LiveTools::sendVotingState($consultation, $voting);
    }

    public static function close(VotingBlock $voting): void
    {
        $consultation = $voting->getMyConsultation();
        if ($voting->votingStatus !== VotingBlock::STATUS_OPEN) {
            throw new FormError('To głosowanie nie jest otwarte.');
        }
        // Nobody's vote may be saved between the counting and the closing
        ResourceLock::lockVotingBlockForWrite($voting);
        try {
            $voting->refresh();
            $voting->closeVoting(publish: true);
        } finally {
            ResourceLock::releaseAllLocks();
        }

        $settings = Groups::settings($consultation);
        $settings->promVotings[$voting->id]['closedAt'] = time();
        $settings->promVotings[$voting->id]['results'] = self::snapshot($voting);
        Groups::saveSettings($consultation, $settings);
        LiveTools::sendVotingState($consultation, $voting);
    }

    /**
     * Merging amendments into a motion, or editing it, overwrites the voting data of the application with nothing but
     * the sums. The protocol needs all of it, so it is kept separately when the voting is closed.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function snapshot(VotingBlock $voting): array
    {
        $results = [];
        foreach ([...$voting->motions, ...$voting->amendments, ...$voting->questions] as $item) {
            $data = $item->getVotingData();
            $entitled = 0;
            foreach ($data->eligibilityList ?? [] as $group) {
                $entitled += count($group->users);
            }
            $results[self::itemKey($item)] = array_filter([
                'outcome' => $item->getVotingResult(),
                'entitled' => $entitled,
                'quorumReached' => $data->quorumReached,
                'votesYes' => $data->votesYes, 'votesNo' => $data->votesNo, 'votesAbstention' => $data->votesAbstention,
                'izby' => $data instanceof PromVotingData ? $data->izby : null,
                'izbyEligible' => $data instanceof PromVotingData ? $data->izbyEligible : null,
                'izbyPresent' => $data instanceof PromVotingData ? $data->izbyPresent : null,
            ], fn ($value): bool => $value !== null);
        }
        return $results;
    }

    /** A voting may also have been closed on the voting page of the application itself */
    public static function completeResults(Consultation $consultation): void
    {
        $settings = Groups::settings($consultation);
        $missing = array_filter(self::all($consultation), fn (VotingBlock $voting): bool => $voting->isClosed() && !isset(self::meta($voting)['results']));
        foreach ($missing as $voting) {
            $settings->promVotings[$voting->id]['closedAt'] ??= time();
            $settings->promVotings[$voting->id]['results'] = self::snapshot($voting);
        }
        if ($missing) {
            Groups::saveSettings($consultation, $settings);
        }
    }

    public static function itemKey(IVotingItem $item): string
    {
        return strtolower((new \ReflectionClass($item))->getShortName()) . $item->id;
    }

    /** The result as it was when the voting was closed */
    public static function result(VotingBlock $voting, IVotingItem $item): PromVotingData
    {
        $data = self::meta($voting)['results'][self::itemKey($item)] ?? null;
        if ($data === null) {
            throw new FormError('Brak zapisanego wyniku głosowania „' . $voting->title . '”. Zakończ głosowanie w panelu PROM.');
        }
        return new PromVotingData(array_diff_key($data, ['outcome' => 1, 'entitled' => 1]));
    }

    public static function outcome(VotingBlock $voting, IVotingItem $item): ?int
    {
        return self::meta($voting)['results'][self::itemKey($item)]['outcome'] ?? null;
    }

    public static function entitled(VotingBlock $voting, IVotingItem $item): int
    {
        return self::meta($voting)['results'][self::itemKey($item)]['entitled'] ?? 0;
    }

    public static function delete(VotingBlock $voting): void
    {
        if ($voting->votingStatus !== VotingBlock::STATUS_PREPARING) {
            throw new FormError('Usunąć można tylko głosowanie, które jeszcze się nie rozpoczęło.');
        }
        $consultation = $voting->getMyConsultation();
        $voting->deleteVoting();
        $settings = Groups::settings($consultation);
        unset($settings->promVotings[$voting->id]);
        Groups::saveSettings($consultation, $settings);
    }

    /** @return int[] finished votings without a document, or only with documents that have been removed */
    public static function clearable(Consultation $consultation): array
    {
        return array_values(array_map(fn (VotingBlock $voting): int => $voting->id, array_filter(self::all($consultation), fn (VotingBlock $voting): bool => $voting->isClosed()
            && !isset(self::meta($voting)['circulation'])
            && !array_filter(self::items($voting), fn (IVotingItem $item): bool => !is_a($item, VotingQuestion::class)))));
    }

    public static function summaryIsCurrent(Consultation $consultation): bool
    {
        $settings = Groups::settings($consultation);
        return $settings->promSummaryAt !== null
            && $settings->promSummaryAt >= max([0, ...array_map(fn (array $meta): int => $meta['closedAt'] ?? 0, array_values($settings->promVotings))]);
    }

    /** Presence checks and procedural votings would pile up in the Rada, which is never closed */
    public static function clear(Consultation $consultation): void
    {
        self::assertNothingOpen($consultation);
        $ids = self::clearable($consultation);
        if ($ids === []) {
            throw new FormError('Nie ma zakończonych głosowań do usunięcia. Głosowania nad dokumentami znikają razem z dokumentami.');
        }
        if (!self::summaryIsCurrent($consultation)) {
            throw new FormError('Najpierw pobierz projekt protokołu posiedzenia.');
        }
        $transaction = Consultation::getDb()->beginTransaction();
        try {
            Purge::votings($consultation, $ids);
            Documents::deleteLog($consultation, [], [], $ids);
            $settings = Groups::settings($consultation);
            $settings->promVotings = array_diff_key($settings->promVotings, array_flip($ids));
            $settings->promLog = [];
            $settings->promPresenceVotingId = null;
            Groups::saveSettings($consultation, $settings);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $consultation->flushCacheWithChildren(null);
    }

    public static function startPresence(Consultation $consultation): void
    {
        self::assertNothingOpen($consultation);
        if (array_sum(array_map('count', Groups::eligible($consultation))) === 0) {
            throw new FormError('Nikt nie ma jeszcze zatwierdzonego prawa głosu. Zrób to w zakładce „Uczestnicy”.');
        }
        $settings = Groups::settings($consultation);
        $number = 1 + count(array_filter($settings->promVotings, fn (array $meta): bool => $meta['type'] === VoteTypes::PRESENCE));
        $quorum = $settings->promSecondDate ? VoteTypes::QUORUM_IZBY_THIRD : VoteTypes::QUORUM_IZBY_HALF;
        if ($settings->promMode === Settings::MODE_RADA) {
            $quorum = IQuorumType::QUORUM_TYPE_NONE;
        }
        $voting = self::create(
            $consultation,
            'Sprawdzenie obecności nr ' . $number,
            ['type' => VoteTypes::PRESENCE, 'rule' => 'obecnosc', 'question' => 'Potwierdź swoją obecność'],
            Groups::VOTE,
            VoteTypes::majority('razem'),
            $quorum,
            presence: true
        );
        $voting->openVoting();
        LiveTools::sendVotingState($consultation, $voting);
    }

    public static function closePresence(Consultation $consultation): void
    {
        $voting = self::openPresenceCheck($consultation);
        if (!$voting) {
            throw new FormError('Sprawdzanie obecności nie jest otwarte.');
        }
        self::close($voting);

        $approved = Groups::ids($consultation, Groups::VOTE);
        Groups::setMembers($consultation, Groups::PRESENT, array_values(array_intersect($voting->getVoterUserIds(), $approved)));

        $settings = Groups::settings($consultation);
        $settings->promPresenceAt = time();
        $settings->promPresenceVotingId = $voting->id;
        Groups::saveSettings($consultation, $settings);
    }

    /** After a break nobody is present until they confirm it again */
    public static function startBreak(Consultation $consultation): void
    {
        self::assertNothingOpen($consultation);
        Groups::setMembers($consultation, Groups::PRESENT, []);
        $settings = Groups::settings($consultation);
        $settings->promPresenceAt = null;
        $settings->promPresenceVotingId = null;
        $settings->promLog[] = ['at' => time(), 'text' => 'Ogłoszono przerwę. Lista obecnych została wyczyszczona.'];
        Groups::saveSettings($consultation, $settings);
    }

    /**
     * @param array<int|string, string> $categories user ID => category
     * @param int[] $rights
     * @param int[] $present
     */
    public static function saveMembers(Consultation $consultation, array $categories, array $rights, array $present): void
    {
        self::assertNothingOpen($consultation);

        $byCategory = array_fill_keys(Groups::CATEGORIES, []);
        $byOrganization = [];
        $known = [];
        foreach (self::people($consultation) as $user) {
            $category = $categories[$user->id] ?? '';
            if (!isset($byCategory[$category])) {
                if (in_array($user->id, $rights, true)) {
                    throw new FormError($user->name . ': prawo głosu wymaga przypisania do Izby.');
                }
                continue;
            }
            $byCategory[$category][] = $user->id;
            $known[] = $user->id;
            if (!in_array($user->id, $rights, true)) {
                continue;
            }
            if (!in_array($category, Groups::IZBY, true)) {
                throw new FormError($user->name . ': prawo głosu mogą mieć tylko delegaci członków zwyczajnych (Izba Pierwsza i Izba Druga).');
            }
            $organization = mb_strtolower(trim((string)$user->organization));
            if ($organization === '') {
                throw new FormError($user->name . ': uzupełnij nazwę organizacji. Bez niej nie da się sprawdzić, czy organizacja ma tylko jeden głos.');
            }
            if (isset($byOrganization[$organization])) {
                throw new FormError('Organizacja „' . $user->organization . '” ma już osobę z prawem głosu: ' . $byOrganization[$organization] . '. Jedna organizacja ma jeden głos.');
            }
            $byOrganization[$organization] = $user->name;
        }
        $rights = array_values(array_intersect($rights, $known));
        $present = array_values(array_intersect($present, $rights));

        $before = Groups::ids($consultation, Groups::PRESENT);
        foreach ($byCategory as $title => $userIds) {
            Groups::setMembers($consultation, $title, $userIds);
        }
        Groups::setMembers($consultation, Groups::VOTE, $rights);
        Groups::setMembers($consultation, Groups::PRESENT, $present);

        $changes = [];
        foreach (array_diff($present, $before) as $userId) {
            $changes[] = User::getCachedUser($userId)?->name . ' (obecna/obecny)';
        }
        foreach (array_diff($before, $present) as $userId) {
            $changes[] = User::getCachedUser($userId)?->name . ' (nieobecna/nieobecny)';
        }
        if ($changes) {
            $settings = Groups::settings($consultation);
            $settings->promLog[] = ['at' => time(), 'text' => 'Ręczna zmiana obecności: ' . implode(', ', $changes)];
            Groups::saveSettings($consultation, $settings);
        }
    }

    /** @return User[] everybody with access to this space, sorted by organization */
    public static function people(Consultation $consultation): array
    {
        $people = [];
        foreach ($consultation->getAllAvailableUserGroups([], true) as $group) {
            foreach ($group->getUsersCached() as $user) {
                if ($user) {
                    $people[$user->id] = $user;
                }
            }
        }
        usort($people, fn (User $a, User $b): int => strnatcasecmp($a->organization . ' ' . $a->name, $b->organization . ' ' . $b->name));
        return $people;
    }
}
