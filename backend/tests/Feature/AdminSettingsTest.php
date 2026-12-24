<?php

use App\Mail\MailSettingsTestMail;
use App\Models\AuditLog;
use App\Models\MailSetting;
use App\Models\User;
use App\Services\MailSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// Administration › Settings (part 3a, Q21): the outgoing email settings an admin enters (password encrypted, never sent
// back to the page), applied at runtime over .env, a test email to the admin's own address, and turning email off.

function asAdmin(string $email = 'team@contactfoot.test'): User
{
    return User::factory()->admin()->create(['name' => 'Team Admin', 'email' => $email]);
}

function asProps($test, User $admin): array
{
    $out = null;
    $test->actingAs($admin)->get(route('admin.settings'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('admin/settings');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function asForm(array $over = []): array
{
    return [
        'host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'robot@example.com',
        'password' => 'S3cret pass!', 'from_address' => 'no-reply@example.com', 'from_name' => 'Contactfoot', ...$over,
    ];
}

function asSave($test, User $admin, array $over = [])
{
    return $test->actingAs($admin)->from(route('admin.settings'))->post(route('admin.settings.save'), asForm($over));
}

it('opens the Settings tab and its actions to active admins only', function () {
    $this->get(route('admin.settings'))->assertRedirect(route('login'));
    $suspended = User::factory()->admin()->create(['status' => 'suspended']);
    foreach ([User::factory()->create(['role' => 'player']), User::factory()->club()->create(), $suspended] as $user) {
        $this->actingAs($user)->get(route('admin.settings'))->assertForbidden();
        foreach (['admin.settings.save', 'admin.settings.test', 'admin.settings.remove'] as $name) {
            $this->actingAs($user)->post(route($name), asForm())->assertForbidden();
        }
    }
    expect(MailSetting::count())->toBe(0);
});

it('says email is not set up and refuses a test email until settings are saved', function () {
    $admin = asAdmin();
    $props = asProps($this, $admin);
    expect($props['mail'])->toBeNull()->and($props['ownEmail'])->toBe('team@contactfoot.test')
        ->and($props['options']['encryptions'])->toBe(['tls', 'ssl', 'none'])
        ->and(MailSettings::isSetUp())->toBeFalse();
    $this->actingAs($admin)->post(route('admin.settings.test'))->assertSessionHasErrors(['test' => 'admin.settings.errors.not_set_up']);
});

it('validates the settings with clear messages', function () {
    $admin = asAdmin();
    $cases = [
        [['host' => ''], 'host'], [['host' => 'https://mail.example.com'], 'host'], [['host' => 'mail.example.com:587'], 'host'],
        [['host' => 'mail example.com'], 'host'], [['host' => str_repeat('a', 256)], 'host'], [['host' => '-mail.example.com'], 'host'],
        [['port' => 0], 'port'], [['port' => 65536], 'port'], [['port' => 'abc'], 'port'], [['port' => ''], 'port'],
        [['encryption' => 'starttls'], 'encryption'], [['encryption' => ''], 'encryption'],
        [['username' => "robot\r\nRCPT TO: x"], 'username'], [['password' => "pass\nword"], 'password'], [['password' => str_repeat('p', 256)], 'password'],
        [['from_address' => 'not-an-email'], 'from_address'], [['from_address' => ''], 'from_address'],
        [['from_name' => str_repeat('n', 101)], 'from_name'],
    ];
    foreach ($cases as $i => [$over, $field]) {
        // A new admin each time: the admin-settings limiter (10 a minute) counts refused requests too.
        asSave($this, asAdmin("team$i@contactfoot.test"), $over)->assertSessionHasErrors([$field => 'admin.settings.errors.'.$field]);
    }
    // A user name without its password the first time.
    asSave($this, $admin, ['password' => ''])->assertSessionHasErrors(['password' => 'admin.settings.errors.password_required']);
    expect(MailSetting::count())->toBe(0);
});

it('saves the settings with the password encrypted, never sends it back, and applies them over .env', function () {
    $admin = asAdmin();
    asSave($this, $admin, ['host' => ' Mail.Example.com ', 'port' => '465', 'encryption' => 'ssl', 'from_address' => 'No-Reply@Example.com', 'from_name' => "Contactfoot \u{202E}Team"])
        ->assertSessionHasNoErrors();
    $s = MailSetting::sole();
    $raw = DB::table('mail_settings')->value('password');
    expect($s->host)->toBe('mail.example.com')->and($s->port)->toBe(465)->and($s->from_address)->toBe('no-reply@example.com')
        ->and($s->from_name)->toBe('Contactfoot Team')->and($s->updated_by)->toBe($admin->id)
        ->and($raw)->not->toContain('S3cret')->and(decrypt($raw, false))->toBe('S3cret pass!');

    $props = asProps($this, $admin);
    expect($props['mail'])->toMatchArray(['host' => 'mail.example.com', 'port' => 465, 'encryption' => 'ssl', 'username' => 'robot@example.com',
        'has_password' => true, 'password_unreadable' => false, 'updated_by' => 'Team Admin', 'tested_at' => null, 'test_ok' => null])
        ->and(json_encode($props))->not->toContain('S3cret')->not->toContain($raw);
    $audit = AuditLog::where('action', 'mail_settings.created')->sole();
    expect($audit->actor_id)->toBe($admin->id)->and($audit->meta['password_changed'])->toBeTrue()
        ->and(json_encode($audit->meta))->not->toContain('S3cret');

    // Applied at runtime: the smtp mailer, the default mailer and the sender.
    MailSettings::apply();
    expect(config('mail.default'))->toBe('smtp')->and(config('mail.mailers.smtp'))->toMatchArray([
        'scheme' => 'smtps', 'host' => 'mail.example.com', 'port' => 465, 'username' => 'robot@example.com', 'password' => 'S3cret pass!',
    ])->and(config('mail.from'))->toBe(['address' => 'no-reply@example.com', 'name' => 'Contactfoot Team']);

    // Empty password: kept. A new one replaces it. "Remove the saved password": gone.
    asSave($this, $admin, ['password' => '', 'encryption' => 'tls', 'port' => 587])->assertSessionHasNoErrors();
    expect(MailSetting::sole()->password)->toBe('S3cret pass!')
        ->and(AuditLog::where('action', 'mail_settings.updated')->latest('id')->first()->meta)->toMatchArray(['password_changed' => false]);
    MailSettings::apply();
    expect(config('mail.mailers.smtp'))->toMatchArray(['scheme' => 'smtp', 'require_tls' => true, 'auto_tls' => true]);
    asSave($this, $admin, ['password' => 'New one'])->assertSessionHasNoErrors();
    expect(MailSetting::sole()->password)->toBe('New one');
    asSave($this, $admin, ['password' => '', 'username' => '', 'forget_password' => true, 'encryption' => 'none', 'port' => 25])->assertSessionHasNoErrors();
    expect(MailSetting::sole())->password->toBeNull()->username->toBeNull()
        ->and(asProps($this, $admin)['mail']['has_password'])->toBeFalse();
    MailSettings::apply();
    expect(config('mail.mailers.smtp'))->toMatchArray(['scheme' => 'smtp', 'auto_tls' => false, 'require_tls' => false, 'password' => null]);
});

it('sends a test email to the admin\'s own address and keeps the result', function () {
    Mail::fake();
    $admin = asAdmin();
    asSave($this, $admin)->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('admin.settings.test'))->assertSessionHasNoErrors();
    Mail::assertSent(MailSettingsTestMail::class, fn ($m) => $m->hasTo('team@contactfoot.test') && count($m->to) === 1);
    expect(MailSetting::sole()->test_ok)->toBeTrue()
        ->and(asProps($this, $admin)['mail']['tested_at'])->not->toBeNull()
        ->and(AuditLog::where('action', 'mail_settings.tested')->sole()->meta)->toBe(['ok' => true]);
    // Saving again: the earlier result no longer counts.
    asSave($this, $admin, ['password' => ''])->assertSessionHasNoErrors();
    expect(MailSetting::sole()->tested_at)->toBeNull();
});

it('reports a failed test email without the server\'s message or any secret', function () {
    $admin = asAdmin();
    // Nothing listens on port 1: the connection is refused at once.
    asSave($this, $admin, ['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none'])->assertSessionHasNoErrors();
    $response = $this->actingAs($admin)->from(route('admin.settings'))->post(route('admin.settings.test'));
    $response->assertSessionHasErrors(['test' => 'admin.settings.errors.connect']);
    expect(json_encode(session('errors')->getBag('default')->toArray()))->not->toContain('S3cret')->not->toContain('robot')
        ->and(MailSetting::sole()->test_ok)->toBeFalse()
        ->and(AuditLog::where('action', 'mail_settings.tested')->sole()->meta)->toBe(['ok' => false, 'error' => 'connect']);
});

it('turns email off: the settings go and the .env ones are used again', function () {
    $admin = asAdmin();
    asSave($this, $admin)->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('admin.settings.remove'))->assertSessionHasNoErrors();
    expect(MailSetting::count())->toBe(0)->and(MailSettings::isSetUp())->toBeFalse()
        ->and(AuditLog::where('action', 'mail_settings.removed')->sole()->meta)->toBe(['host' => 'mail.example.com'])
        ->and(asProps($this, $admin)['mail'])->toBeNull();
    $this->actingAs($admin)->post(route('admin.settings.remove'))->assertSessionHasNoErrors();
});

it('rate limits saving and test emails', function () {
    Mail::fake();
    $admin = asAdmin();
    asSave($this, $admin)->assertSessionHasNoErrors();
    for ($i = 1; $i < 10; $i++) {
        $this->actingAs($admin)->post(route('admin.settings.test'))->assertSessionHasNoErrors();
    }
    $this->actingAs($admin)->post(route('admin.settings.test'))->assertStatus(429);
    $this->actingAs($admin)->get(route('admin.settings'))->assertOk();
});

it('keeps the settings when the deciding admin\'s account is erased, without the name', function () {
    $admin = asAdmin();
    asSave($this, $admin)->assertSessionHasNoErrors();
    $admin->delete();
    expect(MailSetting::sole()->updated_by)->toBeNull();
});
