<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Network › Licensed agents: the directory profile an agent account fills in. Everything is declared by the agent;
// licence_checked_at is set only by an admin who checked the licence in FIFA's directory (Administration, later).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('country', 2);                         // where the agent is based (countries code)
            $table->json('work_countries')->nullable();         // up to 3 other countries they place players in
            $table->json('languages')->nullable();              // languages codes, e.g. ["fr","ar"]
            $table->string('other_languages', 100)->nullable(); // free text, e.g. "Wolof, Twi"
            $table->string('licence_number', 40);               // as declared
            $table->string('licence_body', 80)->nullable();     // e.g. "FIFA", as declared
            $table->string('specialities', 160)->nullable();    // free text, e.g. "LaLiga and Gulf clubs"
            $table->boolean('represents_minors')->default(false); // declared, not checked
            $table->boolean('listed')->default(true);           // shown in the public directory
            $table->timestamp('licence_checked_at')->nullable();
            $table->foreignId('licence_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['listed', 'country']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_profiles');
    }
};
