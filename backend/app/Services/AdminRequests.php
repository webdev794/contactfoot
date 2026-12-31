<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\PhotographerProfile;
use App\Models\PlanGift;
use App\Models\PlanRequest;
use App\Models\SponsorProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Requests (part 3b, decisions.md 2026-12-24): what members asked for while nothing can be paid — plan
 * requests ("Choose" on Plans, PlanRequest), Player Pro gift requests (PlanGift), Photographer Pro requests (the
 * photographer's profile, PhotographerProfile::pro_requested_at) and sponsors' pack requests (the sponsor's profile,
 * SponsorProfile::pack / pack_requested_at, 2026-12-31). Newest first, filtered by type and status. The team marks a
 * request "contacted" or "closed" with a note kept for the team (no payment, the member's plan never changes: Plans
 * rule); the member sees the status on Plans (a sponsor: on Sponsors, "My sponsor profile"). A new request (another plan
 * or pack, Photographer Pro ticked again) waits again (model hooks). Undo of a request's latest decision brings back the
 * status it had before.
 *
 * Privacy (as the other tabs and the Plans rules): the member's name, account type and whether the account is
 * suspended; never an email, phone or date of birth. A gift for a child names the child by first name only while the
 * giver's parent or guardian link counts (as the giver's own Plans page, B223); a gift for another player shows the name
 * or number the giver typed (never matched to an account). Every decision goes to admin_decisions (kind request, subject
 * the request, no user: the note is for the team) and audit_log (request.<decision>, with the status before).
 */
final class AdminRequests
{
    public const TYPES = ['plan', 'gift', 'photographer', 'sponsor'];

    /** Status filters: open = waiting or contacted (the default). */
    public const FILTERS = ['open', 'waiting', 'contacted', 'closed', 'all'];

    public const DECISIONS = [AdminDecision::CONTACTED, AdminDecision::CLOSED];

    /** Requests sent at most (newest first; the page says when there are more). */
    public const MAX_ROWS = 100;

    /** Latest decisions listed, each with Undo while possible. */
    public const MAX_DECIDED = 30;

    /** @return array{0: class-string<Model>, 1: string, 2: string, 3: string} model, date asked, status column, status date column */
    private static function columns(string $type): array
    {
        return match ($type) {
            'plan' => [PlanRequest::class, 'requested_at', 'review_status', 'reviewed_at'],
            'gift' => [PlanGift::class, 'created_at', 'review_status', 'reviewed_at'],
            'sponsor' => [SponsorProfile::class, 'pack_requested_at', 'pack_review_status', 'pack_reviewed_at'],
            default => [PhotographerProfile::class, 'pro_requested_at', 'pro_review_status', 'pro_reviewed_at'],
        };
    }

    private static function query(string $type, string $filter = 'all'): Builder
    {
        [$model, , $status] = self::columns($type);
        $q = $model::query();
        if ($type === 'photographer') {
            $q->whereNotNull('pro_requested_at')->whereHas('user', fn (Builder $u) => $u->where('role', 'photographer'));
        }
        if ($type === 'sponsor') {
            $q->whereNotNull('pack')->whereNotNull('pack_requested_at')->whereHas('user', fn (Builder $u) => $u->where('role', 'sponsor'));
        }

        return match ($filter) {
            'waiting' => $q->whereNull($status),
            'contacted', 'closed' => $q->where($status, $filter),
            'open' => $q->where(fn (Builder $w) => $w->whereNull($status)->orWhere($status, AdminDecision::CONTACTED)),
            default => $q,
        };
    }

    /** Requests nobody has answered yet (the tab's badge). */
    public static function waitingCount(): int
    {
        return array_sum(array_map(fn (string $t) => self::query($t, 'waiting')->count(), self::TYPES));
    }

    /**
     * The requests of a type (null: all) and status filter, newest first, with the counts of the filters.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, types: array<string, int>, statuses: array<string, int>}
     */
    public static function list(?string $type, string $filter): array
    {
        $types = [];
        foreach (self::TYPES as $t) {
            $types[$t] = self::query($t, $filter)->count();
        }
        $statuses = [];
        foreach (self::FILTERS as $f) {
            $statuses[$f] = array_sum(array_map(fn (string $t) => self::query($t, $f)->count(), $type ? [$type] : self::TYPES));
        }

        $items = collect($type ? [$type] : self::TYPES)->flatMap(function (string $t) use ($filter) {
            [, $asked] = self::columns($t);

            return self::query($t, $filter)->with(self::relations($t))->orderByDesc($asked)->orderByDesc('id')
                ->limit(self::MAX_ROWS)->get()->map(fn (Model $m) => ['type' => $t, 'model' => $m, 'at' => $m->{$asked}]);
        })->sortByDesc(fn (array $i) => [$i['at']?->getTimestamp() ?? 0, $i['model']->getKey()])->take(self::MAX_ROWS);

        return [
            'rows' => $items->map(fn (array $i) => self::item($i['type'], $i['model']))->values()->all(),
            'total' => $type ? $types[$type] : array_sum($types),
            'types' => $types,
            'statuses' => $statuses,
        ];
    }

