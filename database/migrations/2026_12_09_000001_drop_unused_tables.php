<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Databases created before the clean-up still hold the sales, purchasing,
 * POS and finance tables the module never used. A fresh install doesn't
 * create them, so this only does something on an older database.
 */
return new class extends Migration
{
    private const TABLES = [
        'cart_items', 'carts', 'product_attributes', 'financial_snapshots', 'kpi_metrics', 'analytics_reports',
        'email_templates', 'price_histories', 'movements', 'printers', 'shippings', 'languages', 'media',
        'quotation_details', 'quotations', 'purchase_return_payments', 'purchase_return_details', 'purchase_returns',
        'sale_return_payments', 'sale_return_details', 'sale_returns', 'purchase_details', 'purchase_payments', 'purchases',
        'sale_payments', 'sale_details', 'sales', 'customers', 'customer_groups', 'expenses', 'expense_categories',
        'adjusted_products', 'adjustments', 'cash_registers',
    ];

    public function up(): void
    {
        if (Schema::hasColumn('products', 'brand_id')) {
            Schema::table('products', function (Blueprint $table): void {
                if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                    $table->dropForeign(['brand_id']);
                }
                $table->dropColumn('brand_id');
            });
        }

        Schema::disableForeignKeyConstraints();
        foreach ([...self::TABLES, 'brands'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();
    }

    public function down(): void
    {
        // Not recreated: the module has no use for them.
    }
};
