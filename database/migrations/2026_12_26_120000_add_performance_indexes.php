<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('correspondences', function (Blueprint $table): void {
            $table->index('ref_date');
            $table->index('party_ref_date');
            $table->index('ref_no');
            $table->index('party_ref_no');
            $table->index('created_at');
        });

        Schema::table('steps', function (Blueprint $table): void {
            $table->index('date');
            $table->index('is_completed');
        });

        Schema::table('party_user', function (Blueprint $table): void {
            $table->index('is_current');
        });
    }

    public function down(): void
    {
        Schema::table('correspondences', function (Blueprint $table): void {
            $table->dropIndex(['ref_date']);
            $table->dropIndex(['party_ref_date']);
            $table->dropIndex(['ref_no']);
            $table->dropIndex(['party_ref_no']);
            $table->dropIndex(['created_at']);
        });

        Schema::table('steps', function (Blueprint $table): void {
            $table->dropIndex(['date']);
            $table->dropIndex(['is_completed']);
        });

        Schema::table('party_user', function (Blueprint $table): void {
            $table->dropIndex(['is_current']);
        });
    }
};