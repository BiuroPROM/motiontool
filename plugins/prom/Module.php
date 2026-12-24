<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\components\UrlHelper;
use app\controllers\ConsultationController;
use app\models\db\{Consultation, IVotingItem, User, VotingBlock};
use app\models\http\{RedirectResponse, ResponseInterface};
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
                     'protocol', 'summary', 'circulations', 'circulation-create', 'circulation-final', 'circulation-cancel',
                     'spaces', 'space-create', 'space-change', 'space-open', 'space-close', 'space-rada', 'space-archive', 'space-delete',
                     'documents', 'documents-protocol', 'documents-delete', 'votings-clear'] as $action) {
            $own[$dom . '<consultationPath:[\w_-]+>/prom/' . $action] = '/prom/panel/' . $action;
        }
        return $own + parent::getAllUrlRoutes($urls, $dom, $dommotion, $dommotionOld, $domamend, $domamendOld);
    }

    /** The start page is the Rada. Whoever only takes part in a Zjazd gets there right away */
    private static function otherHome(): ?Consultation
    {
        $current = Consultation::getCurrent();
        $user = User::getCurrentUser();
        if (!$current || !$user || Spaces::mayManage($current) || count($user->getUserGroupsForConsultation($current)) > 0) {
            return null;
        }
        $visible = Spaces::visible($current->site);
        $open = array_filter($visible, fn (Consultation $space): bool => Spaces::state($space) === Spaces::OPEN);
        return array_values($open)[0] ?? $visible[0] ?? null;
    }

    public static function canAccessConsultationAsUnprivilegedUser(?User $user, Consultation $consultation, ?string $controllerClass, ?string $actionId): ?bool
    {
        return $controllerClass === ConsultationController::class && $actionId === 'home' && self::otherHome() ? true : null;
    }

    public static function hasSiteHomePage(): bool
    {
        return self::otherHome() !== null;
    }

    public static function getSiteHomePage(): ?ResponseInterface
    {
        $space = self::otherHome();
        return $space ? new RedirectResponse(UrlHelper::createUrl('/consultation/index', $space)) : null;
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
