<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use App\Services\TrialDayReminders;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

// Trial days part 2 (decisions.md 2026-12-28): the organising club edits its event (bells on a new date, time or place),
// the reminder bell the day before (trial-days:remind), and a guardian's read-only list of their child's registrations.

function td2Club(bool $verified = true): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['country' => 'BE']);
    $staff = User::factory()->role('club')->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function td2Day(Club $club, array $over = []): TrialDay
{
    $day = new TrialDay(array_merge([
        'club_id' => $club->id, 'title' => 'Pro player trial day', 'city' => 'Abidjan', 'country' => 'CI', 'venue' => 'Stade Félix',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 15, 'age_max' => 24,
        'capacity' => 20, 'description' => 'Two sessions and a match. Bring boots.', 'free_trial_declared' => true,
    ], $over));
    $day->save();

    return $day;
}

function td2Edit(TrialDay $day, array $over = []): array
{
    return array_merge([
        'title' => $day->title, 'city' => $day->city, 'country' => $day->country, 'venue' => $day->venue,
        'event_date' => $day->event_date->toDateString(), 'start_time' => $day->start_time, 'capacity' => $day->capacity,
        'description' => $day->description,
    ], $over);
}

/** An adult player, and a minor with a consented guardian, both registered. */
function td2Registered(TrialDay $day): array
{
    $adult = PlayerProfile::factory()->aged(21)->create()->user->fresh();
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'consent_at' => now()]);
    TrialDayRegistration::register($adult, $day);
    TrialDayRegistration::register($minor, $day);

    return [$adult, $minor, $guardian];
}

function td2Props($test, User $user): array
{
    $out = null;
    $test->actingAs($user)->get(route('trial_days'))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
        $p->component('trial-days/index');
        $out = $p->toArray()['props'];
    });

    return $out;
}

it('lets only the organising club\'s members edit their event; another club, a player or ids in the request are refused', function () {
    [$club, $staff] = td2Club();
    $day = td2Day($club);
    [$otherClub, $otherStaff] = td2Club();
    $player = PlayerProfile::factory()->aged(21)->create()->user->fresh();

    $this->patch(route('trial_days.update', $day), td2Edit($day))->assertRedirect(route('login'));
    $this->actingAs($otherStaff)->patch(route('trial_days.update', $day), td2Edit($day, ['title' => 'Taken over']))->assertForbidden();
    $this->actingAs($player)->patch(route('trial_days.update', $day), td2Edit($day, ['title' => 'Taken over']))->assertForbidden();
    // A club account that is a member of no club.
    $loner = User::factory()->role('club')->create();
    $this->actingAs($loner)->patch(route('trial_days.update', $day), td2Edit($day))->assertForbidden();
    // A suspended member.
    $suspended = User::factory()->role('club')->suspended()->create();
    $club->members()->attach($suspended->id, ['member_role' => 'staff']);
    $this->actingAs($suspended)->patch(route('trial_days.update', $day), td2Edit($day))->assertForbidden();
    expect($day->fresh()->title)->toBe('Pro player trial day');

    // The member edits; club_id, status, position, ages, the women's tag and is_example in the request are ignored.
    $this->actingAs($staff)->patch(route('trial_days.update', $day), td2Edit($day, [
        'title' => 'U21 trial day', 'capacity' => 30, 'description' => "Line one\nLine two",
        'club_id' => $otherClub->id, 'status' => 'removed', 'position' => 'goalkeeper', 'age_min' => 30, 'is_womens' => true,
        'is_example' => true, 'free_trial_declared' => false, 'created_by' => $otherStaff->id,
    ]))->assertSessionHasNoErrors();
    $fresh = $day->fresh();
    expect($fresh->only(['title', 'capacity', 'description', 'club_id', 'status', 'position', 'age_min', 'is_womens', 'is_example', 'free_trial_declared']))
        ->toBe(['title' => 'U21 trial day', 'capacity' => 30, 'description' => "Line one\nLine two", 'club_id' => $club->id, 'status' => 'published',
            'position' => null, 'age_min' => 15, 'is_womens' => false, 'is_example' => false, 'free_trial_declared' => true])
        ->and(AuditLog::where('action', 'trial_day.edited')->where('actor_id', $staff->id)->sole()->meta['fields'])
        ->toEqualCanonicalizing(['title', 'capacity', 'description']);

    // The club's page says it can be edited.
    expect(collect(td2Props($this, $staff)['clubEvents'])->firstWhere('id', $day->id)['editable'])->toBeTrue();
});

