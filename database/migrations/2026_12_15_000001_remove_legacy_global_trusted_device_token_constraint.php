<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Early deployments made token_hash globally unique. That prevents a
        // second account from using the same browser cookie and causes login
        // to fail before its account-specific device approval can be created.
        DB::statement(
            'ALTER TABLE trusted_devices '
            .'DROP CONSTRAINT IF EXISTS trusted_devices_token_hash_unique'
        );
        DB::statement('DROP INDEX IF EXISTS trusted_devices_token_hash_unique');
    }

    public function down(): void
    {
        // Intentionally irreversible: restoring global uniqueness would break
        // browsers that have already been approved for multiple accounts.
    }
};
