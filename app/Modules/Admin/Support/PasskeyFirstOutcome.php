<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** A PasskeyFirstResult with the one detail some of them carry, as the browser gets it. */
final readonly class PasskeyFirstOutcome
{
    public function __construct(
        public PasskeyFirstResult $result,
        public ?string $options = null,
        public ?int $seconds = null,
        public ?string $rpId = null,
        public ?string $credentialId = null,
    ) {}

    /** @return array{result: string, options?: string, seconds?: int, rpId?: string, credentialId?: string} */
    public function toArray(): array
    {
        return [
            'result' => $this->result->value,
            ...($this->options === null ? [] : ['options' => $this->options]),
            ...($this->seconds === null ? [] : ['seconds' => $this->seconds]),
            ...($this->rpId === null ? [] : ['rpId' => $this->rpId]),
            ...($this->credentialId === null ? [] : ['credentialId' => $this->credentialId]),
        ];
    }
}
