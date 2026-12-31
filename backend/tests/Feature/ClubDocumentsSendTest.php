<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\User;
use App\Services\AdminChecks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// My posted offers › Verification documents (decisions.md 2026-12-31): a club's active staff send a new proof document
// (also a first one) while the club is not verified; PDF / JPG / PNG up to 5 MB, real type read from the bytes, kept on
// the private disk; it waits for the team on Administration › Verifications; a refused club waits again.

beforeEach(function () {
    Storage::fake('local');
});

/** A club (waiting unless $state says otherwise) and one active staff member. */
function cdsClub(array $club = []): array
{
    $c = Club::factory()->create(['name' => 'Union Sportive Test', ...$club]);
    $staff = User::factory()->club()->create();
    $c->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$c, $staff];
}

function cdsPdf(string $name = 'affiliation.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n");
}

function cdsSend($test, User $user, Club $club, array $data)
{
    return $test->actingAs($user)->post(route('club_documents.store', $club->id), $data);
}

function cdsProps($test, User $user, string $route): array
{
    $out = null;
    $test->actingAs($user)->get(route($route))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
        $out = $p->toArray()['props'];
    });

    return $out;
}

it('lets a waiting club\'s staff send a document: kept privately, waiting, audited, and on the team\'s queue', function () {
    [$club, $staff] = cdsClub();
    $admin = User::factory()->admin()->create();

    cdsSend($this, $staff, $club, ['type' => 'federation_registration', 'file' => cdsPdf("af\u{202E}fil.pdf")])
        ->assertRedirect()->assertSessionHasNoErrors();

    $doc = ClubDocument::sole();
    expect($doc->club_id)->toBe($club->id)
        ->and($doc->type)->toBe('federation_registration')
        ->and($doc->decision)->toBe('pending')
        ->and($doc->uploaded_by)->toBe($staff->id)
        ->and($doc->original_name)->toBe('affil.pdf')
        // A random name on the private disk, never the name it was sent with; nothing on the public disk.
        ->and($doc->file_path)->toMatch('#^club-documents/[A-Za-z0-9]{40}\.pdf$#')
        ->and($doc->storedFile())->not->toBeNull();
    Storage::disk('local')->assertExists($doc->file_path);
    expect(Storage::disk('public')->allFiles())->toBe([]);
    expect(AuditLog::where('action', 'club_document.sent')->where('actor_id', $staff->id)->where('target_id', $doc->id)->value('meta'))
        ->toBe(['type' => 'federation_registration', 'club_waiting_again' => false]);
    expect($club->fresh()->verification_status)->toBe('pending');

    // The team sees it on Administration › Verifications (waiting club, document "not checked yet"), never its path.
    $props = cdsProps($this, $admin, 'admin');
    $item = collect($props['sections']['club']['waiting'])->firstWhere('id', $club->id);
    expect($item['documents'])->toHaveCount(1)
        ->and($item['documents'][0])->toMatchArray(['id' => $doc->id, 'type' => 'federation_registration', 'decision' => 'pending', 'missing' => false])
        ->and(json_encode($props))->not->toContain('club-documents/');

    // The staff member sees it on My posted offers and can still send (not verified).
    $clubProps = cdsProps($this, $staff, 'club_offers');
    expect($clubProps['clubs'][0]['documents'][0])->toMatchArray(['id' => $doc->id, 'decision' => 'pending', 'can_open' => true])
        ->and($clubProps['clubs'][0]['can_send'])->toBeTrue()
        ->and($clubProps['options']['documentTypes'])->toBe(['federation_registration', 'company_registration', 'official_letter', 'other'])
        ->and($clubProps['options']['maxDocumentKb'])->toBe(5120);
});

it('lets the admin open the sent file (audited) and the club\'s staff too, but not other clubs', function () {
    [$club, $staff] = cdsClub();
    [, $otherStaff] = cdsClub(['name' => 'Autre Club']);
    $admin = User::factory()->admin()->create();
    cdsSend($this, $staff, $club, ['type' => 'official_letter', 'file' => UploadedFile::fake()->image('letter.png', 40, 30)])
        ->assertSessionHasNoErrors();
    $doc = ClubDocument::sole();
    expect($doc->file_path)->toEndWith('.png');

    $this->actingAs($admin)->get(route('club_documents.open', $doc->id))->assertOk()
        ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(AuditLog::where('action', 'club_document.opened')->where('actor_id', $admin->id)->value('meta'))->toBe(['by' => 'admin']);
    $this->actingAs($staff)->get(route('club_documents.open', $doc->id))->assertOk();
    $this->actingAs($otherStaff)->get(route('club_documents.open', $doc->id))->assertNotFound();
});

