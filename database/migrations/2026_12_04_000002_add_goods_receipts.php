<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Goods received at Head Office against a purchase order from the existing
 * system, posted back to it (/v1/goods-receipts). Each line says how many
 * packs were delivered, how many were rejected (and why), and how the accepted
 * packs entered stock: labelled one by one, or counted (single-use).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique(); // GRN-…
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->uuid('received_by')->nullable();
            $table->timestamp('received_at');
            $table->string('delivery_note')->nullable(); // the supplier's delivery note / invoice number
            $table->string('note')->nullable();
            // Set once a purchase-order sync has run after their system accepted it:
            // from then on their received_packs includes it.
            $table->timestamp('reflected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->nullable()->constrained()->nullOnDelete();
            $table->string('po_line_external_id', 64)->nullable(); // kept even if the order line goes away
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('pack_id')->nullable()->constrained('product_packs')->nullOnDelete();
            $table->decimal('delivered_packs', 15, 3);
            $table->decimal('rejected_packs', 15, 3)->default(0);
            $table->string('rejection_reason')->nullable();
            $table->decimal('accepted_packs', 15, 3);
            $table->decimal('accepted_base_quantity', 15, 3);
            $table->decimal('unit_cost_per_pack', 15, 4)->nullable();
            $table->boolean('over_delivery_approved')->default(false);
            $table->uuid('over_delivery_approved_by')->nullable();
            $table->unsignedInteger('barcodes_generated')->default(0);
            $table->decimal('single_use_quantity', 15, 3)->default(0);
            $table->timestamps();
        });

        // Which receipt line a labelled unit came in on.
        Schema::table('stock_items', function (Blueprint $table): void {
            $table->foreignId('goods_receipt_line_id')->nullable()->after('pack_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_items', fn (Blueprint $t) => $t->dropConstrainedForeignId('goods_receipt_line_id'));
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
    }
};
