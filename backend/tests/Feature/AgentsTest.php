<?php

use App\Models\AgentProfile;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\PlayerProfile;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Licensed agents: public directory of agent accounts with a profile (licence declared, never "verified"
// unless an admin checked it), Contact through Messages' safety rules, agents edit their own profile.

function agProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('agents', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('agents/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function agAgent(string $name = 'Awa Diallo', array $profile = []): User
{
    $user = User::factory()->create(['role' => 'agent', 'name' => $name]);
    AgentProfile::create([
        'user_id' => $user->id, 'country' => 'SN', 'work_countries' => ['FR'], 'languages' => ['fr', 'en'],
        'licence_number' => 'L-'.$user->id, 'licence_body' => 'FIFA', 'specialities' => 'Ligue 2 and Belgium', ...$profile,
    ]);

    return $user;
}

function agPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function agForm(array $over = []): array
{
    return [
        'country' => 'MA', 'work_countries' => ['ES', 'AE'], 'languages' => ['ar', 'fr'], 'other_languages' => 'Tamazight',
        'licence_number' => ' 202312-0457 ', 'licence_body' => 'FIFA', 'specialities' => 'LaLiga and Gulf clubs',
        'represents_minors' => true, 'listed' => true, ...$over,
    ];
}

it('shows listed agent profiles to guests, never as checked, and is a built page', function () {
    agAgent('Awa Diallo', ['represents_minors' => true]);
    agAgent('Hidden Agent', ['listed' => false]);
    $suspended = agAgent('Suspended Agent');
    $suspended->forceFill(['status' => 'suspended'])->save();
    // A profile left on an account that is no longer an agent is not shown.
    agAgent('Now A Player')->forceFill(['role' => 'player'])->save();
    User::factory()->create(['role' => 'agent', 'name' => 'No Profile Yet']);

    $props = agProps($this, null);
    expect(collect($props['agents'])->pluck('name')->all())->toBe(['Awa Diallo'])
        ->and($props['agents'][0])->toMatchArray([
            'country' => 'SN', 'work_countries' => ['FR'], 'languages' => ['fr', 'en'], 'licence_body' => 'FIFA',
            'represents_minors' => true, 'licence_checked' => false,
        ])
        ->and($props['viewer'])->toBe(['id' => null, 'isAgent' => false, 'contactBlock' => null])
        ->and($props['myProfile'])->toBeNull()
        ->and($props['stats'])->toHaveKeys(['open_offers', 'countries_covered', 'new_today']);

    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'agents');
    expect($page['built'])->toBeTrue();
});

it('says "checked" only after an admin checked the licence, and a changed licence clears it', function () {
    $agent = agAgent();
    $admin = User::factory()->create();
    $admin->forceFill(['role' => 'admin'])->save();

    expect(fn () => $agent->agentProfile->markLicenceChecked($agent))->toThrow(AuthorizationException::class);
    $agent->agentProfile->markLicenceChecked($admin);
    expect(agProps($this, null)['agents'][0]['licence_checked'])->toBeTrue()
        ->and(AuditLog::where('action', 'agent.licence_checked')->count())->toBe(1);

    $this->actingAs($agent)->put(route('agents.profile'), agForm(['licence_number' => 'NEW-1']))->assertSessionHasNoErrors();
    expect($agent->agentProfile->fresh()->licence_checked_at)->toBeNull();
});

it('lets an agent fill in and edit their own profile', function () {
    $agent = User::factory()->create(['role' => 'agent', 'name' => 'Karim Benali']);
    $props = agProps($this, $agent, ['edit' => 1]);
    expect($props['viewer']['isAgent'])->toBeTrue()->and($props['myProfile'])->toBeNull()->and($props['openEdit'])->toBeTrue();

    $this->actingAs($agent)->put(route('agents.profile'), agForm(['work_countries' => ['ES', 'MA', 'ES']]))
        ->assertRedirect(route('agents'))->assertSessionHasNoErrors();
    $p = $agent->agentProfile()->first();
    expect($p->country)->toBe('MA')
        ->and($p->work_countries)->toBe(['ES'])  // base country and repeats dropped
        ->and($p->licence_number)->toBe('202312-0457')
        ->and($p->represents_minors)->toBeTrue();

    // Hidden from the directory, still the agent's own.
    $this->actingAs($agent)->put(route('agents.profile'), agForm(['listed' => false]))->assertSessionHasNoErrors();
    expect(AgentProfile::where('user_id', $agent->id)->count())->toBe(1);
    $props = agProps($this, $agent);
    expect($props['agents'])->toBe([])->and($props['myProfile']['listed'])->toBeFalse();
});

it('validates the agent profile with translation keys', function () {
    $agent = User::factory()->create(['role' => 'agent']);
    $this->actingAs($agent)->put(route('agents.profile'), agForm([
        'country' => 'XX', 'licence_number' => '', 'languages' => ['xx'], 'specialities' => str_repeat('a', 161),
    ]))->assertSessionHasErrors([
        'country' => 'agents.errors.country',
        'licence_number' => 'agents.errors.licence_number',
        'languages.0' => 'agents.errors.languages',
        'specialities' => 'agents.errors.specialities',
    ]);
    $this->actingAs($agent)->put(route('agents.profile'), agForm(['work_countries' => ['ES', 'FR', 'PT', 'IT']]))
        ->assertSessionHasErrors(['work_countries' => 'agents.errors.work_countries_max']);
    $this->actingAs($agent)->put(route('agents.profile'), agForm(['licence_number' => '   ']))
        ->assertSessionHasErrors(['licence_number' => 'agents.errors.licence_number']);
    expect(AgentProfile::count())->toBe(0);
});

it('keeps other accounts, suspended agents and guests from editing a profile', function () {
    $this->put(route('agents.profile'), agForm())->assertRedirect(route('login'));
    $this->actingAs(agPlayer())->put(route('agents.profile'), agForm())->assertForbidden();
    $suspended = User::factory()->create(['role' => 'agent']);
    $suspended->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($suspended)->put(route('agents.profile'), agForm())->assertForbidden();
    expect(AgentProfile::count())->toBe(0);
});

it('lets an adult contact an agent through Messages, and keeps under-18s and players without a date of birth out', function () {
    $agent = agAgent();
    $adult = agPlayer(22);
    expect(agProps($this, $adult)['viewer']['contactBlock'])->toBeNull();

    $this->actingAs($adult)->post(route('messages.contact', $agent), ['body' => "Representation request\n\nHello"])
        ->assertRedirect();
    $conversation = Conversation::first();
    expect($conversation)->not->toBeNull()
        ->and(Message::where('conversation_id', $conversation->id)->value('body'))->toBe("Representation request\n\nHello");

    $minor = agPlayer(15);
    expect(agProps($this, $minor)['viewer']['contactBlock'])->toBe('clubs_only');
    $this->actingAs($minor)->from(route('agents'))->post(route('messages.contact', $agent), ['body' => 'Hi'])
        ->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);

    $noDob = User::factory()->create(['role' => 'player']);
    expect(agProps($this, $noDob)['viewer']['contactBlock'])->toBe('clubs_only');
    // A consented guardian without a date of birth counts as an adult (Q19).
    Guardian::factory()->create(['guardian_user_id' => $noDob->id, 'minor_user_id' => $minor->id]);
    expect(agProps($this, $noDob)['viewer']['contactBlock'])->toBeNull();
    expect(Conversation::count())->toBe(1);
});

it('fills Protect\'s report form from "Report" on an agent card', function () {
    $out = null;
    $this->get(route('protect', ['report' => '  Awa Diallo ']))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });
    expect($out['prefill'])->toBe('Awa Diallo');
    $this->get(route('protect'))->assertInertia(fn (Assert $p) => $p->where('prefill', null));
    // A hand-made ?report[]= is ignored, not a 500 (B64).
    $this->get(route('protect').'?report[]=x')->assertOk()->assertInertia(fn (Assert $p) => $p->where('prefill', null));
});

it('gives the demo agent a profile once and keeps the agent\'s own edits', function () {
    $this->seed(DemoSeeder::class);
    $karim = User::where('email', 'agent@example.com')->first();
    expect($karim->agentProfile)->not->toBeNull()
        ->and($karim->agentProfile->country)->toBe('MA')
        ->and($karim->agentProfile->licence_checked_at)->toBeNull();

    $karim->agentProfile->update(['specialities' => 'Changed by Karim']);
    $this->seed(DemoSeeder::class);
    expect(AgentProfile::where('user_id', $karim->id)->count())->toBe(1)
        ->and($karim->agentProfile()->first()->specialities)->toBe('Changed by Karim');
});

it('exports the agent profile with the account data', function () {
    $agent = agAgent();
    $this->actingAs($agent)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('agentProfile.country', 'SN');
});
