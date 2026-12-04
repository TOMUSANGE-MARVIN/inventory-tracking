<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock in base units (grams, ml, pieces), as the existing system keeps it.
 *
 *  - A labelled item is one pack: it knows its pack, the amount it started with
 *    and how much services have used of it (what is left is written off when
 *    it is finished).
 *  - Products tracked by QUANTITY get no labels: they are counted in packs, and
 *    a transfer carries them as counted lines.
 *  - Each location's stock row keeps the base amount next to the unit count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_items', function (Blueprint $table): void {
            $table->foreignId('pack_id')->nullable()->after('product_id')->constrained('product_packs')->nullOnDelete();
            $table->decimal('initial_quantity', 15, 3)->nullable()->after('pack_id');
            $table->decimal('used_quantity', 15, 3)->default(0)->after('initial_quantity');
        });

        Schema::table('product_warehouse', function (Blueprint $table): void {
            $table->decimal('quantity_base', 15, 3)->default(0)->after('qty');
        });

        Schema::table('transfer_details', function (Blueprint $table): void {
            $table->boolean('is_counted')->default(false)->after('quantity'); // a QUANTITY-tracked line: packs, no barcodes
            $table->unsignedBigInteger('pack_id')->nullable()->after('is_counted');
            $table->decimal('quantity_base', 15, 3)->nullable()->after('pack_id');
        });

        Schema::table('stock_scans', function (Blueprint $table): void {
            $table->decimal('quantity_base', 15, 3)->nullable()->after('quantity');
        });

        // Existing units started full: one default pack each (1 for products without pack sizes).
        $net = fn (string $productColumn) => "COALESCE((SELECT grams_per_unit FROM products WHERE products.id = {$productColumn}), 1)";

        DB::table('stock_items')->update(['initial_quantity' => DB::raw($net('stock_items.product_id'))]);
        DB::table('product_warehouse')->update(['quantity_base' => DB::raw('qty * ' . $net('product_warehouse.product_id'))]);
    }

    public function down(): void
    {
        Schema::table('stock_scans', fn (Blueprint $t) => $t->dropColumn('quantity_base'));
        Schema::table('transfer_details', fn (Blueprint $t) => $t->dropColumn(['is_counted', 'pack_id', 'quantity_base']));
        Schema::table('product_warehouse', fn (Blueprint $t) => $t->dropColumn('quantity_base'));
        Schema::table('stock_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pack_id');
            $table->dropColumn(['initial_quantity', 'used_quantity']);
        });
    }
};
