<?php

namespace App\Providers;

use App\Models\GuardianInvitation;
use App\Models\User;
use App\Services\MailSettings;
use App\Services\Scores\Scores;
use App\Services\Video\VideoStorage;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(VideoStorage::class);
        $this->app->singleton(Scores::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        self::useAppUrlAsRoot((string) config('app.url'));

        // Shared-hosting maintenance endpoint (routes/deploy.php): few tries per IP, wrong tokens included.
        RateLimiter::for('deploy', fn (Request $request) => [
            Limit::perMinute(5)->by('deploy-m:'.$request->ip()),
            Limit::perHour(20)->by('deploy-h:'.$request->ip()),
        ]);

        self::defineFeatureLimiters();

        // Guardian link (Q20): no emails are sent yet, so an invitation waiting for this account's email rings its bell
        // at sign-up and at sign-in (once per invitation).
        Event::listen(Registered::class, fn (Registered $e) => $e->user instanceof User ? GuardianInvitation::notifyInvitee($e->user) : null);
        Event::listen(Login::class, fn (Login $e) => $e->user instanceof User ? GuardianInvitation::notifyInvitee($e->user) : null);

        // Administration part 3a (Q21): the email settings saved on the Settings tab replace the .env MAIL_* ones (shared
        // hosting: no .env editing), applied when the mail manager is first used in a request.
        $this->app->afterResolving('mail.manager', fn () => MailSettings::apply());
    }

    /**
     * Per-feature rate limits (B39). A named limiter keeps its own counter (the throttle middleware hashes
     * the limiter name with the key), so drill edits never use up "Send the trial" and club decisions
     * never block "Publish". Limits sit well above normal use (a person clicking fast) but stop scripts.
     * Keyed by user, or by IP for guests.
     */
    public static function defineFeatureLimiters(): void
    {
        $limits = [
            // name => [per minute, per hour]
            'passport' => [60, 600],
            'career' => [60, 600],
            'video-upload' => [20, 120],
            'media-edit' => [60, 600],
            'offers-actions' => [60, 600],
            'offers-apply' => [20, 100],
            'reports' => [10, 30],
            'trials-edit' => [120, 1200],
            'trials-review' => [120, 1200],
            'training' => [60, 600],
            'scholarships' => [60, 600],
            // Scholarships: the Report button (each report is read by a person; also 10 an hour per account in the controller).
            'scholarship-reports' => [10, 30],
            'account-export' => [10, 30],
            // Messages: writing, opening, blocking (a fast typist sends a few per minute) and the unread poll
            // (every ~30 s per open tab, plus when a tab comes back).
            'messages' => [30, 300],
            'messages-poll' => [20, 600],
            // Messages: attachments (decisions.md 2026-12-31): sending a photo or PDF (each one is a file kept on the server,
            // a photo is decoded and saved again), and opening them (a conversation may show many photos; each one is
            // checked on every request).
            'message-attachments' => [20, 100],
            'message-attachments-view' => [300, 3000],
            // My posted offers: writing/publishing offers, and decisions on applications (a club may go
            // through a long list quickly).
            'club-offers' => [30, 300],
            'club-applications' => [120, 1200],
            // Contactfoot Protect: "Report a problem" (each report is read by a person) and the agent name lookup
            // (guests too, by IP).
            'protect-report' => [5, 20],
            'protect-lookup' => [30, 300],
            // Network › Licensed agents: an agent saving their directory profile.
            'agents' => [30, 300],
            // Network › Coaches: a coach showing or hiding their profile in the directory.
            'coaches' => [30, 300],
            // Network › For clubs: shortlist stars, scouting notes and the academy tracker (a scout clicks through many
            // cards quickly), and trial invitations (each one is a message to a player, and to guardians of minors).
            'talent' => [120, 1200],
            'talent-invites' => [10, 60],
            // Network › Photographers: a photographer saving their profile, and booking requests (each one is a message
            // to a photographer).
            'photographers' => [30, 300],
            'photographer-bookings' => [10, 60],
            // Photographers: portfolio (decisions.md 2026-12-31): adding (each photo is decoded and saved again by the server)
            // and removing photos; the photos themselves (a page shows many; each one is checked on every request).
            'photographer-portfolio' => [20, 120],
            'photographer-portfolio-view' => [300, 3000],
            // Network › Community: writing and deleting posts (each one is read by everyone), likes (quick clicks),
            // and reports of posts (each one is read by a person).
            'community-posts' => [5, 30],
            'community-likes' => [60, 600],
            'community-reports' => [10, 30],
            // Network › Community: "Show older posts" pages (guests by IP; a reader scrolls back through a few pages).
            'community-pages' => [30, 300],
            // Network › Coaches, Licensed agents, Photographers and Football › News: "Show more" pages (guests by IP; each
            // change of a filter may ask for its own page; decisions.md 2026-12-31 "Directories: paging past 300 profiles").
            'coaches-pages' => [30, 300],
            'agents-pages' => [30, 300],
            'photographers-pages' => [30, 300],
            'news-pages' => [30, 300],
            // Network › Sponsors: a sponsor saving their profile (or asking for a pack), and players applying to or
            // withdrawing from a programme (each application rings the sponsor's bell).
            'sponsors' => [30, 300],
            'sponsor-applications' => [10, 60],
            // Guardian link (Q20): a child naming a parent or guardian by email (each one rings someone's bell; few per
            // child), and accepting, declining, cancelling or ending links.
            'guardian-invites' => [3, 10],
            'guardian' => [30, 300],
            // A child's "Send the email now" on a request made before email was set up (or whose email failed): each one
            // sends an email to an outside address (decisions.md 2026-12-30).
            'guardian-email-now' => [3, 10],
            // Football › Trial days: a club posting or cancelling events (each one is public and rings registered
            // players' bells), and players registering or withdrawing (each registration rings the club's bell).
            'trial-days' => [10, 60],
            'trial-day-registrations' => [20, 120],
            // Trial days part 2: a club editing its event (a new date, time or place rings the registered players' bells).
            'trial-day-edits' => [20, 120],
            // Trial days: attendance: the organising club marking players present / absent and checking their career entries
            // (a club goes through its list quickly; each mark rings the player's bell).
            'trial-day-attendance' => [60, 600],
            // Data › My estimated value: a player saving a setting (each change of the league, slider or months saves).
            'value' => [60, 600],
            // Data › Free agents: page visits (loads, and the reloads after a star, a decision or Contact; the filters work in
            // the browser and send nothing, B146); a club's staff confirming or rejecting contracts.
            'free-agents' => [60, 600],
            'contract-confirmations' => [30, 300],
            // Administration part 3c: a club's staff confirming or rejecting the career entries that name their club.
            'career-confirmations' => [30, 300],
            // Data › Compare players: each change of a picker opens the page again (a club tries many combinations).
            'compare' => [60, 600],
            // Plans: asking for a plan or cancelling it, and gift requests (no payment; each one is read by a person later).
            'plans' => [20, 120],
            // Shareable player card: page loads of a public card and its photo (guests by IP; link previews of chat apps come
            // from their servers), and a player turning sharing on or off or making a new link.
            'player-card' => [60, 600],
            'player-card-edit' => [10, 60],
            // Coach CV (decisions.md 2026-12-30): as the player card; diplomas: the coach's edits and document openings.
            'coach-cv' => [60, 600],
            'coach-cv-edit' => [10, 60],
            'coach-diplomas' => [20, 120],
            'coach-diploma-open' => [60, 600],
            // Data saver (My passport, Settings › Appearance): an account changing its choice.
            'data-saver' => [20, 120],
            // Settings › Emails (bell emails): an account saving its choices; the emails' unsubscribe link (guests by IP:
            // opening the page and the one-click answer of mail apps).
            'email-choices' => [20, 120],
            'email-unsubscribe' => [10, 60],
            // My passport › Profile photo: uploads (each one is decoded and saved again by the server) and the photo's
            // short-lived links (a page may show many photos; the browser caches each link).
            'passport-photo' => [10, 60],
            'passport-photo-view' => [300, 3000],
            // Administration (admin accounts only): decisions (verify, refuse, check, undo, suspend, reactivate: a person
            // goes through a queue quickly), and account searches (each one is a page visit listing emails).
            'admin-actions' => [60, 600],
            // A club's verification documents: each opening streams a file from the private disk (admins and the club's staff).
            'club-documents' => [60, 300],
            // My posted offers: a club's staff sending a new proof document (each one is a file kept on the server).
            'club-document-uploads' => [5, 20],
            'admin-search' => [60, 600],
            // Administration part 2b: the News and Scores editors (writing, editing, publishing, hiding articles; entering and
            // updating matches, often during a live match), apart from the moderation decisions.
            'admin-news' => [60, 600],
            'admin-scores' => [60, 600],
            // Administration part 3a: saving the email settings and sending test emails (each test connects to the mail server).
            'admin-settings' => [10, 60],
            // Administration › Accounts: correcting a member's date of birth (B33 follow-up; rare, each one checked by a person).
            'admin-dob' => [10, 60],
            // Website app mode: the phone app's bell and Messages counts (GET /app/badge), asked on every page the app opens
            // and every ~30 s while it is open; guests by IP (many phones share one address), so the limit is generous.
            'app-badge' => [60, 1800],
            // Phone app (JSON API, guests): the Home screen's public numbers (each opening or refresh of the app's Home).
            'api-home' => [60, 600],
        ];

        foreach ($limits as $name => [$perMinute, $perHour]) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute, $perHour) {
                $who = $request->user()?->getAuthIdentifier() ?? 'ip:'.$request->ip();

                return [
                    Limit::perMinute($perMinute)->by($name.'-m:'.$who),
                    Limit::perHour($perHour)->by($name.'-h:'.$who),
                ];
            });
        }
    }

    /**
     * When the site is installed in a subfolder (APP_URL=https://host/ContactFoot) or behind https, build
     * every URL (url(), route(), redirects, asset() without ASSET_URL, Ziggy, Inertia) from APP_URL, so they
     * never point at /ContactFoot/public or at http://. At the domain root over http (local development:
     * APP_URL=http://127.0.0.1:8000) nothing changes: URLs follow the request as before.
     */
    public static function useAppUrlAsRoot(string $appUrl): void
    {
        $parts = parse_url($appUrl);
        if ($parts === false || empty($parts['host'])) {
            return;
        }

        $hasPath = trim($parts['path'] ?? '', '/') !== '';
        $isHttps = strtolower($parts['scheme'] ?? '') === 'https';
        if (! $hasPath && ! $isHttps) {
            return;
        }

        URL::forceRootUrl(rtrim($appUrl, '/'));
        if ($isHttps) {
            URL::forceScheme('https');
        }
    }
}
