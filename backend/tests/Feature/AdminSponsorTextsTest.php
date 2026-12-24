<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\PlayerProfile;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use App\Services\AdminSponsorTexts;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 2b (B84, decisions.md 2026-12-24): a new or changed public text of a sponsor profile (brand name
// and "What players get") waits for the Contactfoot team on Administration › Sponsor texts. Players see the last
// approved texts (a profile never approved is not listed); the sponsor sees their texts as typed, with "waiting for
// review". Approve, or Refuse with a reason the sponsor reads; Undo of the profile's latest decision; admin_decisions and
// audit_log (never the reason); the sponsor's bell.

function stxAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name]);
}

function stxSponsor(string $name = 'Owner Lagune'): User
{
    return User::factory()->create(['role' => 'sponsor', 'name' => $name]);
}

function stxPlayer(): User
{
    return PlayerProfile::factory()->aged(21)->create(['position' => 'striker', 'origin_country' => 'CI'])->user->fresh();
}

/** Saves the sponsor's form as the page does. */
function stxSave($test, User $sponsor, array $over = [])
{
    return $test->actingAs($sponsor)->from(route('sponsors'))->put(route('sponsors.profile'), [
        'name' => 'Lagune Telecom', 'kind' => 'mobile_operator', 'country' => 'CI', 'offer' => 'Free data bundle to upload your videos.',
        'listed' => true, 'pack' => null, ...$over,
    ]);
}

