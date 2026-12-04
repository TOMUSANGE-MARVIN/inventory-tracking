<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Warehouse;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/** Sent when products at a location reach their minimum. */
class LowStockAlert extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /** @param Collection<int, \App\Models\StockAlert> $alerts */
    public function __construct(public Warehouse $warehouse, public Collection $alerts) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: trans_choice('Low stock at :place: :n product|Low stock at :place: :n products', $this->alerts->count(), [
            'place' => $this->warehouse->name, 'n' => $this->alerts->count(),
        ]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.low-stock-alert');
    }
}
