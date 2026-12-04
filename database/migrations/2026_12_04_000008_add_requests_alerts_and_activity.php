<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module-only records (none of these is sent to the existing system):
 *
 * - client_requests: something a client asked for that the salon does not
 *   stock (e.g. earrings). Bought for that client and paid for by them, so
 *   it is never stock and never a business cost.
 * - stock_alerts: a product at or below its minimum at a location. Raised
 *   (and emailed) once when it drops, cleared when it is back above.
 * - activity_log: who did what, where and when. Written as things happen;
 *   never changed or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique(); // CR-…
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('client_name');
            $table->string('client_phone', 20)->nullable();
            $table->string('item');
            $table->foreignUuid('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('quoted_price', 15, 2)->nullable(); // what the client was told, in total
            $table->decimal('deposit', 15, 2)->default(0);
            $table->string('note')->nullable();
            // requested → ordered → arrived → collected; or cancelled
            $table->string('status', 16)->default('requested');
            $table->uuid('requested_by')->nullable();
            $table->uuid('ordered_by')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->decimal('cost', 15, 2)->nullable(); // what the salon paid for it
            $table->string('bought_from')->nullable();
            $table->uuid('arrived_by')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->uuid('collected_by')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->decimal('amount_paid', 15, 2)->nullable(); // in total, deposit included
            $table->string('receipt_no')->nullable(); // the sale in their till
            $table->uuid('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
        });

        Schema::create('stock_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('minimum_base', 15, 3);
            $table->decimal('level_base', 15, 3); // when raised, then the lowest seen
            $table->string('minimum_source', 16); // their branch minimum, or the product's re-order level
            $table->timestamp('raised_at');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->decimal('cleared_level_base', 15, 3)->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'product_id', 'cleared_at']);
            $table->index('raised_at');
        });

        // The module's own level when their official level was read, so the level
        // can be followed between reads: official + what the module moved since.
        Schema::table('external_stock_levels', function (Blueprint $table): void {
            $table->decimal('module_base_at_report', 15, 3)->nullable()->after('version');
        });

        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('occurred_at');
            $table->uuid('user_id')->nullable();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64); // e.g. emergency_purchase.approved
            $table->string('entity', 64)->nullable();
            $table->string('entity_id', 64)->nullable();
            $table->string('reference')->nullable(); // what staff call it: a label, EP-…, ST-…
            $table->string('description');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip', 45)->nullable();

            $table->index('occurred_at');
            $table->index(['warehouse_id', 'occurred_at']);
            $table->index(['user_id', 'occurred_at']);
            $table->index(['entity', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
        Schema::table('external_stock_levels', fn (Blueprint $table) => $table->dropColumn('module_base_at_report'));
        Schema::dropIfExists('stock_alerts');
        Schema::dropIfExists('client_requests');
    }
};
