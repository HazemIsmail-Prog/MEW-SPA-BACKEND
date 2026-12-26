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

        Schema::create('generated_correspondences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->boolean('code');
            $table->boolean('internal');
            $table->boolean('official');
            $table->boolean('has_attachments');
            $table->unsignedSmallInteger('preferred_pages')->nullable();
            $table->text('address')->nullable();
            $table->string('prefix');
            $table->string('suffix')->nullable();
            $table->string('sender');
            $table->string('receiver');
            $table->string('attention_prefix')->nullable();
            $table->string('attention_to')->nullable();
            $table->string('attention_suffix')->nullable();
            $table->text('subject');
            $table->text('copyTo');
            $table->longText('body');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generated_correspondences');
    }
};
