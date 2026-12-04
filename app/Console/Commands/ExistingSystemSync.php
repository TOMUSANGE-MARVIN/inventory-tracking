<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ExistingSystem\ReferenceSync;
use Illuminate\Console\Command;

class ExistingSystemSync extends Command
{
    protected $signature = 'existing-system:sync {resource?* : Only these, e.g. products services (default: all)}';

    protected $description = 'Copy branches, users, products, services, documents and stock levels from the existing system';

    public function handle(ReferenceSync $sync): int
    {
        $only = $this->argument('resource') ?: null;

        foreach ($only ?? [] as $resource) {
            if (! in_array($resource, ReferenceSync::RESOURCES, true)) {
                $this->error("Unknown resource {$resource}. Use: " . implode(', ', ReferenceSync::RESOURCES));

                return self::INVALID;
            }
        }

        $results = $sync->run($only);

        // New suppliers sent from emergency purchases: has their system matched or created them yet?
        if ($only === null || in_array('suppliers', $only, true)) {
            $resolved = app(\App\Services\SupplierSubmissions::class)->refresh();
            if ($resolved > 0) {
                $this->info("{$resolved} supplier submission(s) resolved.");
            }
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
