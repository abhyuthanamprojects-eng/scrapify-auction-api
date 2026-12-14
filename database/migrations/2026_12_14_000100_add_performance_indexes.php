<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->index(['status', 'created_at'], 'auctions_status_created_at_idx');
            $table->index(['submitted_by', 'status'], 'auctions_submitted_by_status_idx');
            $table->index(['direction', 'status'], 'auctions_direction_status_idx');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->index(['parent_id', 'sort_order'], 'categories_parent_sort_idx');
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropIndex('auctions_status_created_at_idx');
            $table->dropIndex('auctions_submitted_by_status_idx');
            $table->dropIndex('auctions_direction_status_idx');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex('categories_parent_sort_idx');
        });
    }
};
