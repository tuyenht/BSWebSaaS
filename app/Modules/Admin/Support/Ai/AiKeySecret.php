<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use Closure;
use JsonSerializable;
use LogicException;
use Stringable;

/**
 * A decrypted provider key, held so that it never prints: not by var_dump/print_r (__debugInfo),
 * var_export (the key lives inside a closure, which exports as an empty Closure), json_encode,
 * string casts or logs. serialize() is refused, so it never reaches a queue payload or a cache.
 * reveal() is the one way out, for the SDK call that needs it.
 */
final readonly class AiKeySecret implements JsonSerializable, Stringable
{
    private const string MASK = '[hidden AI key]';

    /** @var Closure(): string */
    private Closure $value;

    public function __construct(#[\SensitiveParameter] string $secret)
    {
        $this->value = static fn (): string => $secret;
    }

    public function reveal(): string
    {
        return ($this->value)();
    }

    /** @return array{secret: string} */
    public function __debugInfo(): array
    {
        return ['secret' => self::MASK];
    }

    public function __toString(): string
    {
        return self::MASK;
    }

    public function jsonSerialize(): string
    {
        return self::MASK;
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('An AI key is never serialized.');
    }
}