/** Props of a page as $user sees it (a guest when null). */
function stxProps($test, ?User $user, string $route = 'admin.sponsor_texts', string $component = 'admin/sponsor-texts'): array
{
    $out = null;
    if ($user === null) {
        Auth::forgetGuards();
    }
    ($user ? $test->actingAs($user) : $test)->get(route($route))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** The programmes listed on Network › Sponsors as $user sees them (a guest when null). */
function stxCards($test, ?User $user): array
{
    return stxProps($test, $user, 'sponsors', 'sponsors/index')['sponsors'];
}

/** Approves or refuses a text as the page does, with the version the tab showed (or the one given). */
function stxDecide($test, User $admin, SponsorText $text, string $decision, ?string $reason = null, ?string $version = null)
{
    $version ??= collect(stxProps($test, $admin)['waitingTexts']['texts'])->firstWhere('id', $text->id)['version'] ?? 'x';

    return $test->actingAs($admin)->from(route('admin.sponsor_texts'))->post(route('admin.sponsor_texts.decide', ['text' => $text->id]),
        array_filter(['decision' => $decision, 'version' => $version, 'reason' => $reason], fn ($v) => $v !== null));
}

function stxUndo($test, User $admin, int $decisionId)
{
    return $test->actingAs($admin)->from(route('admin.sponsor_texts'))->post(route('admin.sponsor_texts.undo', ['decision' => $decisionId]));
}

/** The latest bell of one type (notifications.<key>) $user received, or null. */
function stxBell(User $user, string $key): ?array
{
    return $user->notifications()->where('type', 'notifications.'.$key)->latest('id')->first()?->data;
}

it('opens the Sponsor texts tab to active admins only, and its actions are rate limited', function () {
    $this->get(route('admin.sponsor_texts'))->assertRedirect(route('login'));
    $sponsor = stxSponsor();
    stxSave($this, $sponsor)->assertSessionHasNoErrors();
    $text = SponsorText::sole();
    $suspended = User::factory()->admin()->suspended()->create();

    foreach ([stxPlayer(), $sponsor, User::factory()->club()->create(), $suspended] as $user) {
        $this->actingAs($user)->get(route('admin.sponsor_texts'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.sponsor_texts.decide', ['text' => $text->id]), [
            'decision' => 'approve', 'version' => AdminSponsorTexts::version($text),
        ])->assertForbidden();
        $this->actingAs($user)->post(route('admin.sponsor_texts.undo', ['decision' => 1]))->assertForbidden();
    }
    expect($text->fresh()->status)->toBe(SponsorText::PENDING)->and(AdminDecision::count())->toBe(0);
    foreach (['admin.sponsor_texts.decide', 'admin.sponsor_texts.undo'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:admin-actions');
    }

    // The model methods too (B151).
    expect(fn () => $text->approve($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $text->refuse($sponsor))->toThrow(AuthorizationException::class)
        ->and(fn () => $text->reopen(stxPlayer()))->toThrow(AuthorizationException::class);
    expect($text->fresh()->status)->toBe(SponsorText::PENDING)->and(AuditLog::where('action', 'like', 'sponsor_text.%')->count())->toBe(0);
});

it('holds a new sponsor profile until an admin approves it: players never see it, the sponsor sees it as typed', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor, ['name' => "  Lagune\u{202E}   Telecom "])->assertRedirect(route('sponsors'))->assertSessionHasNoErrors();

    $text = SponsorText::sole();
    expect($text->only(['name', 'offer', 'status']))->toBe(['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.', 'status' => 'pending'])
        ->and($text->decided_at)->toBeNull();

    // Guests and players: not listed, and nobody applies to it.
    $player = stxPlayer();
    expect(stxCards($this, null))->toBe([])->and(stxCards($this, $player))->toBe([]);
    $this->actingAs($player)->post(route('sponsors.apply', $sponsor->id))->assertNotFound();

    // The sponsor: their own card as typed, "waiting for review", nothing public yet.
    $own = stxProps($this, $sponsor, 'sponsors', 'sponsors/index');
    expect(collect($own['sponsors'])->pluck('name')->all())->toBe(['Lagune Telecom'])
        ->and($own['myProfile']['review'])->toMatchArray(['state' => 'pending', 'reason' => null, 'public' => null])
        ->and($own['myProfile']['review']['sent_at'])->toBe($text->created_at->toIso8601String());

    // The team's queue, the tab's badge and the admin's Home.
    $props = stxProps($this, $admin);
    expect($props['waiting']['sponsor_texts'])->toBe(1)
        ->and($props['waitingTexts']['total'])->toBe(1)
        ->and($props['waitingTexts']['texts'][0])->toMatchArray([
            'id' => $text->id, 'version' => AdminSponsorTexts::version($text), 'account' => 'Owner Lagune', 'kind' => 'mobile_operator',
            'country' => 'CI', 'listed' => true, 'name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.',
            'approved' => null, 'warnings' => [], 'last' => null,
        ])
        ->and($props['decided'])->toBe([])
        ->and($props['options'])->toMatchArray(['minReason' => 3, 'maxReason' => 300]);
    $home = stxProps($this, $admin, 'home', 'home');
    expect(collect($home['nextSteps'])->firstWhere('key', 'home.steps.review_sponsor_texts'))
        ->toBe(['key' => 'home.steps.review_sponsor_texts', 'params' => ['count' => 1], 'page' => 'admin', 'route' => 'admin.sponsor_texts']);
});

it('approves a waiting text: players see it at once, the sponsor gets a bell, and the reason-less decision is recorded', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    $text = SponsorText::sole();

    stxDecide($this, $admin, $text, 'approve', 'ignored for an approval')->assertRedirect(route('admin.sponsor_texts'))->assertSessionHasNoErrors();
    expect($text->fresh()->status)->toBe(SponsorText::APPROVED)->and($text->fresh()->decided_at)->not->toBeNull();

    $player = stxPlayer();
    expect(stxCards($this, $player))->toHaveCount(1)
        ->and(stxCards($this, $player)[0])->toMatchArray(['id' => $sponsor->id, 'name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.']);
    $this->actingAs($player)->post(route('sponsors.apply', $sponsor->id))->assertSessionHasNoErrors();
    expect(stxProps($this, $sponsor, 'sponsors', 'sponsors/index')['myProfile']['review'])
        ->toBe(['state' => 'approved', 'reason' => null, 'sent_at' => null, 'public' => ['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.']]);

    $decision = AdminDecision::sole();
    expect($decision->only(['kind', 'decision', 'club_id', 'user_id', 'reason', 'decided_by', 'subject_id']))->toBe([
        'kind' => 'sponsor_text', 'decision' => 'approved', 'club_id' => null, 'user_id' => $sponsor->id, 'reason' => null,
        'decided_by' => $admin->id, 'subject_id' => $text->id,
    ])
        ->and(AuditLog::where('action', 'sponsor_text.approved')->sole()->meta)->toBe(['decision_id' => $decision->id])
        ->and(stxBell($sponsor, 'admin_sponsor_text_approved'))->toBe(['key' => 'notifications.admin_sponsor_text_approved', 'params' => [], 'admin_page' => 'sponsors']);
    // The bell links to Sponsors (looked up by key: the player's application rang the sponsor's bell in the same second or later).
    $items = collect($this->actingAs($sponsor)->getJson(route('notifications.index'))->assertOk()->json('items'));
    expect($items->firstWhere('key', 'notifications.admin_sponsor_text_approved')['href'] ?? null)->toBe(route('sponsors'));

    $props = stxProps($this, $admin);
    expect($props['waitingTexts'])->toBe(['texts' => [], 'total' => 0])->and($props['waiting']['sponsor_texts'])->toBe(0)
        ->and($props['decided'][0])->toMatchArray([
            'id' => $decision->id, 'decision' => 'approved', 'account' => 'Owner Lagune', 'name' => 'Lagune Telecom', 'by' => 'Team Admin',
            'reason' => null, 'undo' => true,
        ]);
    // Decided already: a second decision on the same version is refused.
    stxDecide($this, $admin, $text, 'refuse', 'Too late', AdminSponsorTexts::version($text))->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect(AdminDecision::count())->toBe(1);
});

