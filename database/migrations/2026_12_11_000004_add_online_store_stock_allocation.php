<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_stock_allocations', 'online_store')) {
            Schema::table('product_stock_allocations', function (Blueprint $table) {
                $table->unsignedInteger('online_store')->default(0)->after('online');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_stock_allocations', 'online_store')) {
            Schema::table('product_stock_allocations', function (Blueprint $table) {
                $table->dropColumn('online_store');
            });
        }
    }
};
