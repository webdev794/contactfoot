<?php

use App\Exceptions\CannotApply;
use App\Exceptions\OfferNotPublishable;
use App\Models\AdminDecision;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\CoachProfile;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Services\DemoDates;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\WebOfferExamplesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// "Found on the web" offers (client request 2026-12-17, decisions.md 2026-12-31): the team adds offers seen on other sites
// on Administration › Web offers (active admins, admin-actions limiter, version check, audit rows, reasons for the team);
// Opportunities shows them with their tag and "Apply on the original site", never to players under 18 or without a date of
// birth; nobody applies through Contactfoot; save, report and Copy my data work as for any offer.

function wofAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name]);
}

/** The form's fields as the Web offers tab sends them. */
function wofForm(array $over = []): array
{
    return [
        'source_url' => 'https://www.linkedin.com/jobs/view/4012345678', 'organisation' => 'Harbour Town FC',
        'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'GH', 'city' => 'Accra', 'level' => null,
        'league' => 'Division One', 'age_min' => 18, 'age_max' => 23, 'requirement' => null,
        'description' => 'Two days of training and a friendly match for strikers.',
        'deadline' => today()->addDays(30)->toDateString(), 'free_trial_declared' => true, 'is_womens' => false, ...$over,
    ];
}

/** A web offer written and published through the model methods (as the tab does). */
function wofOffer(array $over = [], ?User $admin = null): Offer
{
    $admin ??= wofAdmin();
    $offer = Offer::createWebOffer($admin, wofForm($over));
    $offer->publishWebOffer($admin);

    return $offer->fresh();
}