it('refuses to edit a cancelled, past, hidden or removed event, or one of a club no longer verified', function () {
    [$club, $staff] = td2Club();
    $admin = User::factory()->admin()->create();

    $cancelled = td2Day($club);
    $cancelled->cancelByClub($staff);
    $this->actingAs($staff)->patch(route('trial_days.update', $cancelled), td2Edit($cancelled, ['event_date' => now()->addDays(20)->toDateString()]))
        ->assertSessionHasErrors(['trial_day' => 'trial_days.errors.edit_cancelled']);

    $past = td2Day($club);
    $past->forceFill(['event_date' => now()->subDay()->toDateString()])->saveQuietly();
    $this->actingAs($staff)->patch(route('trial_days.update', $past), td2Edit($past->fresh(), ['event_date' => now()->addDays(5)->toDateString()]))
        ->assertSessionHasErrors(['trial_day' => 'trial_days.errors.edit_past']);

    $hidden = td2Day($club);
    $hidden->hide($admin, 'check');
    $this->actingAs($staff)->patch(route('trial_days.update', $hidden), td2Edit($hidden, ['title' => 'Clean title']))
        ->assertSessionHasErrors(['trial_day' => 'trial_days.errors.edit_review']);
    $removed = td2Day($club);
    $removed->remove($admin, 'scam');
    $this->actingAs($staff)->patch(route('trial_days.update', $removed), td2Edit($removed, ['title' => 'Clean title']))
        ->assertSessionHasErrors(['trial_day' => 'trial_days.errors.edit_review']);

    $today = td2Day($club, ['event_date' => now()->toDateString()]);
    $this->actingAs($staff)->patch(route('trial_days.update', $today), td2Edit($today, ['start_time' => '15:00']))->assertSessionHasNoErrors();
    expect($today->fresh()->start_time)->toBe('15:00');

    $open = td2Day($club);
    $club->forceFill(['verification_status' => 'pending'])->save();
    $this->actingAs($staff)->patch(route('trial_days.update', $open), td2Edit($open, ['title' => 'Other']))
        ->assertSessionHasErrors(['trial_day' => 'trial_days.errors.club_not_verified']);

    expect($cancelled->fresh()->status)->toBe('cancelled')->and($past->fresh()->event_date->lt(today()))->toBeTrue()
        ->and($hidden->fresh()->title)->toBe('Pro player trial day')->and($open->fresh()->title)->toBe('Pro player trial day')
        ->and(collect(td2Props($this, $staff)['clubEvents'])->where('editable', true)->pluck('id')->all())->toBe([]);
});

it('checks the edited texts as when posting (money, guarantee, outside contact), cleans them, and keeps the date and places in range', function () {
    [$club, $staff] = td2Club();
    $day = td2Day($club);
    $edit = fn (array $over) => $this->actingAs($staff)->patch(route('trial_days.update', $day), td2Edit($day->fresh(), $over));

    $edit(['description' => 'Registration fee 10 000 F to pay on the day.'])->assertSessionHasErrors(['description' => 'trial_days.errors.asks_for_money']);
    $edit(['title' => 'Guaranteed contract in Europe'])->assertSessionHasErrors(['title' => 'trial_days.errors.guarantee']);
    $edit(['venue' => 'Call +225 07 12 34 56 78'])->assertSessionHasErrors(['venue' => 'trial_days.errors.outside_contact']);
    $edit(['city' => "\u{200B}\u{202E}"])->assertSessionHasErrors(['city' => 'trial_days.errors.required']);
    $edit(['event_date' => now()->subDay()->toDateString()])->assertSessionHasErrors(['event_date' => 'trial_days.errors.date']);
    $edit(['event_date' => now()->addYears(2)->toDateString()])->assertSessionHasErrors(['event_date' => 'trial_days.errors.date']);
    $edit(['capacity' => 0])->assertSessionHasErrors(['capacity' => 'trial_days.errors.capacity']);
    $edit(['capacity' => 501])->assertSessionHasErrors(['capacity' => 'trial_days.errors.capacity']);
    $edit(['start_time' => '25:00'])->assertSessionHasErrors(['start_time' => 'trial_days.errors.time']);
    expect($day->fresh()->description)->toBe('Two sessions and a match. Bring boots.');

    // Invisible and direction-control characters go; one-line texts stay one line.
    $edit(['title' => "U19\u{202E} day\nTwo", 'venue' => "  Stade\u{200B} Houphouët  ", 'description' => "\u{202E}Bring boots\nand water"])->assertSessionHasNoErrors();
    expect($day->fresh()->only(['title', 'venue', 'description']))->toBe(['title' => 'U19 day Two', 'venue' => 'Stade Houphouët', 'description' => "Bring boots\nand water"]);

    // The places never go under the players already registered.
    [$adult, $minor] = td2Registered($day);
    $edit(['capacity' => 1])->assertSessionHasErrors(['capacity' => 'trial_days.errors.capacity_below_registered']);
    $edit(['capacity' => 2])->assertSessionHasNoErrors();
    expect($day->fresh()->capacity)->toBe(2)->and($day->fresh()->spotsLeft())->toBe(0);
});

