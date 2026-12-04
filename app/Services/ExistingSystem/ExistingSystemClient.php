<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

/**
 * The existing system's API, as the module uses it. Two implementations: the
 * real HTTP API, and a fake serving sample data with the same shape.
 */
interface ExistingSystemClient
{
    /**
     * One page of a collection, e.g. list('products', ['limit' => 200]).
     *
     * @param array<string, scalar|null> $query
     *
     * @throws ExistingSystemException when the call fails
     */
    public function list(string $resource, array $query = [], ?string $cursor = null): Page;

    /**
     * Post a transaction. Returns whatever their API answered, errors included;
     * throws only when no answer came back (network failure, timeout).
     *
     * @param array<string, mixed> $payload
     *
     * @throws ExistingSystemException
     */
    public function post(string $path, array $payload, string $idempotencyKey): PostResult;

    /**
     * Read one record, e.g. get('/v1/supplier-submissions/SUB-1'). Returns its data.
     *
     *
     * @throws ExistingSystemException when the call fails
     *
     * @return array<string, mixed>
     */
    public function get(string $path): array;
}
