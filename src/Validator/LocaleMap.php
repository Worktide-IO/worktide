<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * A map of translations by locale: {"en": "Colour", "de-CH": "Farbe"}.
 * Keys are ISO 639-1 with an optional region, values non-empty strings.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class LocaleMap extends Constraint
{
    public string $invalidKey = 'Use a locale like "en" or "de-CH" as key.';
    public string $invalidValue = 'Translations must be text of at most {{ max }} characters.';

    public function __construct(public int $maxLength = 255, mixed $options = null, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct($options, $groups, $payload);
    }

    /**
     * Trims values and drops empty ones, so "no translation" is a missing key.
     *
     * @param array<mixed> $map
     * @return array<string, string>
     */
    public static function clean(array $map): array
    {
        $out = [];
        foreach ($map as $locale => $text) {
            if (\is_string($text) && trim($text) !== '') {
                $out[(string) $locale] = trim($text);
            } elseif (!\is_string($text)) {
                $out[(string) $locale] = $text; // left for the validator to reject
            }
        }

        return $out;
    }
}