it('rings the registered players and the guardian of a minor when the date, time or place changes, not for other changes', function () {
    [$club, $staff] = td2Club();
    $day = td2Day($club);
    [$adult, $minor, $guardian] = td2Registered($day);
    $withdrawn = PlayerProfile::factory()->aged(22)->create()->user->fresh();
    TrialDayRegistration::register($withdrawn, $day)->withdraw();
    $guardian->notifications()->delete();
    $bells = fn (User $u, string $type) => $u->notifications()->where('type', $type)->count();

    // Title, description and places: no bell.
    $this->actingAs($staff)->patch(route('trial_days.update', $day), td2Edit($day, ['title' => 'New name', 'description' => 'New programme', 'capacity' => 25]))->assertSessionHasNoErrors();
    // Nothing changed: no bell, no audit row.
    $this->actingAs($staff)->patch(route('trial_days.update', $day), td2Edit($day->fresh()))->assertSessionHasNoErrors();
    expect($bells($adult, 'notifications.trial_day_changed'))->toBe(0)->and(AuditLog::where('action', 'trial_day.edited')->count())->toBe(1);

    $newDate = now()->addDays(12)->toDateString();
    foreach ([['event_date' => $newDate], ['start_time' => '14:30'], ['city' => 'Bouaké'], ['venue' => null], ['country' => 'SN']] as $i => $change) {
        $this->actingAs($staff)->patch(route('trial_days.update', $day), td2Edit($day->fresh(), $change))->assertSessionHasNoErrors();
        expect($bells($adult, 'notifications.trial_day_changed'))->toBe($i + 1)
            ->and($bells($minor, 'notifications.trial_day_changed'))->toBe($i + 1)
            ->and($bells($guardian, 'notifications.trial_day_ward_changed'))->toBe($i + 1)
            ->and($withdrawn->notifications()->where('type', 'like', 'notifications.trial_day_changed')->count())->toBe(0);
    }
    $params = $adult->notifications()->where('type', 'notifications.trial_day_changed')->get()->map(fn ($n) => [$n->data['trial_day_id'], $n->data['params']]);
    expect($params->contains(fn ($p) => $p[0] === $day->id && $p[1]['title'] === 'New name' && $p[1]['city'] === 'Bouaké' && $p[1]['date'] === $newDate && $p[1]['club'] === $club->name))->toBeTrue();
    expect($guardian->notifications()->where('type', 'notifications.trial_day_ward_changed')->first()->data['ward_id'])->toBe($minor->id);

    // The guardian's "changed" bells naming the child go when the child's account is erased.
    $minor->delete();
    expect($bells($guardian, 'notifications.trial_day_ward_changed'))->toBe(0);
});

