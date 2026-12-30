<?php

use App\Mail\BellMail;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\EmailCheck;
use App\Models\Guardian;
use App\Models\MailSetting;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use App\Notifications\GuardianNotice;
use App\Notifications\NewMessage;
use App\Services\BellEmails;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;

// Bell emails (decisions.md 2026-12-30): once email is set up, the important bells are also emailed (BellEmails), after
// the response; Settings › Emails holds the account's choices; every email has a signed one-click unsubscribe link.

function beMailOn(): void
{
    MailSetting::forceCreate(['host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls', 'from_address' => 'no-reply@example.com', 'from_name' => 'Contactfoot']);
}

function beFlush(): void
{
    app(BellEmails::class)->flush();
}

function bePlayer(string $name, int $age = 22, array $user = []): User
{
    $profile = PlayerProfile::factory()->aged($age)->create(['name' => $name, 'position' => 'striker', 'origin_country' => 'SN', 'residence_country' => 'SN', 'sex' => 'male']);
    $profile->user->forceFill(['name' => $name, 'language' => 'en', ...$user])->save();

    return $profile->user->fresh();
}

function beClub(string $name = 'FC Lysa'): array
{
    $club = Club::factory()->verified()->create(['name' => $name]);
    $staff = User::factory()->create(['role' => 'club', 'name' => 'Coach Staff', 'language' => 'en']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff->fresh()];
}

/** @return list<BellMail> */
function beSentTo(string $email): array
{
    return Mail::sent(BellMail::class, fn (BellMail $m) => $m->hasTo($email))->all();
}

it('sends nothing while email is not set up', function () {
    Mail::fake();
    $user = bePlayer('Awa Diallo');
    $user->notify(new AdminDecisionNotice('account_warned', ['reason' => 'Be polite']));
    beFlush();
    Mail::assertNothingSent();
    expect($user->notifications()->count())->toBe(1); // the bell itself is unchanged
});

