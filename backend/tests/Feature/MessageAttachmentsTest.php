<?php

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Services\MessageFiles;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

// Messages: attachments (decisions.md 2026-12-31 "Messages: attachments"): one photo (re-saved without hidden data, with
// a small preview) or PDF (kept as sent, only downloaded) per message, in a conversation the sender may write in; served
// only to those who may read the conversation (and the team for a reported one); photos only with a player under 18;
// "Copy my data" lists the files sent; erasing an account deletes its files.

function mafPlayer(int $age = 21, string $name = 'Awa Player'): User
{
    $user = PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user;
    $user->forceFill(['name' => $name])->save();

    return $user->fresh();
}

/** @return array{0: Club, 1: User} a verified club and its staff member */
function mafClub(string $name = 'FC Files'): array
{
    $club = Club::factory()->verified()->create(['name' => $name, 'country' => 'BE']);
    $staff = User::factory()->club()->create(['name' => $name.' Staff']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

/** JPEG bytes of a w × h picture, with an EXIF block (a camera name standing for hidden place and camera data) when asked. */
function mafJpeg(int $w = 800, int $h = 600, bool $exif = false): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, (int) imagecolorallocate($img, 30, 140, 60));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();
    if (! $exif) {
        return $jpeg;
    }
    // TIFF (little endian): IFD0 with Make (ASCII) and Orientation (SHORT, 1); data after the IFD.
    $make = "SECRETCAM-GPS-5.3364N\0";
    $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', 2)
        .pack('vvVV', 0x010F, 2, strlen($make), 38)
        .pack('vvVvv', 0x0112, 3, 1, 1, 0)
        .pack('V', 0).$make;
    $app1 = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\0\0".$tiff;
    $app0 = unpack('n', substr($jpeg, 4, 2))[1];

    return substr($jpeg, 0, 4 + $app0).$app1.substr($jpeg, 4 + $app0);
}

function mafPng(int $w = 1, int $h = 1): string
{
    $img = imagecreatetruecolor($w, $h);
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

/** A small PDF (its bytes start with "%PDF-"), padded to $size bytes when asked. */
function mafPdf(int $size = 0): string
{
    $pdf = DemoSeeder::examplePdf('Contract (test)');

    return $size > strlen($pdf) ? $pdf.str_repeat('%', $size - strlen($pdf)) : $pdf;
}

function mafFile(string $bytes, string $name): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $bytes);
}

function mafSend($test, User $by, Conversation $c, UploadedFile $file, ?string $body = null): TestResponse
{
    return $test->actingAs($by)->post(route('messages.files.store', $c), array_filter(['file' => $file, 'body' => $body], fn ($v) => $v !== null));
}

/** The paths stored under attachments/ on the (fake) private disk. */
function mafStored(): array
{
    return Storage::disk('local')->allFiles(MessageAttachment::FOLDER);
}

/** The case of a reported conversation on Administration › Reports, as $admin sees it. */
function mafReportCase($test, User $admin, Conversation $c): ?array
{
    $props = null;
    $test->actingAs($admin)->get(route('admin.reports'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$props) {
            $p->component('admin/reports');
            $props = $p->toArray()['props'];
        });

    return collect($props['cases'])->firstWhere('key', 'conversation-'.$c->id);
}

