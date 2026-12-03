<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ExistingSystem\OutboundSender;
use Illuminate\Console\Command;

class ExistingSystemSend extends Command
{
    protected $signature = 'existing-system:send {--limit=50 : Most postings to send in one run}';

    protected $description = 'Send queued dispatches, receipts, disposals and refills to the existing system';

    public function handle(OutboundSender $sender): int
    {
        $counts = $sender->sendDue((int) $this->option('limit'));

        $this->info(collect($counts)->map(fn ($n, $status) => "{$status}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
