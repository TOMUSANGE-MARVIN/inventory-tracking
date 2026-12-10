<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

/**
 * Stands in for the existing system until its API is available: serves the
 * sample data in database/fixtures/existing-system.json with the same shape
 * and paging as their API, and accepts postings the way their API would.
 */
class FakeExistingSystemClient implements ExistingSystemClient
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $data;

    /** @var array<int, array{path: string, payload: array<string, mixed>, idempotency_key: string}> */
    public array $posted = [];

    /** @var array<string, PostResult> answers already given, by Idempotency-Key */
    private array $answers = [];

    /** @var array<int, PostResult|ExistingSystemException> answers to give to the next postings, in order */
    private array $queued = [];

    private int $sequence = 0;

    /** Set to make reads fail, as if their system were out of reach. */
    public ?ExistingSystemException $listFailure = null;

    public function __construct(?string $fixture = null)
    {
        $fixture ??= database_path('fixtures/existing-system.json');
        $this->data = json_decode((string) file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    }

    public function list(string $resource, array $query = [], ?string $cursor = null): Page
    {
        if ($this->listFailure) {
            throw $this->listFailure;
        }

        if (! array_key_exists($resource, $this->data) || str_starts_with($resource, '_')) {
            throw new ExistingSystemException("HTTP 404 NOT_FOUND: no such collection {$resource}.", 404);
        }

        $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));
        $offset = (int) ($cursor ?? 0);
        // Filters their API takes, e.g. branch_id on service-transactions.
        $filters = array_diff_key($query, ['limit' => true, 'cursor' => true]);
        $records = array_values(array_filter($this->data[$resource], function (array $r) use ($filters) {
            foreach ($filters as $field => $value) {
                // Date filters: date_from on "date", order_date_from on "order_date".
                if (str_ends_with($field, '_from')) {
                    $dated = substr($field, 0, -5);
                    if (isset($r[$dated]) && (string) $r[$dated] < (string) $value) {
                        return false;
                    }

                    continue;
                }
                if (array_key_exists($field, $r) && (string) $r[$field] !== (string) $value) {
                    return false;
                }
            }

            return true;
        }));
        $page = array_slice($records, $offset, $limit);
        $next = $offset + $limit < count($records) ? (string) ($offset + $limit) : null;

        return new Page($page, $next);
    }

    public function post(string $path, array $payload, string $idempotencyKey): PostResult
    {
        // Their rule: the same key replays the first answer and changes nothing.
        if (isset($this->answers[$idempotencyKey])) {
            $first = $this->answers[$idempotencyKey];

            return new PostResult($first->status, $first->body, replayed: true);
        }

        $this->posted[] = ['path' => $path, 'payload' => $payload, 'idempotency_key' => $idempotencyKey];

        $answer = array_shift($this->queued) ?? new PostResult(201, ['data' => [
            'transaction_reference' => sprintf('ES-TX-%06d', ++$this->sequence),
            'status' => 'POSTED',
        ]]);

        if ($answer instanceof ExistingSystemException) {
            throw $answer;
        }

        if (! $answer->retryable()) {
            $this->answers[$idempotencyKey] = $answer;
        }

        return $answer;
    }

    /** @var array<string, array<string, mixed>> answers to get(), by path */
    public array $getAnswers = [];

    /**
     * One record. A supplier submission not set up here comes back created,
     * with a new supplier id, as their system would for an unknown supplier.
     */
    public function get(string $path): array
    {
        if ($this->listFailure) {
            throw $this->listFailure;
        }
        if (isset($this->getAnswers[$path])) {
            return $this->getAnswers[$path];
        }
        if (str_starts_with($path, '/v1/supplier-submissions/')) {
            return $this->getAnswers[$path] = ['submission_reference' => basename($path), 'status' => 'CREATED', 'supplier_id' => 900 + ++$this->sequence];
        }

        throw new ExistingSystemException("HTTP 404 NOT_FOUND: {$path}", 404);
    }

    /** Make the next posting get this answer (or throw this exception, as if their system were down). */
    public function respondNextWith(PostResult|ExistingSystemException $answer): static
    {
        $this->queued[] = $answer;

        return $this;
    }

    /** Replace a collection's records, e.g. to simulate a change in their system. */
    public function put(string $resource, array $records): static
    {
        $this->data[$resource] = array_values($records);

        return $this;
    }

    /** @return array<int, array<string, mixed>> */
    public function records(string $resource): array
    {
        return $this->data[$resource] ?? [];
    }
}
