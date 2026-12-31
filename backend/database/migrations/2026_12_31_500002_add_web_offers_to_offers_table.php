<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// "Found on the web" offers (client request 2026-12-17, decisions.md 2026-12-31): the Contactfoot team pastes the link of a
// job announcement seen on another site (LinkedIn…) on Administration › Web offers and fills in the offer itself. Such an
// offer has no Contactfoot club: source = web, the organisation as free text, the https link (never fetched by the
// server), is_example for the demo ones. Club offers keep source = club and their club.
//
// offers.club_id becomes nullable. On SQLite that rebuilds the table (create a copy, copy the rows, drop the old one, rename).
// With foreign keys on, dropping the old table would delete every saved offer and application (ON DELETE CASCADE), so the
// keys are switched off first (outside any transaction, where the pragma works), the rebuild runs in a transaction, and it
// is rolled back if any row linked to an offer is missing afterwards or a foreign key no longer holds (compared with the
// check before: a row broken earlier does not stop the migration).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->string('source', 10)->default('club');     // club | web
            $table->string('source_url', 500)->nullable();     // web: the https link of the announcement
            $table->string('organisation', 120)->nullable();   // web: who posted it (free text, never a Contactfoot club)
            $table->boolean('is_example')->default(false);     // demo web offers ("Example" tag)
        });

        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('offers', fn (Blueprint $table) => $table->foreignId('club_id')->nullable()->change());

            return;
        }

        $linked = fn () => [
            DB::table('offers')->count(),
            DB::table('applications')->count(),
            DB::table('saved_offers')->count(),
            DB::table('application_status_history')->count(),
            json_encode(DB::select('PRAGMA foreign_key_check')),
        ];
        Schema::disableForeignKeyConstraints();
        try {
            if ((int) DB::scalar('PRAGMA foreign_keys') !== 0) {
                throw new RuntimeException('Foreign keys could not be switched off: the offers table was left as it is.');
            }
            DB::transaction(function () use ($linked) {
                $before = $linked();
                Schema::table('offers', fn (Blueprint $table) => $table->foreignId('club_id')->nullable()->change());
                if ($linked() !== $before) {
                    throw new RuntimeException('Rows linked to offers changed while the table was rebuilt: nothing was changed.');
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function down(): void
    {
        // club_id stays nullable: web offers have no club and must not be lost by a rollback (they then never show:
        // Offer::publiclyVisible() needs a verified club once `source` is gone).
        Schema::table('offers', function (Blueprint $table) {
            $table->dropColumn(['source', 'source_url', 'organisation', 'is_example']);
        });
    }
};
