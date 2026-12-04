<?php

declare(strict_types=1);

namespace App\Support;

/** Shows an amount in a product's base unit the way staff say it: 750 ml, 1.5 L, 2 kg, 12 pcs. */
class Quantity
{
    private const LARGER = ['ml' => 'L', 'g' => 'kg'];

    public static function format(float|int|string|null $amount, ?string $unit = null): string
    {
        $amount = (float) $amount;
        $unit = $unit ?: 'pcs';
        $key = strtolower($unit);

        if (isset(self::LARGER[$key]) && abs($amount) >= 1000) {
            return self::number($amount / 1000) . ' ' . self::LARGER[$key];
        }

        return self::number($amount) . ' ' . $unit;
    }

    private static function number(float $value): string
    {
        $text = number_format($value, 3, '.', ',');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
