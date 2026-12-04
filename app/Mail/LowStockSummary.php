<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/** The daily list of everything still at or below its minimum. */
class LowStockSummary extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /** @param Collection<int, \App\Models\StockAlert> $alerts */
    public function __construct(public Collection $alerts) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Low stock today: :n product(s) at :m location(s)', [
            'n' => $this->alerts->count(), 'm' => $this->alerts->pluck('warehouse_id')->unique()->count(),
        ]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.low-stock-summary', with: ['byLocation' => $this->alerts->groupBy(fn ($a) => $a->warehouse?->name)]);
    }
}
