<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('correspondences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('from_id')->constrained('parties');
            $table->foreignId('to_id')->constrained('parties');
            $table->text('subject');
            $table->string('ref_no')->nullable();
            $table->string('party_ref_no')->nullable();
            $table->text('content')->nullable();
            $table->text('notes')->nullable();
            $table->date('ref_date')->nullable();
            $table->date('party_ref_date')->nullable();
            $table->integer('alert_after')->default(7);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('correspondences');
    }
};
