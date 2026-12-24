<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\Consultation;
use app\models\exceptions\Internal;
use app\models\settings\AntragsgruenApp;
use yii\db\Query;

/**
 * Removes documents and whole Zjazdy from the database for good. The application itself only hides what is deleted.
 *
 * Everything is deleted table by table, with the foreign keys switched on: a table forgotten here leads to an error
 * and a rollback, not to orphaned data. To be called within a transaction.
 */
class Purge
{
    /** @param int[] $ids */
    private static function delete(string $table, string $column, array $ids): void
    {
        if ($ids) {
            Consultation::getDb()->createCommand()->delete(self::table($table), [$column => $ids])->execute();
        }
    }

    /** @param int[] $ids */
    private static function detach(string $table, string $column, array $ids): void
    {
        if ($ids) {
            Consultation::getDb()->createCommand()->update(self::table($table), [$column => null], [$column => $ids])->execute();
        }
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    private static function ids(string $table, string $column, array $ids, string $select = 'id'): array
    {
        if (!$ids) {
            return [];
        }
        $found = (new Query())->select($select)->from(self::table($table))->where([$column => $ids])->andWhere(['not', [$select => null]])->column(Consultation::getDb());
        return array_values(array_unique(array_map('intval', $found)));
    }

    private static function table(string $name): string
    {
        return AntragsgruenApp::getInstance()->tablePrefix . $name;
    }

    /** @param int[] $ids */
    private static function speechQueues(string $column, array $ids): void
    {
        $queues = self::ids('speechQueue', $column, $ids);
        self::delete('speechQueueItem', 'queueId', $queues);
        self::delete('speechSubqueue', 'queueId', $queues);
        self::delete('speechQueue', 'id', $queues);
    }

    /** @param int[] $motionIds all versions of the documents */
    public static function motions(Consultation $consultation, array $motionIds): void
    {
        $amendmentIds = self::ids('amendment', 'motionId', $motionIds);
        // Proposed changes are stored as amendments, too, and are referenced from what they are proposed for
        do {
            $before = count($amendmentIds);
            $amendmentIds = array_values(array_unique([
                ...$amendmentIds,
                ...self::ids('motion', 'id', $motionIds, 'proposalReferenceId'),
                ...self::ids('motionProposal', 'motionId', $motionIds, 'proposalReferenceId'),
                ...self::ids('amendment', 'id', $amendmentIds, 'proposalReferenceId'),
                ...self::ids('amendmentProposal', 'amendmentId', $amendmentIds, 'proposalReferenceId'),
            ]));
        } while (count($amendmentIds) > $before);

        // These would take other documents with them, or prevent the deletion
        self::detach('motion', 'proposalReferenceId', $amendmentIds);
        self::detach('motion', 'parentMotionId', $motionIds);
        self::detach('amendment', 'proposalReferenceId', $amendmentIds);
        self::detach('amendment', 'amendingAmendmentId', $amendmentIds);
        self::detach('motionProposal', 'proposalReferenceId', $amendmentIds);
        self::detach('amendmentProposal', 'proposalReferenceId', $amendmentIds);
        self::detach('votingBlock', 'assignedToMotionId', $motionIds);

        foreach (['amendmentId' => $amendmentIds, 'motionId' => $motionIds] as $column => $ids) {
            self::delete('vote', $column, $ids);
            self::delete('debateItem', $column, $ids);
            self::speechQueues($column, $ids);
        }
        foreach (['amendmentAdminComment', 'amendmentComment', 'amendmentProposal', 'amendmentSection', 'amendmentSupporter', 'amendmentTag'] as $table) {
            self::delete($table, 'amendmentId', $amendmentIds);
        }
        self::delete('amendment', 'id', $amendmentIds);

        self::delete('motionCommentSupporter', 'motionCommentId', self::ids('motionComment', 'motionId', $motionIds));
        foreach (['motionAdminComment', 'motionComment', 'motionProposal', 'motionSection', 'motionSubscription', 'motionSupporter', 'motionTag'] as $table) {
            self::delete($table, 'motionId', $motionIds);
        }
        self::delete('motion', 'id', $motionIds);
    }

    /** @param int[] $votingIds */
    public static function votings(Consultation $consultation, array $votingIds): void
    {
        // The database would delete the documents along with the voting otherwise
        self::detach('motion', 'votingBlockId', $votingIds);
        self::detach('amendment', 'votingBlockId', $votingIds);
        self::delete('vote', 'votingBlockId', $votingIds);
        self::delete('vote', 'questionId', self::ids('votingQuestion', 'votingBlockId', $votingIds));
        self::delete('votingQuestion', 'votingBlockId', $votingIds);
        self::delete('debateItem', 'votingBlockId', $votingIds);
        self::delete('votingBlock', 'id', $votingIds);
    }

    /** @param int[] $groupIds */
    public static function userGroups(array $groupIds): void
    {
        self::delete('userGroup', 'groupId', $groupIds);
        self::delete('consultationUserGroup', 'id', $groupIds);
    }

    /** The user accounts belong to the site and stay */
    public static function space(Consultation $consultation): void
    {
        $id = [$consultation->id];
        if ($consultation->site->currentConsultationId === $consultation->id) {
            throw new Internal('PROM: głównej przestrzeni nie można usunąć.');
        }

        $motionIds = self::ids('motion', 'consultationId', $id);
        self::motions($consultation, $motionIds);
        self::votings($consultation, self::ids('votingBlock', 'consultationId', $id));
        self::delete('vote', 'questionId', self::ids('votingQuestion', 'consultationId', $id));
        self::delete('votingQuestion', 'consultationId', $id);
        self::delete('debateItem', 'consultationId', $id);
        self::speechQueues('consultationId', $id);

        self::delete('consultationAgendaItem', 'consultationId', $id);
        $typeIds = self::ids('consultationMotionType', 'consultationId', $id);
        self::delete('consultationFile', 'consultationId', $id);
        self::detach('consultationFileGroup', 'parentGroupId', self::ids('consultationFileGroup', 'consultationId', $id));
        self::delete('consultationFileGroup', 'consultationId', $id);
        self::delete('consultationText', 'motionTypeId', $typeIds);
        self::delete('consultationSettingsMotionSection', 'motionTypeId', $typeIds);
        self::delete('consultationMotionType', 'id', $typeIds);
        self::delete('consultationText', 'consultationId', $id);
        self::detach('consultationSettingsTag', 'parentTagId', self::ids('consultationSettingsTag', 'consultationId', $id));
        self::delete('consultationSettingsTag', 'consultationId', $id);
        self::delete('consultationLog', 'consultationId', $id);
        self::delete('userConsultationScreening', 'consultationId', $id);
        self::delete('userNotification', 'consultationId', $id);
        self::delete('backgroundJob', 'consultationId', $id);
        self::userGroups(self::ids('consultationUserGroup', 'consultationId', $id));
        self::delete('consultation', 'id', $id);
    }
}
