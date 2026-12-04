<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StockAlerts;
use Illuminate\Console\Command;

class StockAlertsCheck extends Command
{
    protected $signature = 'stock-alerts:check';

    protected $description = 'Raise and clear low-stock alerts at every location, emailing new ones';

    public function handle(StockAlerts $alerts): int
    {
        ['raised' => $raised, 'cleared' => $cleared] = $alerts->check();
        $this->info("{$raised} raised, {$cleared} cleared.");

        return self::SUCCESS;
    }
}
