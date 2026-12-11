<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $indexes = DB::select("SHOW INDEX FROM `trusted_devices` WHERE `Key_name` = 'trusted_devices_token_hash_unique'");
            if ($indexes !== []) {
                Schema::table('trusted_devices', function (Blueprint $table) {
                    $table->dropUnique(['token_hash']);
                });
            }
        }

        Schema::table('trusted_devices', function (Blueprint $table) {
            $table->unique(['requested_by', 'token_hash'], 'trusted_devices_user_token_unique');
        });
    }

    public function down(): void
    {
        Schema::table('trusted_devices', function (Blueprint $table) {
            $table->dropUnique('trusted_devices_user_token_unique');
        });
    }
};
