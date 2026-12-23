<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{Amendment, Consultation, IMotion, Motion, User, VotingBlock};
use app\models\exceptions\FormError;

/**
 * Cleaning up old documents. A document is removed with all its versions and amendments. It can be restored,
 * and the protocols of the votings on it remain available.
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

    /** @param Motion[] $versions */
    public static function inUse(Consultation $consultation, array $versions): ?string
    {
        $ids = array_map(fn (Motion $motion): int => $motion->id, $versions);
        foreach (Groups::settings($consultation)->promCirculations as $data) {
            if (!in_array($data['stage'], [Circulation::DONE, Circulation::CANCELLED], true) && array_intersect($ids, array_filter([$data['motionId'] ?? null, $data['finalMotionId'] ?? null]))) {
                return 'trwa głosowanie obiegowe';
            }
        }
        foreach ($versions as $motion) {
            foreach ([$motion, ...$motion->amendments] as $item) {
                $voting = $item->votingBlockId ? $consultation->getVotingBlock($item->votingBlockId) : null;
                if ($voting && !$voting->isClosed()) {
                    return $voting->votingStatus === VotingBlock::STATUS_OPEN ? 'trwa głosowanie' : 'czeka na głosowanie';
                }
            }
        }
        return null;
    }

    /**
     * @param int[] $ids of the newest versions
     * @return int number of documents
     */
    public static function delete(Consultation $consultation, array $ids): int
    {
        $selected = array_filter(self::all($consultation), fn (array $versions): bool => in_array($versions[0]->id, $ids, true));
        if ($selected === []) {
            throw new FormError('Zaznacz co najmniej jeden dokument.');
        }
        foreach ($selected as $versions) {
            if ($reason = self::inUse($consultation, $versions)) {
                throw new FormError('Nie można usunąć dokumentu „' . $versions[0]->getTitleWithPrefix() . '”: ' . $reason . '.');
            }
        }

        $transaction = Consultation::getDb()->beginTransaction();
        try {
            $deleted = [];
            foreach ($selected as $versions) {
                $deleted[$versions[0]->id] = [
                    'title' => $versions[0]->getTitleWithPrefix(),
                    'at' => time(),
                    'by' => User::getCurrentUser()?->name,
                    'amendments' => array_merge(...array_map(fn (Motion $motion): array => array_map(fn (Amendment $amendment): array => ['id' => $amendment->id, 'status' => $amendment->status], $motion->amendments), $versions)),
                    'versions' => array_map(fn (Motion $motion): array => ['id' => $motion->id, 'status' => $motion->status, 'slug' => $motion->slug], $versions),
                ];
                foreach ($versions as $motion) {
                    foreach ($motion->amendments as $amendment) {
                        $amendment->setDeleted(); // or they would still be shown as items of their votings, without a motion
                    }
                    $motion->setDeleted();
                }
            }
            // setDeleted() saves nothing in the settings, but other pages may have: always start from the current ones
            $settings = Groups::settings($consultation);
            $settings->promDeleted += $deleted;
            Groups::saveSettings($consultation, $settings);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $consultation->flushCacheWithChildren(null);
        return count($selected);
    }

    public static function restore(Consultation $consultation, int $id): void
    {
        $settings = Groups::settings($consultation);
        $entry = $settings->promDeleted[$id] ?? null;
        if (!$entry) {
            throw new FormError('Nie znaleziono usuniętego dokumentu.');
        }
        $restored = 0;
        foreach ($entry['versions'] as $version) {
            // findOne() leaves out deleted ones
            /** @var Motion|null $motion */
            $motion = Motion::find()->where(['id' => (int)$version['id'], 'consultationId' => $consultation->id])->one();
            if ($motion && (int)$motion->status === IMotion::STATUS_DELETED) {
                $motion->status = (int)$version['status'];
                $taken = $version['slug'] !== null && Motion::findOne(['consultationId' => $consultation->id, 'slug' => $version['slug']]);
                $motion->slug = $taken ? null : $version['slug'];
                $restored += (int)$motion->save();
            }
        }
        foreach ($entry['amendments'] as $data) {
            /** @var Amendment|null $amendment */
            $amendment = Amendment::find()->where(['id' => (int)$data['id']])->one();
            if ($amendment && (int)$amendment->status === IMotion::STATUS_DELETED) {
                $amendment->status = (int)$data['status'];
                $amendment->save();
            }
        }
        if ($restored !== count($entry['versions'])) {
            throw new FormError('Nie udało się przywrócić całego dokumentu.');
        }
        unset($settings->promDeleted[$id]);
        Groups::saveSettings($consultation, $settings);
        $consultation->flushCacheWithChildren(null);
    }
}
