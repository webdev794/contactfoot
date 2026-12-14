<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Code columns hold codes from packages/shared/src/codes/*.json (validated in the models).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);                       // video|photo
            $table->string('video_uid')->nullable();          // Cloudflare Stream video id
            $table->string('file_path')->nullable();          // photos, private disk
            $table->string('category', 30)->nullable();
            $table->string('title')->nullable();
            $table->string('visibility', 20)->default('verified_clubs');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
    }
};
