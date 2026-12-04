<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service usage. The existing system lists each branch's open service lines
 * (a booked service on today's business day, /v1/service-transactions); the
 * worker picks one and scans the items used on it. Each (service line, item)
 * is one usage event, posted to /v1/service-usage-events, which deducts the
 * service's configured grams from branch stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Their copy, refreshed from the scan station. A line no longer listed is closed.
        Schema::create('service_lines', function (Blueprint $table): void {
            $table->id();
            $table->string('external_id', 64)->unique(); // their service_line_id
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('booking_number', 64)->nullable();
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('staff_employee_id', 64)->nullable();
            $table->string('status', 32)->nullable(); // CHECKED_IN, IN_PROGRESS
            $table->date('business_date')->nullable();
            $table->string('client_reference', 128)->nullable(); // a pseudonym: they share no client details
            $table->boolean('is_open')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'is_open']);
        });

        Schema::create('service_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_item_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_scan_id')->nullable()->constrained()->nullOnDelete(); // the client-served scan
            $table->uuid('user_id')->nullable();
            $table->decimal('service_quantity_base', 15, 3); // configured for the service at the time
            $table->decimal('quantity_base', 15, 3);         // this item's share of it
            $table->unsignedInteger('allocation_group_size')->default(1); // items of the product on the line so far
            $table->string('status', 16)->default('posted'); // posted, reversed
            $table->uuid('reversed_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason')->nullable();
            $table->timestamps();

            // Their rule: one event per (service line, physical item).
            $table->unique(['service_line_id', 'stock_item_id']);
        });

        // Which of their employees a user is, to show workers their own bookings first.
        Schema::table('users', function (Blueprint $table): void {
            $table->string('employee_id', 64)->nullable()->after('external_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('employee_id'));
        Schema::dropIfExists('service_usages');
        Schema::dropIfExists('service_lines');
    }
};
