<?php

use App\Models\AgentProfile;
use App\Models\Conversation;
use App\Models\Offer;
use App\Models\Report;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// My space › Contactfoot Protect: public page, "Report a problem" (free-text reports into the admin queue),
// agent name check (never says "licence verified"), "My reports" (own reports only).

function prProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('protect'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('protect/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function prReport(array $over = []): array
{
    return ['type' => 'asks_for_money', 'subject' => 'Agent "Coach Mike"', 'description' => 'Asked me 150,000 CFA for a trial in Europe.', 'anonymous' => false, ...$over];
}

it('opens Protect for guests with the real hero numbers and no reports', function () {
    $props = prProps($this, null);
    expect($props['signedIn'])->toBeFalse()
        ->and($props['myReports'])->toBe([])
        ->and($props['reportTypes'])->toBe(['asks_for_money', 'fake_club', 'fake_profile', 'inappropriate_content', 'minor_safety', 'other'])
        ->and($props['stats'])->toHaveKeys(['open_offers', 'countries_covered', 'new_today']);

    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'protect');
    expect($page['built'])->toBeTrue();
});

it('asks guests to sign in before reporting', function () {
    $this->post(route('protect.report'), prReport())->assertRedirect(route('login'));
    expect(Report::count())->toBe(0);
});

it('stores a free-text report once, anonymous or not, and lists it in My reports', function () {
    $user = User::factory()->create(['role' => 'player']);
    $this->actingAs($user)->from(route('protect'))->post(route('protect.report'), prReport(['anonymous' => true]))
        ->assertRedirect(route('protect'))->assertSessionHasNoErrors();
    // Same type and subject while still open: not sent twice.
    $this->actingAs($user)->post(route('protect.report'), prReport(['anonymous' => true]))->assertSessionHasNoErrors();

    $report = Report::sole();
    expect($report->reporter_id)->toBe($user->id)
        ->and($report->is_anonymous)->toBeTrue()
        ->and($report->visibleReporter())->toBeNull()
        ->and($report->reportable_type)->toBeNull()
        ->and($report->subject)->toBe('Agent "Coach Mike"')
        ->and($report->status)->toBe('open');

    $mine = prProps($this, $user)['myReports'];
    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toMatchArray(['type' => 'asks_for_money', 'status' => 'open', 'about' => ['kind' => 'text', 'text' => 'Agent "Coach Mike"']]);

    // Another type is a new report; once closed, the same one can be sent again.
    $this->actingAs($user)->post(route('protect.report'), prReport(['type' => 'fake_club']))->assertSessionHasNoErrors();
    $report->resolve(User::factory()->admin()->create(), 'resolved');
    $this->actingAs($user)->post(route('protect.report'), prReport())->assertSessionHasNoErrors();
    expect(Report::count())->toBe(3);

    // The admin Home counts open reports.
    $this->actingAs(User::factory()->admin()->create())->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('counters', fn ($c) => collect($c)->contains(fn ($x) => $x['key'] === 'home.counters.open_reports' && $x['value'] === 2)));

    // Reports are in "copy my data".
    $export = $this->actingAs($user)->get(route('account.export'))->assertOk()->json();
    expect($export['reportsMade'])->toHaveCount(3);
});

it('validates the report', function () {
    $cases = [
        [['type' => 'spam'], 'type', 'protect.errors.type'],
        [['type' => ''], 'type', 'protect.errors.type'],
        [['subject' => ''], 'subject', 'protect.errors.subject'],
        [['subject' => str_repeat('a', 201)], 'subject', 'protect.errors.subject'],
        [['description' => ''], 'description', 'protect.errors.description'],
        [['description' => str_repeat('a', 1001)], 'description', 'protect.errors.description'],
    ];
    foreach ($cases as [$over, $field, $message]) {
        // A new user each time: the protect-report limiter (5 a minute) counts refused requests too.
        $this->actingAs(User::factory()->create(['role' => 'player']))->post(route('protect.report'), prReport($over))->assertSessionHasErrors([$field => $message]);
    }
    expect(Report::count())->toBe(0);
});

it('refuses suspended accounts and rate-limits reports', function () {
    $suspended = User::factory()->suspended()->create(['role' => 'player']);
    $this->actingAs($suspended)->post(route('protect.report'), prReport())->assertForbidden();

    $user = User::factory()->create(['role' => 'player']);
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($user)->post(route('protect.report'), prReport(['subject' => "Club $i"]))->assertSessionHasNoErrors();
    }
    $this->actingAs($user)->post(route('protect.report'), prReport(['subject' => 'Club 6']))->assertStatus(429);
    expect(Report::count())->toBe(5);
});

