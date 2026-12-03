<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

/** Their API's answer to a posting. */
final readonly class PostResult
{
    /** @param array<string, mixed> $body */
    public function __construct(
        public int $status,
        public array $body = [],
        public bool $replayed = false,
    ) {}

    public function succeeded(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** Worth sending again later: rate limited, their server erred, or it is down. */
    public function retryable(): bool
    {
        return $this->status === 429 || $this->status >= 500;
    }

    /** Their error code, e.g. INSUFFICIENT_STOCK, or the HTTP status if none was given. */
    public function errorCode(): string
    {
        return (string) ($this->body['error']['code'] ?? $this->body['code'] ?? 'HTTP_' . $this->status);
    }

    public function errorMessage(): string
    {
        return (string) ($this->body['error']['message'] ?? $this->body['message'] ?? '');
    }

    /** The reference their system gives the posting (assumed field names until their spec confirms). */
    public function reference(): ?string
    {
        $ref = $this->body['data']['transaction_reference'] ?? $this->body['transaction_reference']
            ?? $this->body['data']['reference'] ?? $this->body['reference'] ?? null;

        return $ref === null ? null : (string) $ref;
    }
}
