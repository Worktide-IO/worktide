<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Renders number-range patterns: `RE-{YYYY}-{#####}` + 2027-03-04 + 42
 * → `RE-2027-00042`. The counter is padded to the number of `#`, never cut.
 */
final class NumberFormatter
{
    private const COUNTER = '/\{(#{1,10})\}/';
    private const TOKENS = '/\{(YYYY|YY|MM)\}/';
    /** Literal characters allowed between the tokens — safe in file names and e-invoices. */
    private const LITERALS = '/^[A-Za-z0-9\-_\/.]*$/';

    /** Null if the pattern is usable, otherwise a message for the user. */
    public static function validate(string $pattern): ?string
    {
        if (preg_match_all(self::COUNTER, $pattern) !== 1) {
            return 'The pattern needs exactly one counter, e.g. {#####}.';
        }
        $literals = preg_replace([self::COUNTER, self::TOKENS], '', $pattern) ?? '';
        if (str_contains($literals, '{') || str_contains($literals, '}')) {
            return 'Unknown placeholder; allowed are {YYYY}, {YY}, {MM} and {#…}.';
        }
        if (preg_match(self::LITERALS, $literals) !== 1) {
            return 'Only letters, digits and - _ / . are allowed besides the placeholders.';
        }

        return null;
    }

    public static function format(string $pattern, \DateTimeInterface $date, int $counter): string
    {
        $withDate = strtr($pattern, [
            '{YYYY}' => $date->format('Y'),
            '{YY}' => $date->format('y'),
            '{MM}' => $date->format('m'),
        ]);

        return (string) preg_replace_callback(
            self::COUNTER,
            static fn (array $m) => str_pad((string) $counter, \strlen($m[1]), '0', \STR_PAD_LEFT),
            $withDate,
        );
    }
}
