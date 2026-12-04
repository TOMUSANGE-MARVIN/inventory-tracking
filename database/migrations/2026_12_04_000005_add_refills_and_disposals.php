<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each fill of an item, start and end. A refill is a repack from a bulk item
 * (the bulk item goes down) or a purchased refill, posted to /v1/refills. A
 * finish reconciles the fill: initial − service deductions − repacked out =
 * residual, posted to /v1/item-disposals; their system holds a residual above
 * its tolerance for review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_refills', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('refill_no');
            $table->string('type', 16)->nullable(); // repack, purchased (null: from before this was recorded)
            $table->decimal('quantity_base', 15, 3);
            $table->foreignId('source_item_id')->nullable()->constrained('stock_items')->nullOnDelete();
            $table->uuid('source_product_id')->nullable();
            $table->unsignedInteger('source_fill_no')->nullable(); // the bulk item's fill it was taken from
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['stock_item_id', 'refill_no']);
        });

        Schema::create('item_disposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('fill_no'); // 1 = as received, 2 = after the first refill …
            $table->string('outcome', 24); // disposed, needs_refill
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('initial_quantity', 15, 3);
            $table->decimal('service_deductions', 15, 3)->default(0);
            $table->decimal('repacked_out', 15, 3)->default(0);
            $table->decimal('residual', 15, 3); // negative: more used than recorded fill
            $table->boolean('above_tolerance')->default(false);
            $table->string('reason')->nullable(); // why, when finished with a lot left
            $table->uuid('user_id')->nullable();
            $table->timestamps();

            $table->unique(['stock_item_id', 'fill_no']);
        });

        Schema::table('service_usages', function (Blueprint $table): void {
            $table->unsignedInteger('fill_no')->default(1)->after('stock_item_id');
        });

        // History so far, from the scans: finishes and refills in order per item.
        $scans = DB::table('stock_scans')
            ->join('stock_items', 'stock_items.id', '=', 'stock_scans.stock_item_id')
            ->whereIn('stock_scans.action', ['disposed', 'returned_for_refill', 'refilled'])
            ->orderBy('stock_scans.id')
            ->get(['stock_scans.stock_item_id', 'stock_scans.action', 'stock_scans.quantity_base', 'stock_scans.warehouse_id',
                'stock_scans.user_id', 'stock_scans.created_at', 'stock_items.initial_quantity']);

        foreach ($scans->groupBy('stock_item_id') as $itemId => $events) {
            $fill = 1;
            foreach ($events as $e) {
                $initial = (float) ($e->initial_quantity ?? 0);

                if ($e->action === 'refilled') {
                    DB::table('item_refills')->insertOrIgnore([
                        'stock_item_id' => $itemId, 'refill_no' => $fill - 1 ?: 1, 'type' => null, 'quantity_base' => $initial,
                        'warehouse_id' => $e->warehouse_id, 'user_id' => $e->user_id, 'created_at' => $e->created_at, 'updated_at' => $e->created_at,
                    ]);

                    continue;
                }

                $residual = (float) ($e->quantity_base ?? 0);
                DB::table('item_disposals')->insertOrIgnore([
                    'stock_item_id' => $itemId, 'fill_no' => $fill,
                    'outcome' => $e->action === 'disposed' ? 'disposed' : 'needs_refill',
                    'warehouse_id' => $e->warehouse_id, 'initial_quantity' => $initial,
                    'service_deductions' => max(0, $initial - $residual), 'residual' => $residual,
                    'user_id' => $e->user_id, 'created_at' => $e->created_at, 'updated_at' => $e->created_at,
                ]);
                $fill++;
            }
        }
    }

    public function down(): void
    {
        Schema::table('service_usages', fn (Blueprint $t) => $t->dropColumn('fill_no'));
        Schema::dropIfExists('item_disposals');
        Schema::dropIfExists('item_refills');
    }
};
