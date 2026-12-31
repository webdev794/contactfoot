<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Report;
use App\Models\User;
use App\Notifications\GuardianNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Guardian links (part 2a, decisions.md 2026-12-24): parent or guardian links on hold (Q20, B102: a
 * report about the guardian, by the child about the link, about a conversation the guardian wrote in, or about the
 * guardian's account, holds the link until the team checks it; on hold it counts for nothing). For each link: the child
 * and the guardian (names, account type and status, the child's age), since when they are linked and on hold, and the
 * reports about the link or the one that put it on hold. The team releases the hold (Guardian::releaseHold: the link
 * counts again; both get a bell) or ends the link (Guardian::end: deleted, both get the usual bell signed "Contactfoot"),
 * always with a reason kept for the team: the child and the guardian learn the result, not the reason (a safety check).
 * Releasing dismisses the open reports about the link, ending resolves them; reports about a conversation or an account
 * stay on the Reports tab. Undo of a release puts the link on hold again (Guardian::holdAgainBy) and opens its reports
 * again; an ended link can't come back (the child invites the guardian again). Every decision goes to admin_decisions
 * (kind guardian_link, subject the link) and audit_log (guardian_case.<decision>, with the reports closed).
 */
final class AdminGuardians
{
    public const DECISIONS = ['release', 'end'];

    /** Links on hold sent at most (oldest hold first; the page says when there are more). */
    public const MAX_HELD = 100;

    /** Latest decisions listed, each with Undo while possible. */
    public const MAX_DECIDED = 30;

    /** Links on hold, the longest waiting first. */
    public static function heldQuery(): Builder
    {
        return Guardian::whereNotNull('on_hold_at')->orderBy('on_hold_at')->orderBy('id');
    }

    /** Links on hold now (the tab's badge). */
    public static function heldCount(): int
    {
        return self::heldQuery()->count();
    }

    /** @return array{links: list<array<string, mixed>>, total: int} */
    public static function held(): array
    {
        $links = self::heldQuery()->with(['minor.playerProfile', 'minor.coachProfile', 'guardian.playerProfile', 'guardian.coachProfile'])
            ->limit(self::MAX_HELD)->get();

        return [
            'links' => $links->map(fn (Guardian $link) => self::item($link))->values()->all(),
            'total' => self::heldCount(),
        ];
    }

    /**
     * The reports shown with a link, newest first: the open reports about the link (by the child) and the report that
     * last put it on hold (any target: a conversation, the guardian's account), whatever its status.
     *
     * @return Collection<int, Report>
     */
    private static function reports(Guardian $link): Collection
    {
        $open = Report::unhandled()->where('reportable_type', $link->getMorphClass())->where('reportable_id', $link->id)->get();
        $holdId = self::lastHold($link)?->meta['report_id'] ?? null;
        $hold = $holdId ? Report::find($holdId) : null;

        return $open->push($hold)->filter()->unique('id')->sortByDesc('id')->values()->load('reporter');
    }

    /** The audit row of the link's latest hold (meta report_id, or by: admin for an undone release). */
    private static function lastHold(Guardian $link): ?AuditLog
    {
        return AuditLog::where('action', 'guardian.on_hold')->where('target_type', $link->getMorphClass())->where('target_id', $link->id)
            ->latest('id')->first();
    }

    /** Short hash of what the page shows (since when it is on hold, its reports): a decision only applies to that. */
    private static function version(Guardian $link, Collection $reports): string
    {
        $seen = [$link->on_hold_at?->getTimestamp(), $reports->map(fn (Report $r) => $r->id.':'.$r->status)->sort()->values()->all()];

        return substr(sha1((string) json_encode($seen)), 0, 16);
    }

    /** @return array<string, mixed> */
    private static function item(Guardian $link): array
    {
        $reports = self::reports($link);
        $last = self::decisions($link->id)->with('decider:id,name')->first();

        return [
            'id' => $link->id,
            'version' => self::version($link, $reports),
            'on_hold_since' => $link->on_hold_at?->toIso8601String(),
            'linked_since' => $link->consent_at?->toDateString(),
            // On hold again after the team took a release back (no report behind this hold).
            'held_by' => (self::lastHold($link)?->meta['by'] ?? null) === 'admin' ? 'team' : 'report',
            'child' => self::person($link->minor),
            'guardian' => self::person($link->guardian),
            'reports' => $reports->map(fn (Report $r) => [
                ...AdminReports::reportInfo($r),
                // What the report is about: the link (the child's report), a conversation, the guardian's account.
                'about' => match ($r->reportable_type) {
                    $link->getMorphClass() => 'link',
                    (new Conversation)->getMorphClass() => 'conversation',
                    (new User)->getMorphClass() => 'account',
                    default => 'other',
                },
                'by_child' => $r->reporter_id !== null && $r->reporter_id === $link->minor_user_id,
                // Another parent or guardian of the child reported the link (Contactfoot Protect, decisions.md 2026-12-31).
                'by_parent' => $r->reporter_id !== null && $r->reportable_type === $link->getMorphClass() && ! $r->is_anonymous
                    && Guardian::where('minor_user_id', $link->minor_user_id)->where('guardian_user_id', $r->reporter_id)->exists(),
            ])->values()->all(),
            'last' => $last ? [
                'decision' => $last->decision,
                'on' => $last->created_at?->toIso8601String(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ] : null,
        ];
    }

    /** A side of the link: name, account type and status, age (from the date of birth; null when not given). */
    private static function person(?User $u): ?array
    {
        return $u ? [
            'name' => TypedText::clean($u->name) ?: null,
            'role' => $u->role,
            'status' => $u->status,
            'age' => $u->age(),
        ] : null;
    }

    /** The link's decisions on this tab, newest first. */
    private static function decisions(int $linkId): Builder
    {
        return AdminDecision::where('kind', AdminDecision::GUARDIAN_LINK)->where('subject_type', (new Guardian)->getMorphClass())
            ->where('subject_id', $linkId)->orderByDesc('id');
    }

    /**
     * Release the hold or end the link the page showed ($shownVersion), with a reason kept for the team. Refused with
     * admin.errors.changed when the link is no longer on hold or changed meanwhile.
     */
    public static function decide(User $admin, int $id, string $decision, string $reason, string $shownVersion): void
    {
        DB::transaction(function () use ($admin, $id, $decision, $reason, $shownVersion) {
            // Locked until the decision is saved (MySQL; SQLite takes the write lock at BEGIN, B106).
            $link = Guardian::lockForUpdate()->with(['minor', 'guardian'])->find($id);
            if ($link === null || ! $link->isOnHold() || self::version($link, self::reports($link)) !== $shownVersion) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $open = Report::unhandled()->where('reportable_type', $link->getMorphClass())->where('reportable_id', $link->id)->get();

            if ($decision === 'release') {
                $link->releaseHold($admin);
            }
            foreach ($open as $report) {
                $report->resolve($admin, $decision === 'release' ? 'dismissed' : 'resolved', $reason);
            }
            $row = AdminDecision::record($admin, AdminDecision::GUARDIAN_LINK, $decision === 'release' ? AdminDecision::RELEASED : AdminDecision::ENDED, null, null, $reason, $link);
            AuditLog::record($admin, 'guardian_case.'.$row->decision, $link, array_filter(['decision_id' => $row->id, 'reports' => $open->pluck('id')->all()]));

            if ($decision === 'end') {
                // Deleted: every "consented guardian" rule stops at once; both sides get "Contactfoot ended the link".
                $link->end($admin);

                return;
            }
            $childName = TypedText::clean($link->minor?->name);
            $guardianName = TypedText::clean($link->guardian?->name);
            $link->minor?->notify(new GuardianNotice('guardian_released', ['name' => $guardianName], $link->minor_user_id, $link->guardian_user_id));
            $link->guardian?->notify(new GuardianNotice('guardian_released', ['name' => $childName], $link->minor_user_id, $link->guardian_user_id));
        });
    }

    /** The latest decisions of the tab, newest first, with the two sides (also of an ended link) and Undo. @return list<array<string, mixed>> */
    public static function decided(): array
    {
        return AdminDecision::where('kind', AdminDecision::GUARDIAN_LINK)->with('decider:id,name')
            ->orderByDesc('id')->limit(self::MAX_DECIDED)->get()
            ->map(function (AdminDecision $d) {
                $link = Guardian::with(['minor', 'guardian'])->find($d->subject_id);
                [$child, $guardian] = $link ? [$link->minor, $link->guardian] : self::endedSides((int) $d->subject_id);

                return [
                    'id' => $d->id,
                    'decision' => $d->decision,
                    'child' => TypedText::clean($child?->name) ?: null,
                    'guardian' => TypedText::clean($guardian?->name) ?: null,
                    'on' => $d->created_at?->toIso8601String(),
                    'by' => TypedText::clean($d->decider?->name) ?: null,
                    'reason' => $d->reason,
                    'undo' => self::undoable($d, $link),
                ];
            })->values()->all();
    }

    /** The two accounts of an ended (deleted) link, from its audit row guardian.ended. @return array{0: ?User, 1: ?User} */
    private static function endedSides(int $linkId): array
    {
        $meta = AuditLog::where('action', 'guardian.ended')->where('target_type', (new Guardian)->getMorphClass())->where('target_id', $linkId)
            ->latest('id')->first()?->meta ?? [];

        return [User::find($meta['minor_user_id'] ?? 0), User::find($meta['guardian_user_id'] ?? 0)];
    }

    /** Undo: only a release, the link's latest decision, while the link exists and is not on hold again. */
    private static function undoable(AdminDecision $d, ?Guardian $link): bool
    {
        return $d->decision === AdminDecision::RELEASED && $link !== null && ! $link->isOnHold()
            && (int) self::decisions($link->id)->value('id') === $d->id;
    }

    /** Takes a release back: on hold again (both sides get a bell), the reports it closed open again. admin.errors.changed when no longer possible. */
    public static function undo(User $admin, int $decisionId): void
    {
        DB::transaction(function () use ($admin, $decisionId) {
            $d = AdminDecision::where('kind', AdminDecision::GUARDIAN_LINK)->lockForUpdate()->find($decisionId);
            $link = $d ? Guardian::lockForUpdate()->find($d->subject_id) : null;
            if ($d === null || ! self::undoable($d, $link)) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $log = AuditLog::where('action', 'guardian_case.'.AdminDecision::RELEASED)->where('meta->decision_id', $d->id)->latest('id')->first();
            $reports = Report::whereKey($log?->meta['reports'] ?? [])->whereIn('status', ['resolved', 'dismissed'])->get();

            $link->holdAgainBy($admin);
            foreach ($reports as $report) {
                $report->reopen($admin);
            }
            $row = AdminDecision::record($admin, AdminDecision::GUARDIAN_LINK, AdminDecision::UNDONE, null, null, null, $link);
            AuditLog::record($admin, 'guardian_case.undone', $link, array_filter([
                'decision_id' => $row->id, 'undone_id' => $d->id, 'reports' => $reports->pluck('id')->all(),
            ]));
            // Both sides were told "it counts again": now they learn it is on hold again (job 3 note).
            $link->loadMissing(['minor', 'guardian']);
            $link->minor?->notify(new GuardianNotice('guardian_held_again', ['name' => TypedText::clean($link->guardian?->name)], $link->minor_user_id, $link->guardian_user_id));
            $link->guardian?->notify(new GuardianNotice('guardian_held_again', ['name' => TypedText::clean($link->minor?->name)], $link->minor_user_id, $link->guardian_user_id));
        });
    }
}
