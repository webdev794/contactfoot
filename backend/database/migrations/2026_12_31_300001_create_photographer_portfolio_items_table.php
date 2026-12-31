<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Network › Photographers: portfolio (decisions.md 2026-12-31 "Photographers: portfolio"). A photographer account's own
// work samples: photos re-saved by the server as new JPEGs on the private disk under portfolio/{user}/ (never a public
// address, never the uploaded file), at most PortfolioItem::MAX_PER_PHOTOGRAPHER. no_minors_confirmed_at: the
// photographer confirmed the photo shows no player under 18. hidden_*: the Contactfoot team hid it (reason shown to the
// photographer, never who). Erased with the account (rows by foreign key; the files by the User deleting hook).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photographer_portfolio_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('file_path', 200);
            $table->string('caption', 120)->nullable();
            $table->timestamp('no_minors_confirmed_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('hidden_reason', 300)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photographer_portfolio_items');
    }
};