it('emails an important bell in the account\'s language, with the bell\'s text, its page and a one-click unsubscribe link', function () {
    Mail::fake();
    beMailOn();
    [$club, $staff] = beClub('FC Lysa');
    $staff->forceFill(['language' => 'fr'])->save();
    $staff->notify(new AdminDecisionNotice('club_verified', ['club' => 'FC Lysa'], 'club_offers'));
    beFlush();

    $sent = beSentTo($staff->email);
    expect($sent)->toHaveCount(1);
    $mail = $sent[0];
    expect($mail->locale)->toBe('fr')
        ->and($mail->text)->toBe(str_replace('{club}', 'FC Lysa', __('bells.notifications.admin_club_verified', [], 'fr')))
        ->and($mail->text)->toContain('FC Lysa')
        ->and($mail->link)->toBe(route('club_offers'))
        ->and($mail->kind)->toBe('updates')
        ->and($mail->unsubscribe)->toContain('/emails/unsubscribe/'.$staff->id.'/updates?signature=');
    $html = $mail->render();
    expect($html)->toContain('FC Lysa')->toContain(e($mail->unsubscribe))->toContain(route('emails.edit'))
        ->toContain(__('mails.bells.stop_updates', [], 'fr'));
    $headers = $mail->headers()->text;
    expect($headers['List-Unsubscribe'])->toBe('<'.$mail->unsubscribe.'>')
        ->and($headers['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click');
});

it('emails a bell made during a page request after the response', function () {
    Mail::fake();
    beMailOn();
    $user = bePlayer('Awa Diallo');
    Route::middleware('web')->get('/_test/bell', function () use ($user) {
        $user->notify(new AdminDecisionNotice('account_warned', ['reason' => 'Be polite']));
        Mail::assertNothingSent(); // not while the page is being made

        return 'ok';
    });
    $this->get('/_test/bell')->assertOk();
    expect(beSentTo($user->email))->toHaveCount(1);
});

it('emails only the listed bells: not the clubs\' activity bells nor the guardian request (it has its own email)', function () {
    Mail::fake();
    beMailOn();
    $user = bePlayer('Awa Diallo');
    $user->notify(new GuardianNotice('guardian_invited', ['name' => 'Kofi'], 1, null, 1));
    beFlush();
    Mail::assertNotSent(BellMail::class);

    expect(BellEmails::kindOf('notifications.application_received'))->toBeNull()
        ->and(BellEmails::kindOf('notifications.trial_received'))->toBeNull()
        ->and(BellEmails::kindOf('notifications.trial_day_registered'))->toBeNull()
        ->and(BellEmails::kindOf('notifications.sponsor_application'))->toBeNull()
        ->and(BellEmails::kindOf('notifications.community_post_hidden'))->toBeNull()
        ->and(BellEmails::kindOf('notifications.application_contract'))->toBe('updates')
        ->and(BellEmails::kindOf('notifications.trial_day_ward_reminder'))->toBe('updates')
        ->and(BellEmails::kindOf('notifications.guardian_accepted'))->toBe('updates')
        ->and(BellEmails::kindOf('notifications.contract_club_confirmed'))->toBe('updates')
        ->and(BellEmails::kindOf('notifications.admin_club_refused'))->toBe('updates')
        ->and(BellEmails::kindOf('notifications.new_message'))->toBe('messages')
        ->and(BellEmails::kindOf('notifications.ward_message'))->toBe('messages');
});

it('follows the account\'s choices: updates, messages, both off', function () {
    Mail::fake();
    beMailOn();
    [$club, $staff] = beClub();
    $player = bePlayer('Awa Diallo', 22, ['email_updates' => false]);
    $conversation = Conversation::openWithClub($club, $player, $staff);
    $conversation->send($staff, 'Hello Awa');
    $player->notify(new AdminDecisionNotice('account_warned', ['reason' => 'Be polite']));
    beFlush();
    $sent = beSentTo($player->email);
    expect($sent)->toHaveCount(1)->and($sent[0]->kind)->toBe('messages');

    $player->forceFill(['email_updates' => true, 'email_messages' => false])->save();
    $player->notify(new AdminDecisionNotice('account_reactivated', ['reason' => 'ok']));
    ConversationParticipant::where('user_id', $player->id)->update(['emailed_at' => null]);
    $player->unreadNotifications()->where('type', NewMessage::TYPE)->update(['read_at' => now()]);
    $conversation->send($staff, 'Again');
    beFlush();
    $sent = beSentTo($player->email);
    expect($sent)->toHaveCount(2)->and($sent[1]->kind)->toBe('updates');

    $player->forceFill(['email_updates' => false, 'email_messages' => false])->save();
    $player->notify(new AdminDecisionNotice('account_warned', ['reason' => 'Again']));
    beFlush();
    expect(beSentTo($player->email))->toHaveCount(2);
});

it('sends at most one email per conversation and person in 3 hours, never the message text', function () {
    Mail::fake();
    beMailOn();
    [$club, $staff] = beClub('FC Lysa');
    $player = bePlayer('Awa Diallo');
    $conversation = Conversation::openWithClub($club, $player, $staff);
    $conversation->send($staff, 'Secret text call me on +221 77 123 45 67');
    beFlush();
    $sent = beSentTo($player->email);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->text)->toBe('New message from FC Lysa')
        ->and($sent[0]->link)->toBe(route('messages', ['c' => $conversation->id]))
        ->and($sent[0]->render())->not->toContain('Secret text')->not->toContain('123 45 67');

    // Read, then a new message rings the bell again: no second email within 3 hours.
    $player->unreadNotifications()->update(['read_at' => now()]);
    ConversationParticipant::where('user_id', $player->id)->update(['last_read_message_id' => $conversation->messages()->max('id')]);
    $this->travel(2)->hours();
    $conversation->send($staff, 'Second');
    expect($player->unreadNotifications()->where('type', NewMessage::TYPE)->count())->toBe(1);
    beFlush();
    expect(beSentTo($player->email))->toHaveCount(1);

    // Another conversation is not limited by this one.
    [$club2, $staff2] = beClub('Kribi FC');
    Conversation::openWithClub($club2, $player, $staff2)->send($staff2, 'Hi');
    beFlush();
    expect(beSentTo($player->email))->toHaveCount(2);

    // After 3 hours, the first conversation may email again.
    $player->unreadNotifications()->update(['read_at' => now()]);
    ConversationParticipant::where('user_id', $player->id)->update(['last_read_message_id' => $conversation->messages()->max('id')]);
    $this->travel(2)->hours();
    $conversation->send($staff, 'Third');
    beFlush();
    expect(beSentTo($player->email))->toHaveCount(3);
});

