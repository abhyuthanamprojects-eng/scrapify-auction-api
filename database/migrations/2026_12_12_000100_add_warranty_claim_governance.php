<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', function (Blueprint $table) {
            $table->timestamp('acknowledged_at')->nullable()->after('status');
            $table->foreignId('acknowledged_by_user_id')->nullable()->after('acknowledged_at')->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable()->after('resolved_at');
            $table->foreignId('reopened_by_user_id')->nullable()->after('reopened_at')->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable()->after('reopened_by_user_id');
            $table->foreignId('revoked_by_user_id')->nullable()->after('revoked_at')->constrained('users')->nullOnDelete();
            $table->text('last_status_reason')->nullable()->after('revoked_by_user_id');
            $table->string('financial_action')->nullable()->after('last_status_reason');
            $table->string('financial_status')->default('not_requested')->after('financial_action');
            $table->decimal('financial_amount', 15, 2)->nullable()->after('financial_status');
            $table->text('financial_reason')->nullable()->after('financial_amount');
            $table->foreignId('financial_approved_by_user_id')->nullable()->after('financial_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('financial_approved_at')->nullable()->after('financial_approved_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('disputes', function (Blueprint $table) {
            $table->dropForeign(['acknowledged_by_user_id']);
            $table->dropForeign(['reopened_by_user_id']);
            $table->dropForeign(['revoked_by_user_id']);
            $table->dropForeign(['financial_approved_by_user_id']);
            $table->dropColumn([
                'acknowledged_at', 'acknowledged_by_user_id', 'reopened_at', 'reopened_by_user_id',
                'revoked_at', 'revoked_by_user_id', 'last_status_reason', 'financial_action',
                'financial_status', 'financial_amount', 'financial_reason', 'financial_approved_by_user_id',
                'financial_approved_at',
            ]);
        });
    }
};
