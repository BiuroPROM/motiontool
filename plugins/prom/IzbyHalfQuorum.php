<?php

declare(strict_types=1);

namespace app\plugins\prom;

class IzbyHalfQuorum extends IzbyQuorum
{
    public static function getName(): string
    {
        return 'Więcej niż połowa każdej Izby';
    }

    public static function getID(): int
    {
        return 101;
    }

    public static function threshold(int $eligible): int
    {
        return intdiv($eligible, 2) + 1;
    }
}
