<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{IVotingItem, VotingBlock};
use app\models\settings\VotingData;

/** What a voting was decided on. Written once when it is closed, so later changes of the groups do not alter it. */
class PromVotingData extends VotingData
{
    /** @var array<string, array<string, int>>|null */
    public ?array $izby = null;

    /** @var array<string, int>|null people with an approved right to vote */
    public ?array $izbyEligible = null;

    /** @var array<string, int>|null of those, the ones present */
    public ?array $izbyPresent = null;

    public function augmentWithResults(VotingBlock $voting, IVotingItem $votingItem): VotingData
    {
        // First, as the quorum calculated by the parent is not to be derived from numbers of an earlier round
        $this->izby = null;
        $this->izbyEligible = null;
        $this->izbyPresent = null;
        parent::augmentWithResults($voting, $votingItem);

        $consultation = $voting->getMyConsultation();
        if (Groups::isPrepared($consultation)) {
            $this->izbyEligible = array_map('count', Groups::eligible($consultation));
            $this->izbyPresent = Module::isPresenceCheck($voting)
                ? array_map('array_sum', Module::countByIzba($voting, $votingItem))
                : array_map('count', Groups::present($consultation));
        }
        $this->izby = Module::usesIzby($voting) ? Module::countByIzba($voting, $votingItem) : null;
        return $this;
    }

    public function mapToApiResults(VotingBlock $voting): array
    {
        return parent::mapToApiResults($voting) + ($this->izby ?? []);
    }
}