it('puts a refused club back on the waiting list, keeps the refused document, and shows the team the earlier refusal', function () {
    [$club, $staff] = cdsClub();
    $admin = User::factory()->admin()->create(['name' => 'Team Reviewer']);
    $old = ClubDocument::create(['club_id' => $club->id, 'type' => 'other', 'file_path' => 'club-documents/old.pdf', 'original_name' => 'old.pdf']);
    $old->decide($admin, 'rejected', 'Stamp unreadable');
    AdminChecks::decide($admin, 'club', $club, 'refuse', 'No federation proof', 'waiting', AdminChecks::version('club', $club));
    expect($club->fresh()->verification_status)->toBe('rejected');
    expect(cdsProps($this, $staff, 'club_offers')['clubs'][0])->toMatchArray(['verification' => 'rejected', 'can_send' => true]);

    cdsSend($this, $staff, $club, ['type' => 'federation_registration', 'file' => cdsPdf()])->assertSessionHasNoErrors();

    expect($club->fresh()->verification_status)->toBe('pending')
        ->and($old->fresh()->decision)->toBe('rejected')
        ->and($old->fresh()->decision_note)->toBe('Stamp unreadable')
        ->and(ClubDocument::where('club_id', $club->id)->count())->toBe(2);
    expect(AuditLog::where('action', 'club.pending_again')->where('actor_id', $staff->id)->where('target_id', $club->id)->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'club_document.sent')->value('meta'))->toMatchArray(['club_waiting_again' => true]);

    $item = collect(cdsProps($this, $admin, 'admin')['sections']['club']['waiting'])->firstWhere('id', $club->id);
    expect($item)->not->toBeNull()
        ->and($item['state'])->toBe('waiting')
        ->and($item['decision'])->toMatchArray(['decision' => 'resent', 'by' => 'Team Reviewer', 'reason' => 'No federation proof'])
        ->and(collect($item['documents'])->pluck('decision')->all())->toBe(['rejected', 'pending']);

    // The club's staff now read "waiting" (no refusal note); the team decides again as usual.
    expect(cdsProps($this, $staff, 'club_offers')['clubs'][0])->toMatchArray(['verification' => 'pending', 'refused_reason' => null]);
    AdminChecks::decide($admin, 'club', $club->fresh(), 'verify', null, 'waiting', AdminChecks::version('club', $club));
    expect($club->fresh()->isVerified())->toBeTrue();
});

