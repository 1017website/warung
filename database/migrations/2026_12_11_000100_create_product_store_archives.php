<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_store_archives')) {
            Schema::create('product_store_archives', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['product_id', 'store_id']);
                $table->index(['store_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_store_archives');
    }
};