it('sends a photo with a caption: re-saved as a new JPEG without hidden data, with a small preview, shown to the other side', function () {
    $agent = User::factory()->role('agent')->create(['name' => 'Kofi Agent']);
    $player = mafPlayer();
    $c = Conversation::openDirect($agent, $player);
    $upload = mafJpeg(2000, 1500, exif: true);
    expect($upload)->toContain('Exif')->toContain('SECRETCAM');

    mafSend($this, $agent, $c, mafFile($upload, 'IMG_2026.jpg'), "  Our   pitch\r\n ")
        ->assertSessionHasNoErrors()->assertRedirect(route('messages', ['c' => $c->id]));

    $message = Message::sole();
    $a = $message->attachment;
    expect($message->body)->toBe('Our pitch')
        ->and($a->kind)->toBe('photo')->and($a->name)->toBe('IMG_2026.jpg')
        ->and([$a->width, $a->height])->toBe([1600, 1200])
        ->and($a->path)->toStartWith('attachments/'.$c->id.'/');
    $saved = Storage::disk('local')->get($a->path);
    expect($saved)->not->toContain('Exif')->not->toContain('SECRETCAM')->not->toBe($upload)
        ->and(getimagesizefromstring($saved)[2])->toBe(IMAGETYPE_JPEG)
        ->and(strlen($saved))->toBe($a->size);
    $preview = getimagesizefromstring(Storage::disk('local')->get($a->preview_path));
    expect([$preview[0], $preview[1]])->toBe([360, 270]);

    // The other side sees it (links through the checked route, never the stored place) and gets the bell.
    $file = msgProps($this, $player, ['c' => $c->id])['thread']['messages'][0]['file'];
    expect($file)->toMatchArray(['kind' => 'photo', 'width' => 1600, 'height' => 1200, 'size' => $a->size])
        ->and($file)->not->toHaveKey('path')
        ->and(json_encode($file, JSON_UNESCAPED_SLASHES))->not->toContain('attachments/')
        ->and($player->notifications()->count())->toBe(1);
    $full = $this->actingAs($player)->get($file['url'])->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($full->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($full->headers->get('Cache-Control'))->toContain('private');
    $small = $this->actingAs($player)->get($file['thumb'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect(filesize($small->getFile()->getPathname()))->toBeLessThan($a->size);
    // The sender too; the list says "photo" when the latest message has no text of its own.
    $this->actingAs($agent)->get($file['url'])->assertOk();
    mafSend($this, $player, $c, mafFile(mafJpeg(), 'reply.jpg'))->assertSessionHasNoErrors();
    expect(msgProps($this, $agent)['conversations'][0])->toMatchArray(['last' => '', 'last_file' => 'photo']);
});

it('accepts PNG, WebP and 1-pixel photos and PDF files; a PDF is kept as sent and only ever downloaded', function () {
    $agent = User::factory()->role('agent')->create();
    $player = mafPlayer();
    $c = Conversation::openDirect($agent, $player);

    mafSend($this, $agent, $c, mafFile(mafPng(1, 1), 'dot.png'))->assertSessionHasNoErrors();
    expect(MessageAttachment::latest('id')->first()->toArray())->toMatchArray(['kind' => 'photo', 'width' => 1, 'height' => 1]);
    if (function_exists('imagewebp') && in_array('image/webp', MessageFiles::photoMimes(), true)) {
        $img = imagecreatetruecolor(300, 200);
        ob_start();
        imagewebp($img, null, 80);
        mafSend($this, $agent, $c, mafFile((string) ob_get_clean(), 'pic.webp'))->assertSessionHasNoErrors();
        expect(MessageAttachment::latest('id')->first()->kind)->toBe('photo');
    }

    $pdf = mafPdf();
    mafSend($this, $player, $c, mafFile($pdf, "Contrat \u{202E}fdp.exe 2027.pdf"), 'Here is the offer')->assertSessionHasNoErrors();
    $a = MessageAttachment::latest('id')->first();
    expect($a->kind)->toBe('pdf')->and($a->name)->toBe('Contrat fdp.exe 2027.pdf')
        ->and(Storage::disk('local')->get($a->path))->toBe($pdf)->and($a->preview_path)->toBeNull();
    $response = $this->actingAs($agent)->get(route('messages.files.show', $a))->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->toContain('Contrat_fdp.exe_2027.pdf')->toContain("utf-8''Contrat%20fdp.exe%202027.pdf")
        ->and($response->headers->get('Content-Security-Policy'))->toContain('sandbox')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    // No preview of a PDF.
    $this->actingAs($agent)->get(route('messages.files.show', ['attachment' => $a->id, 'size' => 'small']))->assertNotFound();
    $shown = collect(msgProps($this, $agent, ['c' => $c->id])['thread']['messages'])->firstWhere('body', 'Here is the offer');
    expect($shown['file'])->toMatchArray(['kind' => 'pdf', 'name' => 'Contrat fdp.exe 2027.pdf', 'size' => strlen($pdf)]);
});

it('refuses other files by their bytes whatever their name, and files over their limit; nothing is kept', function () {
    $agent = User::factory()->role('agent')->create();
    $player = mafPlayer();
    $c = Conversation::openDirect($agent, $player);
    $gif = base64_decode('R0lGODlhAQABAAAAACw=');

    foreach ([
        ['Pay 50000 F now', 'contract.pdf'], ['just text', 'photo.jpg'], ['<html><script>alert(1)</script></html>', 'page.pdf'],
        [$gif, 'anim.gif'], ['MZ'.str_repeat("\0", 200), 'setup.pdf'],
    ] as [$bytes, $name]) {
        mafSend($this, $agent, $c, mafFile($bytes, $name))->assertSessionHasErrors(['file' => 'messages.errors.file_type']);
    }
    mafSend($this, $agent, $c, mafFile(mafPdf(5 * 1048576 + 1), 'big.pdf'))->assertSessionHasErrors(['file' => 'messages.errors.file_pdf_size']);
    mafSend($this, $agent, $c, mafFile(mafJpeg(200, 200).str_repeat("\0", 10 * 1048576), 'big.jpg'))
        ->assertSessionHasErrors(['file' => 'messages.errors.file_photo_size']);
    $this->actingAs($agent)->post(route('messages.files.store', $c), ['body' => 'No file'])->assertSessionHasErrors(['file' => 'messages.errors.file_required']);
    mafSend($this, $agent, $c, mafFile(mafPdf(), 'a.pdf'), str_repeat('a', Message::MAX_LENGTH + 1))->assertSessionHasErrors(['body' => 'messages.errors.body_invalid']);

    expect(Message::count())->toBe(0)->and(MessageAttachment::count())->toBe(0)->and(mafStored())->toBe([]);
    // At the limit: accepted.
    mafSend($this, $agent, $c, mafFile(mafPdf(5 * 1048576), 'five.pdf'))->assertSessionHasNoErrors();
    expect(MessageAttachment::sole()->size)->toBe(5 * 1048576);
});

it('lets only those who may read the conversation open a file; the team only for a reported one, each opening audited', function () {
    [$club, $staff] = mafClub();
    $minor = mafPlayer(15, 'Kofi Minor');
    $parent = User::factory()->create(['name' => 'Akosua Parent']);
    $link = Guardian::factory()->create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->id]);
    $c = Conversation::openWithClub($club, $minor, $staff);
    mafSend($this, $staff, $c, mafFile(mafJpeg(), 'pitch.jpg'), 'Our pitch')->assertSessionHasNoErrors();
    $a = MessageAttachment::sole();
    $url = route('messages.files.show', $a);
    $thumb = route('messages.files.show', ['attachment' => $a->id, 'size' => 'small']);
    auth()->logout();
    // Guests: 404 (the file's existence is not revealed).
    $this->get($url)->assertNotFound();
    $this->get($thumb)->assertNotFound();

    // Both sides and the parent whose link counts (their copy shows it too).
    $this->actingAs($minor)->get($url)->assertOk();
    $this->actingAs($minor)->get(route('messages.files.show', ['attachment' => $a->id, 'size' => 'big']))->assertNotFound();
    $this->actingAs($staff)->get($thumb)->assertOk();
    $this->actingAs($parent)->get($url)->assertOk();
    expect(msgProps($this, $parent, ['c' => $c->id])['thread']['messages'][0]['file']['url'])->toBe($url);
    // Strangers, other clubs' staff and the team without a report: 404.
    [, $otherStaff] = mafClub('FC Other');
    $admin = User::factory()->admin()->create();
    foreach ([mafPlayer(30, 'Sam Stranger'), $otherStaff, $admin] as $who) {
        $this->actingAs($who)->get($url)->assertNotFound();
    }

    // Reported: the team opens what was sent before the report (Administration › Reports), each full opening audited.
    $this->actingAs($minor)->post(route('messages.report', $c), ['type' => 'inappropriate_content'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->get($thumb)->assertOk();
    expect(AuditLog::where('action', 'message_file.opened')->count())->toBe(0);
    $this->actingAs($admin)->get($url)->assertOk();
    $audit = AuditLog::where('action', 'message_file.opened')->sole();
    expect($audit->actor_id)->toBe($admin->id)->and($audit->target_id)->toBe($a->id)
        ->and($audit->meta)->toEqual(['kind' => 'photo', 'conversation_id' => $c->id]);
    // Members opening it are not audited.
    $this->actingAs($staff)->get($url)->assertOk();
    expect(AuditLog::where('action', 'message_file.opened')->count())->toBe(1);
    // A file sent after the report is not part of it; a suspended admin sees nothing.
    $this->travel(5)->minutes();
    mafSend($this, $staff, $c, mafFile(mafJpeg(), 'later.jpg'))->assertSessionHasNoErrors();
    $this->actingAs($admin)->get(route('messages.files.show', MessageAttachment::latest('id')->first()))->assertNotFound();
    $admin->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($admin->fresh())->get($url)->assertNotFound();

    // The parent's link on hold: their copy is hidden, and so are its files.
    $link->forceFill(['on_hold_at' => now()])->save();
    $this->actingAs($parent)->get($url)->assertNotFound();
});

it('keeps PDF files away from players under 18: photos only, whoever sends them; the page offers photos only', function () {
    [$club, $staff] = mafClub();
    $minor = mafPlayer(15, 'Kofi Minor');
    $parent = User::factory()->create(['name' => 'Akosua Parent']);
    Guardian::factory()->create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->id]);
    $c = Conversation::openWithClub($club, $minor, $staff);
    $c->send($staff, 'Hello Kofi');

    foreach ([$staff, $minor, $parent] as $who) {
        mafSend($this, $who, $c, mafFile(mafPdf(), 'contract.pdf'))->assertSessionHasErrors(['file' => 'messages.errors.file_minor_pdf']);
        $attach = msgProps($this, $who, ['c' => $c->id])['thread']['attach'];
        expect($attach['pdf'])->toBeFalse()->and($attach['accept'])->not->toContain('pdf');
    }
    mafSend($this, $staff, $c, mafFile(mafJpeg(), 'pitch.jpg'))->assertSessionHasNoErrors();
    mafSend($this, $minor, $c, mafFile(mafJpeg(), 'me.jpg'))->assertSessionHasNoErrors();
    mafSend($this, $parent, $c, mafFile(mafJpeg(), 'us.jpg'))->assertSessionHasNoErrors();
    expect(MessageAttachment::pluck('kind')->all())->toBe(['photo', 'photo', 'photo'])
        ->and(Message::latest('id')->first()->by_guardian)->toBeTrue();

    // An adult's conversation offers PDF files; a PDF received before the date of birth was corrected to under 18 is
    // then held back from the player (the page says why), and from the address too.
    $adult = mafPlayer(19, 'Sam Adult');
    $c2 = Conversation::openWithClub($club, $adult, $staff);
    expect(msgProps($this, $adult, ['c' => $c2->id])['thread']['attach'])->toMatchArray(['pdf' => true, 'photoMb' => 10, 'pdfMb' => 5]);
    mafSend($this, $staff, $c2, mafFile(mafPdf(), 'contract.pdf'))->assertSessionHasNoErrors();
    $pdf = MessageAttachment::latest('id')->first();
    $adult->playerProfile->forceFill(['date_of_birth' => now()->subYears(16)->toDateString()])->save();
    $adult = $adult->fresh();
    expect(msgProps($this, $adult, ['c' => $c2->id])['thread']['messages'][0]['file'])->toEqual(['id' => $pdf->id, 'kind' => 'pdf', 'blocked' => true]);
    $this->actingAs($adult)->get(route('messages.files.show', $pdf))->assertNotFound();
    $this->actingAs($staff)->get(route('messages.files.show', $pdf))->assertOk();
});

it('refuses files where messages are refused: blocked, the club through an offer held for a money report (B117), strangers', function () {
    [$club, $staff] = mafClub();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker']);
    $player = mafPlayer();
    $application = Application::submit($player, $offer);
    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])->assertSessionHasNoErrors();
    $c = Conversation::sole();

    // Reported for money: hidden, the club's files are refused as its messages are; the player still sends.
    Report::create(['reporter_id' => mafPlayer(25, 'Ama Reporter')->id, 'type' => 'asks_for_money', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id]);
    expect(Conversation::contextHeldForMoney($application->fresh()))->toBeTrue();
    mafSend($this, $staff, $c, mafFile(mafJpeg(), 'pitch.jpg'))->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    expect(msgProps($this, $staff, ['c' => $c->id])['thread']['attach'])->toBeNull();
    mafSend($this, $player, $c, mafFile(mafPdf(), 'receipt.pdf'))->assertSessionHasNoErrors();

    // Blocked: nobody sends files.
    $this->actingAs($player)->post(route('messages.block', $c))->assertRedirect();
    mafSend($this, $player, $c, mafFile(mafJpeg(), 'again.jpg'))->assertSessionHasErrors(['message' => 'messages.errors.blocked']);
    // Not part of it: 404, nothing stored.
    mafSend($this, mafPlayer(30, 'Sam Stranger'), $c, mafFile(mafJpeg(), 'x.jpg'))->assertNotFound();
    expect(MessageAttachment::count())->toBe(1)->and(count(mafStored()))->toBe(1);
});

