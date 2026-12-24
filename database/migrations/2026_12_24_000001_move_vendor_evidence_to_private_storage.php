<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    public function up(): void
    {
        if (Artisan::call('security:move-vendor-evidence', ['--apply' => true]) !== 0) {
            throw new RuntimeException('Vendor evidence migration failed. Review the security:move-vendor-evidence output and storage before retrying.');
        }
    }

    public function down(): void
    {
        // Evidence must never be moved back to public storage on rollback.
    }
};
