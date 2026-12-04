<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StockAlerts;
use Illuminate\Console\Command;

class StockAlertsSummary extends Command
{
    protected $signature = 'stock-alerts:summary';

    protected $description = 'Email the daily list of products still at or below their minimum';

    public function handle(StockAlerts $alerts): int
    {
        $alerts->check();
        $this->info($alerts->sendSummary() . ' summary email(s) queued.');

        return self::SUCCESS;
    }
}