it('leaves a name that gives an outside contact out of the email', function () {
    Mail::fake();
    beMailOn();
    $player = bePlayer('Awa Diallo');
    $other = bePlayer('Call me +221 77 123 45 67');
    $conversation = Conversation::openDirect($other, $player);
    $conversation->send($other, 'Hello');
    beFlush();
    $sent = beSentTo($player->email);
    expect($sent)->toHaveCount(1)->and($sent[0]->text)->toBe(__('mails.bells.generic_message', [], 'en'))
        ->and($sent[0]->render())->not->toContain('123 45 67');
});

it('never emails an under-18 about clubs: the parent or guardian whose link counts gets it; link news still go to the child', function () {
    Mail::fake();
    beMailOn();
    [$club, $staff] = beClub('FC Lysa');
    $minor = bePlayer('Junior Kone', 16);
    $guardian = User::factory()->create(['role' => 'player', 'name' => 'Awa Kone', 'language' => 'en']);
    $other = User::factory()->create(['role' => 'player', 'name' => 'Not Counting']);
    Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent', 'consent_at' => now()]);
    // A link without consent does not count: no copy, no email.
    Guardian::create(['guardian_user_id' => $other->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent']);

    Conversation::openWithClub($club, $minor, $staff)->send($staff, 'Come to our trial');
    beFlush();
    expect($minor->notifications()->count())->toBe(1) // the child still has the bell
        ->and(beSentTo($minor->email))->toBe([])
        ->and(beSentTo($other->email))->toBe([]);
    $sent = beSentTo($guardian->email);
    expect($sent)->toHaveCount(1)->and($sent[0]->text)->toBe('FC Lysa wrote to Junior Kone');

    $minor->notify(new GuardianNotice('guardian_released', ['name' => 'Awa Kone'], $minor->id, $guardian->id));
    beFlush();
    expect(beSentTo($minor->email))->toHaveCount(1);
    expect(BellEmails::forMinors('notifications.application_contract'))->toBeFalse()
        ->and(BellEmails::forMinors('notifications.trial_day_reminder'))->toBeFalse()
        ->and(BellEmails::forMinors('notifications.admin_account_warned'))->toBeTrue();
});

it('sends nothing to an address still to confirm', function () {
    Mail::fake();
    beMailOn();
    $user = bePlayer('Awa Diallo');
    EmailCheck::forceCreate(['user_id' => $user->id, 'email' => EmailCheck::normalize($user->email)]);
    $user->notify(new AdminDecisionNotice('account_warned', ['reason' => 'Be polite']));
    beFlush();
    Mail::assertNotSent(BellMail::class);
});

it('logs a failed email without the address and keeps the page working', function () {
    beMailOn();
    $user = bePlayer('Awa Diallo');
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down '.$user->email));
    $user->notify(new AdminDecisionNotice('account_warned', ['reason' => 'Be polite']));
    beFlush();
    $log = AuditLog::where('action', 'bell_email.failed')->sole();
    expect(json_encode($log->toArray()))->not->toContain($user->email);
});

it('saves the choices on Settings › Emails', function () {
    $user = bePlayer('Awa Diallo');
    $this->actingAs($user)->get(route('emails.edit'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('settings/emails')
        ->where('choices', ['updates' => true, 'messages' => true])->where('setUp', false)->where('minor', false));
    $this->actingAs($user)->patch(route('emails.update'), ['updates' => false, 'messages' => false])->assertRedirect();
    expect($user->fresh()->email_updates)->toBeFalse()->and($user->fresh()->email_messages)->toBeFalse()
        ->and(AuditLog::where('action', 'bell_email.choices')->count())->toBe(1);
    $this->actingAs($user)->patch(route('emails.update'), ['updates' => 'x'])->assertSessionHasErrors(['updates', 'messages']);

    // In "copy my data" with the account.
    $export = $this->actingAs($user)->get(route('account.export'))->json('user');
    expect($export)->toMatchArray(['email_updates' => false, 'email_messages' => false]);

    auth()->forgetGuards();
    $this->get(route('emails.edit'))->assertRedirect(route('login'));
    $minor = bePlayer('Junior Kone', 16);
    $this->actingAs($minor)->get(route('emails.edit'))->assertInertia(fn (Assert $p) => $p->where('minor', true));
});

it('stops emails with the signed link without signing in; opening it changes nothing; an altered link does not work', function () {
    $user = bePlayer('Awa Diallo');
    $link = BellEmails::unsubscribeLink($user, 'messages');

    $this->get($link)->assertOk()->assertInertia(fn (Assert $p) => $p->component('emails/unsubscribe')->where('state', 'ask')->where('kind', 'messages'));
    expect($user->fresh()->email_messages)->toBeTrue();

    $this->post($link, ['choice' => 'this'])->assertRedirect($link);
    expect($user->fresh()->email_messages)->toBeFalse()->and($user->fresh()->email_updates)->toBeTrue();
    $this->get($link)->assertInertia(fn (Assert $p) => $p->where('done', 'messages'));

    $updates = BellEmails::unsubscribeLink($user, 'updates');
    $this->post($updates, ['choice' => 'all'])->assertRedirect();
    expect($user->fresh()->email_updates)->toBeFalse();
    expect(AuditLog::where('action', 'bell_email.unsubscribed')->count())->toBe(2);

    // Altered: another account's number, the other kind, no signature.
    $other = bePlayer('Grace Wanjiru');
    $forged = str_replace('/'.$user->id.'/', '/'.$other->id.'/', $link);
    $this->get($forged)->assertInertia(fn (Assert $p) => $p->where('state', 'invalid')->where('action', null));
    $this->post($forged, ['choice' => 'all'])->assertForbidden();
    $this->post(str_replace('/messages?', '/updates?', BellEmails::unsubscribeLink($other, 'messages')), ['choice' => 'this'])->assertForbidden();
    $this->post(URL::route('emails.unsubscribe.store', ['user' => $other->id, 'kind' => 'updates']))->assertForbidden();
    expect($other->fresh()->email_messages)->toBeTrue()->and($other->fresh()->email_updates)->toBeTrue();
});

it('answers the mail apps\' one-click unsubscribe (RFC 8058) without a CSRF token', function () {
    $user = bePlayer('Awa Diallo');
    $this->withMiddleware()->post(BellEmails::unsubscribeLink($user, 'updates'), ['List-Unsubscribe' => 'One-Click'])->assertNoContent();
    expect($user->fresh()->email_updates)->toBeFalse()->and($user->fresh()->email_messages)->toBeTrue();
});

it('keeps the emails\' bell texts in step with the website\'s (node scripts/i18n/build-mail-bells.mjs)', function () {
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $json = json_decode((string) file_get_contents(base_path('../packages/shared/src/i18n/locales/'.$lang.'.json')), true);
        $bells = require lang_path($lang.'/bells.php');
        foreach (['notifications', 'positions', 'offer_types'] as $group) {
            foreach ($json as $key => $text) {
                if (! str_starts_with($key, $group.'.') || in_array($key, ['notifications.title', 'notifications.empty', 'notifications.sign_in', 'notifications.unread.one', 'notifications.unread.other'], true)) {
                    continue;
                }
                expect($bells[$group][substr($key, strlen($group) + 1)] ?? null)->toBe($text, "$lang $key");
            }
        }
        foreach (['generic_update', 'generic_message', 'open', 'open_message', 'message_safety', 'why_updates', 'why_messages', 'stop_updates', 'stop_messages', 'settings'] as $key) {
            expect(trans('mails.bells.'.$key, [], $lang, false))->not->toBe('mails.bells.'.$key, "$lang $key");
        }
    }
});

it('works with the unsubscribe link the phone app opens, ?lang= added (B299)', function () {
    $user = bePlayer('Awa Diallo');
    $link = BellEmails::unsubscribeLink($user, 'messages').'&lang=fr';
    $this->get($link)->assertOk()->assertInertia(fn (Assert $p) => $p->where('state', 'ask'));
    $back = $this->post($link, ['choice' => 'this'])->assertRedirect()->headers->get('Location');
    expect($user->fresh()->email_messages)->toBeFalse();
    $this->get($back)->assertInertia(fn (Assert $p) => $p->where('state', 'ask')->where('done', 'messages'));
    $this->post($link.'&x=1', ['choice' => 'all'])->assertForbidden();
});
