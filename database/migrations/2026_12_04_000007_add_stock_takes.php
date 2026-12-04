<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock takes. Someone counts a location: scans every labelled unit there and
 * counts the packs of counted products. Each product line sets the count
 * against the existing system's official level (and its version); a
 * difference needs a reason. Head Office approves (not the counter); the
 * module then matches what was counted and the adjustment is posted to
 * /v1/stock-adjustments, which refuses it if their stock changed since.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_takes', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique(); // ST-…, our module_stocktake_id
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            // counting → submitted → approved | rejected; or cancelled
            $table->string('status', 16)->default('counting');
            $table->uuid('counted_by')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('submitted_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
        });

        Schema::create('stock_take_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_take_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('expected_base', 15, 3)->nullable(); // their official level when counting started
            $table->string('expected_version', 64)->nullable();
            $table->decimal('module_base', 15, 3)->default(0);   // what the module had there
            $table->unsignedInteger('counted_packs')->nullable(); // counted products
            $table->decimal('counted_base', 15, 3)->default(0);
            $table->decimal('delta_base', 15, 3)->default(0);     // counted − official
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->unique(['stock_take_id', 'product_id']);
        });

        // The labelled units scanned at the location, with what was left in each.
        Schema::create('stock_take_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_take_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('remaining_base', 15, 3);
            $table->timestamps();

            $table->unique(['stock_take_id', 'stock_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_take_items');
        Schema::dropIfExists('stock_take_lines');
        Schema::dropIfExists('stock_takes');
    }
};
