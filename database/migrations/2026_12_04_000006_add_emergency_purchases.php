<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emergency purchases: a branch buys something it has run out of, paid from
 * petty cash. Requested, approved with a maximum amount, bought (actual amount,
 * supplier, receipt photo), and – once within the approved amount or approved
 * over it – added to the branch's stock and posted to /v1/emergency-purchases.
 *
 * A supplier not in the existing system is submitted to /v1/supplier-submissions;
 * their system matches or creates it and gives back its id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_submissions', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique(); // SS-…, our module_supplier_ref
            $table->string('name', 100);
            $table->string('normalised_name', 100)->index();
            $table->string('phone', 20)->nullable(); // E.164
            $table->string('tin', 32)->nullable();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('submitted_by')->nullable();
            // submitted → matched | created | pending_review | rejected
            $table->string('status', 16)->default('submitted');
            $table->string('es_supplier_id', 64)->nullable();
            $table->uuid('supplier_id')->nullable(); // our supplier, once their id is known
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('emergency_purchases', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique(); // EP-…
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('pack_id')->nullable()->constrained('product_packs')->nullOnDelete();
            $table->unsignedInteger('quantity_packs');
            $table->string('reason'); // why it could not wait for a requisition
            $table->decimal('estimated_amount', 15, 2)->nullable();
            // requested → approved | rejected → purchased (over_limit until approved) → posted; or cancelled
            $table->string('status', 16)->default('requested');
            $table->uuid('requested_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->decimal('approved_maximum', 15, 2)->nullable();
            $table->string('decision_note')->nullable();
            $table->uuid('purchased_by')->nullable();
            $table->timestamp('purchased_at')->nullable();
            $table->decimal('actual_amount', 15, 2)->nullable();
            $table->decimal('reference_amount', 15, 2)->nullable(); // reference price × packs, for the variance
            $table->uuid('supplier_id')->nullable();
            $table->foreignId('supplier_submission_id')->nullable()->constrained()->nullOnDelete();
            $table->string('receipt_path')->nullable();
            $table->boolean('missing_receipt')->default(false);
            $table->string('missing_receipt_reason')->nullable();
            $table->uuid('over_limit_approved_by')->nullable();
            $table->timestamp('over_limit_approved_at')->nullable();
            $table->timestamp('posted_at')->nullable(); // into stock and queued for their system
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emergency_purchases');
        Schema::dropIfExists('supplier_submissions');
    }
};
