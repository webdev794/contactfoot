<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Administration part 2b (B84, decisions.md 2026-12-24): versions of each sponsor's public texts (brand name and "What
// players get"). A new or changed text waits for the Contactfoot team (pending); players see the latest approved one.
// The texts already on the page were public before the review existed: they become each profile's approved version, so
// nothing disappears from Network › Sponsors when this runs (the demo sponsors included).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsor_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsor_profile_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('offer', 300);
            // pending | approved | refused | withdrawn (replaced before the team decided)
            $table->string('status', 12)->default('pending');
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['sponsor_profile_id', 'status']);
            $table->index(['status', 'id']);
        });

        $now = now();
        DB::table('sponsor_profiles')->orderBy('id')->select(['id', 'name', 'offer', 'updated_at'])
            ->each(function (object $profile) use ($now) {
                DB::table('sponsor_texts')->insert([
                    'sponsor_profile_id' => $profile->id,
                    'name' => mb_substr((string) $profile->name, 0, 80),
                    'offer' => mb_substr((string) $profile->offer, 0, 300),
                    'status' => 'approved',
                    'decided_at' => $now,
                    'created_at' => $profile->updated_at ?? $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('sponsor_texts');
    }
};
