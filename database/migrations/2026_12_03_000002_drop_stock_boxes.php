<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Boxes are gone: every unit is labelled and moved on its own. Units and their
 * scan history stay; only the box records and the links to them are dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_scans', fn (Blueprint $b) => $b->dropConstrainedForeignId('box_id'));
        Schema::table('stock_items', fn (Blueprint $b) => $b->dropConstrainedForeignId('box_id'));
        Schema::dropIfExists('stock_boxes');
    }

    /** Puts the structure back, empty: the box records themselves cannot be restored. */
    public function down(): void
    {
        Schema::create('stock_boxes', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('code')->nullable()->unique();
            $blueprint->unsignedBigInteger('warehouse_id')->nullable();
            $blueprint->string('status', 16);
            $blueprint->uuid('transfer_id')->nullable();
            $blueprint->string('batch')->nullable();
            $blueprint->string('note')->nullable();
            $blueprint->timestamps();

            $blueprint->foreign('warehouse_id')->references('id')->on('warehouses')->nullOnDelete();
            $blueprint->index(['warehouse_id', 'status']);
        });

        Schema::table('stock_items', function (Blueprint $blueprint): void {
            $blueprint->foreignId('box_id')->nullable()->after('product_id')->constrained('stock_boxes')->nullOnDelete();
        });

        Schema::table('stock_scans', function (Blueprint $blueprint): void {
            $blueprint->foreignId('box_id')->nullable()->after('stock_item_id')->constrained('stock_boxes')->nullOnDelete();
        });
    }
};
