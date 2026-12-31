<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\Video\VideoStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Messages: attachments (decisions.md 2026-12-31 "Messages: attachments"). One file per message, sent by a member in a
 * conversation they may already write in (Conversation::sendBlockReason: blocked, B50 minors, B117 money holds…):
 * - a photo: JPEG, PNG or WebP by its bytes, at least 1 px, up to config('message_files.photo_max_mb'); never kept as
 *   sent: ProfilePhoto::reencode decodes it with the profile photo's safety checks and saves only its pixels as a new
 *   JPEG (longest side message_files.max_side, no EXIF / GPS / camera data), plus a small preview shown first;
 * - a PDF: by its bytes ("%PDF-" and finfo), up to message_files.pdf_max_mb; kept as sent, never opened, run or
 *   previewed by the server, served only as a download (MessageAttachmentsController::show);
 * - nothing else. No PDF in a conversation with a player under 18 (Conversation::fileBlockReason).
 * Files go to the private disk under attachments/{conversation}/ with random names; one upload at a time per account.
 * Errors are translation keys on "file" (messages.errors.file_*, and the photo's passport.photo.errors.*) or "message"
 * (messages.errors.*, the conversation's own refusals).
 */
class MessageFiles
{
    public function __construct(private ProfilePhoto $photos) {}

    /** Photo upload limit in bytes: the site's own and PHP's, whichever is lower. */
    public static function photoMaxBytes(): int
    {
        return self::limit((int) config('message_files.photo_max_mb', 10));
    }

    /** PDF upload limit in bytes: the site's own and PHP's, whichever is lower. */
    public static function pdfMaxBytes(): int
    {
        return self::limit((int) config('message_files.pdf_max_mb', 5));
    }

    private static function limit(int $mb): int
    {
        $own = max(1, $mb) * 1048576;
        $php = VideoStorage::phpUploadLimit();

        return $php === null ? $own : min($own, $php);
    }

    /** The photo types this server can re-save (WebP is left out when GD can't read it). */
    public static function photoMimes(): array
    {
        return ProfilePhoto::supportedMimes();
    }

    /**
     * What the page needs for its attach button in a conversation $viewer may write in: the types offered by the file
     * picker, whether PDF files may be sent here, and the limits in MB (for the page's own checks before uploading).
     *
     * @return array<string, mixed>
     */
    public static function options(Conversation $conversation, User $viewer): array
    {
        $pdf = $conversation->allowsPdf($viewer);

        return [
            'pdf' => $pdf,
            'photoTypes' => self::photoMimes(),
            'accept' => implode(',', [...self::photoMimes(), ...($pdf ? ['application/pdf', '.pdf'] : [])]),
            'photoMb' => round(self::photoMaxBytes() / 1048576, 1),
            'pdfMb' => round(self::pdfMaxBytes() / 1048576, 1),
            'photoBytes' => self::photoMaxBytes(),
            'pdfBytes' => self::pdfMaxBytes(),
        ];
    }

    /** The upload's kind read from its bytes, never its name: photo, pdf, or null (anything else). */
    public static function kindOf(UploadedFile $file): ?string
    {
        $path = $file->isValid() ? $file->getRealPath() : false;
        if (! $path) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $mime = is_string($mime) ? strtolower($mime) : '';
        if (in_array($mime, (array) config('photos.mimes'), true)) {
            return MessageAttachment::PHOTO;
        }
        if ($mime === 'application/pdf' && file_get_contents($path, false, null, 0, 5) === '%PDF-') {
            return MessageAttachment::PDF;
        }

        return null;
    }

    /**
     * $by sends $file (with an optional caption) in $conversation: checked, stored, then written through
     * Conversation::send() (the bell rings as for any message). A failed step leaves no file behind.
     *
     * @throws ValidationException
     */
    public function send(Conversation $conversation, User $by, UploadedFile $file, ?string $caption): Message
    {
        $kind = self::kindOf($file);
        if ($kind === null) {
            throw self::fail('file_type');
        }
        $size = (int) $file->getSize();
        if ($kind === MessageAttachment::PHOTO && $size > self::photoMaxBytes()) {
            throw self::fail('file_photo_size');
        }
        if ($kind === MessageAttachment::PDF && $size > self::pdfMaxBytes()) {
            throw self::fail('file_pdf_size');
        }
        $conversation->load('participants.user', 'club');
        if ($reason = $conversation->sendBlockReason($by)) {
            throw ValidationException::withMessages(['message' => 'messages.errors.'.$reason]);
        }
        if ($reason = $conversation->fileBlockReason($by, $kind)) {
            throw self::fail($reason);
        }

        // One upload at a time per account (a photo is decoded and saved again by the server).
        $lock = Cache::lock('message-file-user:'.$by->id, max(30, (int) config('photos.lock_seconds', 90)));
        if (! $lock->get()) {
            throw self::fail('file_busy');
        }
        $written = [];
        try {
            $attachment = $kind === MessageAttachment::PHOTO
                ? $this->storePhoto($conversation, $file, $written)
                : $this->storePdf($conversation, $file, $written);
            $attachment->name = self::cleanName($file->getClientOriginalName());

            return $conversation->send($by, $caption ?? '', $attachment);
        } catch (\Throwable $e) {
            // Nothing saved: no file left behind on the server.
            if ($written !== []) {
                Storage::disk('local')->delete($written);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /** @param list<string> $written paths written so far (removed by the caller when a later step fails) */
    private function storePhoto(Conversation $conversation, UploadedFile $file, array &$written): MessageAttachment
    {
        try {
            $jpeg = $this->photos->reencode($file, 1, max(1, (int) config('message_files.max_side', 1600)));
        } catch (ValidationException $e) {
            // The profile photo's own refusals (unreadable, too many pixels, busy…), shown under the attach button.
            throw ValidationException::withMessages(['file' => $e->errors()['photo'][0] ?? 'messages.errors.file_type']);
        }
        $info = @getimagesizefromstring($jpeg);
        $path = self::write($conversation, $jpeg, 'jpg', $written);
        $preview = self::previewJpeg($jpeg);
        $previewPath = null;
        if ($preview !== null) {
            try {
                $previewPath = self::write($conversation, $preview, 'jpg', $written, ProfilePhoto::smallPath($path));
            } catch (ValidationException) {
                $previewPath = null; // the conversation shows the photo itself instead
            }
        }

        $attachment = new MessageAttachment;
        $attachment->forceFill([
            'kind' => MessageAttachment::PHOTO,
            'size' => strlen($jpeg),
            'path' => $path,
            'preview_path' => $previewPath,
            'width' => $info !== false ? (int) $info[0] : null,
            'height' => $info !== false ? (int) $info[1] : null,
        ]);

        return $attachment;
    }

    /** @param list<string> $written */
    private function storePdf(Conversation $conversation, UploadedFile $file, array &$written): MessageAttachment
    {
        $bytes = file_get_contents((string) $file->getRealPath());
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF-')) {
            throw self::fail('file_type');
        }
        $path = self::write($conversation, $bytes, 'pdf', $written);

        $attachment = new MessageAttachment;
        $attachment->forceFill(['kind' => MessageAttachment::PDF, 'size' => strlen($bytes), 'path' => $path]);

        return $attachment;
    }

    /**
     * Writes $bytes on the private disk under attachments/{conversation}/ (a random name, or $path) and checks the write
     * (the private disk does not throw: B283). @param list<string> $written
     */
    private static function write(Conversation $conversation, string $bytes, string $extension, array &$written, ?string $path = null): string
    {
        $disk = Storage::disk('local');
        $path ??= MessageAttachment::FOLDER.'/'.$conversation->id.'/'.Str::random(40).'.'.$extension;
        try {
            $ok = $disk->put($path, $bytes) === true && $disk->size($path) === strlen($bytes);
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }
        if (! $ok) {
            try {
                $disk->delete($path);
            } catch (\Throwable) {
                // nothing more to clean
            }

            throw self::fail('file_not_saved');
        }
        $written[] = $path;

        return $path;
    }

    /**
     * The preview shown first in the conversation, made from OUR stored JPEG (never from an upload): its longest side
     * message_files.preview_side px, never enlarged. Null when the bytes are not such a JPEG or GD can't.
     */
    public static function previewJpeg(string $jpeg): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }
        $info = @getimagesizefromstring($jpeg);
        if ($info === false || ($info[2] ?? null) !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1
            || max($info[0], $info[1]) > max(1, (int) config('message_files.max_side', 1600))) {
            return null;
        }
        [$w, $h] = $info;
        $scale = min(1, max(1, (int) config('message_files.preview_side', 360)) / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        try {
            $image = @imagecreatefromstring($jpeg);
        } catch (\Throwable) {
            $image = false;
        }
        if (! $image instanceof \GdImage) {
            return null;
        }
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        unset($image);
        ob_start();
        imagejpeg($out, null, (int) config('message_files.preview_quality', 72));
        $small = (string) ob_get_clean();
        unset($out);

        return $small === '' ? null : $small;
    }

    /** The name the file was sent with: no folder, direction or invisible characters, one line, at most 150 characters (its end kept). */
    public static function cleanName(?string $name): ?string
    {
        $name = TypedText::clean(TypedText::withoutDirectionControls(basename(str_replace('\\', '/', (string) $name))));

        return $name === '' ? null : mb_substr($name, -150);
    }

    /**
     * What a page shows of a message's file for $viewer (Messages, Administration › Reports): never where it is stored.
     * Photos: the links to the full photo and its preview, the stored size in pixels; PDF: its name, size and download
     * link; "removed" once the sender erased their account; "blocked" for a player under 18 and a PDF (they receive
     * photos only; such a PDF could only be from before their date of birth was corrected).
     *
     * @return array<string, mixed>
     */
    public static function shown(MessageAttachment $a, User $viewer): array
    {
        if (! $a->isRemoved() && $a->kind === MessageAttachment::PDF && Conversation::isProtected($viewer)) {
            return ['id' => $a->id, 'kind' => $a->kind, 'blocked' => true];
        }

        return self::shownToTeam($a);
    }

    /**
     * shown() for the Contactfoot team on Administration › Reports (a reported conversation's last messages): the same
     * links, opened through the same checked route (MessageAttachment::canBeOpenedBy: a file sent before the report).
     *
     * @return array<string, mixed>
     */
    public static function shownToTeam(MessageAttachment $a): array
    {
        if ($a->isRemoved()) {
            return ['id' => $a->id, 'kind' => $a->kind, 'removed' => true];
        }
        $data = [
            'id' => $a->id,
            'kind' => $a->kind,
            'size' => $a->size,
            'url' => route('messages.files.show', ['attachment' => $a->id]),
        ];

        return $a->kind === MessageAttachment::PHOTO
            ? [...$data, 'thumb' => route('messages.files.show', ['attachment' => $a->id, 'size' => 'small']), 'width' => $a->width, 'height' => $a->height]
            : [...$data, 'name' => $a->name];
    }

    private static function fail(string $key): ValidationException
    {
        return ValidationException::withMessages(['file' => 'messages.errors.'.$key]);
    }
}
