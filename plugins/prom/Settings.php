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