it('limits files to 20 a minute per account (message-attachments)', function () {
    $agent = User::factory()->role('agent')->create();
    $c = Conversation::openDirect($agent, mafPlayer());
    for ($i = 0; $i < 20; $i++) {
        mafSend($this, $agent, $c, mafFile(mafPdf(), "f$i.pdf"))->assertSessionHasNoErrors();
    }
    mafSend($this, $agent, $c, mafFile(mafPdf(), 'one-more.pdf'))->assertTooManyRequests();
    expect(MessageAttachment::count())->toBe(20);
});

it('lists the files sent in "Copy my data" without where they are stored; erasing the account deletes them', function () {
    $agent = User::factory()->role('agent')->create(['name' => 'Kofi Agent']);
    $player = mafPlayer();
    $c = Conversation::openDirect($agent, $player);
    mafSend($this, $agent, $c, mafFile(mafPdf(), 'offer.pdf'), 'The offer')->assertSessionHasNoErrors();
    mafSend($this, $agent, $c, mafFile(mafJpeg(), 'pitch.jpg'))->assertSessionHasNoErrors();
    mafSend($this, $player, $c, mafFile(mafJpeg(), 'me.jpg'))->assertSessionHasNoErrors();
    expect(count(mafStored()))->toBe(5); // two photos with their previews, one PDF

    $export = $this->actingAs($agent)->getJson(route('account.export'))->assertOk();
    expect($export->json('message_files_sent'))->toHaveCount(2)
        ->and($export->json('message_files_sent.0'))->toMatchArray(['conversation_id' => $c->id, 'kind' => 'pdf', 'name' => 'offer.pdf', 'size' => strlen(mafPdf()), 'deleted' => false])
        ->and($export->json('message_files_sent.0.sent_at'))->not->toBeNull()
        ->and($export->json('message_files_sent.1'))->toMatchArray(['kind' => 'photo', 'name' => 'pitch.jpg'])
        ->and($export->json('conversations.0.messages.2.file'))->toMatchArray(['kind' => 'photo', 'name' => 'me.jpg'])
        ->and($export->getContent())->not->toContain('attachments/')->not->toContain('preview_path');

    // Erased: the agent's files go, the messages stay for the player ("Deleted user", "File deleted").
    $agent->delete();
    expect(count(mafStored()))->toBe(2)
        ->and(MessageAttachment::whereNotNull('removed_at')->count())->toBe(2)
        ->and(MessageAttachment::whereNotNull('removed_at')->where(fn ($q) => $q->whereNotNull('name')->orWhereNotNull('path'))->count())->toBe(0);
    $messages = msgProps($this, $player, ['c' => $c->id])['thread']['messages'];
    expect($messages[0])->toMatchArray(['author' => null, 'body' => 'The offer'])
        ->and($messages[0]['file'])->toMatchArray(['kind' => 'pdf', 'removed' => true])
        ->and($messages[2]['file']['kind'])->toBe('photo')->and($messages[2]['file'])->not->toHaveKey('removed');
    $this->actingAs($player)->get(route('messages.files.show', MessageAttachment::orderBy('id')->first()))->assertNotFound();

    // Nobody left: the conversation goes with every file.
    $player->delete();
    expect(Conversation::count())->toBe(0)->and(MessageAttachment::count())->toBe(0)->and(mafStored())->toBe([]);
});

