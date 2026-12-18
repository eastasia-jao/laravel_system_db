<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentation_branches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('code', 50)->unique();
            $table->string('status', 20)->default('active')->index();
            $table->foreignId('legacy_store_hub_id')->nullable()->unique()->constrained('store_hubs')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->foreignId('source_documentation_branch_id')->nullable()->after('source_hub_id')->constrained('documentation_branches')->nullOnDelete();
            $table->foreignId('target_documentation_branch_id')->nullable()->after('target_hub_id')->constrained('documentation_branches')->nullOnDelete();
        });

        $now = now();
        DB::table('store_hubs')
            ->where('is_head_office', false)
            ->orderBy('id')
            ->get(['id', 'name', 'code', 'status'])
            ->each(function ($hub) use ($now) {
                DB::table('documentation_branches')->insertOrIgnore([
                    'name' => strtoupper($hub->name),
                    'code' => strtoupper($hub->code),
                    'status' => $hub->status,
                    'legacy_store_hub_id' => $hub->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_documentation_branch_id');
            $table->dropConstrainedForeignId('target_documentation_branch_id');
        });

        Schema::dropIfExists('documentation_branches');
    }
};
