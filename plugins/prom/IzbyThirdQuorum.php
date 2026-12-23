<?php

declare(strict_types=1);

namespace app\plugins\prom;

class IzbyThirdQuorum extends IzbyQuorum
{
    public static function getName(): string
    {
        return 'Co najmniej 1/3 każdej Izby (drugi termin)';
    }

    public static function getID(): int
    {
        return 102;
    }

    public static function threshold(int $eligible): int
    {
        return max(1, (int)ceil($eligible / 3));
    }
}