it('sends one reminder the day before to each registered player and a minor\'s guardian, however often the command runs', function () {
    [$club, $staff] = td2Club();
    $tomorrow = td2Day($club, ['event_date' => now()->addDay()->toDateString()]);
    [$adult, $minor, $guardian] = td2Registered($tomorrow);
    $withdrawn = PlayerProfile::factory()->aged(22)->create()->user->fresh();
    TrialDayRegistration::register($withdrawn, $tomorrow)->withdraw();
    $later = td2Day($club, ['event_date' => now()->addDays(3)->toDateString()]);
    $laterPlayer = PlayerProfile::factory()->aged(20)->create()->user->fresh();
    TrialDayRegistration::register($laterPlayer, $later);
    $cancelled = td2Day($club, ['event_date' => now()->addDay()->toDateString()]);
    $cancelledPlayer = PlayerProfile::factory()->aged(20)->create()->user->fresh();
    TrialDayRegistration::register($cancelledPlayer, $cancelled);
    $cancelled->cancelByClub($staff);
    $hidden = td2Day($club, ['event_date' => now()->addDay()->toDateString()]);
    $hiddenPlayer = PlayerProfile::factory()->aged(20)->create()->user->fresh();
    TrialDayRegistration::register($hiddenPlayer, $hidden);
    $hidden->hide(User::factory()->admin()->create(), 'check');

    $this->artisan('trial-days:remind')->expectsOutput('Trial day reminders sent: 2')->assertSuccessful();
    $this->artisan('trial-days:remind')->expectsOutput('Trial day reminders sent: 0')->assertSuccessful();
    expect(TrialDayReminders::send())->toBe(0);

    $reminders = fn (User $u, string $type = 'notifications.trial_day_reminder') => $u->notifications()->where('type', $type)->count();
    expect($reminders($adult))->toBe(1)->and($reminders($minor))->toBe(1)
        ->and($reminders($guardian, 'notifications.trial_day_ward_reminder'))->toBe(1)
        ->and($reminders($withdrawn))->toBe(0)->and($reminders($laterPlayer))->toBe(0)
        ->and($reminders($cancelledPlayer))->toBe(0)->and($reminders($hiddenPlayer))->toBe(0);
    $bell = $adult->notifications()->where('type', 'notifications.trial_day_reminder')->sole();
    expect($bell->data)->toMatchArray(['trial_day_id' => $tomorrow->id])
        ->and($bell->data['params'])->toMatchArray(['title' => 'Pro player trial day', 'city' => 'Abidjan', 'date' => now()->addDay()->toDateString()]);

    // Withdrawing and registering again: still one reminder for this registration.
    TrialDayRegistration::where('user_id', $adult->id)->first()->withdraw();
    TrialDayRegistration::register($adult, $tomorrow);
    expect(TrialDayReminders::send())->toBe(0)->and($reminders($adult))->toBe(1);

    // A player registering late the day before still gets theirs at the next run.
    $late = PlayerProfile::factory()->aged(23)->create()->user->fresh();
    TrialDayRegistration::register($late, $tomorrow);
    expect(TrialDayReminders::send())->toBe(1)->and($reminders($late))->toBe(1);

    // The later event: reminded only once its day before comes; the club moving it gets the new date reminded once.
    $this->travel(2)->days();
    expect(TrialDayReminders::send())->toBe(1)->and($reminders($laterPlayer))->toBe(1);
    $later->editByClub($staff, ['event_date' => now()->addDays(5)->toDateString()]);
    $this->travel(4)->days();
    expect(TrialDayReminders::send())->toBe(1)->and(TrialDayReminders::send())->toBe(0)->and($reminders($laterPlayer))->toBe(2);
});

it('runs the reminder every hour through the scheduler (cron schedule:run)', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'trial-days:remind'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 * * * *')
        ->and(array_keys(Artisan::all()))->toContain('trial-days:remind');
});