it('keeps the approved texts public while a change waits or is refused, with the reason for the sponsor, and undoes decisions', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    $player = stxPlayer();
    stxSave($this, $sponsor);
    stxDecide($this, $admin, SponsorText::sole(), 'approve')->assertSessionHasNoErrors();

    stxSave($this, $sponsor, ['name' => 'Lagune Telecom CI', 'offer' => 'Free kit. Visa guaranteed. Hurry, apply today!'])->assertSessionHasNoErrors();
    $new = SponsorText::latest('id')->first();
    expect($new->status)->toBe(SponsorText::PENDING)->and(SponsorText::count())->toBe(2);

    // Players: still the approved texts. The sponsor: their texts as typed, waiting, with what players see meanwhile.
    expect(stxCards($this, $player)[0])->toMatchArray(['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.']);
    $own = stxProps($this, $sponsor, 'sponsors', 'sponsors/index');
    expect($own['sponsors'][0])->toMatchArray(['name' => 'Lagune Telecom CI', 'offer' => 'Free kit. Visa guaranteed. Hurry, apply today!'])
        ->and($own['myProfile']['review'])->toMatchArray(['state' => 'pending', 'public' => ['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.']]);

    // The team: the new texts next to the approved ones, the checker's warnings and the last decision.
    $item = stxProps($this, $admin)['waitingTexts']['texts'][0];
    expect($item)->toMatchArray(['id' => $new->id, 'name' => 'Lagune Telecom CI', 'warnings' => ['guaranteed_visa', 'urgency']])
        ->and($item['approved'])->toMatchArray(['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.'])
        ->and($item['last'])->toMatchArray(['decision' => 'approved', 'by' => 'Team Admin', 'reason' => null]);

    // A refusal needs a reason of 3 to 300 visible characters.
    foreach ([null, '   ', 'No', "\u{200B}o\u{200B}k\u{2066}", str_repeat('a', 301)] as $bad) {
        stxDecide($this, $admin, $new, 'refuse', $bad)->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    }
    stxDecide($this, $admin, $new, 'maybe')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    expect($new->fresh()->status)->toBe(SponsorText::PENDING)->and(AdminDecision::count())->toBe(1);

    stxDecide($this, $admin, $new, 'refuse', "  Promising a visa\u{200B} is not allowed.  ")->assertSessionHasNoErrors();
    $refusal = AdminDecision::latest('id')->first();
    expect($new->fresh()->status)->toBe(SponsorText::REFUSED)
        ->and($refusal->only(['decision', 'user_id', 'reason', 'subject_id']))->toBe(['decision' => 'refused', 'user_id' => $sponsor->id, 'reason' => 'Promising a visa is not allowed.', 'subject_id' => $new->id])
        ->and(AuditLog::where('action', 'sponsor_text.refused')->sole()->meta)->toBe(['decision_id' => $refusal->id])
        ->and(stxBell($sponsor, 'admin_sponsor_text_refused'))->toMatchArray(['params' => ['reason' => 'Promising a visa is not allowed.'], 'admin_page' => 'sponsors']);
    expect(stxCards($this, $player)[0]['name'])->toBe('Lagune Telecom')
        ->and(stxProps($this, $sponsor, 'sponsors', 'sponsors/index')['myProfile']['review'])->toMatchArray([
            'state' => 'refused', 'reason' => 'Promising a visa is not allowed.', 'sent_at' => $new->created_at->toIso8601String(),
        ]);

    // Undo: only the profile's latest decision; the text waits again and the sponsor gets a bell.
    $decided = collect(stxProps($this, $admin)['decided']);
    expect($decided->pluck('decision')->all())->toBe(['refused', 'approved'])->and($decided->pluck('undo')->all())->toBe([true, false]);
    stxUndo($this, $admin, $decided[1]['id'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    stxUndo($this, $admin, $refusal->id)->assertSessionHasNoErrors();
    $undone = AdminDecision::latest('id')->first();
    expect($new->fresh()->status)->toBe(SponsorText::PENDING)->and($new->fresh()->decided_at)->toBeNull()
        ->and($undone->only(['decision', 'user_id', 'reason', 'subject_id']))->toBe(['decision' => 'undone', 'user_id' => $sponsor->id, 'reason' => null, 'subject_id' => $new->id])
        ->and(AuditLog::where('action', 'sponsor_text.undone')->sole()->meta)->toBe(['decision_id' => $undone->id, 'undone_id' => $refusal->id])
        ->and(stxBell($sponsor, 'admin_sponsor_text_reset'))->toMatchArray(['params' => [], 'admin_page' => 'sponsors'])
        ->and(stxProps($this, $sponsor, 'sponsors', 'sponsors/index')['myProfile']['review']['state'])->toBe('pending');
    stxUndo($this, $admin, $refusal->id)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect(collect(stxProps($this, $admin)['decided'])->pluck('undo')->all())->toBe([false, false, false]);

    // Approved now: players see the new texts. Undoing the approval brings the earlier approved texts back.
    stxDecide($this, $admin, $new, 'approve')->assertSessionHasNoErrors();
    expect(stxCards($this, $player)[0])->toMatchArray(['name' => 'Lagune Telecom CI', 'offer' => 'Free kit. Visa guaranteed. Hurry, apply today!']);
    stxUndo($this, $admin, AdminDecision::latest('id')->value('id'))->assertSessionHasNoErrors();
    expect(stxCards($this, $player)[0])->toMatchArray(['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.'])
        ->and(AdminSponsorTexts::waitingCount())->toBe(1);
});

it('takes a first approval back: the profile leaves the page until the team approves it again', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    stxDecide($this, $admin, SponsorText::sole(), 'approve')->assertSessionHasNoErrors();
    expect(stxCards($this, null))->toHaveCount(1);

    stxUndo($this, $admin, AdminDecision::sole()->id)->assertSessionHasNoErrors();
    expect(stxCards($this, null))->toBe([])
        ->and(SponsorProfile::sole()->isInDirectory())->toBeFalse()
        ->and(stxProps($this, $sponsor, 'sponsors', 'sponsors/index')['myProfile']['review'])->toMatchArray(['state' => 'pending', 'public' => null]);
});

