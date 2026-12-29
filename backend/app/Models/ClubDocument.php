<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\TypedText;
use Database\Factories\ClubDocumentFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Proof submitted for club verification. Files live on the private disk ("local": storage/app/private, never a public
 * URL or symlink) under club-documents/. Administration › Verifications (decisions.md 2026-12-29): active admins open
 * each file and accept or refuse it (decide(): audit_log, the reason shown to the club's staff); the club's own staff
 * open their uploads and read each decision on "My posted offers". A document's decision never changes the club's
 * status: verifying or refusing the club stays the team's final step (Club::verify / reject).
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
