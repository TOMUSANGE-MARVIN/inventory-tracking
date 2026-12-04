<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use App\Models\IntegrationLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The existing system's real API. Every call carries a correlation id and is
 * written to integration_logs, so either side can trace a call by its id.
 */
class HttpExistingSystemClient implements ExistingSystemClient
{
    private const TOKEN_CACHE_KEY = 'existing_system.access_token';

    public function __construct(private readonly array $config) {}

    public function list(string $resource, array $query = [], ?string $cursor = null): Page
    {
        $query = array_filter($query + ['cursor' => $cursor], fn ($v) => $v !== null && $v !== '');
        $response = $this->send('GET', '/v1/' . ltrim($resource, '/'), fn (PendingRequest $r, string $url) => $r->get($url, $query));

        if (! $response->successful()) {
            throw new ExistingSystemException($this->describe($response), $response->status());
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            throw new ExistingSystemException("Unexpected answer from {$resource}: no data list.", $response->status());
        }

        $next = $response->json('meta.next_cursor');

        return new Page(array_values($data), $next === null || $next === '' ? null : (string) $next);
    }

    public function post(string $path, array $payload, string $idempotencyKey): PostResult
    {
        $response = $this->send('POST', $path, fn (PendingRequest $r, string $url) => $r
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post($url, $payload));

        return new PostResult(
            status: $response->status(),
            body: (array) ($response->json() ?? []),
            replayed: strtolower((string) $response->header('Idempotent-Replayed')) === 'true',
        );
    }

    public function get(string $path): array
    {
        $response = $this->send('GET', $path, fn (PendingRequest $r, string $url) => $r->get($url));

        if (! $response->successful()) {
            throw new ExistingSystemException($this->describe($response), $response->status());
        }

        return (array) ($response->json('data') ?? $response->json() ?? []);
    }

    /** @param callable(PendingRequest, string): Response $call */
    private function send(string $method, string $path, callable $call, bool $retriedAuth = false): Response
    {
        $correlationId = (string) Str::uuid();
        $started = hrtime(true);
        $url = $this->config['base_url'] . '/' . ltrim($path, '/');

        try {
            $response = $call(
                Http::acceptJson()
                    ->asJson()
                    ->timeout((int) ($this->config['timeout'] ?? 20))
                    ->withToken($this->token())
                    ->withHeaders(['X-Correlation-Id' => $correlationId]),
                $url,
            );
        } catch (ConnectionException $e) {
            $this->log($method, $path, 0, $correlationId, $started, null, $e->getMessage());

            throw new ExistingSystemException('The existing system could not be reached: ' . $e->getMessage());
        }

        $this->log($method, $path, $response->status(), $correlationId, $started, $response);

        // An expired token: fetch a new one and try once more.
        if ($response->status() === 401 && ! $retriedAuth && ! $this->config['auth']['static_token']) {
            Cache::forget(self::TOKEN_CACHE_KEY);

            return $this->send($method, $path, $call, true);
        }

        return $response;
    }

    private function token(): string
    {
        $auth = $this->config['auth'];

        if ($auth['static_token']) {
            return (string) $auth['static_token'];
        }

        if (! $auth['token_url'] || ! $auth['client_id']) {
            throw new ExistingSystemException('The existing system connection is not configured (token URL and client id).');
        }

        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if ($cached) {
            return $cached;
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout((int) ($this->config['timeout'] ?? 20))->post($auth['token_url'], [
                'grant_type' => 'client_credentials',
                'client_id' => $auth['client_id'],
                'client_secret' => $auth['client_secret'],
                'scope' => implode(' ', $auth['scopes']),
            ]);
        } catch (ConnectionException $e) {
            throw new ExistingSystemException('Could not get a token from the existing system: ' . $e->getMessage());
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! $token) {
            throw new ExistingSystemException('The existing system refused the token request: ' . $this->describe($response), $response->status());
        }

        // Renew a minute before it expires.
        Cache::put(self::TOKEN_CACHE_KEY, $token, max(60, (int) $response->json('expires_in', 3600) - 60));

        return $token;
    }

    private function describe(Response $response): string
    {
        $code = $response->json('error.code') ?? $response->json('code');
        $message = $response->json('error.message') ?? $response->json('message');

        return trim("HTTP {$response->status()} " . ($code ? "{$code}: " : '') . ($message ?? Str::limit($response->body(), 300)));
    }

    private function log(string $method, string $path, int $status, string $correlationId, int $started, ?Response $response, ?string $error = null): void
    {
        try {
            $data = $response?->json('data');

            IntegrationLog::query()->create([
                'method' => $method,
                'path' => Str::limit($path, 250, ''),
                'status' => $status,
                'records' => $method === 'GET' && is_array($data) && array_is_list($data) ? count($data) : null,
                'error' => $error ?? ($response && ! $response->successful() ? Str::limit($this->describe($response), 2000) : null),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'correlation_id' => $correlationId,
            ]);
        } catch (Throwable $e) {
            report($e); // logging must never break the call itself
        }
    }
}
