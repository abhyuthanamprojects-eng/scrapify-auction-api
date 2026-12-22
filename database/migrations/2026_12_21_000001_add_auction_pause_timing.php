<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('resume_at')->nullable()->index();
            $table->text('pause_message')->nullable();
            $table->text('pause_reason')->nullable();
            $table->unsignedBigInteger('paused_by')->nullable();
            $table->unsignedBigInteger('paused_seconds')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'resume_at', 'pause_message', 'pause_reason', 'paused_by', 'paused_seconds']);
        });
    }
};
