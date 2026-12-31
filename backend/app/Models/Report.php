<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\TypedText;
use Database\Factories\ReportFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A problem raised about any target (offer, user, club, media, player profile, conversation...), or, from
 * Contactfoot Protect, about someone named in free text (subject, no target row).
 * reporter_id is kept for signed-in users (rate limit per account) but is never shown when
 * is_anonymous; use visibleReporter(). An offer, a trial day or a club's scholarship reported for asking money is hidden at once; Community posts: see
 * CommunityPost::reported().
 * Administration › Reports (part 2a, decisions.md 2026-12-24): the team takes reports in hand (reviewing), closes them
 * (resolved = handled, dismissed) or opens them again (Undo), only through resolve() / reopen() (audit_log). Who closed
 * a report and the team's note stay with the team: never in the reporter's "copy my data" ($hidden).
 */
class Report extends Model
{
    /** @use HasFactory<ReportFactory> */
    use HasFactory, ValidatesCodes;

    /** Statuses of a report the team has not closed yet (Received, In progress). */
    public const OPEN_STATUSES = ['open', 'reviewing'];

    protected $fillable = ['reporter_id', 'is_anonymous', 'type', 'reportable_type', 'reportable_id', 'subject', 'description'];

    protected $hidden = ['reporter_id', 'handled_by', 'resolution_note'];

    protected array $codeFields = [
        'type' => 'report_types',
        'status' => 'report_statuses',
    ];

    protected $attributes = ['status' => 'open', 'is_anonymous' => false];

    protected function casts(): array
    {
        return [
            'is_anonymous' => 'boolean',
            'handled_at' => 'datetime',
        ];
    }

    /**
     * Part 2b: the description is saved cleaned, whatever page sends it (Protect, Messages, Community, offers, trial days,
     * guardian links): direction controls (TypedText's free-text cleaning, B154) and the other invisible characters
     * (TypedText::INVISIBLE) are left out, line breaks kept. A description made only of those characters is no description.
     */
    protected function description(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => self::cleanDescription($value));
    }

    /** The description as it is saved: see description(). Null when nothing visible is left. */
    public static function cleanDescription(?string $value): ?string
    {
        $text = trim(preg_replace(TypedText::INVISIBLE, '', TypedText::withoutDirectionControls($value)) ?? '');

        return $text === '' ? null : $text;
    }

    protected static function booted(): void
    {
        static::created(function (Report $report) {
            $target = $report->reportable;
            if ($report->type === 'asks_for_money' && $target instanceof Offer && $target->status === 'published') {
                $target->hideBySystem('reported_asks_for_money');
            }
            // Football › Trial days: same rule as offers (spec: "paid 'guaranteed' events blocked").
            if ($report->type === 'asks_for_money' && $target instanceof TrialDay && $target->status === 'published') {
                $target->hideBySystem('reported_asks_for_money');
            }
            // Virtual trials (decisions.md 2026-12-31): same rule as trial days.
            if ($report->type === 'asks_for_money' && $target instanceof VirtualTrial && $target->status === 'published') {
                $target->hideBySystem('reported_asks_for_money');
            }
            // Scholarships (decisions.md 2026-12-29): a club's scholarship too; the ones Contactfoot lists stay listed
            // until the team decides (a report can't take the team's own rows off the page).
            if ($report->type === 'asks_for_money' && $target instanceof Scholarship && $target->status === 'published' && $target->club_id !== null) {
                $target->hideBySystem('reported_asks_for_money');
            }
            // Network › Community: money / minor at risk, or several people → hidden pending review.
            if ($target instanceof CommunityPost) {
                $target->reported($report);
            }
            // Guardian link (Q20): a report about a guardian (the link itself, or the guardian's account) puts the link on
            // hold until an admin checks it: the child's own report always, another parent's (Protect) within the B102
            // rules (Guardian::reported).
            if ($target instanceof Guardian) {
                $target->reported($report);
            }
            if ($target instanceof User) {
                Guardian::holdLinksOf($target, $report);
            }
            // B96: a Messages report is about the other side of the conversation; a guardian there is reported too.
            if ($target instanceof Conversation) {
                Guardian::holdLinksInConversation($target, $report);
            }
        });
    }

    public function reportable(): MorphTo
    {
        return $this->morphTo();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /**
     * One open report per reporter, item and reason (Messages, Community, guardian link): sending it again while the team
     * has not closed the first adds nothing; once the team closed it (Administration › Reports), a new report is saved and
     * its rules run again (hide, hold).
     */
    public static function openOnce(array $key, array $values = []): self
    {
        return self::unhandled()->where($key)->first() ?? self::create([...$key, ...$values]);
    }

    /** The reporter as others may see them: null when anonymous. */
    public function visibleReporter(): ?User
    {
        return $this->is_anonymous ? null : $this->reporter;
    }

    /** Reports the team has not closed yet (open or in progress). */
    public function scopeUnhandled(Builder $query): Builder
    {
        return $query->whereIn('reports.status', self::OPEN_STATUSES);
    }

    /**
     * Admin decision (reviewing = in progress; resolved = handled; dismissed); written to the audit log, without the note.
     * A suspended admin decides nothing (B151).
     */
    public function resolve(User $admin, string $status, ?string $note = null): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate reports.');
        }
        $this->forceFill([
            'status' => $status,
            'handled_by' => $admin->id,
            'handled_at' => now(),
            'resolution_note' => $note,
        ])->save();
        AuditLog::record($admin, "report.$status", $this);
    }

    /** Undo on the Reports tab: the report is open again (Received), as if the team had not decided. */
    public function reopen(User $admin): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate reports.');
        }
        $this->forceFill(['status' => 'open', 'handled_by' => null, 'handled_at' => null, 'resolution_note' => null])->save();
        AuditLog::record($admin, 'report.reopened', $this);
    }
}