it('refuses a file that is not a real PDF, JPG or PNG, and stores nothing', function (string $name, string $bytes) {
    [$club, $staff] = cdsClub();
    cdsSend($this, $staff, $club, ['type' => 'other', 'file' => UploadedFile::fake()->createWithContent($name, $bytes)])
        ->assertSessionHasErrors(['file' => 'diplomas.errors.document_type']);
    expect(ClubDocument::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'text named .pdf' => ['fake.pdf', 'just some text'],
    'HTML named .png' => ['page.png', '<html><script>alert(1)</script></html>'],
    'SVG' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'GIF' => ['anim.gif', "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;"],
]);

it('refuses a file over 5 MB, a missing file and a missing or unknown type', function () {
    [$club, $staff] = cdsClub();
    cdsSend($this, $staff, $club, ['type' => 'other', 'file' => UploadedFile::fake()->create('big.pdf', ClubDocument::MAX_KB + 1, 'application/pdf')])
        ->assertSessionHasErrors(['file' => 'diplomas.errors.document_size']);
    cdsSend($this, $staff, $club, ['type' => 'other'])->assertSessionHasErrors(['file' => 'club_documents.errors.file']);
    cdsSend($this, $staff, $club, ['file' => cdsPdf()])->assertSessionHasErrors(['type' => 'club_documents.errors.type']);
    cdsSend($this, $staff, $club, ['type' => 'passport', 'file' => cdsPdf()])->assertSessionHasErrors(['type' => 'club_documents.errors.type']);
    expect(ClubDocument::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses everyone but the club\'s active staff (403), and guests sign in', function () {
    [$club, $staff] = cdsClub();
    [, $otherStaff] = cdsClub(['name' => 'Autre Club']);
    $suspended = User::factory()->club()->suspended()->create();
    $club->members()->attach($suspended->id, ['member_role' => 'staff']);
    $player = User::factory()->create(['role' => 'player']);
    $admin = User::factory()->admin()->create();
    $data = fn () => ['type' => 'other', 'file' => cdsPdf()];

    foreach ([$otherStaff, $suspended, $player, $admin] as $user) {
        cdsSend($this, $user, $club, $data())->assertForbidden();
    }
    auth()->logout();
    $this->post(route('club_documents.store', $club->id), $data())->assertRedirect(route('login'));
    $this->actingAs($staff)->post(route('club_documents.store', 999999), $data())->assertNotFound();
    expect(ClubDocument::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    // The page offers no form to a suspended member.
    expect(cdsProps($this, $suspended, 'club_offers')['clubs'][0]['can_send'])->toBeFalse();
});

it('needs no document from a verified club, and stops at the most documents per club', function () {
    [$verified, $staff] = cdsClub(['verification_status' => 'verified']);
    expect(cdsProps($this, $staff, 'club_offers')['clubs'][0]['can_send'])->toBeFalse();
    cdsSend($this, $staff, $verified, ['type' => 'other', 'file' => cdsPdf()])
        ->assertSessionHasErrors(['send' => 'club_documents.errors.verified']);
    // B316: the page that follows has no form for that club any more, so the message shows above the documents.
    $this->actingAs($staff)->from(route('club_offers'))->followingRedirects()
        ->post(route('club_documents.store', $verified->id), ['type' => 'other', 'file' => cdsPdf()])
        ->assertInertia(fn (Assert $p) => $p->where('errors.send', 'club_documents.errors.verified')->where('clubs.0.can_send', false));
    expect(file_get_contents(resource_path('js/pages/club-offers/index.tsx')))
        ->toContain("const lateError = sendError && (sendError === 'club_documents.errors.verified' || !clubs.some((c) => c.can_send)) ? sendError : undefined;")
        ->toContain('{t(lateError)}')
        // B316 re-test: the form above it goes and the page keeps its scroll, so it is scrolled into view (phones).
        ->toContain('useScrollIntoView(lateRef, !!lateError)')->toContain('<p ref={lateRef} role="alert"');

    [$club, $staff2] = cdsClub(['name' => 'Full Club']);
    for ($i = 0; $i < ClubDocument::MAX; $i++) {
        ClubDocument::create(['club_id' => $club->id, 'type' => 'other', 'file_path' => "club-documents/f$i.pdf"]);
    }
    cdsSend($this, $staff2, $club, ['type' => 'other', 'file' => cdsPdf()])
        ->assertSessionHasErrors(['send' => 'club_documents.errors.too_many']);
    expect(ClubDocument::count())->toBe(ClubDocument::MAX)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(AuditLog::where('action', 'club_document.sent')->count())->toBe(0);
});

it('has its own limiter: 5 sends a minute', function () {
    [$club, $staff] = cdsClub();
    for ($i = 0; $i < 5; $i++) {
        cdsSend($this, $staff, $club, ['type' => 'other'])->assertSessionHasErrors('file');
    }
    cdsSend($this, $staff, $club, ['type' => 'other', 'file' => cdsPdf()])->assertStatus(429);
    expect(ClubDocument::count())->toBe(0);
    // Opening documents keeps its own counter.
    $doc = ClubDocument::create(['club_id' => $club->id, 'type' => 'other', 'file_path' => 'club-documents/x.pdf']);
    Storage::disk('local')->put($doc->file_path, "%PDF-1.4\n%%EOF\n");
    $this->actingAs($staff)->get(route('club_documents.open', $doc->id))->assertOk();
});

it('has the form\'s texts in all 8 languages, and the temporary "will come later" text is gone', function () {
    $keys = ['club_documents.none', 'club_documents.send.first_title', 'club_documents.send.title', 'club_documents.send.intro',
        'club_documents.send.intro_refused', 'club_documents.send.type', 'club_documents.send.choose_type', 'club_documents.send.file',
        'club_documents.send.submit', 'club_documents.send.sent', 'club_documents.errors.type', 'club_documents.errors.file',
        'club_documents.errors.verified', 'club_documents.errors.too_many', 'admin.verify.resent', 'admin.verify.resent_by',
        'diplomas.errors.document_type', 'diplomas.errors.document_size', 'diplomas.errors.document_save'];
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $locale) {
        $texts = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$locale.json")), true);
        foreach ($keys as $key) {
            expect($texts[$key] ?? '')->not->toBe('', "$locale $key");
        }
        expect($texts)->not->toHaveKey('club_documents.resend')
            ->and($texts['club_documents.send.intro'])->toContain('{club}')
            ->and($texts['club_documents.send.file'])->toContain('{mb}')
            ->and($texts['admin.verify.resent_by'])->toContain('{name}')->toContain('{date}');
    }
});
