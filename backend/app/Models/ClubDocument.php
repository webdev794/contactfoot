<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\TypedText;
use Database\Factories\ClubDocumentFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Proof submitted for club verification. Files live on the private disk ("local": storage/app/private, never a public
 * URL or symlink) under club-documents/. Administration › Verifications (decisions.md 2026-12-29): active admins open
 * each file and accept or refuse it (decide(): audit_log, the reason shown to the club's staff); the club's own staff
 * open their uploads and read each decision on "My posted offers". A document's decision never changes the club's
 * status: verifying or refusing the club stays the team's final step (Club::verify / reject).
 * Since 2026-12-31 the club's active staff send new documents from "My posted offers" (send()) while the club is not
 * verified; a refused club is then waiting again (Club::waitAgain). Earlier documents and their decisions are kept.
 */
class ClubDocument extends Model
{
    /** @use HasFactory<ClubDocumentFactory> */
    use HasFactory, ValidatesCodes;

    /** The folder of the private disk the files are kept in: a stored path outside it is never opened. */
    public const DIR = 'club-documents';

    /** Real content types (read from the file, never from its name) shown in the browser; anything else is downloaded. */
    public const INLINE_TYPES = [
        'application/pdf' => 'pdf',
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /** Files a club's staff may send (decisions.md 2026-12-31): the type read from the file's bytes => the stored extension. */
    public const UPLOAD_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** Largest file a club's staff may send, in KB (5 MB, as coaches' diplomas). */
    public const MAX_KB = 5120;

    /** Documents a club may hold in all (sent by its staff or earlier); beyond, the team is written to. */
    public const MAX = 20;

    protected $fillable = ['club_id', 'type', 'file_path', 'original_name', 'uploaded_by'];

    protected $hidden = ['file_path'];

    protected array $codeFields = [
        'type' => 'club_document_types',
        'decision' => 'club_document_decisions',
    ];

    protected $attributes = ['decision' => 'pending'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Active admins, and the club's own staff while their account is not suspended (ClubPolicy::viewDocuments). */
    public function canBeOpenedBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->isActiveAdmin() || (! $user->isSuspended() && $user->isMemberOf($this->club_id));
    }

    /** The club's active staff: a club or academy account of the club, not suspended (admins and others never send). */
    public static function canBeSentBy(?User $user, Club $club): bool
    {
        return $user !== null && $user->isClub() && ! $user->isSuspended() && $user->isMemberOf($club);
    }

    /** The upload's real type when the club's staff may send it (PDF, JPG, PNG read from its bytes), else null. */
    public static function uploadType(UploadedFile $file): ?string
    {
        if (! $file->isValid()) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $type = is_string($type) ? strtolower($type) : '';

        return isset(self::UPLOAD_TYPES[$type]) ? $type : null;
    }

    /**
     * A club's staff member sends a new proof document from "My posted offers" (decisions.md 2026-12-31): only the
     * club's active staff (else AuthorizationException: 403), only while the club is not verified, at most MAX documents
     * per club; the file (PDF / JPG / PNG, checked by the caller with uploadType()) is kept on the private disk under a
     * random name and waits for the team ("Not checked yet"). Earlier documents and their decisions stay. A club the
     * team refused is waiting again (Club::waitAgain), so it is back on Administration › Verifications.
     * Audit club_document.sent (and club.pending_again). Errors are translation keys under "send".
     */
    public static function send(User $member, Club $club, string $type, UploadedFile $file): self
    {
        if (! self::canBeSentBy($member, $club)) {
            throw new AuthorizationException('Only the club\'s active staff send its documents.');
        }
        $mime = self::uploadType($file);
        if ($mime === null) {
            throw ValidationException::withMessages(['file' => 'diplomas.errors.document_type']);
        }
        $path = null;
        try {
            return DB::transaction(function () use ($member, $club, $type, $file, $mime, &$path) {
                // Read again, locked (MySQL; SQLite locks at BEGIN): verified or full meanwhile → nothing is kept.
                $fresh = Club::query()->lockForUpdate()->find($club->id);
                if ($fresh === null) {
                    throw new AuthorizationException('The club is gone.');
                }
                if ($fresh->isVerified()) {
                    throw ValidationException::withMessages(['send' => 'club_documents.errors.verified']);
                }
                if (self::where('club_id', $fresh->id)->count() >= self::MAX) {
                    throw ValidationException::withMessages(['send' => 'club_documents.errors.too_many']);
                }
                $stored = Storage::disk('local')->putFileAs(self::DIR, $file, Str::random(40).'.'.self::UPLOAD_TYPES[$mime]);
                if (! is_string($stored) || $stored === '') {
                    throw ValidationException::withMessages(['send' => 'diplomas.errors.document_save']);
                }
                $path = $stored;
                $name = TypedText::clean(TypedText::withoutDirectionControls((string) $file->getClientOriginalName()));
                $document = new self(['type' => $type, 'original_name' => mb_substr($name, -150) ?: null]);
                $document->forceFill(['club_id' => $fresh->id, 'file_path' => $stored, 'uploaded_by' => $member->id, 'decision' => 'pending'])->save();
                $waitingAgain = $fresh->verification_status === 'rejected';
                AuditLog::record($member, 'club_document.sent', $document, ['type' => $type, 'club_waiting_again' => $waitingAgain]);
                if ($waitingAgain) {
                    $fresh->waitAgain($member);
                }

                return $document;
            });
        } catch (Throwable $e) {
            // Nothing saved: no file left behind on the server.
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /**
     * The team's decision on this document: approved (accepted), rejected (refused, with the reason the club's staff
     * read: cleaned like every typed text, 3 to 300 characters) or pending (the decision taken back). Active admins only;
     * audit_log club_document.approved / rejected / undone. The club's own status never changes here.
     */
    public function decide(User $admin, string $decision, ?string $note = null): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins review club documents.');
        }
        if (! in_array($decision, ['approved', 'rejected', 'pending'], true)) {
            throw new InvalidArgumentException("Unknown club document decision: $decision");
        }
        $reason = null;
        if ($decision === 'rejected') {
            $reason = TypedText::clean($note);
            $length = mb_strlen($reason);
            if ($length < AdminDecision::MIN_REASON || $length > AdminDecision::MAX_REASON) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
            }
        }
        $from = $this->decision;
        $undo = $decision === 'pending';
        $this->forceFill([
            'decision' => $decision,
            'decision_note' => $reason,
            'reviewer_id' => $undo ? null : $admin->id,
            'decided_at' => $undo ? null : now(),
        ])->save();
        AuditLog::record($admin, $undo ? 'club_document.undone' : "club_document.$decision", $this, $undo ? ['from' => $from] : []);
    }

    /**
     * The file's absolute path on the private disk, or null when the stored path is not a plain file name under
     * club-documents/ (no "..", no other folder, no absolute path), is a link, or the file is not there.
     */
    public function storedFile(): ?string
    {
        $path = (string) $this->file_path;
        if (! preg_match('#^'.self::DIR.'/[A-Za-z0-9][A-Za-z0-9._-]{0,190}$#D', $path) || str_contains($path, '..')) {
            return null;
        }
        $disk = Storage::disk('local');
        $full = $disk->path($path);
        $dir = realpath($disk->path(self::DIR));
        if ($dir === false || is_link($full) || ! is_file($full)) {
            return null;
        }
        $real = realpath($full);

        return $real !== false && dirname($real) === $dir ? $real : null;
    }

    /** The content type read from the file's bytes (finfo), never from its name. */
    public static function contentType(string $file): string
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file);

        return is_string($type) && $type !== '' ? strtolower($type) : 'application/octet-stream';
    }

    /**
     * The name the browser gets in Content-Disposition: the name it was sent with (cleaned: no folder, quotes,
     * control, invisible or direction characters; at most 100 characters), else "document-<id>"; a file shown inline
     * gets the extension of its real type. Second value: the ASCII fallback (filename=).
     *
     * @return array{0: string, 1: string}
     */
    public function downloadName(?string $inlineExtension = null): array
    {
        $name = TypedText::clean(TypedText::withoutDirectionControls((string) $this->original_name));
        $name = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}"\\\\\/:*?<>|%]+/u', '_', $name) ?? '';
        $name = trim(preg_replace('/\.{2,}/', '.', $name) ?? '', ' ._');
        $base = $name === '' ? 'document-'.$this->id : $name;
        if ($inlineExtension !== null) {
            $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $base).'.'.$inlineExtension;
        }
        $base = mb_substr($base, -100);
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', Str::ascii($base)) ?? '';
        $ascii = trim($ascii, '._');
        if ($ascii === '' || ! preg_match('/[A-Za-z0-9]/', $ascii)) {
            $ascii = 'document-'.$this->id.($inlineExtension ? '.'.$inlineExtension : '');
        }

        return [$base, $ascii];
    }
}
