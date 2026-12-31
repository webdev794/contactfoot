<?php

use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/** B39: each feature has its own named limiter, so one feature's use never blocks another. */
it('uses a named limiter with its own counter on every throttled site route', function () {
    $named = ['passport', 'career', 'video-upload', 'media-edit', 'offers-actions', 'offers-apply', 'reports', 'trials-edit', 'trials-review', 'training', 'scholarships', 'account-export', 'messages', 'messages-poll', 'club-offers', 'club-applications', 'protect-report', 'protect-lookup', 'agents', 'coaches', 'talent', 'talent-invites', 'photographers', 'photographer-bookings', 'community-posts', 'community-likes', 'community-reports', 'sponsors', 'sponsor-applications', 'guardian-invites', 'guardian', 'trial-days', 'trial-day-registrations', 'trial-day-edits', 'value', 'compare', 'free-agents', 'contract-confirmations', 'plans', 'admin-actions', 'admin-search'];
    // Administration part 2b: the News and Scores editors.
    $named = [...$named, 'admin-news', 'admin-scores'];
    // Network directories and News: "Show more" pages (decisions.md 2026-12-31 "Directories: paging past 300 profiles").
    $named = [...$named, 'coaches-pages', 'agents-pages', 'photographers-pages', 'news-pages'];
    // Administration part 3a: the Settings tab (email settings and test emails).
    $named = [...$named, 'admin-settings'];
    // Website app mode: the phone app's badge (GET /app/badge).
    $named = [...$named, 'app-badge'];
    // Phone app part 1: the Home screen's API.
    $named = [...$named, 'api-home'];
    // Administration part 3c: Career confirmations (club staff).
    $named = [...$named, 'career-confirmations'];
    // Shareable player card: the public card and its photo, and the player's switch.
    $named = [...$named, 'player-card', 'player-card-edit'];
    // Administration › Accounts: correcting a date of birth (B33 follow-up).
    $named = [...$named, 'admin-dob'];
    // Scholarships: the Report button (decisions.md 2026-12-29).
    $named = [...$named, 'scholarship-reports'];
    // Administration › Verifications: opening a club's proof documents (decisions.md 2026-12-29).
    $named = [...$named, 'club-documents'];
    expect(collect(Route::getRoutes()->getByName('club_documents.open')->gatherMiddleware()))->toContain('throttle:club-documents');
    expect(collect(Route::getRoutes()->getByName('scholarships.report')->gatherMiddleware()))->toContain('throttle:scholarship-reports');
    // My passport › Profile photo: uploads and the photo's short-lived links.
    $named = [...$named, 'passport-photo', 'passport-photo-view'];
    // Data saver (decisions.md 2026-12-30): an account changing its choice.
    $named = [...$named, 'data-saver'];
    // Photographers: portfolio (decisions.md 2026-12-31): adding and removing photos, and the photos themselves.
    $named = [...$named, 'photographer-portfolio', 'photographer-portfolio-view'];
    expect(collect(Route::getRoutes()->getByName('photographers.portfolio.store')->gatherMiddleware()))->toContain('throttle:photographer-portfolio');
    // Admin two-factor sign-in (decisions.md 2026-12-30): the code after the password, and the set-up page's actions.
    $named = [...$named, 'two-factor', 'admin-two-factor'];
    // Trial days: attendance (decisions.md 2026-12-30): the organising club's marks and entry checks.
    $named = [...$named, 'trial-day-attendance'];
    // Bell emails (decisions.md 2026-12-30): Settings › Emails and the emails' unsubscribe link.
    $named = [...$named, 'email-choices', 'email-unsubscribe'];
    // "Send the email now" of a guardian request made before email was set up (decisions.md 2026-12-30).
    $named = [...$named, 'guardian-email-now'];
    // Coaches (decisions.md 2026-12-30): the public Coach CV and its photo, the coach's switch, diplomas and their documents.
    $named = [...$named, 'coach-cv', 'coach-cv-edit', 'coach-diplomas', 'coach-diploma-open'];
    // My posted offers › Verification documents (decisions.md 2026-12-31): a club's staff sending a new proof document.
    $named = [...$named, 'club-document-uploads'];
    expect(collect(Route::getRoutes()->getByName('club_documents.store')->gatherMiddleware()))->toContain('throttle:club-document-uploads');
    // Network › Community: "Show older posts" pages (decisions.md 2026-12-31).
    $named = [...$named, 'community-pages'];
    expect(collect(Route::getRoutes()->getByName('community.older')->gatherMiddleware()))->toContain('throttle:community-pages');
    // Messages: attachments (decisions.md 2026-12-31): sending a photo or PDF, and opening the files.
    $named = [...$named, 'message-attachments', 'message-attachments-view'];
    expect(collect(Route::getRoutes()->getByName('messages.files.store')->gatherMiddleware()))->toContain('throttle:message-attachments')
        ->and(collect(Route::getRoutes()->getByName('messages.files.show')->gatherMiddleware()))->toContain('throttle:message-attachments-view');
    foreach ($named as $name) {
        expect(RateLimiter::limiter($name))->not->toBeNull();
    }

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => ! str_starts_with($r->uri(), '_deploy') && ! str_starts_with($r->uri(), 'email/') && ! str_starts_with($r->uri(), 'verify-email'));
    foreach ($routes as $route) {
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'throttle:')) {
                // A plain "throttle:N,1" shares one counter per user across all such routes.
                expect(substr($m, 9))->toBeIn($named, $route->uri().' uses '.$m);
            }
        }
    }

    foreach (['passport.update', 'career.store', 'video_studio.store', 'media.update', 'offers.save', 'offers.apply', 'offers.report', 'virtual_trials.attach', 'virtual_trials.send', 'virtual_trials.review', 'scholarships.track', 'scholarships.store', 'scholarships.posted.store', 'scholarships.posted.update', 'scholarships.posted.close', 'scholarships.posted.reopen', 'scholarships.womens', 'account.export', 'messages.unread', 'messages.contact', 'messages.send', 'messages.report', 'club_offers.store', 'club_offers.update', 'club_offers.publish', 'club_offers.close', 'club_offers.destroy', 'club_offers.decide', 'protect.report', 'protect.agents', 'agents.profile', 'coaches.listing', 'clubs.listing', 'clubs.invite', 'clubs.shortlist', 'clubs.unshortlist', 'clubs.notes.store', 'clubs.notes.destroy', 'clubs.academy.store', 'clubs.academy.update', 'clubs.academy.destroy', 'photographers.profile', 'photographers.book', 'community.store', 'community.destroy', 'community.like', 'community.unlike', 'community.report', 'sponsors.profile', 'sponsors.apply', 'sponsors.withdraw', 'trial_days.store', 'trial_days.update', 'trial_days.cancel', 'trial_days.register', 'trial_days.withdraw', 'trial_days.report', 'messages.trial_day', 'value.settings', 'compare_players', 'free_agents', 'free_agents.decide', 'plans.request', 'plans.cancel', 'plans.gift', 'plans.gift.cancel', 'admin.accounts', 'admin.verifications.decide', 'admin.accounts.suspend', 'admin.accounts.reactivate', 'admin.accounts.dob', 'admin.club_documents.decide', 'club_documents.open'] as $name) {
        expect(collect(Route::getRoutes()->getByName($name)->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue($name);
    }
    foreach (['card.show', 'card.photo', 'passport.card.share', 'passport.card.renew', 'passport.card.stop'] as $name) {
        expect(collect(Route::getRoutes()->getByName($name)->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue($name);
    }
    // Administration part 2b.
    foreach (['admin.sponsor_texts.decide', 'admin.sponsor_texts.undo', 'admin.news.store', 'admin.news.update', 'admin.news.publish', 'admin.news.hide', 'admin.scores.store', 'admin.scores.update', 'admin.scores.remove'] as $name) {
        expect(collect(Route::getRoutes()->getByName($name)->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue($name);
    }
});

it('keeps separate counters per feature and per user', function () {
    $user = User::factory()->create(['role' => 'player']);
    $other = User::factory()->create(['role' => 'player']);

    // Use up the trial edit limit (120 per minute).
    for ($i = 0; $i < 120; $i++) {
        $this->actingAs($user)->post(route('virtual_trials.send', 999999))->assertNotFound();
    }
    $this->actingAs($user)->post(route('virtual_trials.send', 999999))->assertStatus(429);

    // Other features and other users are not affected.
    $this->actingAs($user)->patch(route('virtual_trials.review', 999999), ['status' => 'seen'])->assertNotFound();
    $this->actingAs($user)->post(route('career.store'), [])->assertSessionHasErrors();
    $this->actingAs($other)->post(route('virtual_trials.send', 999999))->assertNotFound();
});

it('answers a refused Inertia request with the translation key, not the raw error page (B38, B39)', function () {
    $user = User::factory()->create(['role' => 'player']);
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($user)->post(route('offers.report', 999999));
    }

    $this->actingAs($user)->post(route('offers.report', 999999), [], ['X-Inertia' => 'true'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertSeeText('errors.too_many_requests', false);

    // Plain browser request: the error page (no translation key), in the visitor's language (B130).
    $this->actingAs($user)->post(route('offers.report', 999999))->assertStatus(429)->assertDontSeeText('errors.too_many_requests');
});

it('shows plain page loads over a limit a translated page in all 8 languages (B130)', function () {
    $locales = array_keys(SetLocale::LOCALES);
    // Guests are counted by IP address: use up the "compare" limit (a page anyone may open).
    for ($i = 0; $i < 60; $i++) {
        $this->get(route('compare_players'))->assertOk();
    }
    foreach ($locales as $locale) {
        $texts = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$locale.json")), true);
        // The page's texts are copies (the release ships backend/ only): they must match the shared translations.
        $this->get(route('compare_players'), ['Accept-Language' => $locale])
            ->assertStatus(429)
            ->assertSee('<html lang="'.$locale.'" dir="'.SetLocale::dir($locale).'">', false)
            ->assertSee($texts['errors.too_many_requests'])
            ->assertSee($texts['coming_soon.back'])
            ->assertSee('href="'.url('/').'"', false);
    }
    // The language chosen in this browser wins over the browser's languages; no language at all: French.
    $this->withCookie(SetLocale::COOKIE, 'de')->get(route('compare_players'), ['Accept-Language' => 'ru'])
        ->assertSee('<html lang="de" dir="ltr">', false);
    $this->withCookie(SetLocale::COOKIE, 'xx')->get(route('compare_players'), ['Accept-Language' => 'xx'])
        ->assertSee('<html lang="fr" dir="ltr">', false);
    // JSON callers still get JSON.
    $this->getJson(route('compare_players'))->assertStatus(429)->assertJsonStructure(['message']);
    // Installed in a folder (the test server's /ContactFoot): the way back and the logo stay in that folder.
    AppServiceProvider::useAppUrlAsRoot('https://example.test/ContactFoot');
    expect(view('errors.429')->render())->toContain('href="https://example.test/ContactFoot"')
        ->toContain('src="https://example.test/ContactFoot/images/contactfoot-logo.webp"');
});

it('answers a body over post_max_size with errors.too_big for Inertia and a 413 page otherwise (B38)', function () {
    $user = User::factory()->create(['role' => 'player']);
    $tooBig = ['CONTENT_LENGTH' => (string) (PHP_INT_MAX)];

    $this->actingAs($user)->call('POST', route('video_studio.store'), [], [], [], $tooBig + ['HTTP_X_INERTIA' => 'true'])
        ->assertStatus(413)
        ->assertSeeText('errors.too_big', false);

    $this->actingAs($user)->call('POST', route('video_studio.store'), [], [], [], $tooBig)
        ->assertStatus(413)
        ->assertSeeText('Content Too Large');
});
