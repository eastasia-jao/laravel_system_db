<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The account/token uniqueness constraint is enforced by migration
        // 2026_12_11_000002 on both MySQL and SQLite.
    }

    public function down(): void
    {
        // No-op: keeping the account/token constraint is required.
    }
};
