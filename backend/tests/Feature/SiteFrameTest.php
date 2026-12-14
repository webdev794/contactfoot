<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function sitePages(): array
{
    return json_decode(file_get_contents(base_path('routes/pages.json')), true);
}

test('home renders for guests with empty data', function () {
    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('home')
            ->where('profile', null)
            ->where('auth.user', null)
            ->where('auth.isAdmin', false)
            ->where('stats.open_offers', 0)
            ->has('counters', 5)
            ->has('recommended', 0)
            // (Home's data belongs to the home-data task; only check the guest is invited to sign up)
            ->where('nextSteps', fn ($steps) => collect($steps)->contains('key', 'home.steps.create_account'))
        );
});

test('home renders for a signed-in player with their name', function () {
    $user = User::factory()->create(['name' => 'Yaya Kouamé']);
    $user->forceFill(['role' => 'player'])->save();

    $this->actingAs($user)->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('home')
            ->where('profile.name', 'Yaya Kouamé')
            ->where('profile.role', 'player')
            ->where('isRecruiter', false)
            ->has('counters', 5)
            ->where('auth.user.id', $user->id)
        );
});

test('home shows recruiter counters to clubs', function () {
    $user = User::factory()->create();
    $user->forceFill(['role' => 'club'])->save();

    $this->actingAs($user)->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('isRecruiter', true)->has('counters', 4));
});

test('every menu page returns 200', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['role' => 'admin'])->save();

    expect(sitePages())->toHaveCount(26);

    foreach (sitePages() as $page) {
        $response = $this->actingAs($admin)->get($page['path']);
        $response->assertOk();
        if (! $page['built']) {
            $response->assertInertia(fn (Assert $p) => $p->component('coming-soon')->where('page', $page['id']));
        }
    }
});

test('public coming-soon pages open for guests', function () {
    foreach (sitePages() as $page) {
        if ($page['adminOnly'] ?? false) {
            continue;
        }
        $this->get($page['path'])->assertOk();
    }
});

test('administration is hidden from and closed to non-admins', function () {
    $player = User::factory()->create();
    $player->forceFill(['role' => 'player'])->save();

    $this->get('/admin')->assertRedirect('/login');

    $this->actingAs($player)->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('auth.isAdmin', false));
    $this->actingAs($player)->get('/admin')->assertForbidden();
});

test('admins get the administration link flag', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['role' => 'admin'])->save();

    $this->actingAs($admin)->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('auth.isAdmin', true));
});

test('dashboard redirects to home', function () {
    $this->get('/dashboard')->assertRedirect('/');
});
