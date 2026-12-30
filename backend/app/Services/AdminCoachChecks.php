<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\CoachCareerEntry;
use App\Models\CoachDiploma;
use App\Models\CoachProfile;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Career checks, coaches' section (decisions.md 2026-12-30): the team finds a coach (name or email, or
 * the coaches with a check request waiting: a career entry or a diploma), sees the main licence with its state, the
 * coaching career entries (level, request, the team's last decision) and the diplomas (document link, status, request).
 * - An entry: "Checked by Contactfoot" or back to "Declared" (also the answer to a request the team could not check),
 *   with a reason the coach reads in a bell (CoachCareerEntry::markCheckedByTeam / backToDeclared: audit_log;
 *   admin_decisions kind coach_career_check).
 * - A diploma: verified (no reason needed) or refused with a reason (CoachDiploma::decide: audit_log; admin_decisions kind
 *   coach_diploma); a decided one can be changed the other way.
 * A decision applies only to what the page showed (version), else admin.errors.changed. The email is shown to find the
 * right person (admin only); never a phone number or the date of birth.
 */
final class AdminCoachChecks
{
    public const ENTRY_DECISIONS = ['team_checked', 'declared'];

    public const DIPLOMA_DECISIONS = ['verified', 'refused'];

    /** Coaches with a request still waiting (an entry not yet answered, or a declared diploma asked for a check). */
    private static function requested(): Builder
    {
        return CoachProfile::query()->where(fn (Builder $q) => $q
            ->whereHas('careerEntries', fn (Builder $e) => $e->whereNotNull('verification_requested_at'))
            ->orWhereHas('diplomas', fn (Builder $d) => $d->whereNotNull('verification_requested_at')));
    }

    public static function requestedCount(): int
    {
        return self::requested()->whereHas('user', fn (Builder $u) => $u->where('role', 'coach'))->count();
    }

    /** @return array{coaches: list<array<string, mixed>>, more: bool} */
    public static function search(string $q, bool $requestedOnly): array
    {
        $max = AdminCareerChecks::MAX_RESULTS;
        $query = CoachProfile::query()->whereHas('user', fn (Builder $u) => $u->where('role', 'coach'))
            ->when($requestedOnly, fn (Builder $b) => $b->whereIn('id', self::requested()->select('id')))
            ->orderBy('id');
        if ($q !== '') {
            $users = User::query()->where('role', 'coach')->orderBy('name')->orderBy('id');
            $byAccount = TextSearch::keys($users, ['name', 'email'], $q, $max + 1);
            $byPassport = TextSearch::keys(CoachProfile::query()->orderBy('id'), ['name'], $q, $max + 1);
            $query->where(fn (Builder $w) => $w->whereIn('user_id', $byAccount)->orWhereIn('id', $byPassport));
        }
        $profiles = $query->with('user')->limit($max + 1)->get();

        return [
            'coaches' => $profiles->take($max)->sortBy(fn (CoachProfile $p) => [mb_strtolower($p->displayName()), $p->id])
                ->map(fn (CoachProfile $p) => self::card($p))->values()->all(),
            'more' => $profiles->count() > $max,
        ];
    }

    /** @return array<string, mixed> */
    private static function card(CoachProfile $p): array
    {
        $last = fn (string $kind) => AdminDecision::where('kind', $kind)->where('user_id', $p->user_id)
            ->with('decider:id,name')->orderByDesc('id')->get()->unique('subject_id')->keyBy('subject_id');
        $entryDecisions = $last(AdminDecision::COACH_CAREER_CHECK);
        $diplomaDecisions = $last(AdminDecision::COACH_DIPLOMA);
        $line = fn (?AdminDecision $d) => $d ? [
            'decision' => $d->decision,
            'on' => $d->created_at?->toIso8601String(),
            'by' => TypedText::clean($d->decider?->name) ?: null,
            'reason' => $d->reason,
        ] : null;
        $licence = TypedText::clean($p->declared_licence);

        return [
            'id' => $p->user_id,
            'name' => $p->displayName(),
            'email' => $p->user?->email,
            'status' => $p->user?->status,
            'minor' => $p->isMinor(),
            'licence' => $licence !== '' ? [
                'name' => $licence,
                'state' => $p->licence_checked_at !== null ? 'checked' : ($p->licence_not_confirmed_at !== null ? 'not_confirmed' : 'declared'),
            ] : null,
            'entries' => $p->careerEntries()->get()->map(fn (CoachCareerEntry $e) => [
                ...$e->publicData(),
                'id' => $e->id,
                'version' => $e->checkVersion(),
                'verification' => $e->verification_level ?? 'declared',
                'requested_on' => $e->verification_requested_at?->toIso8601String(),
                'team_checked_on' => $e->team_checked_at?->toIso8601String(),
                'last' => $line($entryDecisions->get($e->id)),
            ])->values()->all(),
            'diplomas' => $p->diplomas()->get()->map(fn (CoachDiploma $d) => [
                'id' => $d->id,
                'version' => $d->checkVersion(),
                'title' => $d->title,
                'issuer' => $d->issuer,
                'year' => $d->year,
                // The document opens in a new tab through the guarded route (active admins and the coach only).
                'document' => $d->file_path !== null ? route('career.diplomas.document', $d->id) : null,
                'document_missing' => $d->file_path !== null && $d->storedFile() === null,
                'status' => $d->status,
                'requested_on' => $d->verification_requested_at?->toIso8601String(),
                'last' => $line($diplomaDecisions->get($d->id)),
            ])->values()->all(),
        ];
    }

    /** An entry "Checked by Contactfoot" (from not checked) or back to "Declared" (from a check or a request), with a reason. */
    public static function decideEntry(User $admin, int $entryId, string $decision, string $reason, string $shownVersion): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $entryId, $decision, $reason, $shownVersion) {
            $entry = CoachCareerEntry::whereKey($entryId)->lockForUpdate()->with('coachProfile.user')->first();
            $coach = $entry?->coachProfile?->user;
            $check = $decision === 'team_checked';
            $allowed = $check ? $entry?->team_checked_at === null
                : ($entry?->team_checked_at !== null || $entry?->verification_requested_at !== null);
            if ($entry === null || $coach === null || ! hash_equals($entry->checkVersion(), $shownVersion) || ! $allowed) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            AdminDecision::record($admin, AdminDecision::COACH_CAREER_CHECK, $check ? AdminDecision::CHECKED : AdminDecision::DECLARED, null, $coach, $reason, $entry);
            $check ? $entry->markCheckedByTeam($admin) : $entry->backToDeclared($admin);
            $coach->notify(new AdminDecisionNotice($check ? 'coach_career_checked' : 'coach_career_declared', [
                'club' => TypedText::clean($entry->club_name),
                'year' => (string) $entry->start_year,
                'reason' => $reason,
            ], 'career'));
        });
    }

    /** A diploma verified (from declared or refused) or refused with a reason (from declared or verified). */
    public static function decideDiploma(User $admin, int $diplomaId, string $decision, ?string $reason, string $shownVersion): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $diplomaId, $decision, $reason, $shownVersion) {
            $diploma = CoachDiploma::whereKey($diplomaId)->lockForUpdate()->with('coachProfile.user')->first();
            $coach = $diploma?->coachProfile?->user;
            if ($diploma === null || $coach === null || ! hash_equals($diploma->checkVersion(), $shownVersion) || $diploma->status === $decision) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $diploma->decide($admin, $decision, $reason);
            AdminDecision::record($admin, AdminDecision::COACH_DIPLOMA, $decision === 'verified' ? AdminDecision::VERIFIED : AdminDecision::REFUSED, null, $coach, $diploma->refusal_reason, $diploma);
            $coach->notify(new AdminDecisionNotice($decision === 'verified' ? 'diploma_verified' : 'diploma_refused', array_filter([
                'title' => TypedText::clean($diploma->title),
                'reason' => $diploma->refusal_reason,
            ], fn ($v) => $v !== null), 'career'));
        });
    }
}