it('never applies a decision to texts that changed meanwhile, and sends a version only for a new name or text', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    $first = SponsorText::sole();
    $shown = AdminSponsorTexts::version($first);
    stxDecide($this, $admin, $first, 'approve', version: 'not-the-version')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    // The sponsor changes the text while the tab is open: the version shown is withdrawn, the new one waits.
    stxSave($this, $sponsor, ['offer' => 'Free data and a phone for the best young player.']);
    expect($first->fresh()->status)->toBe(SponsorText::WITHDRAWN);
    stxDecide($this, $admin, $first, 'approve', version: $shown)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect(AdminDecision::count())->toBe(0)->and(AdminSponsorTexts::waitingCount())->toBe(1);

    // A save that changes neither the name nor the text sends nothing new (type, country, listing, pack are codes).
    stxSave($this, $sponsor, ['offer' => 'Free data and a phone for the best young player.', 'kind' => 'kit_supplier', 'country' => 'SN']);
    expect(SponsorText::count())->toBe(2);
    stxDecide($this, $admin, SponsorText::latest('id')->first(), 'approve')->assertSessionHasNoErrors();
    expect(stxCards($this, null)[0])->toMatchArray(['kind' => 'kit_supplier', 'country' => 'SN']);

    // A change, then the approved text typed again: the change is withdrawn, nothing waits.
    stxSave($this, $sponsor, ['offer' => 'Something new for players.']);
    expect(AdminSponsorTexts::waitingCount())->toBe(1);
    stxSave($this, $sponsor, ['offer' => 'Free data and a phone for the best young player.']);
    expect(AdminSponsorTexts::waitingCount())->toBe(0)
        ->and(SponsorText::where('status', SponsorText::WITHDRAWN)->count())->toBe(2)
        ->and(stxProps($this, $sponsor, 'sponsors', 'sponsors/index')['myProfile']['review']['state'])->toBe('approved');

    // A newer text sent after a decision: that decision can no longer be undone.
    stxSave($this, $sponsor, ['offer' => 'Another new text for players.']);
    $approval = collect(stxProps($this, $admin)['decided'])->firstWhere('decision', 'approved');
    expect($approval['undo'])->toBeFalse();
    stxUndo($this, $admin, $approval['id'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect(SponsorText::latest('id')->first()->status)->toBe(SponsorText::PENDING);
});

it('leaves suspended sponsor accounts out of the queue', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    $text = SponsorText::sole();
    $version = AdminSponsorTexts::version($text);

    $sponsor->forceFill(['status' => 'suspended'])->save();
    expect(AdminSponsorTexts::waitingCount())->toBe(0)->and(stxProps($this, $admin)['waitingTexts'])->toBe(['texts' => [], 'total' => 0]);
    stxDecide($this, $admin, $text, 'approve', version: $version)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    $sponsor->forceFill(['status' => 'active'])->save();
    expect(AdminSponsorTexts::waitingCount())->toBe(1);
});

