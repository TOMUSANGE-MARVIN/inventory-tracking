<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What did not arrive on a transfer, one row per case: a labelled unit, or the
 * packs a counted line came up short. Head Office decides each: written off
 * (a loss) or found at a location (back into stock). The decision is posted to
 * the existing system (/v1/missing-item-confirmations).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('missing_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('transfer_id');
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('stock_item_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('pack_id')->nullable();
            $table->unsignedInteger('packs')->default(1);
            $table->decimal('quantity_base', 15, 3)->default(0);
            $table->boolean('empty_container')->default(false); // an empty refillable container, not stock
            $table->foreignId('from_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('to_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->string('status', 16)->default('open'); // open, written_off, recovered
            $table->foreignId('found_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->uuid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->foreign('transfer_id')->references('id')->on('transfers')->cascadeOnDelete();
            $table->index(['status', 'to_warehouse_id']);
        });

        // Cases already open: units still missing, and counted lines that came up short.
        $now = now();

        DB::table('stock_scans')
            ->join('transfers', 'transfers.id', '=', 'stock_scans.transfer_id')
            ->leftJoin('stock_items', 'stock_items.id', '=', 'stock_scans.stock_item_id')
            ->leftJoin('transfer_items', fn ($j) => $j->on('transfer_items.transfer_id', '=', 'stock_scans.transfer_id')
                ->on('transfer_items.stock_item_id', '=', 'stock_scans.stock_item_id'))
            ->leftJoin('transfer_details', fn ($j) => $j->on('transfer_details.transfer_id', '=', 'stock_scans.transfer_id')
                ->on('transfer_details.product_id', '=', 'stock_scans.product_id')->where('transfer_details.is_counted', true))
            ->where('stock_scans.action', 'marked_missing')
            ->where(fn ($q) => $q->whereNull('stock_scans.stock_item_id')->orWhere('stock_items.status', 'missing'))
            ->orderBy('stock_scans.id')
            ->get([
                'stock_scans.transfer_id', 'stock_scans.product_id', 'stock_scans.stock_item_id', 'stock_scans.quantity',
                'stock_scans.quantity_base', 'stock_scans.created_at', 'stock_items.pack_id as item_pack_id',
                'transfer_details.pack_id as line_pack_id', 'transfers.from_warehouse_id', 'transfers.to_warehouse_id', 'transfer_items.from_stock',
            ])
            ->each(fn ($s) => DB::table('missing_items')->insert([
                'transfer_id' => $s->transfer_id,
                'product_id' => $s->product_id,
                'stock_item_id' => $s->stock_item_id,
                'pack_id' => $s->item_pack_id ?? $s->line_pack_id,
                'packs' => $s->stock_item_id ? 1 : (int) $s->quantity,
                'quantity_base' => $s->quantity_base ?? 0,
                'empty_container' => $s->stock_item_id !== null && $s->from_stock !== null && ! $s->from_stock,
                'from_warehouse_id' => $s->from_warehouse_id,
                'to_warehouse_id' => $s->to_warehouse_id,
                'status' => 'open',
                'created_at' => $s->created_at ?? $now,
                'updated_at' => $now,
            ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('missing_items');
    }
};
