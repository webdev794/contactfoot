<?php

namespace App\Models;

use App\Services\TypedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * A coach's diploma or licence beyond the passport's main licence (decisions.md 2026-12-30 "Coaches: verified diplomas"):
 * title ("CAF A licence"), issuer, year and an optional document (PDF, JPG or PNG) kept on the private disk under
 * coach-diplomas/ (never a public address), opened only by the coach and active admins (DiplomaController::open).
 * The coach asks for a check (verification_requested_at); the Contactfoot team marks it verified, or refused with a
 * reason the coach reads (decide(): audit_log, Administration › Career checks). Any change of the title, issuer, year or
 * document makes it "declared" again (the request and the decision go). Only verified diplomas reach the public Coach CV,
 * and never their document. The file is deleted with the row (also when the account is erased: User deleting hook).
 */
class CoachDiploma extends Model
{
    public const DIR = 'coach-diplomas';

    /** At most this many diplomas per coach. */
    public const MAX = 20;

    public const MAX_TEXT = 120;

    /** Largest document, in kilobytes (a scan or a phone photo of a certificate). */
    public const MAX_KB = 5120;

    /** Real content types accepted (read from the file's bytes) => extension. */
    public const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** What the team decides on: changing any of it makes the diploma "declared" again. */
    public const DECLARED_FIELDS = ['title', 'issuer', 'year', 'file_path'];

    public const STATUSES = ['declared', 'verified', 'refused'];

    protected $fillable = ['title', 'issuer', 'year'];

    /** Never in "copy my data" or any page: the stored path and who decided. */
    protected $hidden = ['file_path', 'decided_by'];

    protected $attributes = ['status' => 'declared'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'verification_requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CoachDiploma $d) {
            foreach (['title', 'issuer'] as $field) {
                $d->{$field} = TypedText::clean($d->{$field});
                if (! preg_match('/[\p{L}\p{N}]/u', $d->{$field})) {
                    throw ValidationException::withMessages([$field => 'diplomas.errors.required']);
                }
            }
            if (! in_array($d->status, self::STATUSES, true)) {
                throw ValidationException::withMessages(['status' => 'diplomas.errors.invalid']);
            }
            // What the team decided on is no longer what the coach shows: "declared" again.
            if ($d->exists && $d->isDirty(self::DECLARED_FIELDS)) {
                $d->forceFill(['status' => 'declared', 'verification_requested_at' => null, 'refusal_reason' => null, 'decided_at' => null, 'decided_by' => null]);
            }
        });
        // An old document replaced or removed: its file goes.
        static::updated(function (CoachDiploma $d) {
            $old = $d->getOriginal('file_path');
            if ($d->wasChanged('file_path') && is_string($old) && self::isOwnPath($old)) {
                Storage::disk('local')->delete($old);
            }
        });
        static::deleted(function (CoachDiploma $d) {
            if ($d->file_path && self::isOwnPath($d->file_path)) {
                Storage::disk('local')->delete($d->file_path);
            }
        });
    }

    public function coachProfile(): BelongsTo
    {
        return $this->belongsTo(CoachProfile::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** A stored path this model wrote: a plain file name under coach-diplomas/. */
    public static function isOwnPath(string $path): bool
    {
        return (bool) preg_match('#^'.self::DIR.'/[A-Za-z0-9][A-Za-z0-9._-]{0,190}$#D', $path) && ! str_contains($path, '..');
    }

    /** The document's absolute path on the private disk, or null (no document, a path outside coach-diplomas/, missing, a link). */
    public function storedFile(): ?string
    {
        $path = (string) $this->file_path;
        if (! self::isOwnPath($path)) {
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

    /** The coach who owns the diploma (not suspended) and active admins; nobody else (the document is never public). */
    public function canBeOpenedBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->isActiveAdmin() || (! $user->isSuspended() && $this->coachProfile?->user_id === $user->id);
    }

    /**
     * The coach asks the team to check it: only a "declared" diploma not already waiting (a refused one is changed first:
     * a new document, title, issuer or year makes it "declared" again).
     */
    public function requestCheck(): void
    {
        if ($this->status === 'declared' && $this->verification_requested_at === null) {
            $this->forceFill(['verification_requested_at' => now()])->save();
        }
    }

    /**
     * The team's decision: verified, or refused with a reason the coach reads (cleaned, 3 to 300 characters). Active
     * admins only; audit_log coach_diploma.verified / refused. The request is answered either way.
     */
    public function decide(User $admin, string $status, ?string $reason = null): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin checks diplomas.');
        }
        if (! in_array($status, ['verified', 'refused'], true)) {
            throw ValidationException::withMessages(['decision' => 'admin.errors.invalid']);
        }
        $clean = null;
        if ($status === 'refused') {
            $clean = TypedText::clean($reason);
            if (mb_strlen($clean) < AdminDecision::MIN_REASON || mb_strlen($clean) > AdminDecision::MAX_REASON) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
            }
        }
        $this->forceFill([
            'status' => $status,
            'refusal_reason' => $clean,
            'verification_requested_at' => null,
            'decided_at' => now(),
            'decided_by' => $admin->id,
        ])->save();
        AuditLog::record($admin, "coach_diploma.$status", $this);
    }

    /** Short hash of what the team decides on (the declared facts and the decision): a decision applies only to that. */
    public function checkVersion(): string
    {
        return substr(sha1(json_encode([$this->id, $this->title, $this->issuer, $this->year, $this->file_path, $this->status]) ?: ''), 0, 16);
    }

    /**
     * The coach's own view (My career): everything but the stored path; whether a document is on the server.
     *
     * @return array<string, mixed>
     */
    public function ownerData(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'issuer' => $this->issuer,
            'year' => $this->year,
            'has_document' => $this->file_path !== null,
            'document_name' => $this->file_path !== null ? TypedText::clean($this->original_name) : null,
            'status' => $this->status,
            'requested' => $this->verification_requested_at !== null,
            'refusal_reason' => $this->status === 'refused' ? $this->refusal_reason : null,
            'decided_on' => $this->decided_at?->toDateString(),
        ];
    }
}