    /** @return list<string> */
    private static function relations(string $type): array
    {
        return $type === 'gift' ? ['user', 'forUser'] : ['user'];
    }

    private static function typeOf(Model $m): string
    {
        return match (true) {
            $m instanceof PlanRequest => 'plan',
            $m instanceof PlanGift => 'gift',
            $m instanceof SponsorProfile => 'sponsor',
            default => 'photographer',
        };
    }

    private static function askedAt(Model $m): ?string
    {
        [, $asked] = self::columns(self::typeOf($m));

        return $m->{$asked}?->toIso8601String();
    }

    private static function statusOf(Model $m): ?string
    {
        [, , $status] = self::columns(self::typeOf($m));

        return $m->{$status};
    }

    /** Short hash of what the page shows (the request's date and status; a sponsor's pack): a decision only applies to that. */
    private static function version(Model $m): string
    {
        $parts = [self::typeOf($m), $m->getKey(), self::askedAt($m), self::statusOf($m) ?? 'waiting'];
        if ($m instanceof SponsorProfile) {
            $parts[] = $m->pack;
        }

        return substr(sha1(implode('|', $parts)), 0, 16);
    }

    /** The request's decisions on this tab since it was sent, newest first. */
    private static function decisions(Model $m): Builder
    {
        [, $asked] = self::columns(self::typeOf($m));

        return AdminDecision::where('kind', AdminDecision::REQUEST)->where('subject_type', $m->getMorphClass())
            ->where('subject_id', $m->getKey())->where('created_at', '>=', $m->{$asked})->orderByDesc('id');
    }

