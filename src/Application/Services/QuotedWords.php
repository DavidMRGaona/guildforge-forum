<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

/**
 * Whether a quotation says what the quoted post says. Only letters and digits are compared, so
 * formatting and spacing do not matter.
 */
final class QuotedWords
{
    public static function areIn(string $quotation, string $original): bool
    {
        return str_contains(self::words($original), self::words($quotation));
    }

    public static function areTheSame(string $quotation, string $other): bool
    {
        return self::words($quotation) === self::words($other);
    }

    private static function words(string $text): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? '');
    }
}
