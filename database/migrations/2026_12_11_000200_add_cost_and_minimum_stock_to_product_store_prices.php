<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_store_prices', 'purchase_price')) {
            Schema::table('product_store_prices', fn (Blueprint $table) => $table->decimal('purchase_price', 15, 2)->nullable());
        }
        if (! Schema::hasColumn('product_store_prices', 'minimum_stock')) {
            Schema::table('product_store_prices', fn (Blueprint $table) => $table->unsignedInteger('minimum_stock')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('product_store_prices', fn (Blueprint $table) => $table->dropColumn(['purchase_price', 'minimum_stock']));
    }
};
