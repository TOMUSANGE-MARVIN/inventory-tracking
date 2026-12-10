<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ExistingSystem\ReferenceSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ExistingSystemSync extends Command
{
    protected $signature = 'existing-system:sync
        {resource?* : Only these, e.g. products services (default: all)}
        {--frequent : Only what is read every 5 minutes (config existing_system.sync.frequent)}
        {--reference : Only what is read hourly: everything not read every 5 minutes}
        {--recent : Read documents only from the last recent_days}';

    protected $description = 'Copy branches, users, products, services, documents and stock levels from the existing system';

    public function handle(ReferenceSync $sync): int
    {
        $only = $this->argument('resource') ?: null;
        $frequent = (array) config('existing_system.sync.frequent', []);
        if ($this->option('frequent')) {
            $only = $frequent;
        } elseif ($this->option('reference')) {
            $only = array_values(array_diff(ReferenceSync::RESOURCES, $frequent));
        }

        foreach ($only ?? [] as $resource) {
            if (! in_array($resource, ReferenceSync::RESOURCES, true)) {
                $this->error("Unknown resource {$resource}. Use: " . implode(', ', ReferenceSync::RESOURCES));

                return self::INVALID;
            }
        }

        // One sync at a time: the 5-minute, hourly and nightly runs can fall on the same minute.
        $results = Cache::lock('existing-system:sync', 900)->block(300, fn () => $sync->run($only, (bool) $this->option('recent')));

        // New suppliers sent from emergency purchases: has their system matched or created them yet? (Only open ones are asked.)
        $resolved = app(\App\Services\SupplierSubmissions::class)->refresh();
        if ($resolved > 0) {
            $this->info("{$resolved} supplier submission(s) resolved.");
        }

        // Fresh official levels: raise or clear low-stock alerts straight away.
        if (in_array(($results['stock-levels'] ?? null)?->status, ['ok', 'partial'], true)) {
            app(\App\Services\StockAlerts::class)->check();
        }

        $this->table(['Resource', 'Status', 'Records', 'Problem'], collect($results)->map(fn ($state, $resource) => [
            $resource, $state->status, $state->records, (string) $state->error,
        ])->values()->all());

        return collect($results)->contains(fn ($state) => $state->status === 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
