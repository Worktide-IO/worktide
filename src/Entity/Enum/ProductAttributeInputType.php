<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * How an attribute is entered and stored. Codes are the same as ws_commerce's
 * `frontend_input`, so the ws_commerce module can pass attributes through.
 */
enum ProductAttributeInputType: string
{
    case Text = 'text';
    case Textarea = 'textarea';
    case Number = 'number';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Date = 'date';
    case Select = 'select';
    case Multiselect = 'multiselect';

    /** The typed value table the values live in (same split as ws_commerce). */
    public function backendTable(): string
    {
        return match ($this) {
            self::Text => 'product_values_varchar',
            self::Textarea => 'product_values_text',
            self::Number, self::Boolean => 'product_values_int',
            self::Decimal => 'product_values_decimal',
            self::Date => 'product_values_datetime',
            self::Select, self::Multiselect => 'product_values_option',
        };
    }

    public function hasOptions(): bool
    {
        return $this === self::Select || $this === self::Multiselect;
    }
}
