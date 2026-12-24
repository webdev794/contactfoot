<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Database\Factories\ClubDocumentFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Proof submitted for club verification. Files live on the private disk (never a public URL). */
class ClubDocument extends Model
{
    /** @use HasFactory<ClubDocumentFactory> */
    use HasFactory, ValidatesCodes;

    protected $fillable = ['club_id', 'type', 'file_path', 'original_name', 'uploaded_by'];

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

    public function decide(User $admin, string $decision, ?string $note = null): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins review club documents.');
        }
        $this->forceFill([
            'decision' => $decision,
            'decision_note' => $note,
            'reviewer_id' => $admin->id,
            'decided_at' => now(),
        ])->save();
        AuditLog::record($admin, "club_document.$decision", $this);
    }
}
