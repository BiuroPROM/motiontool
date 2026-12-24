<?php

declare(strict_types=1);

namespace app\plugins\prom;

class Settings extends \app\models\settings\Consultation
{
    public const MODE_ZJAZD = 'zjazd';
    public const MODE_RADA = 'rada';

    public ?string $promMode = null;

    /**
     * The space the voting rights were approved for. A new Zjazd created as a copy of the last one inherits
     * the members of all groups; as long as this ID is not its own, nobody has a right to vote there.
     */
    public int $promPreparedFor = 0;

    /** 'Y-m-d'; a Zjazd without dates is open until it is closed by hand */
    public ?string $promFirstDay = null;
    public ?string $promLastDay = null;

    /** Spaces::OPEN or Spaces::CLOSED if the administration decided differently from the dates */
    public ?string $promForced = null;

    /** The state in force, see Spaces::apply() */
    public ?string $promState = null;

    /** @var array<int, string> motion ID => state of the document its protocol was downloaded for, see Documents */
    public array $promExported = [];

    /** When the summary of the votings was downloaded */
    public ?int $promSummaryAt = null;

    /** When the Zjazd was closed, and when its archive was downloaded; both are needed before it is deleted */
    public ?int $promClosedAt = null;
    public ?int $promArchivedAt = null;

    /** @var array<string, int> e-mails about closing and deleting this Zjazd that have been sent */
    public array $promMails = [];

    /** The second date of a Zjazd without quorum on the first one (§ 29 ust. 3) */
    public bool $promSecondDate = false;

    /** \app\models\db\VotingBlock::VOTES_PUBLIC_ADMIN or VOTES_PUBLIC_ALL */
    public int $promVotesPublic = 2;

    public ?int $promPresenceAt = null;
    public ?int $promPresenceVotingId = null;

    /** @var array<int|string, array<string, mixed>> voting ID => type and details of a voting created in the panel */
    public array $promVotings = [];

    /** @var array<int, array<string, mixed>> */
    public array $promCirculations = [];

    /** @var array<int, array{at: int, text: string}> */
    public array $promLog = [];
}