it('shows the checker\'s warnings in its rule order, also outside contacts in a text saved past the form', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor, ['name' => 'Send a copy of your passport', 'offer' => 'Visa guaranteed for every selected player.'])->assertSessionHasNoErrors();
    expect(stxProps($this, $admin)['waitingTexts']['texts'][0]['warnings'])->toBe(['guaranteed_visa', 'identity_documents']);

    // The form refuses contacts and money; a text saved another way (before the checks existed) still shows them.
    stxSave($this, $sponsor, ['offer' => 'Call us on +221 77 123 45 67 for the kit.'])->assertSessionHasErrors(['offer' => 'sponsors.errors.contact']);
    SponsorProfile::sole()->update(['name' => 'Lagune Telecom', 'offer' => 'Call us on +221 77 123 45 67 for the kit.']);
    $texts = stxProps($this, $admin)['waitingTexts'];
    expect($texts['total'])->toBe(1)->and($texts['texts'][0]['warnings'])->toBe(['outside_contact']);
});

it('gives the sponsor every version of their texts in "copy my data", without who decided', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    stxDecide($this, $admin, SponsorText::sole(), 'approve')->assertSessionHasNoErrors();
    stxSave($this, $sponsor, ['offer' => 'Free data and a phone for the best young player.']);

    $export = $this->actingAs($sponsor)->get(route('account.export'))->assertOk()->json();
    expect(collect($export['sponsor_texts'])->map(fn ($t) => [$t['offer'], $t['status']])->all())->toBe([
        ['Free data bundle to upload your videos.', 'approved'],
        ['Free data and a phone for the best young player.', 'pending'],
    ])
        ->and(array_keys($export['sponsor_texts'][0]))->toBe(['name', 'offer', 'status', 'sent_at', 'decided_at'])
        ->and(json_encode($export))->not->toContain('Team Admin');
});

