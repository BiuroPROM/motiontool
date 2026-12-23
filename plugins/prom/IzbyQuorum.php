<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{IVotingItem, VotingBlock};
use app\models\quorumType\IQuorumType;

/**
 * A quorum every chamber has to reach on its own, established from the list of those entitled to vote and
 * the registered presence (§ 7 ust. 2 Regulaminu Zjazdu). It is always shown per chamber: a total could be
 * above the sum of both targets although one of the chambers has missed its own.
 */
abstract class IzbyQuorum extends IQuorumType
{
    abstract public static function threshold(int $eligible): int;

    public static function getDescription(): string
    {
        return static::getName();
    }

    /**
     * @param array<string, int> $eligible
     * @param array<string, int> $present
     */
    public static function isReached(array $eligible, array $present): bool
    {
        foreach ($eligible as $izba => $number) {
            if ($number === 0 || ($present[$izba] ?? 0) < static::threshold($number)) {
                return false;
            }
        }
        return $eligible !== [];
    }

    /** @return array{array<string, int>, array<string, int>} */
    private function numbers(VotingBlock $votingBlock, IVotingItem $votingItem): array
    {
        $data = $votingItem->getVotingData();
        if ($votingBlock->isClosed() && $data instanceof PromVotingData && $data->izbyEligible && $data->izbyPresent) {
            return [$data->izbyEligible, $data->izbyPresent];
        }
        $consultation = $votingBlock->getMyConsultation();
        $present = Module::isPresenceCheck($votingBlock)
            ? array_map('array_sum', Module::countByIzba($votingBlock, $votingItem))
            : array_map('count', Groups::present($consultation));

        return [array_map('count', Groups::eligible($consultation)), $present];
    }

    public function getQuorum(VotingBlock $votingBlock): ?int
    {
        return null;
    }

    public function getRelevantVotedCount(VotingBlock $votingBlock, IVotingItem $votingItem): ?int
    {
        return null;
    }

    public function getRelevantEligibleVotersCount(VotingBlock $votingBlock): int
    {
        return array_sum(array_map('count', Groups::eligible($votingBlock->getMyConsultation())));
    }

    public function getCustomQuorumTarget(VotingBlock $votingBlock): ?string
    {
        $parts = [];
        foreach (Groups::eligible($votingBlock->getMyConsultation()) as $izba => $userIds) {
            $parts[] = $izba . ': ' . static::threshold(count($userIds)) . ' z ' . count($userIds);
        }
        return implode(', ', $parts);
    }

    public function getCustomQuorumCurrent(VotingBlock $votingBlock, IVotingItem $votingItem): ?string
    {
        [$eligible, $present] = $this->numbers($votingBlock, $votingItem);
        $parts = [];
        foreach ($eligible as $izba => $number) {
            $parts[] = $izba . ' ' . ($present[$izba] ?? 0) . ' (min. ' . static::threshold($number) . ')';
        }
        return 'Obecni: ' . implode(', ', $parts);
    }

    public function hasReachedQuorum(VotingBlock $votingBlock, IVotingItem $votingItem): bool
    {
        $consultation = $votingBlock->getMyConsultation();
        $present = Module::isPresenceCheck($votingBlock)
            ? array_map('array_sum', Module::countByIzba($votingBlock, $votingItem))
            : array_map('count', Groups::present($consultation));

        return static::isReached(array_map('count', Groups::eligible($consultation)), $present);
    }
}
