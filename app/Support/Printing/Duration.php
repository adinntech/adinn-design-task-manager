<?php

namespace App\Support\Printing;

/** Seconds as "2 h 15 min". */
final class Duration
{
    public static function format(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds > 0 ? $seconds.' sec' : '0 min';
        }
        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);

        return trim(($hours ? $hours.' h ' : '').($minutes % 60 || ! $hours ? ($minutes % 60).' min' : ''));
    }

    public static function number(float|int|string|null $value): ?string
    {
        return $value === null ? null : rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.');
    }
}
