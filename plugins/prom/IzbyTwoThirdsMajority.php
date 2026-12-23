<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\IMotion;
use app\models\majorityType\IMajorityType;
use app\models\settings\VotingData;

/**
 * Two thirds of all votes cast in each Izba. An abstention is a vote cast (Regulamin Rady, zał. 3, część A pkt 6;
 * a blank ballot counts as an abstention and as valid), so it makes two thirds harder to reach.
 */
class IzbyTwoThirdsMajority extends IMajorityType
{
    public static function getName(): string { return '2/3 oddanych głosów w każdej Izbie'; }
    public static function getDescription(): string { return '2/3 w każdej Izbie'; }
    public static function getID(): int { return 102; }

    public function calculateResult(VotingData $votingData): int
    {
        if (!$votingData instanceof PromVotingData || !$votingData->izby) {
            return IMotion::STATUS_REJECTED;
        }
        foreach ($votingData->izby as $c) {
            if (!($c['yes'] > 0 && 3 * $c['yes'] >= 2 * ($c['yes'] + $c['no'] + $c['abstention']))) {
                return IMotion::STATUS_REJECTED;
            }
        }
        return IMotion::STATUS_ACCEPTED;
    }
}
