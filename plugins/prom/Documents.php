<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{Amendment, Consultation, ConsultationLog, IMotion, Motion, User, VotingBlock};
use app\models\exceptions\FormError;
use yii\db\Query;

/**
 * Finished documents do not stay in the Rada: the administration downloads their protocol and removes them for good,
 * with all versions, amendments and votes.
 */
class Documents
{
    /** @return Motion[] all versions of a document, newest first */
    public static function versions(Consultation $consultation, Motion $motion): array
    {
        $versions = [];
        $queue = [$motion];
        while ($queue) {
            $current = array_shift($queue);
            if (isset($versions[$current->id])) {
                continue;
            }
            $versions[$current->id] = $current;
            foreach ($consultation->motions as $other) {
                if ($other->parentMotionId === $current->id || $current->parentMotionId === $other->id) {
                    $queue[] = $other;
                }
            }
        }
        krsort($versions);
        return array_values($versions);
    }

    /** @return Motion[][] documents as lists of their versions, oldest document first */
    public static function all(Consultation $consultation): array
    {
        $documents = [];
        $seen = [];
        foreach ($consultation->motions as $motion) {
            if (isset($seen[$motion->id]) || $motion->status === IMotion::STATUS_DRAFT) {
                continue;
            }
            $versions = self::versions($consultation, $motion);
            foreach ($versions as $version) {
                $seen[$version->id] = true;
            }
            $documents[] = $versions;
        }
        usort($documents, fn (array $a, array $b): int => self::date($a) <=> self::date($b));
        return $documents;
    }

    /** @param Motion[] $versions */
    public static function date(array $versions): int
    {
        return max(array_map(fn (Motion $motion): int => (int)strtotime((string)($motion->datePublication ?: $motion->dateCreation)), $versions));
    }

    /**
     * @param Motion[] $versions
     * @return array<Motion|Amendment> everything that may have been voted on
     */
    public static function items(array $versions): array
    {
        $items = [];
        foreach ($versions as $motion) {
            array_push($items, $motion, ...$motion->amendments);
        }
        return $items;
    }

    /** @param Motion[] $versions */
    public static function inUse(Consultation $consultation, array $versions): ?string
    {
        $ids = array_map(fn (Motion $motion): int => $motion->id, $versions);
        foreach (Groups::settings($consultation)->promCirculations as $data) {
            if (!in_array($data['stage'], [Circulation::DONE, Circulation::CANCELLED], true) && array_intersect($ids, array_filter([$data['motionId'] ?? null, $data['finalMotionId'] ?? null]))) {
                return 'trwa głosowanie obiegowe';
            }
        }
        foreach (self::items($versions) as $item) {
            $voting = $item->votingBlockId ? $consultation->getVotingBlock($item->votingBlockId) : null;
            if ($voting && !$voting->isClosed()) {
                return $voting->votingStatus === VotingBlock::STATUS_OPEN ? 'trwa głosowanie' : 'czeka na głosowanie';
            }
        }
        return null;
    }

    /**
     * The result of the last voting on the document itself, if there was one
     *
     * @param Motion[] $versions
     */
    public static function result(Consultation $consultation, array $versions): ?string
    {
        foreach ($versions as $motion) {
            $voting = $motion->votingBlockId ? $consultation->getVotingBlock($motion->votingBlockId) : null;
            if ($voting?->isClosed() && Votings::meta($voting) !== []) {
                return Protocol::decision($voting, $motion);
            }
        }
        return null;
    }

    /**
     * Changes whenever something changes that belongs into the protocol
     *
     * @param Motion[] $versions
     */
    private static function fingerprint(Consultation $consultation, array $versions): string
    {
        $votings = Groups::settings($consultation)->promVotings;
        return md5((string)json_encode(array_map(fn (IMotion $item): array => [
            $item::class, $item->id, $item->status, $item->votingStatus, $item->titlePrefix, $item->dateContentModification,
            $item->votingBlockId, $votings[$item->votingBlockId]['closedAt'] ?? null,
        ], self::items($versions))));
    }

    /** @param Motion[] $versions */
    public static function isExported(Consultation $consultation, array $versions): bool
    {
        return (Groups::settings($consultation)->promExported[$versions[0]->id] ?? null) === self::fingerprint($consultation, $versions);
    }

    /**
     * @param int[] $ids of the newest versions
     * @return Motion[][]
     */
    private static function selected(Consultation $consultation, array $ids): array
    {
        $selected = array_values(array_filter(self::all($consultation), fn (array $versions): bool => in_array($versions[0]->id, $ids, true)));
        if ($selected === []) {
            throw new FormError('Zaznacz co najmniej jeden dokument.');
        }
        return $selected;
    }