it('shows only the user\'s own reports, with offer and conversation reports too', function () {
    $user = User::factory()->create(['role' => 'player']);
    $offer = Offer::factory()->published()->create(['position' => 'striker']);
    Report::create(['reporter_id' => $user->id, 'type' => 'other', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id]);
    $other = User::factory()->create(['role' => 'agent']);
    $c = Conversation::openDirect($other, $user);
    Report::create(['reporter_id' => $user->id, 'type' => 'harassment', 'reportable_type' => $c->getMorphClass(), 'reportable_id' => $c->id]);
    Report::create(['reporter_id' => $other->id, 'type' => 'other', 'subject' => 'Someone else', 'description' => 'x']);

    $mine = prProps($this, $user)['myReports'];
    expect(collect($mine)->pluck('about.kind')->all())->toBe(['conversation', 'offer'])
        ->and($mine[1]['about'])->toMatchArray(['text' => $offer->club->name, 'position' => 'striker'])
        ->and(json_encode($mine))->not->toContain('Someone else');
});

it('looks up agent accounts by name without saying the licence is verified', function () {
    User::factory()->create(['role' => 'agent', 'name' => 'Karim Benali']);
    User::factory()->create(['role' => 'agent', 'name' => 'Karima Diop']);
    User::factory()->suspended()->create(['role' => 'agent', 'name' => 'Karim Suspended']);
    User::factory()->create(['role' => 'player', 'name' => 'Karim Player']);

    $none = ['licence_checked' => false, 'licence_not_confirmed' => false, 'licence_declared' => false];
    $this->getJson(route('protect.agents', ['name' => 'karim']))->assertOk()
        ->assertExactJson(['agents' => [['name' => 'Karim Benali'] + $none, ['name' => 'Karima Diop'] + $none]]);
    $this->getJson(route('protect.agents', ['name' => 'BENALI']))->assertOk()->assertExactJson(['agents' => [['name' => 'Karim Benali'] + $none]]);
    $this->getJson(route('protect.agents', ['name' => 'Nobody']))->assertOk()->assertExactJson(['agents' => []]);
    // LIKE wildcards are plain text.
    $this->getJson(route('protect.agents', ['name' => '%%%']))->assertOk()->assertExactJson(['agents' => []]);
    $this->getJson(route('protect.agents', ['name' => 'Ka']))->assertStatus(422);
});

it('marks an agent whose licence an admin checked, like the directory (B70)', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $checked = User::factory()->create(['role' => 'agent', 'name' => 'Fatou Ndiaye']);
    $declared = User::factory()->create(['role' => 'agent', 'name' => 'Fatou Sarr']);
    User::factory()->create(['role' => 'agent', 'name' => 'Fatou Without Profile']);
    foreach ([$checked, $declared] as $agent) {
        AgentProfile::create(['user_id' => $agent->id, 'country' => 'SN', 'languages' => ['fr'], 'licence_number' => 'X-1', 'listed' => true]);
    }
    $checked->agentProfile->markLicenceChecked($admin);

    $res = $this->getJson(route('protect.agents', ['name' => 'fatou']))->assertOk()->assertExactJson(['agents' => [
        ['name' => 'Fatou Ndiaye', 'licence_checked' => true, 'licence_not_confirmed' => false, 'licence_declared' => true],
        ['name' => 'Fatou Sarr', 'licence_checked' => false, 'licence_not_confirmed' => false, 'licence_declared' => true],
        ['name' => 'Fatou Without Profile', 'licence_checked' => false, 'licence_not_confirmed' => false, 'licence_declared' => false],
    ]]);
    expect(strtolower($res->getContent()))->not->toContain('verified');

    // A changed licence loses the check, here too.
    $checked->agentProfile->update(['licence_number' => 'X-2']);
    $this->getJson(route('protect.agents', ['name' => 'Ndiaye']))->assertOk()
        ->assertExactJson(['agents' => [['name' => 'Fatou Ndiaye', 'licence_checked' => false, 'licence_not_confirmed' => false, 'licence_declared' => true]]]);
});

it('has every Protect text in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/48-protect.json')), true);
    $keys = array_values(array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//')));
    expect(count($keys))->toBeGreaterThan(30);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $locale = json_decode(file_get_contents("$dir/$lang.json"), true);
        foreach ([...$keys, 'nav.protect', 'pages.protect.title', 'pages.protect.subtitle'] as $key) {
            expect($locale)->toHaveKey($key);
        }
    }
});

it('saves the subject without direction controls or invisible characters and refuses one with nothing visible (B243)', function () {
    $user = User::factory()->create(['role' => 'player']);
    $this->actingAs($user)->post(route('protect.report'), prReport(['subject' => "Odd \u{202E}subject\u{202C}"]))->assertSessionHasNoErrors();
    expect(Report::sole()->subject)->toBe('Odd subject');

    $other = User::factory()->create(['role' => 'player']);
    $this->actingAs($other)->post(route('protect.report'), prReport(['subject' => "\u{202E}\u{2066} \u{200B}"]))
        ->assertSessionHasErrors(['subject' => 'protect.errors.subject']);
    expect(Report::count())->toBe(1);

    // A row saved before the fix is shown cleaned in My reports.
    Report::sole()->forceFill(['subject' => "Old \u{202E}one"])->saveQuietly();
    expect(prProps($this, $user)['myReports'][0]['about'])->toBe(['kind' => 'text', 'text' => 'Old one']);
});