it('shows a guardian their child\'s registrations read only, only through a link that counts', function () {
    [$club] = td2Club();
    $day = td2Day($club);
    $cancelledDay = td2Day($club, ['title' => 'Second day']);
    [$adult, $minor, $guardian] = td2Registered($day);
    TrialDayRegistration::register($minor, $cancelledDay);
    $cancelledDay->cancelByClub($club->members()->first());
    $withdrawnDay = td2Day($club, ['title' => 'Third day']);
    TrialDayRegistration::register($minor, $withdrawnDay)->withdraw();

    $props = td2Props($this, $guardian);
    expect($props['wardRegistrations'])->toHaveCount(1)
        ->and($props['wardRegistrations'][0]['ward'])->toBe(['id' => $minor->id, 'name' => $minor->playerProfile->name])
        ->and(collect($props['wardRegistrations'][0]['events'])->pluck('id')->all())->toEqualCanonicalizing([$day->id, $cancelledDay->id])
        ->and(collect($props['wardRegistrations'][0]['events'])->firstWhere('id', $cancelledDay->id)['status'])->toBe('cancelled')
        ->and($props['wardRegistrations'][0]['events'][0])->not->toHaveKeys(['registration', 'block', 'registered']);

    // The guardian can't withdraw the child (players act on their own registration only).
    $this->actingAs($guardian)->delete(route('trial_days.withdraw', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.not_registered']);
    expect(TrialDayRegistration::where('user_id', $minor->id)->where('trial_day_id', $day->id)->value('status'))->toBe('registered');

    // A link on hold, not consented or ended does not count: nothing shown.
    $link = Guardian::where('guardian_user_id', $guardian->id)->first();
    $link->forceFill(['on_hold_at' => now()])->save();
    expect(td2Props($this, $guardian)['wardRegistrations'])->toBe([]);
    $link->forceFill(['on_hold_at' => null, 'consent_at' => null])->save();
    expect(td2Props($this, $guardian)['wardRegistrations'])->toBe([]);

    // Other members (the adult player, another parent) never see the child's list.
    $stranger = User::factory()->create(['role' => 'player']);
    expect(td2Props($this, $adult)['wardRegistrations'])->toBe([])->and(td2Props($this, $stranger)['wardRegistrations'])->toBe([]);
    $this->get(route('trial_days'))->assertInertia(fn (Assert $p) => $p->where('wardRegistrations', []));
});

it('closes the Edit form with a button that is not called "Cancel" beside "Cancel this trial day" (B263)', function () {
    $page = file_get_contents(resource_path('js/pages/trial-days/index.tsx'));
    $club = substr($page, strpos($page, 'function ClubEvent('), strpos($page, 'function TrialDayForm(') - strpos($page, 'function ClubEvent('));
    // The club's event card no longer uses the generic "Cancel" for closing the form or saying no to the cancel.
    expect($club)->not->toContain("t('virtual_trials.cancel')")
        ->toContain("editing ? t('trial_days.edit.close') : t('trial_days.edit.button')")
        ->toContain("t('trial_days.club.cancel_no')");

    // In the 8 languages, both differ from the event's cancel button and from the plain "Cancel".
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $l = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
        foreach (['trial_days.edit.close', 'trial_days.club.cancel_no'] as $key) {
            expect($l[$key] ?? '')->not->toBe('')
                ->not->toBe($l['virtual_trials.cancel'])
                ->not->toBe($l['trial_days.club.cancel']);
        }
    }
    $ar = json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/ar.json')), true);
    expect($ar['trial_days.edit.close'])->not->toContain('إلغاء');
});

it('keeps the Edit form open with the typed values and its reason when the save is refused meanwhile (B264)', function () {
    [$club, $staff] = td2Club();
    $admin = User::factory()->admin()->create();
    $day = td2Day($club);
    expect(collect(td2Props($this, $staff)['clubEvents'])->firstWhere('id', $day->id)['editable'])->toBeTrue();

    // The form was opened; meanwhile the event is hidden, cancelled or over. The save comes back to the page with the
    // reason as `errors.trial_day` (shown by the form's FieldError, translated) and the event no longer editable.
    $day->hide($admin, 'check');
    $this->actingAs($staff)->from(route('trial_days'))
        ->patch(route('trial_days.update', $day), td2Edit($day, ['title' => 'New title typed']))
        ->assertRedirect(route('trial_days'))->assertSessionHasErrors(['trial_day' => 'trial_days.errors.edit_review']);
    $this->actingAs($staff)->get(route('trial_days'))->assertInertia(fn (Assert $p) => $p
        ->where('errors.trial_day', 'trial_days.errors.edit_review')
        ->where('clubEvents', fn ($events) => collect($events)->firstWhere('id', $day->id)['editable'] === false));
    expect($day->fresh()->title)->toBe('Pro player trial day');

    // The page keeps the form mounted while `editing` (not only while the event is editable), the form shows the
    // trial_day reason, has its own Close once the card's Edit / Close button is gone, and closes after a cancel.
    $page = file_get_contents(resource_path('js/pages/trial-days/index.tsx'));
    expect($page)->not->toContain('editing && d.editable')
        ->toContain('{editing && (')
        ->toContain('<FieldError message={errors.trial_day} />')
        ->toContain("{event && !event.editable && (\n                        <button type=\"button\" onClick={onDone}")
        ->toContain("setConfirm(false);\n                    setEditing(false);");

    // The three reasons exist in the 8 languages.
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $l = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
        foreach (['edit_cancelled', 'edit_past', 'edit_review'] as $reason) {
            expect($l["trial_days.errors.$reason"] ?? '')->not->toBe('');
        }
    }
});

it('puts the free-trial declaration\'s error right after its box on Trial days and Virtual trials, so the box is linked to it (B317)', function () {
    // InputError links the error to the last field before it in the same block: the checkbox, not the button.
    foreach (['trial-days' => 'errors.trial_day', 'virtual-trials' => 'errors.trial'] as $page => $eventError) {
        $source = file_get_contents(resource_path("js/pages/$page/index.tsx"));
        expect($source)->toMatch("#onChange=\\{\\(e\\) => form\\.setData\\('free_trial_declared', e\\.target\\.checked\\)\\}[\\s\\S]{0,300}</label>\\s*<FieldError message=\\{errors\\.free_trial_declared\\} />#")
            ->toContain("<FieldError message={{$eventError}} />")
            ->not->toContain('errors.free_trial_declared ??');
    }
});
