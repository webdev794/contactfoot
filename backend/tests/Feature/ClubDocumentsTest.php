<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\Offer;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Administration › Verifications (decisions.md 2026-12-29): the clubs' proof documents open from the page (by id, streamed
// from the private disk) for active admins and the club's own staff; the team decides per document (audit_log); the
// club's staff read each decision on My posted offers. Also the "Women's football" filter on Opportunities.

const PNG_1PX = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xff\xff?\x00\x05\xfe\x02\xfe\xa7\x35\x81\x84\x00\x00\x00\x00IEND\xaeB`\x82";

beforeEach(function () {
    Storage::fake('local');
});

/** A club waiting for verification, its owner and one document with its file on the private disk. */
function cdClub(array $doc = [], string|false|null $bytes = null): array
{
    $club = Club::factory()->create(['name' => 'Étoile Test FC']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $document = ClubDocument::create([
        'club_id' => $club->id, 'type' => 'federation_registration', 'file_path' => 'club-documents/test-'.uniqid().'.pdf',
        'original_name' => 'affiliation.pdf', 'uploaded_by' => $staff->id, ...$doc,
    ]);
    if ($bytes !== false) {
        Storage::disk('local')->put($document->file_path, $bytes ?? DemoSeeder::examplePdf('Example'));
    }

    return [$club, $staff, $document];
}

function cdAdminProps($test, User $admin): array
{
    $out = null;
    $test->actingAs($admin)->get(route('admin'))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
        $out = $p->toArray()['props'];
    });

    return $out;
}

function cdClubProps($test, User $user): array
{
    $out = null;
    $test->actingAs($user)->get(route('club_offers'))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
        $out = $p->toArray()['props'];
    });

    return $out;
}

it('streams a PDF inline to an active admin with its real type, nosniff, a clean name, and writes the audit log', function () {
    [, , $doc] = cdClub(['original_name' => "aff\u{202E}il\"iation/../x.pdf"]);
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin)->get(route('club_documents.open', $doc->id));
    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $disposition = $response->headers->get('Content-Disposition');
    expect($disposition)->toStartWith('inline;')
        ->and($disposition)->not->toContain('..')->not->toContain('/')->not->toContain("\u{202E}")->not->toContain('\\"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    expect(AuditLog::where('action', 'club_document.opened')->where('target_id', $doc->id)->where('actor_id', $admin->id)->count())->toBe(1);
});

it('lets the club\'s own active staff open their uploads, and nobody else', function () {
    [$club, $staff, $doc] = cdClub();
    $this->actingAs($staff)->get(route('club_documents.open', $doc->id))->assertOk();
    expect(AuditLog::where('action', 'club_document.opened')->where('actor_id', $staff->id)->value('meta'))->toBe(['by' => 'club']);

    // Another club's staff, a player (guardians are player accounts), a scout, an agent, a suspended admin, a suspended staff member: 404.
    [, $otherStaff] = cdClub();
    $suspendedStaff = User::factory()->club()->suspended()->create();
    $club->members()->attach($suspendedStaff->id, ['member_role' => 'staff']);
    foreach ([
        $otherStaff, User::factory()->create(), User::factory()->role('scout')->create(), User::factory()->role('agent')->create(),
        User::factory()->admin()->suspended()->create(), $suspendedStaff,
    ] as $user) {
        $this->actingAs($user)->get(route('club_documents.open', $doc->id))->assertNotFound();
    }
    auth()->logout();
    $this->get(route('club_documents.open', $doc->id))->assertRedirect(route('login'));
    expect(AuditLog::where('action', 'club_document.opened')->count())->toBe(1);
});

it('refuses wrong ids and paths from the request, and never opens a stored path outside the documents folder', function () {
    [, , $doc] = cdClub();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $this->get('/club-documents/999999')->assertNotFound();
    $this->get('/club-documents/abc')->assertNotFound();
    $this->get('/club-documents/'.$doc->id.'?path=../../.env')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get('/club-documents/..%2F..%2F.env')->assertNotFound();

    // A row whose stored path leaves club-documents/ (bad data) is treated as missing: nothing is read.
    Storage::disk('local')->put('secret.txt', 'secret');
    foreach (['secret.txt', 'club-documents/../secret.txt', '/etc/passwd', 'club-documents/sub/x.pdf', 'C:\\Windows\\win.ini', 'club-documents/'] as $path) {
        $doc->forceFill(['file_path' => $path])->save();
        $this->get(route('club_documents.open', $doc->id))->assertRedirect(route('admin').'#admin-club');
    }
    expect(AuditLog::where('action', 'club_document.opened')->count())->toBe(1);
});

it('sends the member back with a clear message when the file is missing, never a 500', function () {
    [, $staff, $doc] = cdClub([], false);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('club_documents.open', $doc->id))
        ->assertRedirect(route('admin').'#admin-club')->assertSessionHasErrors(['document' => 'club_documents.errors.missing']);
    $this->actingAs($staff)->get(route('club_documents.open', $doc->id))
        ->assertRedirect(route('club_offers'))->assertSessionHasErrors(['document' => 'club_documents.errors.missing']);
    expect(AuditLog::where('action', 'club_document.opened')->count())->toBe(0);

    $item = collect(cdAdminProps($this, $admin)['sections']['club']['waiting'])->firstWhere('id', $doc->club_id);
    expect($item['documents'][0])->toMatchArray(['id' => $doc->id, 'missing' => true, 'decision' => 'pending']);
});

it('refuses to accept a document whose file is not on the server, but still lets the admin refuse it and undo (B277)', function () {
    [, , $doc] = cdClub([], false);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $decide = fn (array $data) => $this->post(route('admin.club_documents.decide', $doc->id), $data);

    // A crafted request, or Accept from a page opened before the file went missing.
    $decide(['decision' => 'accept', 'state' => 'pending'])->assertSessionHasErrors(['decision' => 'club_documents.missing']);
    expect($doc->fresh()->decision)->toBe('pending')->and($doc->fresh()->reviewer_id)->toBeNull()
        ->and(AuditLog::where('action', 'club_document.approved')->exists())->toBeFalse();

    // A stored path outside the documents folder counts as missing too.
    [, , $outside] = cdClub(['file_path' => '../../.env'], false);
    $this->post(route('admin.club_documents.decide', $outside->id), ['decision' => 'accept', 'state' => 'pending'])
        ->assertSessionHasErrors(['decision' => 'club_documents.missing']);
    expect($outside->fresh()->decision)->toBe('pending');

    $decide(['decision' => 'refuse', 'state' => 'pending', 'reason' => 'File missing, please send it again'])->assertSessionHasNoErrors();
    expect($doc->fresh()->decision)->toBe('rejected');
    $decide(['decision' => 'undo', 'state' => 'rejected'])->assertSessionHasNoErrors();
    expect($doc->fresh()->decision)->toBe('pending');

    // Once the file is there again, Accept works.
    Storage::disk('local')->put($doc->file_path, DemoSeeder::examplePdf('Example'));
    $decide(['decision' => 'accept', 'state' => 'pending'])->assertSessionHasNoErrors();
    expect($doc->fresh()->decision)->toBe('approved');
});

it('shows images inline with the type read from the bytes, and anything else as a download', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    // A PNG sent with a .pdf name: shown as the image it is, named .png.
    [, , $png] = cdClub(['original_name' => 'scan.pdf'], PNG_1PX);
    $r = $this->get(route('club_documents.open', $png->id))->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($r->headers->get('Content-Disposition'))->toStartWith('inline;')->toContain('scan.png');

    // HTML (or SVG) named .pdf: never shown by the browser, a download of unknown type.
    foreach (['<html><script>alert(1)</script></html>', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'] as $bytes) {
        [, , $html] = cdClub(['original_name' => 'letter.pdf'], $bytes);
        $r = $this->get(route('club_documents.open', $html->id))->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($r->headers->get('Content-Disposition'))->toStartWith('attachment;');
    }

    // No usable name: document-<id>; an Arabic name keeps its UTF-8 form with an ASCII fallback.
    [, , $noName] = cdClub(['original_name' => "\u{200B}\u{202E}"]);
    expect($this->get(route('club_documents.open', $noName->id))->headers->get('Content-Disposition'))->toContain('document-'.$noName->id.'.pdf');
    [, , $arabic] = cdClub(['original_name' => 'شهادة.pdf']);
    expect($this->get(route('club_documents.open', $arabic->id))->headers->get('Content-Disposition'))->toContain("filename*=utf-8''");
});

it('decides per document through the model, with the audit log, a cleaned reason and the stale-page check', function () {
    [$club, , $doc] = cdClub();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $decide = fn (array $data) => $this->post(route('admin.club_documents.decide', $doc->id), $data);

    // A refusal needs a reason of 3 to 300 visible characters (cleaned like every typed text).
    $decide(['decision' => 'refuse', 'state' => 'pending', 'reason' => " \u{202E}\u{200B}ab "])->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $decide(['decision' => 'refuse', 'state' => 'pending', 'reason' => str_repeat('a', 301)])->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $decide(['decision' => 'maybe', 'state' => 'pending'])->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    expect($doc->fresh()->decision)->toBe('pending');

    $decide(['decision' => 'refuse', 'state' => 'pending', 'reason' => "Stamp\u{202E} unreadable,\nsend a clear scan"])->assertSessionHasNoErrors();
    $doc->refresh();
    expect($doc->decision)->toBe('rejected')->and($doc->decision_note)->toBe('Stamp unreadable, send a clear scan')
        ->and($doc->reviewer_id)->toBe($admin->id)->and($doc->decided_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'club_document.rejected')->where('target_id', $doc->id)->where('actor_id', $admin->id)->exists())->toBeTrue()
        // The reason is not copied into the audit log, and the club's own status does not change.
        ->and(AuditLog::where('action', 'club_document.rejected')->value('meta'))->toBeNull()
        ->and($club->fresh()->verification_status)->toBe('pending');

    // A page that still shows "pending": accept refused as changed meanwhile; accepting a decided document needs Undo first.
    $decide(['decision' => 'accept', 'state' => 'pending'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $decide(['decision' => 'accept', 'state' => 'rejected'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $decide(['decision' => 'undo', 'state' => 'pending'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $decide(['decision' => 'undo', 'state' => 'rejected'])->assertSessionHasNoErrors();
    $doc->refresh();
    expect($doc->decision)->toBe('pending')->and($doc->decision_note)->toBeNull()->and($doc->reviewer_id)->toBeNull()
        ->and(AuditLog::where('action', 'club_document.undone')->value('meta'))->toBe(['from' => 'rejected']);

    $decide(['decision' => 'accept', 'state' => 'pending', 'reason' => 'ignored'])->assertSessionHasNoErrors();
    expect($doc->fresh()->decision)->toBe('approved')->and($doc->fresh()->decision_note)->toBeNull()
        ->and($club->fresh()->verification_status)->toBe('pending');
});

it('lets only active admins decide on a document', function () {
    [, $staff, $doc] = cdClub();
    $this->actingAs($staff)->post(route('admin.club_documents.decide', $doc->id), ['decision' => 'accept', 'state' => 'pending'])->assertForbidden();
    $this->actingAs(User::factory()->admin()->suspended()->create())
        ->post(route('admin.club_documents.decide', $doc->id), ['decision' => 'accept', 'state' => 'pending'])->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())
        ->post(route('admin.club_documents.decide', 999999), ['decision' => 'accept', 'state' => 'pending'])->assertNotFound();
    expect($doc->fresh()->decision)->toBe('pending');
    expect(fn () => $doc->decide($staff, 'approved'))->toThrow(AuthorizationException::class);
    expect(fn () => $doc->decide(User::factory()->admin()->create(), 'rejected', 'no'))->toThrow(ValidationException::class);
});

it('shows each document, its decision and the reason to the club\'s staff, never who decided', function () {
    [$club, $staff, $doc] = cdClub();
    $admin = User::factory()->admin()->create(['name' => 'Secret Reviewer']);
    $doc->decide($admin, 'rejected', 'Stamp unreadable');
    ClubDocument::create(['club_id' => $club->id, 'type' => 'other', 'file_path' => 'club-documents/none.pdf', 'original_name' => 'b.pdf']);

    $props = cdClubProps($this, $staff);
    $docs = $props['clubs'][0]['documents'];
    expect($docs)->toHaveCount(2)
        ->and($docs[0])->toMatchArray(['id' => $doc->id, 'decision' => 'rejected', 'reason' => 'Stamp unreadable', 'missing' => false, 'can_open' => true])
        ->and($docs[1])->toMatchArray(['decision' => 'pending', 'reason' => null, 'missing' => true])
        ->and(json_encode($props))->not->toContain('Secret Reviewer')->not->toContain('club-documents/');

    // The admin page lists the same documents with the decision, who decided and when; never the stored path.
    $admin2 = User::factory()->admin()->create();
    $props = cdAdminProps($this, $admin2);
    $item = collect($props['sections']['club']['waiting'])->firstWhere('id', $club->id);
    expect($item['documents'][0])->toMatchArray(['id' => $doc->id, 'decision' => 'rejected', 'reason' => 'Stamp unreadable', 'decided_by' => 'Secret Reviewer'])
        ->and(json_encode($props))->not->toContain('club-documents/');

    // A suspended staff member sees the list but no Open link.
    $suspended = User::factory()->club()->suspended()->create();
    $club->members()->attach($suspended->id, ['member_role' => 'staff']);
    expect(cdClubProps($this, $suspended)['clubs'][0]['documents'][0]['can_open'])->toBeFalse();
});

it('gives the demo clubs\' documents an example PDF once, never over an existing file', function () {
    $this->seed(DemoSeeder::class);
    $disk = Storage::disk('local');
    $kribi = ClubDocument::where('file_path', 'club-documents/demo-etoile-kribi-fecafoot.pdf')->firstOrFail();
    expect($disk->exists($kribi->file_path))->toBeTrue()->and($kribi->storedFile())->not->toBeNull()
        ->and(ClubDocument::contentType($kribi->storedFile()))->toBe('application/pdf');
    $disk->put($kribi->file_path, 'kept');
    $this->seed(DemoSeeder::class);
    expect($disk->get($kribi->file_path))->toBe('kept')->and(ClubDocument::count())->toBe(2);
});

it('never writes the demo PDFs into the real storage when tests seed the demo (B278)', function () {
    // Every test runs on fake disks (tests/TestCase.php), not on storage/app/private.
    $real = storage_path('app/private/club-documents/demo-etoile-kribi-fecafoot.pdf');
    $before = is_file($real) ? filemtime($real) : null;
    expect(Storage::disk('local')->path('x'))->not->toStartWith(storage_path('app/private'))
        ->and(Storage::disk('public')->path('x'))->not->toStartWith(storage_path('app/public'));

    $this->seed(DemoSeeder::class);

    clearstatcache();
    expect(Storage::disk('local')->exists('club-documents/demo-etoile-kribi-fecafoot.pdf'))->toBeTrue()
        ->and(is_file($real) ? filemtime($real) : null)->toBe($before);
});

it('filters Opportunities by women\'s football, publicly visible offers only, and keeps the filter in the page links', function () {
    $club = Club::factory()->verified()->create();
    $womens = Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => true]);
    $mens = Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => false]);
    Offer::factory()->create(['club_id' => $club->id, 'is_womens' => true]); // draft
    $hidden = Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => true]);
    $hidden->hideBySystem('reported_asks_for_money');

    $props = function (array $query) {
        $out = null;
        $this->get(route('opportunities', $query))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

        return $out;
    };

    $all = $props([]);
    expect($all['options']['womens'])->toBe(1)->and(collect($all['offers'])->pluck('id')->all())->toContain($mens->id);
    $only = $props(['womens' => '1']);
    expect(collect($only['offers'])->pluck('id')->all())->toBe([$womens->id])
        ->and($only['total'])->toBe(1)->and((array) $only['filters'])->toBe(['womens' => true]);
    // Other values are ignored (an old or edited link keeps working), and the filter combines with the others.
    expect((array) $props(['womens' => 'yes'])['filters'])->toBe([])
        ->and($props(['womens' => '1', 'role' => 'coach'])['total'])->toBe(0);

    // With no listed women's offer the count is 0 (the page then shows the filter only while it is on).
    $womens->forceFill(['is_womens' => false])->save();
    expect($props(['womens' => '1'])['options']['womens'])->toBe(0);
});