    /** @return array<string, mixed> */
    private static function item(string $type, Model $m): array
    {
        [, , $status, $statusAt] = self::columns($type);
        $member = $m->user;
        $last = self::decisions($m)->with('decider:id,name')->first();

        return [
            'key' => $type.'-'.$m->getKey(),
            'type' => $type,
            'id' => $m->getKey(),
            'version' => self::version($m),
            'requested_at' => self::askedAt($m),
            'status' => $m->{$status} ?? 'waiting',
            'status_at' => $m->{$status} ? $m->{$statusAt}?->toIso8601String() : null,
            'member' => $member ? [
                'name' => TypedText::clean($member->name) ?: null,
                'role' => $member->role,
                'suspended' => $member->isSuspended(),
            ] : null,
            ...match ($type) {
                'plan' => ['plan' => $m->plan, 'period' => $m->period],
                'gift' => ['plan' => $m->plan, 'months' => $m->months, 'recipient' => self::recipient($m)],
                // The programme as the sponsor typed it last (the team reads its texts on Sponsor texts anyway).
                'sponsor' => ['pack' => $m->pack, 'brand' => [
                    'name' => TypedText::clean($m->name) ?: null,
                    'kind' => $m->kind,
                    'country' => $m->country,
                    'listed' => (bool) $m->listed,
                ]],
                default => ['studio' => [
                    'name' => TypedText::clean($m->name) ?: null,
                    'city' => TypedText::clean($m->city) ?: null,
                    'country' => $m->country,
                    'listed' => (bool) $m->listed,
                ]],
            },
            'last' => $last ? [
                'decision' => $last->decision,
                'on' => $last->created_at?->toIso8601String(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ] : null,
        ];
    }

    /**
     * Who a gift is for: the giver's child (first name only while the link counts, as on the giver's Plans page) or
     * another player as the giver typed it (declared 18 or over).
     *
     * @return array{kind: string, name: string|null, link_counts: bool}
     */
    private static function recipient(PlanGift $g): array
    {
        if ($g->for_user_id === null) {
            return ['kind' => 'other', 'name' => PlanGift::cleanRecipient((string) $g->recipient) ?: null, 'link_counts' => true];
        }
        $counts = $g->linkCounts();
        $first = $counts ? explode(' ', TypedText::clean($g->forUser?->name))[0] : '';

        return ['kind' => 'child', 'name' => $first !== '' ? $first : null, 'link_counts' => $counts];
    }

    private static function find(string $type, int $id, bool $lock = false): ?Model
    {
        $q = self::query($type);

        return ($lock ? $q->lockForUpdate() : $q)->with(self::relations($type))->find($id);
    }

    /**
     * Marks the request the page showed ($shownVersion) contacted or closed, with a note for the team. Refused with
     * admin.errors.changed when the request was cancelled, sent again or decided meanwhile, or already has that status.
     */
    public static function decide(User $admin, string $type, int $id, string $decision, string $note, string $shownVersion): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $type, $id, $decision, $note, $shownVersion) {
            // Locked until the decision is saved (MySQL; SQLite takes the write lock at BEGIN, B106).
            $m = self::find($type, $id, true);
            if ($m === null || self::version($m) !== $shownVersion || self::statusOf($m) === $decision) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            [, , $status, $statusAt] = self::columns($type);
            $from = self::statusOf($m) ?? 'waiting';
            $m->forceFill([$status => $decision, $statusAt => now()])->saveQuietly();
            $row = AdminDecision::record($admin, AdminDecision::REQUEST, $decision, null, null, $note, $m);
            AuditLog::record($admin, 'request.'.$decision, $m, ['decision_id' => $row->id, 'from' => $from]);
        });
    }

    /** The latest decisions of the tab, newest first, with Undo while possible. @return list<array<string, mixed>> */
    public static function decided(): array
    {
        return AdminDecision::where('kind', AdminDecision::REQUEST)->with(['decider:id,name', 'subject'])
            ->orderByDesc('id')->limit(self::MAX_DECIDED)->get()
            ->map(function (AdminDecision $d) {
                $m = $d->subject;
                $type = match ($d->subject_type) {
                    (new PlanRequest)->getMorphClass() => 'plan',
                    (new PlanGift)->getMorphClass() => 'gift',
                    (new SponsorProfile)->getMorphClass() => 'sponsor',
                    default => 'photographer',
                };

                return [
                    'id' => $d->id,
                    'decision' => $d->decision,
                    'type' => $type,
                    'member' => $m ? (TypedText::clean($m->user?->name) ?: null) : null,
                    // The request was cancelled by the member or erased with the account (a sponsor removed the pack or
                    // asked for one again since).
                    'gone' => $m === null || ($m instanceof SponsorProfile
                        && ($m->pack === null || $m->pack_requested_at === null || $m->pack_requested_at->gt($d->created_at))),
                    'on' => $d->created_at?->toIso8601String(),
                    'by' => TypedText::clean($d->decider?->name) ?: null,
                    'reason' => $d->reason,
                    'undo' => self::undoable($d, $m),
                ];
            })->values()->all();
    }

    /** Undo: a request's latest decision (not an undo), while the request is the same one and still has that status. */
    private static function undoable(AdminDecision $d, ?Model $m): bool
    {
        if ($m === null || ! in_array($d->decision, self::DECISIONS, true) || self::statusOf($m) !== $d->decision) {
            return false;
        }
        if ($m instanceof PhotographerProfile && $m->pro_requested_at === null) {
            return false;
        }
        if ($m instanceof SponsorProfile && ($m->pack === null || $m->pack_requested_at === null)) {
            return false;
        }

        return (int) self::decisions($m)->value('id') === $d->id;
    }

    /** Takes a decision back: the request gets the status it had before. admin.errors.changed when no longer possible. */
    public static function undo(User $admin, int $decisionId): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $decisionId) {
            $d = AdminDecision::where('kind', AdminDecision::REQUEST)->lockForUpdate()->find($decisionId);
            $m = $d?->subject;
            if ($d === null || ! self::undoable($d, $m)) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $log = AuditLog::where('action', 'request.'.$d->decision)->where('meta->decision_id', $d->id)->latest('id')->first();
            $from = $log?->meta['from'] ?? 'waiting';
            $previous = in_array($from, self::DECISIONS, true) ? $from : null;
            [, , $status, $statusAt] = self::columns(self::typeOf($m));
            // The date of the status before is not kept: the time of the undo stands for it.
            $m->forceFill([$status => $previous, $statusAt => $previous ? now() : null])->saveQuietly();
            $row = AdminDecision::record($admin, AdminDecision::REQUEST, AdminDecision::UNDONE, null, null, null, $m);
            AuditLog::record($admin, 'request.undone', $m, ['decision_id' => $row->id, 'undone_id' => $d->id, 'to' => $from]);
        });
    }
}
