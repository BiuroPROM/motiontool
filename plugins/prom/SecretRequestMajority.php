<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\IMotion;
use app\models\majorityType\IMajorityType;
use app\models\settings\VotingData;

/** § 23 ust. 6: at least 10% of those present with a right to vote, and no fewer than three people */
class SecretRequestMajority extends IMajorityType
{
    public static function getName(): string
    {
        return 'Co najmniej 10% obecnych, nie mniej niż 3 osoby';
    }

    public static function getDescription(): string
    {
        return self::getName();
    }

    public static function getID(): int
    {
        return VoteTypes::MAJORITY_SECRET_REQUEST;
    }

    public static function threshold(int $present): int
    {
        return max(3, intdiv($present + 9, 10));
    }

    public function calculateResult(VotingData $votingData): int
    {
        if (!$votingData instanceof PromVotingData || $votingData->izbyPresent === null) {
            return IMotion::STATUS_REJECTED;
        }
        $needed = self::threshold(array_sum($votingData->izbyPresent));
        return $votingData->votesYes >= $needed ? IMotion::STATUS_ACCEPTED : IMotion::STATUS_REJECTED;
    }
}