it('erases the texts, the decisions about them and the bells with the sponsor\'s account, and keeps them when the deciding admin goes', function () {
    $admin = stxAdmin();
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    stxDecide($this, $admin, SponsorText::sole(), 'refuse', 'Name the real brand, please.')->assertSessionHasNoErrors();
    $other = stxSponsor('Owner Other');
    stxSave($this, $other, ['name' => 'Other Brand']);
    $kept = SponsorText::where('name', 'Other Brand')->sole();
    stxDecide($this, $admin, $kept, 'approve')->assertSessionHasNoErrors();

    // The deciding admin's account goes: the texts and decisions stay, without the name.
    $this->actingAs($admin)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect($kept->fresh())->status->toBe(SponsorText::APPROVED)->decided_by->toBeNull()
        ->and(AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->count())->toBe(2)
        ->and(AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->whereNotNull('decided_by')->count())->toBe(0);
    $team = stxAdmin('Second Admin');
    expect(collect(stxProps($this, $team)['decided'])->pluck('by')->all())->toBe([null, null]);

    // The sponsor's account goes: their texts, the decisions about them and their bells go with it.
    $this->actingAs($sponsor)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(SponsorText::pluck('name')->all())->toBe(['Other Brand'])
        ->and(AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->pluck('user_id')->all())->toBe([$other->id])
        ->and(collect(stxProps($this, $team)['decided'])->pluck('name')->all())->toBe(['Other Brand'])
        ->and(collect(stxCards($this, stxPlayer()))->pluck('name')->all())->toBe(['Other Brand']);
});

it('approves the texts already on the page when the migration runs', function () {
    $sponsor = stxSponsor();
    stxSave($this, $sponsor);
    $hidden = stxSponsor('Owner Hidden');
    stxSave($this, $hidden, ['name' => 'Hidden Brand', 'listed' => false]);
    expect(stxCards($this, null))->toBe([]);

    $path = 'database/migrations/2026_12_24_310001_create_sponsor_texts_table.php';
    Artisan::call('migrate:rollback', ['--path' => $path]);
    Artisan::call('migrate', ['--path' => $path]);

    expect(SponsorText::orderBy('id')->get()->map(fn ($t) => [$t->name, $t->status])->all())
        ->toBe([['Lagune Telecom', 'approved'], ['Hidden Brand', 'approved']])
        ->and(collect(stxCards($this, null))->pluck('name')->all())->toBe(['Lagune Telecom'])
        ->and(AdminSponsorTexts::waitingCount())->toBe(0);
});

it('seeds the demo sponsors approved and one new text waiting for the team, once', function () {
    $this->seed(DemoSeeder::class);
    $sahel = User::firstWhere('email', 'sponsor@example.com');
    $admin = User::firstWhere('email', 'admin@example.com');

    // Players see the three demo programmes; Sahel Telecom with its approved text.
    $cards = collect(stxCards($this, stxPlayer()));
    expect($cards->pluck('name')->sort()->values()->all())->toBe(['Atlas Sportswear', 'Club des 100 Diaspora', 'Sahel Telecom'])
        ->and($cards->firstWhere('id', $sahel->id)['offer'])->toBe('Free data bundle to upload your videos.');

    // One text waits, Sahel Telecom's, with the checker's warning; sponsor@ sees it waiting; no bell.
    $queue = stxProps($this, $admin)['waitingTexts'];
    expect($queue['total'])->toBe(1)
        ->and($queue['texts'][0])->toMatchArray([
            'account' => 'Sahel Telecom', 'name' => 'Sahel Telecom', 'warnings' => ['urgency'],
            'offer' => 'Free data bundle to upload your videos. Hurry: only 50 bundles left this month, apply today!',
        ])
        ->and($queue['texts'][0]['approved']['offer'])->toBe('Free data bundle to upload your videos.')
        ->and(stxProps($this, $sahel, 'sponsors', 'sponsors/index')['myProfile']['review']['state'])->toBe('pending')
        ->and($sahel->notifications()->where('type', 'like', 'notifications.admin_sponsor%')->count())->toBe(0);
    expect(collect(stxProps($this, $admin, 'home', 'home')['nextSteps'])->firstWhere('key', 'home.steps.review_sponsor_texts')['params'])
        ->toBe(['count' => 1]);

    // Seeding again changes nothing, also after the team decided.
    stxDecide($this, $admin, SponsorText::where('status', SponsorText::PENDING)->sole(), 'refuse', 'Please take out the pressure to apply today.')
        ->assertSessionHasNoErrors();
    $this->seed(DemoSeeder::class);
    expect(AdminSponsorTexts::waitingCount())->toBe(0)
        ->and(SponsorText::count())->toBe(4)
        ->and(AuditLog::where('action', DemoSeeder::SPONSOR_TEXTS_SEEDED_ACTION)->count())->toBe(1);
});
