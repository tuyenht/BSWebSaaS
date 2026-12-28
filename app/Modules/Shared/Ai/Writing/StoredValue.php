<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use BackedEnum;
use Closure;

/**
 * Reads the plain values that toStorage() of a brief, an outline or a written part gave, after a trip
 * through JSON (an object's fields in any order). A value of another type, a field missing or one too many
 * throws PostStorageException: nothing is converted, filled in or left out. $what names the place for the
 * message. Pure and stateless.
 */
final class StoredValue
{
    /**
     * An object of exactly these fields.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    public static function fields(mixed $value, string $what, array $names): array
    {
        if (! is_array($value) || count($value) !== count($names)) {
            throw new PostStorageException($what);
        }
        $fields = [];
        foreach ($names as $name) {
            if (! array_key_exists($name, $value)) {
                throw new PostStorageException($what);
            }
            $fields[$name] = $value[$name];
        }

        return $fields;
    }

    public static function text(mixed $value, string $what): string
    {
        return is_string($value) ? $value : throw new PostStorageException($what);
    }

    /** A whole number, 0 or more. */
    public static function number(mixed $value, string $what): int
    {
        return is_int($value) && $value >= 0 ? $value : throw new PostStorageException($what);
    }

    /**
     * A list, each entry read by $read.
     *
     * @template T
     *
     * @param  Closure(mixed): T  $read
     * @return list<T>
     */
    public static function list(mixed $value, string $what, Closure $read): array
    {
        return is_array($value) && array_is_list($value) ? array_map($read, $value) : throw new PostStorageException($what);
    }

    /** @return list<string> */
    public static function texts(mixed $value, string $what): array
    {
        return self::list($value, $what, static fn (mixed $text): string => self::text($text, $what));
    }

    /**
     * A case of a closed list, by its value.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    public static function choice(mixed $value, string $what, string $enum): BackedEnum
    {
        return $enum::tryFrom(self::text($value, $what)) ?? throw new PostStorageException($what);
    }
}
