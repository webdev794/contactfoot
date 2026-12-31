<?php

use App\Models\AuditLog;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;

// Contactfoot Protect › "Report a parent or guardian link" (decisions.md 2026-12-31): the child reports one of their
// links, or another parent or guardian of the child (whose link counts) reports the child's other link. The child's
// report holds the link at once; another parent's holds it only for "not a parent or guardian" or "not safe", once a day
// (B102); "Something else" waits in the team's queue. The guardian is never told who reported it or why.

function pgrChild(int $age = 14, string $name = 'Awa Diallo'): User
{
    $user = PlayerProfile::factory()->aged($age)->create(['name' => $name])->user;
    $user->forceFill(['name' => $name])->save();

    return $user->fresh();
}

function pgrAdult(string $name): User
{
    return User::factory()->create(['role' => 'player', 'name' => $name]);
}

function pgrLink(User $child, User $guardian, array $over = []): Guardian
{
    return Guardian::factory()->create(['minor_user_id' => $child->id, 'guardian_user_id' => $guardian->id, 'consent_at' => now()->subDays(10), ...$over]);
}

function pgrProps($test, User $user, string $route = 'protect'): array
{
    $out = null;
    $test->actingAs($user)->get(route($route))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

function pgrSend($test, User $user, Guardian $link, string $type, ?string $description = null)
{
    return $test->actingAs($user)->post(route('protect.guardian_report', ['link' => $link->id]), array_filter(['type' => $type, 'description' => $description]));
}

it('lets the child report a link: on hold at once, the guardian loses access, in My reports and the team\'s queues', function () {
    $child = pgrChild();
    $mother = pgrAdult('Mariama Diallo');
    $link = pgrLink($child, $mother);
    expect($mother->isConsentedGuardian())->toBeTrue();

    // The child sees the link (the guardian's name only); the guardian sees nothing to report (they end their own link).
    $props = pgrProps($this, $child);
    expect($props['guardianLinks'])->toBe([['id' => $link->id, 'name' => 'Mariama Diallo', 'child' => null]])
        ->and($props['guardianReportTypes'])->toBe(['fake_profile', 'minor_safety', 'other'])
        ->and(json_encode($props['guardianLinks']))->not->toContain($mother->email)->not->toContain('date_of_birth');
    expect(pgrProps($this, $mother)['guardianLinks'])->toBe([]);
    pgrSend($this, $mother, $link, 'minor_safety')->assertNotFound();

    pgrSend($this, $child, $link, 'fake_profile', "She is not my mother\u{200B}")->assertRedirect(route('protect'))->assertSessionHasNoErrors();

    $report = Report::sole();
    expect($report->reporter_id)->toBe($child->id)
        ->and($report->reportable_id)->toBe($link->id)
        ->and($report->type)->toBe('fake_profile')
        ->and($report->description)->toBe('She is not my mother')
        ->and($report->is_anonymous)->toBeFalse()
        ->and($link->fresh()->isOnHold())->toBeTrue()
        ->and(AuditLog::where('action', 'guardian.on_hold')->sole()->meta['report_id'])->toBe($report->id);
    // The guardian loses access at once, and is not told (no bell); their My passport says only "on hold".
    expect($mother->fresh()->isConsentedGuardian())->toBeFalse()
        ->and($mother->fresh()->countingWards()->count())->toBe(0)
        ->and($child->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and($mother->notifications()->count())->toBe(0);
    $passport = pgrProps($this, $mother, 'passport');
    expect($passport['guardianPanel']['links'][0]['state'])->toBe('on_hold')
        ->and(json_encode($passport))->not->toContain('She is not my mother')->not->toContain('"reporter');
    expect(pgrProps($this, $mother)['myReports'])->toBe([]);

    // The child's My reports names the link.
    $mine = pgrProps($this, $child)['myReports'];
    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toMatchArray(['type' => 'fake_profile', 'status' => 'open', 'about' => ['kind' => 'guardian_link', 'text' => 'Mariama Diallo']]);

    // The team: a guardian link case on the Reports tab, and the link on the Guardian links tab, sent by the child.
    $admin = User::factory()->admin()->create();
    $reports = pgrProps($this, $admin, 'admin.reports');
    $case = collect($reports['cases'])->firstWhere('key', 'guardian-'.$link->id);
    expect($case['about'])->toMatchArray(['child' => 'Awa Diallo', 'guardian' => 'Mariama Diallo', 'on_hold' => true]);
    $held = pgrProps($this, $admin, 'admin.guardians')['held']['links'][0];
    expect($held['id'])->toBe($link->id)
        ->and($held['reports'][0])->toMatchArray(['type' => 'fake_profile', 'about' => 'link', 'by_child' => true, 'by_parent' => false]);
});

it('lets another parent or guardian report the child\'s other link, holding it only for a safety reason, once a day', function () {
    $child = pgrChild();
    $mother = pgrAdult('Mariama Diallo');
    $father = pgrAdult('Ousmane Diallo');
    $aunt = pgrAdult('Kadiatou Barry');
    $motherLink = pgrLink($child, $mother);
    $fatherLink = pgrLink($child, $father);
    $auntLink = pgrLink($child, $aunt);

    // The mother sees the child's other links (never her own), with the child's name.
    expect(pgrProps($this, $mother)['guardianLinks'])->toBe([
        ['id' => $fatherLink->id, 'name' => 'Ousmane Diallo', 'child' => 'Awa Diallo'],
        ['id' => $auntLink->id, 'name' => 'Kadiatou Barry', 'child' => 'Awa Diallo'],
    ]);
    pgrSend($this, $mother, $motherLink, 'minor_safety')->assertNotFound();

    // "Something else": saved for the team's queue, nothing held.
    pgrSend($this, $mother, $auntLink, 'other', 'She asks Awa for her passwords')->assertSessionHasNoErrors();
    expect($auntLink->fresh()->isOnHold())->toBeFalse()->and(Report::count())->toBe(1);
    // It waits on the team's Reports tab as a guardian link case (not on hold), with the details and the reporter.
    $admin = User::factory()->admin()->create();
    $case = collect(pgrProps($this, $admin, 'admin.reports')['cases'])->firstWhere('key', 'guardian-'.$auntLink->id);
    expect($case['about'])->toMatchArray(['child' => 'Awa Diallo', 'guardian' => 'Kadiatou Barry', 'on_hold' => false])
        ->and(json_encode($case))->toContain('She asks Awa for her passwords')->toContain('Mariama Diallo');

    // "Not safe": held at once.
    pgrSend($this, $mother, $fatherLink, 'minor_safety')->assertSessionHasNoErrors();
    expect($fatherLink->fresh()->isOnHold())->toBeTrue()->and($father->fresh()->isConsentedGuardian())->toBeFalse()
        ->and($mother->fresh()->isConsentedGuardian())->toBeTrue()
        ->and($father->notifications()->count())->toBe(0);

    // A second holding report within 24 hours is only saved (B102: one hold per reporter a day).
    pgrSend($this, $mother, $auntLink, 'fake_profile')->assertSessionHasNoErrors();
    expect($auntLink->fresh()->isOnHold())->toBeFalse()->and(Report::count())->toBe(3);
    $this->travel(25)->hours();
    pgrSend($this, $mother, $auntLink, 'minor_safety')->assertSessionHasNoErrors();
    expect($auntLink->fresh()->isOnHold())->toBeTrue();

    // My reports: whose link and with whom.
    $mine = collect(pgrProps($this, $mother)['myReports']);
    expect($mine->pluck('about')->unique()->values()->all())->toBe([
        ['kind' => 'ward_guardian_link', 'text' => 'Kadiatou Barry', 'child' => 'Awa Diallo'],
        ['kind' => 'ward_guardian_link', 'text' => 'Ousmane Diallo', 'child' => 'Awa Diallo'],
    ]);

    // The team sees who sent it: another parent or guardian of the child (by name), not the child.
    $item = collect(pgrProps($this, $admin, 'admin.guardians')['held']['links'])->firstWhere('id', $fatherLink->id);
    expect($item['reports'][0])->toMatchArray(['type' => 'minor_safety', 'by_child' => false, 'by_parent' => true])
        ->and($item['reports'][0]['by']['name'])->toBe('Mariama Diallo');
    // The father, now on hold, can no longer report the mother's link (his own link does not count).
    pgrSend($this, $father, $motherLink, 'minor_safety')->assertNotFound();
    expect(pgrProps($this, $father)['guardianLinks'])->toBe([]);
});

it('refuses links the account is not part of, guests, suspended accounts and links that do not count', function () {
    $child = pgrChild();
    $mother = pgrAdult('Mariama Diallo');
    $father = pgrAdult('Ousmane Diallo');
    $link = pgrLink($child, $mother);
    $fatherLink = pgrLink($child, $father);

    // A stranger, another child, a guardian of another child, an admin: 404 (ids not revealed), nothing listed.
    $otherChild = pgrChild(13, 'Binta Sow');
    $otherParent = pgrAdult('Fanta Sow');
    pgrLink($otherChild, $otherParent);
    foreach ([pgrAdult('Stranger'), $otherChild, $otherParent, User::factory()->admin()->create()] as $user) {
        pgrSend($this, $user, $link, 'minor_safety')->assertNotFound();
        expect(pgrProps($this, $user)['guardianLinks'])->not->toContain(['id' => $link->id]);
    }
    pgrSend($this, $mother, $link, 'minor_safety')->assertNotFound();
    $this->actingAs($child)->post(route('protect.guardian_report', ['link' => 999999]), ['type' => 'other', 'description' => 'x'])->assertNotFound();

    // A parent whose own link does not count (adult child, not consented, on hold) reports no other link.
    $fatherLink->forceFill(['consent_at' => null])->save();
    pgrSend($this, $father, $link, 'minor_safety')->assertNotFound();
    $fatherLink->forceFill(['consent_at' => now(), 'on_hold_at' => now()])->save();
    pgrSend($this, $father, $link, 'minor_safety')->assertNotFound();

    // Guests sign in; suspended accounts are refused (and see nothing to report).
    auth()->logout();
    $this->post(route('protect.guardian_report', ['link' => $link->id]), ['type' => 'minor_safety'])->assertRedirect(route('login'));
    $child->forceFill(['status' => 'suspended'])->save();
    pgrSend($this, $child, $link, 'minor_safety')->assertForbidden();
    expect(pgrProps($this, $child)['guardianLinks'])->toBe([]);
    expect(Report::count())->toBe(0)->and($link->fresh()->isOnHold())->toBeFalse();
});

it('validates the reason and the details', function () {
    $child = pgrChild();
    $link = pgrLink($child, pgrAdult('Mariama Diallo'));

    pgrSend($this, $child, $link, 'spam')->assertSessionHasErrors(['type' => 'guardian.errors.report_type']);
    pgrSend($this, $child, $link, '')->assertSessionHasErrors(['type' => 'guardian.errors.report_type']);
    pgrSend($this, $child, $link, 'other')->assertSessionHasErrors(['description' => 'protect.errors.guardian_details']);
    pgrSend($this, $child, $link, 'other', "\u{200B}\u{2067} ")->assertSessionHasErrors(['description' => 'protect.errors.guardian_details']);
    pgrSend($this, $child, $link, 'minor_safety', str_repeat('a', 1001))->assertSessionHasErrors(['description' => 'guardian.errors.report_details']);
    expect(Report::count())->toBe(0)->and($link->fresh()->isOnHold())->toBeFalse();

    pgrSend($this, $child, $link, 'other', 'He keeps writing to my coach')->assertSessionHasNoErrors();
    expect(Report::sole()->description)->toBe('He keeps writing to my coach')->and($link->fresh()->isOnHold())->toBeTrue();
});

it('keeps one open report per reporter, link and reason; once the team closed it, a new report holds again', function () {
    $child = pgrChild();
    $link = pgrLink($child, pgrAdult('Mariama Diallo'));

    pgrSend($this, $child, $link, 'minor_safety')->assertSessionHasNoErrors();
    pgrSend($this, $child, $link, 'minor_safety', 'Again')->assertSessionHasNoErrors();
    expect(Report::count())->toBe(1);
    // Another reason is another report (the link stays on hold, one audit row).
    pgrSend($this, $child, $link, 'fake_profile')->assertSessionHasNoErrors();
    expect(Report::count())->toBe(2)->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(1);

    // The team releases the link and closes the reports; the child reports it again: saved and held again.
    $admin = User::factory()->admin()->create();
    $link->fresh()->releaseHold($admin);
    Report::all()->each->resolve($admin, 'dismissed');
    expect($link->fresh()->counts())->toBeTrue();
    pgrSend($this, $child, $link, 'minor_safety')->assertSessionHasNoErrors();
    expect(Report::count())->toBe(3)->and($link->fresh()->isOnHold())->toBeTrue();
});

it('limits how many reports an account sends (reports limiter)', function () {
    $child = pgrChild();
    $link = pgrLink($child, pgrAdult('Mariama Diallo'));
    RateLimiter::clear('reports');

    for ($i = 0; $i < 10; $i++) {
        pgrSend($this, $child, $link, 'other', "Detail $i")->assertSessionHasNoErrors();
    }
    pgrSend($this, $child, $link, 'other', 'One more')->assertStatus(429);
    expect(Report::count())->toBe(1);
});

it('never shows emails, dates of birth or who reported to anyone but the team', function () {
    $child = pgrChild();
    $mother = pgrAdult('Mariama Diallo');
    $father = pgrAdult('Ousmane Diallo');
    pgrLink($child, $mother);
    $fatherLink = pgrLink($child, $father);
    pgrSend($this, $child, $fatherLink, 'minor_safety', 'He frightens me')->assertSessionHasNoErrors();

    $dob = $child->playerProfile->date_of_birth->toDateString();
    foreach ([$child, $mother, $father] as $user) {
        // Only the viewer's own email (the signed-in account's menu); never another side's, nor the child's date of birth.
        $json = json_encode(pgrProps($this, $user));
        foreach ([$child, $mother, $father] as $other) {
            if ($other->isNot($user)) {
                expect($json)->not->toContain($other->email);
            }
        }
        if ($user->isNot($child)) {
            expect($json)->not->toContain($dob);
        }
    }
    // The mother is not told her child reported the father (no state, no report); the father sees only "on hold".
    expect(json_encode(pgrProps($this, $mother)))->not->toContain('He frightens me')->not->toContain('on_hold');
    expect(json_encode(pgrProps($this, $father, 'passport')))->not->toContain('He frightens me')->not->toContain('"reporter');
});

it('has every text of the section in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/85-protect-guardian-report.json')), true);
    $keys = array_values(array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//')));
    expect(count($keys))->toBeGreaterThan(15);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $locale = json_decode(file_get_contents("$dir/$lang.json"), true);
        foreach ($keys as $key) {
            expect($locale)->toHaveKey($key);
            expect(substr_count($locale[$key], '{child}'))->toBe(substr_count($spec[$key]['manual']['en'], '{child}'));
            expect(substr_count($locale[$key], '{name}'))->toBe(substr_count($spec[$key]['manual']['en'], '{name}'));
        }
    }
});

