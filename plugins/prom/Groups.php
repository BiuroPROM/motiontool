<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\{Consultation, ConsultationUserGroup, User, VotingBlock};
use app\models\exceptions\{FormError, Internal};
use app\models\policies\{IPolicy, UserGroups};

/**
 * Who somebody is (exactly one category), whether they were given a right to vote in this space, and
 * whether they are present are three separate questions, each answered by groups of its own.
 */
class Groups
{
    public const IZBA_1 = 'Izba Pierwsza';
    public const IZBA_2 = 'Izba Druga';
    public const IZBY = [self::IZBA_1, self::IZBA_2];

    public const ASSOCIATED = 'Członkowie stowarzyszeni';
    public const SUPPORTING = 'Członkowie wspierający';
    public const YOUTH = 'Przedstawiciele grup młodzieży';
    public const GUESTS = 'Organy PROM i goście';

    public const VOTE = 'Prawo głosu (zatwierdzone)';
    public const PRESENT = 'Obecni z prawem głosu';

    /** Member organizations: may submit drafts and amendments, comment and speak */
    public const DELEGATES = [self::IZBA_1, self::IZBA_2, self::ASSOCIATED, self::SUPPORTING];

    public const CATEGORIES = [self::IZBA_1, self::IZBA_2, self::ASSOCIATED, self::SUPPORTING, self::YOUTH, self::GUESTS];

    /** @var array<int, Settings> */
    private static array $settings = [];

    /**
     * The database layer may hold several objects for one and the same consultation (e.g. the one a voting points to).
     * All of them have to see the same settings here, or they would overwrite each other's changes.
     */
    public static function settings(Consultation $consultation): Settings
    {
        if (!isset(self::$settings[$consultation->id])) {
            $settings = $consultation->getSettings();
            if (!$settings instanceof Settings) {
                throw new Internal('PROM: the plugin is not active');
            }
            self::$settings[$consultation->id] = $settings;
        }
        return self::$settings[$consultation->id];
    }

    public static function saveSettings(Consultation $consultation, Settings $settings): void
    {
        self::$settings[$consultation->id] = $settings;
        $consultation->setSettings($settings);
        if (!$consultation->save()) {
            throw new Internal('PROM: could not save the settings');
        }
    }

    /** Far beyond any Zjazd; keeps the settings, which are read on every page, from growing without limit */
    public static function assertSpaceLeft(Consultation $consultation): void
    {
        if (strlen((string)json_encode(self::settings($consultation), JSON_PRETTY_PRINT)) > 1000000) {
            throw new FormError('W tej przestrzeni nie zmieści się więcej głosowań. Załóż nową, np. na kolejny rok.');
        }
    }

    public static function isPrepared(Consultation $consultation): bool
    {
        return self::settings($consultation)->promPreparedFor === $consultation->id;
    }

    public static function find(Consultation $consultation, string $title): ?ConsultationUserGroup
    {
        foreach ($consultation->getAllAvailableUserGroups([], true) as $group) {
            if ($group->title === $title && $group->consultationId === $consultation->id) {
                return $group;
            }
        }
        return null;
    }

    public static function get(Consultation $consultation, string $title): ConsultationUserGroup
    {
        $group = self::find($consultation, $title);
        if (!$group) {
            throw new FormError('Brak grupy „' . $title . '”. Najpierw przygotuj przestrzeń w panelu PROM.');
        }
        return $group;
    }

    /** @return int[] */
    public static function ids(Consultation $consultation, string $title): array
    {
        if (!self::isPrepared($consultation) && in_array($title, [self::VOTE, self::PRESENT], true)) {
            return [];
        }
        return array_map('intval', self::find($consultation, $title)?->getUserIds() ?? []);
    }

    /** @param int[] $userIds */
    public static function setMembers(Consultation $consultation, string $title, array $userIds): void
    {
        $group = self::get($consultation, $title);
        $current = array_map('intval', $group->getUserIds());
        foreach (array_diff($current, $userIds) as $userId) {
            User::findOne($userId)?->unlink('userGroups', $group, true);
        }
        foreach (array_diff($userIds, $current) as $userId) {
            User::findOne($userId)?->link('userGroups', $group);
        }
        $group->refresh();
        ConsultationUserGroup::flushUserIdCache();
    }

    /** @return array<string, int[]> Izba => everyone whose right to vote was approved; the base of the quorum */
    public static function eligible(Consultation $consultation): array
    {
        $approved = self::ids($consultation, self::VOTE);
        $eligible = [];
        foreach (self::IZBY as $izba) {
            $eligible[$izba] = array_values(array_intersect(self::ids($consultation, $izba), $approved));
        }
        if (array_intersect($eligible[self::IZBA_1], $eligible[self::IZBA_2]) !== []) {
            // Counting such a person twice would produce a wrong result without anyone noticing
            throw new Internal('PROM: ta sama osoba jest w obu Izbach. Popraw kategorie w panelu PROM.');
        }
        return $eligible;
    }

