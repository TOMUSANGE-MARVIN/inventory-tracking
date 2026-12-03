<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The integration is now driven by the existing system's own API (see
 * docs/client-system/Endpoint_to_Source_Traceability.xlsx): the module reads
 * reference data from it and posts each stock transaction to it.
 *
 *  - Local copies of their products, packs, barcodes, roles, suppliers,
 *    purchase orders, requisitions/transfers and stock levels take the fields
 *    their API returns.
 *  - outbound_transactions is the queue of postings to their API, each with
 *    its own Idempotency-Key (replaces the updates feed, integration_events).
 *  - integration_sync_states records how each reference sync last went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('integration_events');

        Schema::table('products', function (Blueprint $blueprint): void {
            $blueprint->string('base_uom', 32)->nullable();
            // individual: every unit gets its own barcode; quantity: counted by quantity only.
            $blueprint->string('tracking_mode', 16)->default('individual');
            $blueprint->decimal('reorder_level', 15, 3)->nullable();
            $blueprint->decimal('expected_heads_per_pack', 12, 2)->nullable();
            $blueprint->decimal('reference_price', 15, 2)->nullable();
        });

        // Pack sizes a product is bought and moved in, with their net quantity in base units.
        Schema::create('product_packs', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('external_id', 64)->unique();
            $blueprint->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $blueprint->string('package_type', 64)->nullable();
            $blueprint->decimal('net_quantity', 15, 3)->default(0);
            $blueprint->boolean('is_default')->default(false);
            $blueprint->boolean('is_active')->default(true);
            $blueprint->timestamps();
        });

        // Manufacturer (general) barcodes: tell which product an item is, not which unit.
        Schema::create('product_barcodes', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $blueprint->string('barcode', 64)->unique();
            $blueprint->timestamps();
        });

        Schema::table('service_products', function (Blueprint $blueprint): void {
            // Their grams per service are free text; unreadable values are flagged, not guessed.
            $blueprint->boolean('invalid_config')->default(false);
        });

        Schema::create('external_roles', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('external_id', 64)->unique();
            $blueprint->string('name');
            $blueprint->boolean('status')->default(true);
            $blueprint->json('permissions')->nullable();
            $blueprint->timestamps();
        });

        Schema::table('suppliers', function (Blueprint $blueprint): void {
            $blueprint->string('external_id', 64)->nullable()->unique();
            $blueprint->boolean('is_emergency_supplier')->default(false);
            $blueprint->string('payable_gl_code', 64)->nullable();
        });

        Schema::table('purchase_orders', function (Blueprint $blueprint): void {
            $blueprint->string('supplier_external_id', 64)->nullable();
            $blueprint->decimal('total_cost', 15, 2)->nullable();
        });

        Schema::table('purchase_order_lines', function (Blueprint $blueprint): void {
            $blueprint->string('external_id', 64)->nullable();
            $blueprint->string('pack_external_id', 64)->nullable();
            $blueprint->decimal('ordered_packs', 15, 3)->nullable();
            $blueprint->decimal('unit_cost_per_pack', 15, 2)->nullable();
            $blueprint->decimal('received_packs', 15, 3)->default(0);
        });

        // Requisitions and transfer orders are separate documents in their system.
        Schema::table('transfer_requests', function (Blueprint $blueprint): void {
            $blueprint->dropUnique(['external_id']);
        });
        Schema::table('transfer_requests', function (Blueprint $blueprint): void {
            $blueprint->string('kind', 16)->default('requisition');
            $blueprint->unique(['kind', 'external_id']);
        });

        Schema::table('transfer_request_lines', function (Blueprint $blueprint): void {
            $blueprint->string('external_id', 64)->nullable();
            $blueprint->string('pack_external_id', 64)->nullable();
            $blueprint->decimal('packs', 15, 3)->nullable();
        });

        Schema::table('external_stock_levels', function (Blueprint $blueprint): void {
            $blueprint->dropColumn('grams'); // quantity is already in base units (grams/ml)
        });
        Schema::table('external_stock_levels', function (Blueprint $blueprint): void {
            $blueprint->decimal('unit_cost', 15, 4)->nullable();
            $blueprint->decimal('in_transit_quantity', 15, 3)->nullable();
            $blueprint->decimal('minimum_level', 15, 3)->nullable();
            $blueprint->unsignedBigInteger('version')->nullable();
        });

        // Postings to the existing system's API, sent in order and retried until accepted.
        Schema::create('outbound_transactions', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->uuid('idempotency_key')->unique();
            $blueprint->string('type', 48);
            $blueprint->string('natural_key', 128);
            $blueprint->string('method', 8)->default('POST');
            $blueprint->string('path');
            $blueprint->json('payload');
            // pending → accepted, or rejected (refused by their rules) / failed (gave up retrying)
            $blueprint->string('status', 16)->default('pending')->index();
            $blueprint->foreignId('depends_on_id')->nullable()->constrained('outbound_transactions')->nullOnDelete();
            $blueprint->unsignedSmallInteger('attempts')->default(0);
            $blueprint->timestamp('next_attempt_at')->nullable();
            $blueprint->timestamp('sent_at')->nullable();
            $blueprint->unsignedSmallInteger('response_status')->nullable();
            $blueprint->json('response')->nullable();
            $blueprint->string('es_reference')->nullable();
            $blueprint->text('last_error')->nullable();
            $blueprint->timestamps();
            $blueprint->unique(['type', 'natural_key']);
        });

        Schema::create('integration_sync_states', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('resource', 48)->unique();
            $blueprint->string('status', 16)->nullable();
            $blueprint->unsignedInteger('records')->default(0);
            $blueprint->timestamp('last_started_at')->nullable();
            $blueprint->timestamp('last_succeeded_at')->nullable();
            $blueprint->text('error')->nullable();
            $blueprint->timestamps();
        });

        Schema::table('integration_logs', function (Blueprint $blueprint): void {
            $blueprint->string('correlation_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('integration_logs', fn (Blueprint $b) => $b->dropColumn('correlation_id'));
        Schema::dropIfExists('integration_sync_states');
        Schema::dropIfExists('outbound_transactions');
        Schema::table('external_stock_levels', function (Blueprint $blueprint): void {
            $blueprint->dropColumn(['unit_cost', 'in_transit_quantity', 'minimum_level', 'version']);
            $blueprint->decimal('grams', 15, 2)->nullable();
        });
        Schema::table('transfer_request_lines', fn (Blueprint $b) => $b->dropColumn(['external_id', 'pack_external_id', 'packs']));
        Schema::table('transfer_requests', function (Blueprint $blueprint): void {
            $blueprint->dropUnique(['kind', 'external_id']);
            $blueprint->dropColumn('kind');
        });
        Schema::table('transfer_requests', fn (Blueprint $b) => $b->unique('external_id'));
        Schema::table('purchase_order_lines', fn (Blueprint $b) => $b->dropColumn(['external_id', 'pack_external_id', 'ordered_packs', 'unit_cost_per_pack', 'received_packs']));
        Schema::table('purchase_orders', fn (Blueprint $b) => $b->dropColumn(['supplier_external_id', 'total_cost']));
        Schema::table('suppliers', function (Blueprint $blueprint): void {
            $blueprint->dropUnique(['external_id']);
            $blueprint->dropColumn(['external_id', 'is_emergency_supplier', 'payable_gl_code']);
        });
        Schema::dropIfExists('external_roles');
        Schema::table('service_products', fn (Blueprint $b) => $b->dropColumn('invalid_config'));
        Schema::dropIfExists('product_barcodes');
        Schema::dropIfExists('product_packs');
        Schema::table('products', fn (Blueprint $b) => $b->dropColumn(['base_uom', 'tracking_mode', 'reorder_level', 'expected_heads_per_pack', 'reference_price']));
        Schema::create('integration_events', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('type', 48)->index();
            $blueprint->json('payload');
            $blueprint->timestamp('occurred_at');
            $blueprint->timestamps();
        });
    }
};
