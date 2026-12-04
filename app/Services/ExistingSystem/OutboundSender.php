<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use App\Models\OutboundTransaction;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends queued postings to the existing system, oldest first.
 *
 *  - accepted: their system applied it (or had already, on a replay).
 *  - rejected: their rules refused it (e.g. INSUFFICIENT_STOCK). Not retried
 *    by itself: a person looks at it, fixes the cause, and retries.
 *  - failed: no answer after every retry (network, 429, 5xx).
 *
 * A posting that depends on another (a receipt on its dispatch) waits until
 * that one is accepted, and takes their reference for it where needed.
 */
class OutboundSender
{
    public function __construct(private readonly ExistingSystemClient $client) {}

    /** @return array{accepted: int, rejected: int, retrying: int, failed: int, waiting: int} */
    public function sendDue(int $limit = 50): array
    {
        $counts = ['accepted' => 0, 'rejected' => 0, 'retrying' => 0, 'failed' => 0, 'waiting' => 0];

        $due = OutboundTransaction::query()
            ->where('status', OutboundTransaction::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($due as $transaction) {
            $counts[$this->send($transaction)]++;
        }

        return $counts;
    }

    /** @return 'accepted'|'rejected'|'retrying'|'failed'|'waiting' */
    public function send(OutboundTransaction $transaction): string
    {
        // Read fresh: an earlier posting in this same run may just have been accepted.
        $dependency = $transaction->depends_on_id ? OutboundTransaction::query()->find($transaction->depends_on_id) : null;
        if ($dependency && $dependency->status !== OutboundTransaction::ACCEPTED) {
            $transaction->update(['last_error' => "Waiting for #{$dependency->id} ({$dependency->type}, {$dependency->status})."]);

            return 'waiting';
        }

        $transaction->fill(['attempts' => $transaction->attempts + 1, 'sent_at' => now()]);

        try {
            $result = $this->client->post($this->path($transaction, $dependency), $transaction->payload, $transaction->idempotency_key);
        } catch (ExistingSystemException $e) {
            return $this->retryLater($transaction, null, $e->getMessage());
        }

        $transaction->fill(['response_status' => $result->status, 'response' => $result->body]);

        if ($result->succeeded()) {
            $transaction->fill([
                'status' => OutboundTransaction::ACCEPTED,
                'es_reference' => $result->reference(),
                'last_error' => null,
                'next_attempt_at' => null,
            ])->save();

            return 'accepted';
        }

        $error = trim($result->errorCode() . ': ' . $result->errorMessage(), ': ');

        if ($result->retryable() || $result->status === 401) {
            return $this->retryLater($transaction, $result->status, $error);
        }

        $transaction->fill(['status' => OutboundTransaction::REJECTED, 'last_error' => $error, 'next_attempt_at' => null])->save();

        return 'rejected';
    }

    /**
     * Send a rejected or failed posting again. A rejected one gets a new
     * Idempotency-Key: with the old one their API would only replay the refusal.
     */
    public function retry(OutboundTransaction $transaction): void
    {
        if (! in_array($transaction->status, [OutboundTransaction::REJECTED, OutboundTransaction::FAILED], true)) {
            throw new RuntimeException(__('Only rejected or failed postings can be retried.'));
        }

        $transaction->update([
            'idempotency_key' => $transaction->status === OutboundTransaction::REJECTED ? (string) Str::uuid() : $transaction->idempotency_key,
            'status' => OutboundTransaction::PENDING,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'last_error' => null,
        ]);
    }

    private function retryLater(OutboundTransaction $transaction, ?int $status, string $error): string
    {
        $giveUp = $transaction->attempts >= (int) config('existing_system.max_attempts', 10);

        $transaction->fill([
            'status' => $giveUp ? OutboundTransaction::FAILED : OutboundTransaction::PENDING,
            'response_status' => $status,
            'last_error' => Str::limit($error, 2000),
            // 1, 2, 4, 8… minutes, at most an hour.
            'next_attempt_at' => $giveUp ? null : now()->addSeconds(min(3600, 60 * 2 ** ($transaction->attempts - 1))),
        ])->save();

        return $giveUp ? 'failed' : 'retrying';
    }

    /** Fill in references only known once the posting it depends on was accepted. */
    private function path(OutboundTransaction $transaction, ?OutboundTransaction $dependency): string
    {
        // {dispatch_reference}, {event_reference}: the reference their system gave the posting this one depends on.
        return (string) preg_replace(
            '/\{[a-z_]+_reference\}/',
            rawurlencode((string) ($dependency?->es_reference ?? $dependency?->natural_key ?? '')),
            $transaction->path,
        );
    }
}