    /** @return array<string, int[]> */
    public static function present(Consultation $consultation): array
    {
        $present = self::ids($consultation, self::PRESENT);
        return array_map(
            fn (array $ids): array => array_values(array_intersect($ids, $present)),
            self::eligible($consultation)
        );
    }

    public static function categoryOf(Consultation $consultation, User $user): ?string
    {
        foreach (self::CATEGORIES as $category) {
            if (in_array($user->id, self::ids($consultation, $category), true)) {
                return $category;
            }
        }
        return null;
    }

    /** @param string[] $titles */
    public static function policy(Consultation $consultation, \app\models\db\IHasPolicies $base, array $titles, bool $andAdmins = false): UserGroups
    {
        /** @var UserGroups $policy */
        $policy = IPolicy::getInstanceFromDb((string)UserGroups::getPolicyID(), $consultation, $base);
        $groups = array_map(fn (string $title) => self::get($consultation, $title), $titles);
        if ($andAdmins) {
            array_push($groups, ...array_values(array_filter(
                $consultation->getAllAvailableUserGroups([], true),
                fn (ConsultationUserGroup $group): bool => in_array($group->templateId, [ConsultationUserGroup::TEMPLATE_SITE_ADMIN, ConsultationUserGroup::TEMPLATE_CONSULTATION_ADMIN], true)
            )));
        }
        $policy->setAllowedUserGroups($groups);
        return $policy;
    }

    /** Who may submit something as long as the space is open */
    public static function allowDelegates(Consultation $consultation): void
    {
        foreach ($consultation->motionTypes as $type) {
            if (!$type->amendmentsOnly) {
                $type->setMotionPolicy(self::policy($consultation, $type, self::DELEGATES, true));
            }
            $type->setAmendmentPolicy(self::policy($consultation, $type, self::DELEGATES, true));
            $type->setCommentPolicy(self::policy($consultation, $type, [...self::DELEGATES, self::YOUTH], true));
            $type->save();
        }
    }

    /**
     * Creates the groups and sets what each of them may do. Starts without anybody having a right to vote.
     */
    public static function prepare(Consultation $consultation, string $mode): void
    {
        // The column holds 64 KB by default, which is enough for about 40 votings only
        $db = Consultation::getDb();
        $column = $db->getTableSchema(Consultation::tableName(), true)?->getColumn('settings');
        if ($column?->dbType === 'text') {
            $db->createCommand('ALTER TABLE ' . $db->quoteTableName(Consultation::tableName()) . ' MODIFY `settings` MEDIUMTEXT DEFAULT NULL')->execute();
        }

        foreach ([...self::CATEGORIES, self::VOTE, self::PRESENT] as $title) {
            if (!self::find($consultation, $title)) {
                $group = new ConsultationUserGroup();
                $group->siteId = $consultation->siteId;
                $group->consultationId = $consultation->id;
                $group->title = $title;
                $group->position = 0;
                $group->selectable = 1;
                $group->save();
            }
        }
        $consultation->getAllAvailableUserGroups(); // without the cache, to find the new ones

        self::setMembers($consultation, self::VOTE, []);
        self::setMembers($consultation, self::PRESENT, []);

        self::allowDelegates($consultation);

        $settings = self::settings($consultation);
        $settings->promMode = $mode;
        $settings->promPreparedFor = $consultation->id;
        $settings->promFirstDay = null;
        $settings->promLastDay = null;
        $settings->promForced = null;
        $settings->promState = null;
        $settings->promExported = [];
        $settings->promSummaryAt = null;
        $settings->promClosedAt = null;
        $settings->promArchivedAt = null;
        $settings->promMails = [];
        $settings->maintenanceMode = false;
        $settings->promSecondDate = false;
        $settings->promVotesPublic = VotingBlock::VOTES_PUBLIC_ALL;
        $settings->promPresenceAt = null;
        $settings->promPresenceVotingId = null;
        $settings->promVotings = [];
        $settings->promCirculations = [];
        $settings->promLog = [];
        // A closed platform: accounts are created by the administration only
        $settings->forceLogin = true;
        $settings->managedUserAccounts = true;
        $settings->votingPage = true;
        $settings->hasSpeechLists = true;
        $settings->speechPage = true;
        $settings->speechRequiresLogin = true;
        self::saveSettings($consultation, $settings);
    }
}
