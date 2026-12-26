<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Self-links (parent_id = child_id) are rejected by the relation
     * validation rules and the attach-parent endpoint, so no database
     * check constraint is needed here.
     */
    public function up(): void
    {
        Schema::create('correspondence_relations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->constrained('correspondences')->cascadeOnDelete();
            $table->foreignId('child_id')->constrained('correspondences')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['parent_id', 'child_id'], 'corr_relations_unique');
            $table->index('child_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('correspondence_relations');
    }
};
