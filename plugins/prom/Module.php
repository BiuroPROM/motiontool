<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{Consultation, IVotingItem, VotingBlock};
use app\models\settings\{Layout, VotingData};
use app\models\votings\AnswerTemplates;
use app\plugins\ModuleBase;

class Module extends ModuleBase
{
    public static function getConsultationSettingsClass(Consultation $consultation): string
    {
        return Settings::class;
    }

    public static function getForcedLayoutHooks(Layout $layoutSettings, ?Consultation $consultation): array
    {
        return [new LayoutHooks($layoutSettings, $consultation)];
    }

    public static function getActiveAssetBundles(\yii\web\Controller $controller): array
    {
        return [Assets::class];
    }

    public static function getAllUrlRoutes(array $urls, string $dom, string $dommotion, string $dommotionOld, string $domamend, string $domamendOld): array
    {
        $own = [$dom . '<consultationPath:[\w_-]+>/prom' => '/prom/panel/index'];
        foreach (['members', 'prepare', 'presence-start', 'presence-close', 'break', 'options', 'vote-create', 'vote-open', 'vote-close', 'vote-delete',
                     'protocol', 'summary', 'circulations', 'circulation-create', 'circulation-final', 'circulation-cancel'] as $action) {
            $own[$dom . '<consultationPath:[\w_-]+>/prom/' . $action] = '/prom/panel/' . $action;
        }
        return $own + parent::getAllUrlRoutes($urls, $dom, $dommotion, $dommotionOld, $domamend, $domamendOld);
    }

    public static function getAdditionalMajorityTypes(): array
    {
        return [
            VoteTypes::MAJORITY_IZBY_SIMPLE => IzbySimpleMajority::class,
            VoteTypes::MAJORITY_IZBY_TWO_THIRDS => IzbyTwoThirdsMajority::class,
            VoteTypes::MAJORITY_SECRET_REQUEST => SecretRequestMajority::class,
        ];
    }

    public static function getAdditionalQuorumTypes(): array
    {
        return [
            VoteTypes::QUORUM_IZBY_HALF => IzbyHalfQuorum::class,
            VoteTypes::QUORUM_IZBY_THIRD => IzbyThirdQuorum::class,
        ];
    }

    public static function getVotingDataClass(Consultation $consultation): ?string
    {
        return PromVotingData::class;
    }

    public static function usesIzby(VotingBlock $voting): bool
    {
        return in_array($voting->majorityType, [VoteTypes::MAJORITY_IZBY_SIMPLE, VoteTypes::MAJORITY_IZBY_TWO_THIRDS], true)
            || in_array($voting->quorumType, [VoteTypes::QUORUM_IZBY_HALF, VoteTypes::QUORUM_IZBY_THIRD], true);
    }

    public static function isPresenceCheck(VotingBlock $voting): bool
    {
        return $voting->getAnswerTemplate() === AnswerTemplates::TEMPLATE_PRESENT;
    }

    /** @return array<string, array<string, int>> Izba => answer => votes */
    public static function countByIzba(VotingBlock $voting, IVotingItem $item): array
    {
        $answers = $voting->getAnswers();
        $votes = $voting->getVotesForVotingItem($item);
        $result = [];
        foreach (Groups::eligible($voting->getMyConsultation()) as $izba => $userIds) {
            $counts = [];
            foreach ($answers as $answer) {
                $counts[$answer->apiId] = 0;
            }
            foreach ($votes as $vote) {
                if (in_array($vote->userId, $userIds, true)) {
                    // One organization, one vote (§ 19 ust. 2): a weight set by accident must not count
                    $counts[$vote->getVoteForApi($answers)]++;
                }
            }
            $result[$izba] = $counts;
        }
        return $result;
    }

    public static function calculateVoteResultsForApi(VotingBlock $voting, IVotingItem $item): ?array
    {
        if (!self::usesIzby($voting)) {
            return null;
        }
        $izby = self::countByIzba($voting, $item);
        $total = [];
        foreach ($izby as $counts) {
            foreach ($counts as $answer => $count) {
                $total[$answer] = ($total[$answer] ?? 0) + $count;
            }
        }
        return [VotingData::ORGANIZATION_DEFAULT => $total] + $izby;
    }
}
