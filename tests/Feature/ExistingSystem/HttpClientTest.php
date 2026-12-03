<?php

declare(strict_types=1);

use App\Models\IntegrationLog;
use App\Services\ExistingSystem\ExistingSystemException;
use App\Services\ExistingSystem\HttpExistingSystemClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function httpClient(array $auth = []): HttpExistingSystemClient
{
    return new HttpExistingSystemClient(array_replace_recursive(config('existing_system'), [
        'base_url' => 'https://es.test',
        'auth' => array_replace([
            'token_url' => 'https://es.test/oauth/token',
            'client_id' => 'module',
            'client_secret' => 'secret',
            'static_token' => null,
        ], $auth),
    ]));
}

beforeEach(fn () => Cache::flush());

it('gets a token by client credentials, reuses it, and follows the page cursor', function () {
    Http::fake([
        'es.test/oauth/token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600]),
        'es.test/v1/products?limit=2' => Http::response(['data' => [['id' => 1], ['id' => 2]], 'meta' => ['next_cursor' => 'abc']]),
        'es.test/v1/products?limit=2&cursor=abc' => Http::response(['data' => [['id' => 3]], 'meta' => ['next_cursor' => null]]),
    ]);

    $client = httpClient();
    $first = $client->list('products', ['limit' => 2]);
    $second = $client->list('products', ['limit' => 2], $first->nextCursor);

    expect($first->nextCursor)->toBe('abc')
        ->and(array_column($second->data, 'id'))->toBe([3])
        ->and($second->nextCursor)->toBeNull();

    Http::assertSentCount(3); // one token request for both calls
    Http::assertSent(fn (Request $r) => $r->url() === 'https://es.test/oauth/token'
        && $r['grant_type'] === 'client_credentials' && str_contains($r['scope'], 'catalog:read'));
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://es.test/v1/products')
        && $r->hasHeader('Authorization', 'Bearer tok-1') && $r->hasHeader('X-Correlation-Id'));

    $log = IntegrationLog::query()->latest('id')->first();
    expect($log->path)->toBe('/v1/products')
        ->and($log->records)->toBe(1)
        ->and($log->correlation_id)->not->toBeNull();
});

it('posts with the idempotency key and reports a replay', function () {
    Http::fake(['es.test/v1/refills' => Http::response(['data' => ['transaction_reference' => 'ES-9']], 201, ['Idempotent-Replayed' => 'true'])]);

    $result = httpClient(['static_token' => 'fixed'])->post('/v1/refills', ['item_barcode' => 'SP-1'], 'key-123');

    expect($result->succeeded())->toBeTrue()
        ->and($result->replayed)->toBeTrue()
        ->and($result->reference())->toBe('ES-9');
    Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', 'key-123') && $r->hasHeader('Authorization', 'Bearer fixed'));
});

it('fetches a new token once when the old one has expired', function () {
    Cache::put('existing_system.access_token', 'old', 600);
    Http::fake([
        'es.test/oauth/token' => Http::response(['access_token' => 'new', 'expires_in' => 3600]),
        'es.test/v1/branches*' => Http::sequence()
            ->push(['error' => ['code' => 'UNAUTHENTICATED']], 401)
            ->push(['data' => [], 'meta' => ['next_cursor' => null]]),
    ]);

    httpClient()->list('branches');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/branches') && $r->hasHeader('Authorization', 'Bearer new'));
});

it('turns an error answer to a read into an exception with their error code', function () {
    Http::fake(['es.test/v1/services*' => Http::response(['error' => ['code' => 'INSUFFICIENT_SCOPE', 'message' => 'Needs catalog:read']], 403)]);

    expect(fn () => httpClient(['static_token' => 'x'])->list('services'))
        ->toThrow(ExistingSystemException::class, 'HTTP 403 INSUFFICIENT_SCOPE: Needs catalog:read');
});

it('throws and logs when the existing system cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    expect(fn () => httpClient(['static_token' => 'x'])->post('/v1/refills', [], 'k'))
        ->toThrow(ExistingSystemException::class, 'could not be reached');

    expect(IntegrationLog::query()->latest('id')->value('status'))->toBe(0);
});