/** Props of a page as $user sees it (null: a guest). */
function wofProps($test, ?User $user, string $route, string $component, array $query = []): array
{
    $out = null;
    if ($user === null) {
        Auth::forgetGuards();
    }
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** One offer of the Web offers tab, as the admin sees it. */
function wofItem($test, User $admin, int $id): ?array
{
    return collect(wofProps($test, $admin, 'admin.web_offers', 'admin/web-offers')['offers'])->firstWhere('id', $id);
}

/** The cards of Opportunities as $user sees them. */
function wofBoard($test, ?User $user, array $query = []): array
{
    return wofProps($test, $user, 'opportunities', 'opportunities/index', $query);
}

function wofPlayer(?int $age = 21): User
{
    $profile = $age === null ? PlayerProfile::factory()->create(['date_of_birth' => null]) : PlayerProfile::factory()->aged($age)->create();

    return $profile->user->fresh();
}

it('opens the Web offers tab to active admins only, through the admin-actions limiter', function () {
    $offer = wofOffer();
    $this->get(route('admin.web_offers'))->assertRedirect(route('login'));

    foreach ([wofPlayer(), User::factory()->club()->create(), User::factory()->admin()->suspended()->create()] as $user) {
        $this->actingAs($user)->get(route('admin.web_offers'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.web_offers.store'), wofForm(['organisation' => 'Not by an admin']))->assertForbidden();
        $this->actingAs($user)->post(route('admin.web_offers.update', $offer), wofForm(['organisation' => 'Changed', 'version' => 'x']))->assertForbidden();
        foreach (['publish', 'unpublish', 'remove'] as $action) {
            $this->actingAs($user)->post(route("admin.web_offers.$action", $offer), ['version' => 'x', 'reason' => 'Because'])->assertForbidden();
        }
    }
    expect(Offer::count())->toBe(1)->and($offer->fresh()->organisation)->toBe('Harbour Town FC')->and($offer->fresh()->status)->toBe('published');

    foreach (['store', 'update', 'publish', 'unpublish', 'remove'] as $name) {
        expect(Route::getRoutes()->getByName("admin.web_offers.$name")->gatherMiddleware())->toContain('throttle:admin-actions');
    }
    // The model methods check the admin too (a suspended admin, a club account).
    $suspended = User::factory()->admin()->suspended()->create();
    expect(fn () => Offer::createWebOffer($suspended, wofForm()))->toThrow(AuthorizationException::class)
        ->and(fn () => $offer->fresh()->unpublishWebOffer($suspended, 'Filled'))->toThrow(AuthorizationException::class)
        ->and(fn () => $offer->fresh()->removeWebOffer(User::factory()->club()->create(), 'Filled'))->toThrow(AuthorizationException::class);
    // A club's offer is never handled there (404), nor by the web offer methods.
    $clubOffer = Offer::factory()->published()->create();
    $admin = wofAdmin();
    $this->actingAs($admin)->post(route('admin.web_offers.update', $clubOffer), wofForm(['version' => 'x']))->assertNotFound();
    $this->actingAs($admin)->post(route('admin.web_offers.remove', $clubOffer), ['version' => 'x', 'reason' => 'Not a web offer'])->assertNotFound();
    expect(fn () => $clubOffer->removeWebOffer($admin, 'Not a web offer'))->toThrow(AuthorizationException::class)
        ->and($clubOffer->fresh()->status)->toBe('published');
});

it('adds a web offer as a draft or on the board at once, cleaned, never tied to a club, with audit rows', function () {
    $admin = wofAdmin();
    $this->actingAs($admin)->from(route('admin.web_offers'))->post(route('admin.web_offers.store'), wofForm([
        'source_url' => "  HTTPS://www.LinkedIn.com/jobs/view/4012345678\u{200B} ", 'organisation' => "  Harbour\u{202E} Town FC ",
        'club_id' => Offer::factory()->published()->create()->club_id, 'is_example' => true, 'status' => 'published', 'publish' => false,
    ]))->assertRedirect(route('admin.web_offers'))->assertSessionHasNoErrors();
    $draft = Offer::where('source', Offer::SOURCE_WEB)->sole();
    expect($draft->status)->toBe('draft')->and($draft->club_id)->toBeNull()->and($draft->is_example)->toBeFalse()
        ->and($draft->source_url)->toBe('https://www.LinkedIn.com/jobs/view/4012345678')
        ->and($draft->organisation)->toBe('Harbour Town FC')->and($draft->created_by)->toBe($admin->id)
        ->and($draft->sourceHost())->toBe('linkedin.com')
        ->and(AuditLog::where('action', 'web_offer.created')->sole())->actor_id->toBe($admin->id);
    expect(wofItem($this, $admin, $draft->id))->toMatchArray([
        'status' => 'draft', 'state' => 'draft', 'host' => 'linkedin.com', 'organisation' => 'Harbour Town FC', 'publish_block' => null,
        'author' => 'Team Admin', 'link' => null, 'open_reports' => 0, 'decision' => null,
    ]);
    // A draft is not on the board (only the club's offer whose club_id was sent is).
    expect(collect(wofBoard($this, null)['offers'])->pluck('id')->all())->not->toContain($draft->id)->toHaveCount(1);

    $this->actingAs($admin)->post(route('admin.web_offers.store'), wofForm(['organisation' => 'Lakeview Academy', 'publish' => true]))
        ->assertSessionHasNoErrors();
    $live = Offer::where('organisation', 'Lakeview Academy')->sole();
    expect($live->status)->toBe('published')->and($live->published_at)->not->toBeNull()->and($live->isOpen())->toBeTrue()
        ->and(AuditLog::where('target_id', $live->id)->orderBy('id')->pluck('action')->all())->toBe(['web_offer.created', 'web_offer.published'])
        ->and(wofItem($this, $admin, $live->id))->toMatchArray(['state' => 'open', 'link' => route('opportunities', ['offer' => $live->id])]);
});

it('refuses a link that is not a plain https one, a missing organisation, ages under 18 and what the checker refuses', function () {
    $admin = wofAdmin();
    $post = fn (array $over) => $this->actingAs($admin)->post(route('admin.web_offers.store'), wofForm(['publish' => true, ...$over]));

    foreach ([
        'http://www.linkedin.com/jobs/view/1', 'javascript:alert(1)', 'https://user:secret@example.com/job', 'https://localhost/job',
        'https://example.com/job offer', 'https://example.com/'.str_repeat('a', 490), 'www.linkedin.com/jobs/view/1', '',
    ] as $url) {
        $post(['source_url' => $url])->assertSessionHasErrors(['source_url' => 'admin.web_offers.errors.link']);
    }
    $post(['organisation' => '   '])->assertSessionHasErrors(['organisation' => 'admin.web_offers.errors.organisation']);
    $post(['organisation' => str_repeat('x', 121)])->assertSessionHasErrors(['organisation' => 'admin.web_offers.errors.organisation']);
    $post(['age_min' => 16, 'age_max' => 20])->assertSessionHasErrors(['age_min' => 'admin.web_offers.errors.age_range']);
    $post(['age_min' => 25, 'age_max' => 20])->assertSessionHasErrors(['age_max' => 'admin.web_offers.errors.age_range']);
    $post(['free_trial_declared' => false])->assertSessionHasErrors(['free_trial_declared' => 'admin.web_offers.errors.free_trial']);
    $post(['description' => ''])->assertSessionHasErrors(['description' => 'club_offers.errors.description_required']);
    $post(['deadline' => null])->assertSessionHasErrors(['deadline' => 'club_offers.errors.deadline_missing']);
    // The offer checker reads the team's texts as on clubs' offers (organisation included).
    $post(['description' => 'Essai gratuit. Envoyez 25 000 F de frais de dossier par Orange Money avant vendredi.'])
        ->assertSessionHasErrors(['description' => 'admin.web_offers.errors.asks_for_money']);
    $post(['description' => 'Guaranteed pro contract for the best player of the trial.'])
        ->assertSessionHasErrors(['description' => 'admin.web_offers.errors.guarantee']);
    $post(['organisation' => 'Harbour FC, call 77 123 45 67'])->assertSessionHasErrors(['organisation' => 'admin.web_offers.errors.outside_contact']);
    expect(Offer::count())->toBe(0);

    // A draft keeps the text as typed; the tab says why it can't go online, and Publish is refused for that reason.
    $post(['description' => 'Guaranteed pro contract for the best player of the trial.', 'publish' => false])->assertSessionHasNoErrors();
    $draft = Offer::sole();
    $item = wofItem($this, $admin, $draft->id);
    expect($item['publish_block'])->toBe('guarantee');
    $this->actingAs($admin)->post(route('admin.web_offers.publish', $draft), ['version' => $item['version']])
        ->assertSessionHasErrors(['offer' => 'admin.web_offers.errors.guarantee']);
    expect($draft->fresh()->status)->toBe('draft');

    // The model refuses what the form would refuse (no club, an https link, an organisation, adults only).
    expect(fn () => Offer::createWebOffer($admin, wofForm(['source_url' => 'http://example.com/job'])))->toThrow(ValidationException::class)
        ->and(fn () => Offer::createWebOffer($admin, wofForm(['age_max' => 17, 'age_min' => null])))->toThrow(ValidationException::class)
        ->and(fn () => $draft->fresh()->forceFill(['club_id' => Offer::factory()->create()->club_id])->save())->toThrow(ValidationException::class)
        ->and(fn () => Offer::factory()->create()->forceFill(['source_url' => 'https://example.com/job'])->save())->toThrow(ValidationException::class);
});

it('edits, publishes, takes off the board and removes a web offer only as the tab showed it, with reasons for the team', function () {
    $admin = wofAdmin();
    $this->actingAs($admin)->post(route('admin.web_offers.store'), wofForm(['publish' => false]))->assertSessionHasNoErrors();
    $offer = Offer::sole();
    $shown = wofItem($this, $admin, $offer->id)['version'];

    $this->actingAs($admin)->post(route('admin.web_offers.update', $offer), wofForm(['city' => 'Tema', 'version' => $shown]))
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->city)->toBe('Tema')
        ->and(AuditLog::where('action', 'web_offer.edited')->sole()->meta)->toBe(['fields' => ['city']]);
    // The page still showed the old version: refused, nothing overwritten.
    $this->actingAs($admin)->post(route('admin.web_offers.update', $offer), wofForm(['city' => 'Kumasi', 'version' => $shown]))
        ->assertSessionHasErrors(['offer' => 'admin.errors.changed']);
    $this->actingAs($admin)->post(route('admin.web_offers.publish', $offer), ['version' => $shown])
        ->assertSessionHasErrors(['offer' => 'admin.errors.changed']);
    expect($offer->fresh()->city)->toBe('Tema')->and($offer->fresh()->status)->toBe('draft');

    $this->actingAs($admin)->post(route('admin.web_offers.publish', $offer), ['version' => wofItem($this, $admin, $offer->id)['version']])
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('published')->and(collect(wofBoard($this, null)['offers'])->pluck('id')->all())->toBe([$offer->id]);

    // Taking it off the board needs a reason of 3 to 300 characters, kept for the team only.
    $version = wofItem($this, $admin, $offer->id)['version'];
    $this->actingAs($admin)->post(route('admin.web_offers.unpublish', $offer), ['version' => $version, 'reason' => 'no'])
        ->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $this->actingAs($admin)->post(route('admin.web_offers.unpublish', $offer), ['version' => $version, 'reason' => 'The club filled the position'])
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('closed')
        ->and(AdminDecision::sole())->toMatchArray([
            'kind' => 'web_offer', 'decision' => 'unpublished', 'reason' => 'The club filled the position', 'club_id' => null, 'user_id' => null,
            'decided_by' => $admin->id, 'subject_id' => $offer->id,
        ])
        ->and(AuditLog::where('action', 'web_offer.unpublished')->sole()->meta)->toBeNull()
        ->and(collect(wofBoard($this, null)['offers'])->pluck('id')->all())->toBe([])
        ->and(wofItem($this, $admin, $offer->id))->toMatchArray([
            'state' => 'closed', 'link' => null, 'decision' => ['decision' => 'unpublished', 'reason' => 'The club filled the position', 'at' => AdminDecision::sole()->created_at->toIso8601String()],
        ]);

    // Published again, then removed for good: nothing can be changed or published any more.
    $this->actingAs($admin)->post(route('admin.web_offers.publish', $offer), ['version' => wofItem($this, $admin, $offer->id)['version']])
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('published');
    $this->actingAs($admin)->post(route('admin.web_offers.remove', $offer), ['version' => wofItem($this, $admin, $offer->id)['version'], 'reason' => 'Fake announcement'])
        ->assertSessionHasNoErrors();
    $item = wofItem($this, $admin, $offer->id);
    expect($offer->fresh()->status)->toBe('removed')->and($item['state'])->toBe('removed')
        ->and(AdminDecision::where('decision', 'removed')->sole()->reason)->toBe('Fake announcement')
        ->and(AuditLog::where('action', 'web_offer.removed')->count())->toBe(1);
    $this->actingAs($admin)->post(route('admin.web_offers.update', $offer), wofForm(['version' => $item['version']]))
        ->assertSessionHasErrors(['offer' => 'admin.errors.changed']);
    $this->actingAs($admin)->post(route('admin.web_offers.publish', $offer), ['version' => $item['version']])
        ->assertSessionHasErrors(['offer' => 'admin.errors.changed']);
    expect($offer->fresh()->status)->toBe('removed')
        ->and(wofProps($this, $admin, 'admin.web_offers', 'admin/web-offers', ['status' => 'removed'])['offers'])->toHaveCount(1)
        ->and(wofProps($this, $admin, 'admin.web_offers', 'admin/web-offers', ['status' => 'draft'])['offers'])->toHaveCount(0);
});

it('shows web offers to guests and adults with their tag, never to players under 18 or without a date of birth', function () {
    $web = wofOffer();
    $club = Offer::factory()->published()->create();

    $guest = wofBoard($this, null);
    $card = collect($guest['offers'])->firstWhere('id', $web->id);
    expect(collect($guest['offers'])->pluck('id')->sort()->values()->all())->toBe([$web->id, $club->id])
        ->and($card['web'])->toBe(['organisation' => 'Harbour Town FC', 'host' => 'linkedin.com', 'url' => 'https://www.linkedin.com/jobs/view/4012345678', 'example' => false])
        ->and($card['club']['name'])->toBeNull()->and($card['club']['verified'])->toBeFalse()
        ->and(collect($guest['offers'])->firstWhere('id', $club->id)['web'])->toBeNull()
        // The hero numbers count the offers of verified clubs only.
        ->and($guest['stats']['open_offers'])->toBe(1);
    $this->get(route('opportunities', ['offer' => $web->id]))->assertInertia(fn (Assert $p) => $p->where('focusId', $web->id));
    $this->get(route('opportunities', ['q' => 'harbour town']))->assertInertia(fn (Assert $p) => $p->where('total', 1));

    $adult = wofPlayer(21);
    $board = wofBoard($this, $adult);
    expect(collect($board['offers'])->pluck('id')->all())->toContain($web->id)
        ->and(collect($board['offers'])->firstWhere('id', $web->id)['apply_block'])->toBe('web_offer');
    $coach = CoachProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    expect(collect(wofBoard($this, $coach)['offers'])->pluck('id')->all())->toContain($web->id);

    foreach (['minor' => wofPlayer(16), 'no date of birth' => wofPlayer(null)] as $who => $player) {
        $board = wofBoard($this, $player);
        expect(collect($board['offers'])->pluck('id')->all())->toBe([$club->id], $who);
        $this->actingAs($player)->get(route('opportunities', ['offer' => $web->id]))
            ->assertInertia(fn (Assert $p) => $p->where('focusId', null)->where('focus', null)->where('focusMissing', true));
        $this->actingAs($player)->post(route('offers.save', $web))->assertNotFound();
        $this->actingAs($player)->post(route('offers.report', $web), ['type' => 'spam'])->assertSessionHasErrors(['report' => 'not_available']);
        $this->actingAs($player)->post(route('offers.apply', $web))->assertSessionHasErrors(['apply' => 'offer_closed']);
    }
    expect(Report::count())->toBe(0)->and(Application::count())->toBe(0);

    // Off the lists that show only Contactfoot's offers: Women's football and the phone app's Home.
    $womens = wofOffer(['is_womens' => true, 'organisation' => 'Ladies FC']);
    expect(collect(wofProps($this, null, 'womens_football', 'womens-football/index')['offers'])->pluck('id')->all())->not->toContain($womens->id)
        ->and(collect($this->getJson('/api/v1/home?lang=en')->assertOk()->json('offers'))->pluck('id')->all())->not->toContain($web->id);

    // Past its deadline it leaves the board by itself (the tab says so).
    $web->forceFill(['deadline' => today()->subDay()->toDateString()])->saveQuietly();
    expect(collect(wofBoard($this, null)['offers'])->pluck('id')->all())->not->toContain($web->id)
        ->and(wofItem($this, wofAdmin('Second Admin'), $web->id)['state'])->toBe('expired');
});

it('refuses applying through Contactfoot while save, report and Copy my data work, and the report reaches Administration', function () {
    $web = wofOffer();
    $player = wofPlayer(23);

    $this->actingAs($player)->post(route('offers.apply', $web), ['message' => 'Hello'])->assertSessionHasErrors(['apply' => 'web_offer']);
    expect(Application::count())->toBe(0)
        ->and(fn () => Application::create(['user_id' => $player->id, 'offer_id' => $web->id]))->toThrow(CannotApply::class, 'web_offer');

    $this->actingAs($player)->post(route('offers.save', $web))->assertSessionHasNoErrors();
    expect($player->savedOffers()->pluck('offers.id')->all())->toBe([$web->id])
        ->and(wofBoard($this, $player, ['saved' => 1])['savedCount'])->toBe(1);
    $export = $this->actingAs($player)->getJson(route('account.export'))->assertOk()->json();
    expect($export['savedOffers'][0])->toMatchArray(['id' => $web->id, 'source' => 'web', 'organisation' => 'Harbour Town FC'])
        ->and($export['applications'])->toBe([]);

    $this->actingAs($player)->post(route('offers.report', $web), ['type' => 'fake_club', 'description' => 'The club does not exist'])
        ->assertSessionHasNoErrors();
    $admin = wofAdmin();
    $reports = wofProps($this, $admin, 'admin.reports', 'admin/reports', ['type' => 'offers']);
    $case = collect($reports['cases'])->firstWhere('key', 'offer-'.$web->id);
    expect($case['about'])->toMatchArray(['club' => null, 'web' => ['organisation' => 'Harbour Town FC', 'host' => 'linkedin.com'], 'status' => 'published'])
        ->and($reports['counters']['suspicious_offers'])->toBe(1)
        ->and(wofItem($this, $admin, $web->id)['open_reports'])->toBe(1);

    // Reported for asking money: hidden at once; the team removes it on the Reports tab (no club to tell).
    $this->actingAs(wofPlayer(30))->post(route('offers.report', $web), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($web->fresh()->status)->toBe('hidden')->and(wofItem($this, $admin, $web->id)['state'])->toBe('hidden');
    $case = collect(wofProps($this, $admin, 'admin.reports', 'admin/reports', ['type' => 'offers'])['cases'])->firstWhere('key', 'offer-'.$web->id);
    expect($case['actions'])->toBe(['in_progress', 'put_back', 'remove']);
    $this->actingAs($admin)->post(route('admin.reports.decide', ['kind' => 'offer', 'id' => $web->id]), [
        'decision' => 'remove', 'version' => $case['version'], 'reason' => 'The announcement asks for a fee',
    ])->assertSessionHasNoErrors();
    expect($web->fresh()->status)->toBe('removed')->and(Report::where('status', 'open')->count())->toBe(0)
        ->and(AdminDecision::where('decision', 'removed')->sole()->club_id)->toBeNull()
        ->and(collect(wofProps($this, $admin, 'admin.reports', 'admin/reports')['decided'])->first()['label'])->toMatchArray(['club' => 'Harbour Town FC']);
});

it('seeds two example web offers once, on test sites only, and keeps them open with the demo dates', function () {
    $this->seed(DatabaseSeeder::class);
    $examples = Offer::where('source', Offer::SOURCE_WEB)->orderBy('id')->get();
    expect($examples->pluck('organisation')->all())->toBe(array_keys(DemoDates::WEB_OFFERS))
        ->and($examples->every(fn (Offer $o) => $o->is_example && $o->isOpen() && str_starts_with($o->source_url, 'https://example.com/')))->toBeTrue()
        ->and(AuditLog::where('action', WebOfferExamplesSeeder::SEEDED_ACTION)->count())->toBe(1)
        ->and(collect(wofBoard($this, null)['offers'])->where('web.example', true)->count())->toBe(2);

    // The team removes one: a later db:seed never brings it back.
    $admin = User::firstWhere('email', 'admin@example.com');
    $examples[0]->removeWebOffer($admin, 'Not needed any more');
    $this->seed(DatabaseSeeder::class);
    expect(Offer::where('source', Offer::SOURCE_WEB)->count())->toBe(2)->and($examples[0]->fresh()->status)->toBe('removed');

    // Weeks later the demo dates move the other one's deadline ahead; the removed one stays as it is.
    $this->travel(70)->days();
    expect($examples[1]->fresh()->isOpen())->toBeFalse();
    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('Example web offers: 1 moved, 0 already fine, 1 left as they are')
        ->and($examples[1]->fresh()->isOpen())->toBeTrue()->and($examples[0]->fresh()->status)->toBe('removed');

    // Never on the live site.
    Offer::query()->where('source', Offer::SOURCE_WEB)->get()->each->delete();
    AuditLog::where('action', WebOfferExamplesSeeder::SEEDED_ACTION)->delete();
    app()->detectEnvironment(fn () => 'production');
    app(WebOfferExamplesSeeder::class)->run();
    app()->detectEnvironment(fn () => 'testing');
    expect(Offer::where('source', Offer::SOURCE_WEB)->count())->toBe(0);
});

it('keeps a published web offer online only while its edits meet the rules', function () {
    $admin = wofAdmin();
    $offer = wofOffer([], $admin);
    $version = wofItem($this, $admin, $offer->id)['version'];
    $this->actingAs($admin)->post(route('admin.web_offers.update', $offer), wofForm(['description' => 'Send 50 000 F of registration fees first.', 'version' => $version]))
        ->assertSessionHasErrors(['description' => 'admin.web_offers.errors.asks_for_money']);
    $this->actingAs($admin)->post(route('admin.web_offers.update', $offer), wofForm(['free_trial_declared' => false, 'version' => $version]))
        ->assertSessionHasErrors(['free_trial_declared' => 'admin.web_offers.errors.free_trial']);
    expect($offer->fresh()->description)->toBe('Two days of training and a friendly match for strikers.')->and($offer->fresh()->status)->toBe('published');
    // Saved through the model too: the saving hook reads the texts again.
    expect(fn () => $offer->fresh()->editWebOffer($admin, ['requirement' => 'WhatsApp me first']))->toThrow(OfferNotPublishable::class, 'outside_contact');
});
