<?php

declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\NumberSyntax;

/** A configured seat count is a non-negative integer, never a rounded number. */
final class ConfirmedSeatCounts
{
    public static function parse(mixed $value): ?int
    {
        if (is_float($value)) {
            // JSON numbers can already have lost precision. Do not convert an
            // out-of-range or fractional float into a supposedly exact count.
            if (! is_finite($value) || $value < 0 || floor($value) !== $value
                || $value > min(PHP_INT_MAX, 9007199254740991)) {
                return null;
            }
            $value = (int) $value;
        }

        if (is_string($value)) {
            try {
                // The numeric editor can return decimal or exponent strings.
                // Parse exactly, with bounded expansion; reject fractional
                // values and integers outside the platform range.
                $value = BigInteger::parse(trim($value), NumberSyntax::SCIENTIFIC, 64)->toInt();
            } catch (MathException) {
                return null;
            }
        }

        return is_int($value) && $value >= 0 ? $value : null;
    }
}
