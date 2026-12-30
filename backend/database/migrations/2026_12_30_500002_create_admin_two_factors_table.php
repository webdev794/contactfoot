<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Admin two-factor sign-in (decisions.md 2026-12-30), in its own tables (no columns on users):
// - admin_two_factors: one row per admin account that started or finished the set-up. The key is encrypted with the app
//   key and never sent to a page after the set-up; last_step is the last time step used (a code is never accepted twice);
//   recovery_codes holds the keyed hashes of the single-use recovery codes left.
// - site_settings: site-wide switches set on Administration › Settings (first one: "Require two-factor sign-in for admin
//   accounts", off until launch).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_two_factors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('secret');
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('last_step')->nullable();
            $table->text('recovery_codes')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_settings');
        Schema::dropIfExists('admin_two_factors');
    }
};
