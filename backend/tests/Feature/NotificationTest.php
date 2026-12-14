<?php

use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function notifyUser(User $user, string $key, array $params = [], bool $read = false): void
{
    $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'data' => ['key' => $key, 'params' => $params],
        'read_at' => $read ? now() : null,
    ]);
}

test('the unread count is shared with signed-in users', function () {
    $user = User::factory()->create();
    notifyUser($user, 'notifications.message_reply', ['name' => 'Awa Diallo']);
    notifyUser($user, 'notifications.video_viewed', ['club' => 'SK Nordvik']);
    notifyUser($user, 'notifications.new_match', ['percent' => 88, 'club' => 'Kristall FK', 'country' => 'Latvia'], read: true);

    $this->actingAs($user)->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('notifications.unread', 2));
});

test('guests have no notifications and cannot list them', function () {
    $this->get('/')->assertInertia(fn (Assert $page) => $page->where('notifications.unread', 0));
    $this->getJson('/notifications')->assertUnauthorized();
    $this->postJson('/notifications/read')->assertUnauthorized();
});

test('the panel lists the latest 10 of the user only', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    foreach (range(1, 12) as $i) {
        notifyUser($user, 'notifications.video_viewed', ['club' => "Club $i"]);
    }
    notifyUser($other, 'notifications.message_reply', ['name' => 'Someone']);

    $this->actingAs($user)->getJson('/notifications')
        ->assertOk()
        ->assertJsonCount(10, 'items')
        ->assertJsonPath('unread', 12)
        ->assertJsonPath('items.0.key', 'notifications.video_viewed')
        ->assertJsonMissing(['name' => 'Someone']);
});

test('opening the panel marks notifications read', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    notifyUser($user, 'notifications.message_reply', ['name' => 'Awa Diallo']);
    notifyUser($other, 'notifications.message_reply', ['name' => 'Awa Diallo']);

    $this->actingAs($user)->postJson('/notifications/read')->assertOk()->assertJsonPath('unread', 0);

    expect($user->unreadNotifications()->count())->toBe(0)
        ->and($other->unreadNotifications()->count())->toBe(1);
});
