<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Code columns hold codes from packages/shared/src/codes/*.json (validated in the models).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clubs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->char('country', 2)->index();
            $table->string('city')->nullable();
            $table->string('federation')->nullable();
            $table->string('level', 30)->nullable();      // offer_levels code
            $table->string('league')->nullable();         // league name as written, e.g. "Botola 2"
            $table->boolean('is_womens')->default(false);
            $table->string('verification_status', 20)->default('pending')->index();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('crest_primary', 9)->nullable();   // #rrggbb
            $table->string('crest_secondary', 9)->nullable();
            $table->string('emblem_path')->nullable();
            $table->string('website')->nullable();
            $table->timestamps();
        });

        Schema::create('club_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('member_role', 20)->default('owner'); // owner|staff
            $table->timestamps();
            $table->unique(['club_id', 'user_id']);
        });

        Schema::create('club_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('file_path');                  // private disk, never public
            $table->string('original_name')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 20)->default('pending');
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('club_documents');
        Schema::dropIfExists('club_members');
        Schema::dropIfExists('clubs');
    }
};