    /** @param int[] $ids of the newest versions */
    public static function export(Consultation $consultation, array $ids, User $author): string
    {
        $selected = self::selected($consultation, $ids);
        $content = Protocol::documents($consultation, $selected, $author);
        $settings = Groups::settings($consultation);
        foreach ($selected as $versions) {
            $settings->promExported[$versions[0]->id] = self::fingerprint($consultation, $versions);
        }
        Groups::saveSettings($consultation, $settings);
        return $content;
    }

    /**
     * Drafts, e.g. of merging amendments, belong to the document as well but are not part of $consultation->motions
     *
     * @param int[] $ids
     * @return int[]
     */
    private static function withHidden(Consultation $consultation, array $ids): array
    {
        do {
            $count = count($ids);
            $children = (new Query())->select('id')->from(Motion::tableName())->where(['consultationId' => $consultation->id, 'parentMotionId' => $ids])->column();
            $ids = array_values(array_unique([...$ids, ...array_map('intval', $children)]));
        } while (count($ids) > $count);
        return $ids;
    }

    /** @param int[] $ids of the newest versions */
    public static function delete(Consultation $consultation, array $ids): void
    {
        $selected = self::selected($consultation, $ids);
        foreach ($selected as $versions) {
            $title = '„' . $versions[0]->getTitleWithPrefix() . '”';
            if ($reason = self::inUse($consultation, $versions)) {
                throw new FormError('Nie można usunąć dokumentu ' . $title . ': ' . $reason . '.');
            }
            if (!self::isExported($consultation, $versions)) {
                throw new FormError('Najpierw pobierz protokół dokumentu ' . $title . '. Jeśli już go masz, dokument zmienił się od tego czasu i trzeba pobrać protokół jeszcze raz.');
            }
        }

        $transaction = Consultation::getDb()->beginTransaction();
        try {
            $settings = Groups::settings($consultation);
            $motionIds = $amendmentIds = $votingIds = [];
            foreach ($selected as $versions) {
                unset($settings->promExported[$versions[0]->id]);
                foreach (self::items($versions) as $item) {
                    if ($item instanceof Motion) {
                        $motionIds[] = $item->id;
                    } else {
                        $amendmentIds[] = $item->id;
                    }
                    if ($item->votingBlockId) {
                        $votingIds[$item->votingBlockId] = true;
                    }
                }
            }
            $motionIds = self::withHidden($consultation, $motionIds);
            Purge::motions($consultation, $motionIds);

            // A voting may also have been about documents that stay
            $empty = [];
            foreach (array_keys($votingIds) as $votingId) {
                /** @var VotingBlock|null $voting */
                $voting = VotingBlock::findOne($votingId);
                if ($voting && Votings::items($voting) === []) {
                    $empty[] = $votingId;
                    unset($settings->promVotings[$votingId]);
                } elseif (isset($settings->promVotings[$votingId]['results'])) {
                    $gone = [...array_map(fn (int $id): string => 'motion' . $id, $motionIds), ...array_map(fn (int $id): string => 'amendment' . $id, $amendmentIds)];
                    $settings->promVotings[$votingId]['results'] = array_diff_key($settings->promVotings[$votingId]['results'], array_flip($gone));
                }
            }
            Purge::votings($consultation, $empty);

            $groupIds = [];
            foreach ($settings->promCirculations as $number => $data) {
                if (in_array($data['motionId'], $motionIds, true)) {
                    unset($settings->promCirculations[$number]);
                    foreach (Circulation::groupTitles($number) as $title) {
                        $groupIds[] = Groups::find($consultation, $title)?->id;
                    }
                }
            }
            Purge::userGroups(array_values(array_filter($groupIds)));

            self::deleteLog($consultation, $motionIds, $amendmentIds, $empty);
            Groups::saveSettings($consultation, $settings);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $consultation->flushCacheWithChildren(null);
    }

    /**
     * @param int[] $motionIds
     * @param int[] $amendmentIds
     * @param int[] $votingIds
     */
    public static function deleteLog(Consultation $consultation, array $motionIds, array $amendmentIds, array $votingIds): void
    {
        foreach ([
            [$motionIds, ConsultationLog::MOTION_ACTION_TYPES],
            [$amendmentIds, ConsultationLog::AMENDMENT_ACTION_TYPES],
            [$votingIds, ConsultationLog::VOTING_ACTION_TYPES],
        ] as [$ids, $types]) {
            if ($ids) {
                ConsultationLog::deleteAll(['consultationId' => $consultation->id, 'actionReferenceId' => $ids, 'actionType' => $types]);
            }
        }
    }
}