it('deletes a message\'s file with the message', function () {
    $agent = User::factory()->role('agent')->create();
    $c = Conversation::openDirect($agent, mafPlayer());
    mafSend($this, $agent, $c, mafFile(mafJpeg(), 'pitch.jpg'))->assertSessionHasNoErrors();
    expect(mafStored())->toHaveCount(2);
    Message::sole()->delete();
    expect(MessageAttachment::count())->toBe(0)->and(mafStored())->toBe([]);
});

it('shows a reported conversation\'s files to the team on Administration › Reports', function () {
    [$club, $staff] = mafClub();
    $player = mafPlayer();
    $c = Conversation::openWithClub($club, $player, $staff);
    mafSend($this, $staff, $c, mafFile(mafPdf(), 'fees.pdf'), 'Pay the fee')->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('messages.report', $c), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    $admin = User::factory()->admin()->create();

    $a = MessageAttachment::sole();
    $shown = mafReportCase($this, $admin, $c)['about']['messages'][0];
    expect($shown)->toMatchArray(['text' => 'Pay the fee'])
        ->and($shown['file'])->toMatchArray(['kind' => 'pdf', 'name' => 'fees.pdf', 'url' => route('messages.files.show', $a)])
        ->and($shown['file'])->not->toHaveKey('path');
    $this->actingAs($admin)->get($shown['file']['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(AuditLog::where('action', 'message_file.opened')->count())->toBe(1);
});

it('seeds one drawn demo photo in Awa Diallo\'s conversation with FC Rivière-Nord, once', function () {
    $this->seed(DemoSeeder::class);
    $a = MessageAttachment::sole();
    $message = $a->message;
    expect($a->kind)->toBe('photo')->and($message->user->email)->toBe('club@example.com')
        ->and($message->body)->toBe('Our training ground for the trial (example photo).')
        ->and($message->conversation->participants()->where('role', 'person')->first()->user->email)->toBe('awa.diallo@example.com')
        ->and(Storage::disk('local')->exists($a->path))->toBeTrue()
        ->and(Storage::disk('local')->exists($a->preview_path))->toBeTrue()
        ->and(AuditLog::where('action', DemoSeeder::MESSAGE_ATTACHMENT_SEEDED_ACTION)->count())->toBe(1);

    $this->seed(DemoSeeder::class);
    expect(MessageAttachment::count())->toBe(1);
});

it('has every attachment text in the 8 languages, with the same {placeholders} as English, and every key the code uses', function () {
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/91-message-attachments.json')), true, flags: JSON_THROW_ON_ERROR);
    $keys = array_values(array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//')));
    expect($keys)->not->toBeEmpty();
    $locales = [];
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $locales[$lang] = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/{$lang}.json")), true, flags: JSON_THROW_ON_ERROR);
    }
    $placeholders = function (string $text): array {
        preg_match_all('/\{(\w+)\}/', $text, $m);
        $names = array_values(array_unique($m[1]));
        sort($names);

        return $names;
    };
    foreach ($locales as $lang => $locale) {
        foreach ($keys as $key) {
            expect($locale[$key] ?? '')->not->toBe('', "{$lang}: {$key}")
                ->and($placeholders($locale[$key] ?? ''))->toBe($placeholders($locales['en'][$key]), "{$lang}: {$key}");
        }
    }
    // German says "Sie" (decisions.md 2026-12-31).
    foreach ($keys as $key) {
        expect(preg_match('/\b(du|dich|dir|dein\w*)\b/iu', $locales['de'][$key]))->toBe(0, "de: {$key}");
    }
    // Every text key the server and the pages give for attachments exists.
    $code = implode("\n", array_map('file_get_contents', [
        app_path('Services/MessageFiles.php'), app_path('Models/Conversation.php'), app_path('Http/Controllers/MessageAttachmentsController.php'),
        resource_path('js/pages/messages/index.tsx'), resource_path('js/components/messages/message-file.tsx'), resource_path('js/pages/admin/reports.tsx'),
    ]));
    // (Not "messages.errors.file_*" of a comment.)
    preg_match_all("/messages\\.(?:errors|attach)\\.[a-z_]+(?![a-z_*])|fail\\('([a-z_]+)'\\)|'(file_[a-z_]+)'/", $code, $m, PREG_SET_ORDER);
    $used = collect($m)->map(fn ($match) => ($match[2] ?? '') !== '' ? 'messages.errors.'.$match[2]
        : (($match[1] ?? '') !== '' ? 'messages.errors.'.$match[1] : $match[0]))->unique()->values();
    expect($used->count())->toBeGreaterThan(10);
    foreach ($used as $key) {
        expect($locales['en'])->toHaveKey($key);
    }
});
