<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('shopee_price', 14, 4)->nullable()->change();
            $table->decimal('lazada_price', 14, 4)->nullable()->change();
            $table->decimal('tiktok_price', 14, 4)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('shopee_price', 12, 2)->nullable()->change();
            $table->decimal('lazada_price', 12, 2)->nullable()->change();
            $table->decimal('tiktok_price', 12, 2)->nullable()->change();
        });
    }
};
