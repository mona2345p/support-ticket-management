<?php

namespace App\Support\Exports;

use BackedEnum;
use DateTimeInterface;
use Stringable;

final class FormulaSanitizer
{
    public static function sanitize(mixed $value): string
    {
        $text = self::text($value);

        return preg_match('/\A[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    public static function sanitizeCell(mixed $value): string
    {
        return self::sanitize($value);
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    public static function sanitizeMany(array $values): array
    {
        return array_map(static fn (mixed $value): string => self::sanitize($value), $values);
    }

    private static function text(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