it('answers a report sent from a page opened before the link changed with a plain 404 the page turns into a translated line (B318)', function () {
    $child = pgrChild();
    $mother = pgrAdult('Mariama Diallo');
    $father = pgrAdult('Ousmane Diallo');
    $motherLink = pgrLink($child, $mother);
    $fatherLink = pgrLink($child, $father);

    // The mother's page lists the father's link; meanwhile the child reports the mother's own link (held at once).
    expect(collect(pgrProps($this, $mother)['guardianLinks'])->pluck('id')->all())->toBe([$fatherLink->id]);
    pgrSend($this, $child, $motherLink, 'minor_safety')->assertSessionHasNoErrors();
    $before = Report::count();

    // The open page sends its report: refused as for any id (nothing stored, the hold count unchanged), and the
    // reloaded list no longer offers the link.
    pgrSend($this, $mother, $fatherLink, 'minor_safety')->assertNotFound();
    expect(Report::count())->toBe($before)->and($fatherLink->fresh()->on_hold_at)->toBeNull()
        ->and(pgrProps($this, $mother)['guardianLinks'])->toBe([]);

    // The page catches that answer (404, or 403 once suspended) instead of Inertia's raw error page, says it in the
    // section (kept when the reloaded list is empty) and reloads the list.
    $page = file_get_contents(resource_path('js/pages/protect/index.tsx'));
    expect($page)->toContain("router.on('invalid'")->toContain('status !== 404 && status !== 403')->toContain('event.preventDefault()')
        ->toContain("router.reload({ only: ['guardianLinks', 'myReports'] })")->toContain("t('protect.guardian.gone')")
        ->toContain('guardianLinks.length > 0 || linkGone');
    $dir = base_path('../packages/shared/src/i18n/locales');
    $en = json_decode(file_get_contents("$dir/en.json"), true)['protect.guardian.gone'];
    foreach (['fr', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $text = json_decode(file_get_contents("$dir/$lang.json"), true)['protect.guardian.gone'] ?? '';
        expect($text)->not->toBe('')->not->toBe($en);
    }
    // Never says how the link changed (another parent must not learn that the child reported someone).
    expect(strtolower($en))->not->toContain('hold')->not->toContain('report sent');
});
