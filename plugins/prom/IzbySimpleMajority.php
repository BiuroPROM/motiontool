<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\IMotion;
use app\models\majorityType\IMajorityType;
use app\models\settings\VotingData;

class IzbySimpleMajority extends IMajorityType
{
    public static function getName(): string { return 'Zwykła większość w każdej Izbie'; }
    public static function getDescription(): string { return 'Zwykła większość w każdej Izbie'; }
    public static function getID(): int { return 101; }

    public function calculateResult(VotingData $votingData): int
    {
        if (!$votingData instanceof PromVotingData || !$votingData->izby) {
            return IMotion::STATUS_REJECTED;
        }
        foreach ($votingData->izby as $c) {
            if (!($c['yes'] > $c['no'])) {
                return IMotion::STATUS_REJECTED;
            }
        }
        return IMotion::STATUS_ACCEPTED;
    }
}
