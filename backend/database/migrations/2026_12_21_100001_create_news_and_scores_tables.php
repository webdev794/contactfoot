<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Football › News and scores.
// - news_articles: written by Contactfoot admins only (no user posts). Plain text, shown as text (never HTML); no images.
//   Written in one language (`language`, a site locale) with optional versions in other site languages (`translations`:
//   {"fr": {"title", "summary", "body"}, ...}). status changes only through App\Models\NewsArticle's methods (audit_log).
// - football_matches: scores entered by admins (source "admin") until a scores data provider is chosen (config/scores.php);
//   a provider that imports matches later fills source + external_id. Changed only through App\Models\FootballMatch.
// - is_example: demo rows of the test site (DemoSeeder), shown with an "Example" tag.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news_articles', function (Blueprint $table) {
            $table->id();
            $table->string('category', 20);                        // news_categories code
            $table->string('language', 5);                         // site locale the article is written in
            $table->string('title', 200);
            $table->string('summary', 400)->nullable();
            $table->text('body')->nullable();                      // plain text
            $table->json('translations')->nullable();              // other site languages
            $table->string('source_name', 120)->nullable();        // original source (e.g. "CAF")
            $table->string('source_url', 500)->nullable();         // http(s) only
            $table->string('status', 20)->default('draft');        // news_article_statuses code
            $table->boolean('is_example')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'published_at']);
        });

        Schema::create('football_matches', function (Blueprint $table) {
            $table->id();
            $table->string('competition', 120)->nullable();
            $table->string('home_team', 120);
            $table->string('away_team', 120);
            $table->unsignedSmallInteger('home_score')->nullable();
            $table->unsignedSmallInteger('away_score')->nullable();
            $table->string('status', 20)->default('upcoming');     // match_statuses code
            $table->unsignedSmallInteger('minute')->nullable();    // while live
            $table->timestamp('kickoff_at')->nullable();
            $table->string('source', 30)->default('admin');        // admin | a provider's name
            $table->string('external_id', 100)->nullable();        // the provider's match id
            $table->boolean('is_example')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'kickoff_at']);
            $table->unique(['source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('football_matches');
        Schema::dropIfExists('news_articles');
    }
};
