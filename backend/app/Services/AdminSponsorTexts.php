<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Sponsor texts (part 2b, B84, decisions.md 2026-12-24): new or changed public texts of sponsor profiles
 * (brand name and "What players get") wait here before players see them (SponsorText). Newest first, each with the text
 * players see now (the last approved one, or none: the profile is not on the page yet) and the warnings of the rule-based
 * checker (ScamSignals, not AI: the form already refuses money requests and outside contacts, so a warning here is a
 * reason to read closely). The team approves (players see the new text at once) or refuses with a reason the sponsor
 * reads in their bell (players keep the previous text). Undo takes back the profile's latest decision while the sponsor
 * has not sent a newer text: the version waits again (an approval undone: players see the one before). Every decision
 * goes to admin_decisions (kind sponsor_text, user the sponsor, subject the version) and audit_log (sponsor_text.*, with
 * the decision's id; never the reason). Sponsor accounts that are suspended are left out (their profile is not public).
 */
final class AdminSponsorTexts
{
    public const DECISIONS = ['approve', 'refuse'];

    /** Texts waiting sent at most (newest first; the page says when there are more). */
    public const MAX_WAITING = 100;

    /** Latest decisions listed, each with Undo while possible. */
    public const MAX_DECIDED = 30;

    /** Versions waiting for the team, newest first: of sponsor accounts that are not suspended. */
    public static function waitingQuery(): Builder
    {
        return SponsorText::where('status', SponsorText::PENDING)
            ->whereHas('profile.user', fn (Builder $u) => $u->where('role', 'sponsor')->where('status', '!=', 'suspended'))
            ->orderByDesc('id');
    }

    /** Texts waiting now (the tab's badge, the admin's Home). */
    public static function waitingCount(): int
    {
        return self::waitingQuery()->count();
    }

    /** @return array{texts: list<array<string, mixed>>, total: int} */
    public static function waiting(): array
    {
        $texts = self::waitingQuery()->with(['profile.user', 'profile.approvedText'])->limit(self::MAX_WAITING)->get();

        return [
            'texts' => $texts->map(fn (SponsorText $t) => self::item($t))->values()->all(),
            'total' => self::waitingCount(),
        ];
    }

    /** Short hash of what the page shows of the version: a decision only applies to that. */
    public static function version(SponsorText $text): string
    {
        return substr(sha1((string) json_encode([$text->id, $text->status, $text->name, $text->offer])), 0, 16);
    }

    /**
     * What the checker finds in the name or the text, in its rule order, plus outside_contact (a phone number, an email,
     * a link or a social handle). Texts saved before the form's checks, or written past them, can still carry them.
     *
     * @return list<string>
     */
    public static function warnings(SponsorText $text): array
    {
        $found = [];
        $contact = false;
        foreach ([$text->name, $text->offer] as $value) {
            $check = ScamSignals::check((string) $value);
            $found = [...$found, ...$check['flags']];
            $contact = $contact || $check['outsideContact'];
        }
        $flags = array_values(array_filter(array_keys(ScamSignals::WEIGHTS), fn (string $f) => in_array($f, $found, true)));

        return $contact ? [...$flags, 'outside_contact'] : $flags;
    }

    /** @return array<string, mixed> */
    private static function item(SponsorText $text): array
    {
        $profile = $text->profile;
        $approved = $profile?->approvedText;
        $last = $profile ? self::decisions($profile)->with('decider:id,name')->first() : null;

        return [
            'id' => $text->id,
            'version' => self::version($text),
            'sent_at' => $text->created_at?->toIso8601String(),
            'account' => TypedText::clean($profile?->user?->name) ?: null,
            'kind' => $profile?->kind,
            'country' => $profile?->country,
            'listed' => (bool) $profile?->listed,
            'name' => TypedText::clean($text->name),
            'offer' => TypedText::clean($text->offer),
            // What players see now; null: the profile was never approved (not on the page yet).
            'approved' => $approved ? [
                'name' => TypedText::clean($approved->name),
                'offer' => TypedText::clean($approved->offer),
                'on' => $approved->decided_at?->toIso8601String(),
            ] : null,
            'warnings' => self::warnings($text),
            // The team's latest decision on this profile's texts (an earlier version), with the reason it gave.
            'last' => $last ? [
                'decision' => $last->decision,
                'on' => $last->created_at?->toIso8601String(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ] : null,
        ];
    }

    /** Decisions about one profile's texts (every version), newest first. */
    private static function decisions(SponsorProfile $profile): Builder
    {
        return AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->where('subject_type', (new SponsorText)->getMorphClass())
            ->whereIn('subject_id', SponsorText::where('sponsor_profile_id', $profile->id)->select('id'))
            ->orderByDesc('id');
    }

    /**
     * Approve or refuse the version the page showed ($shownVersion). A refusal needs the reason (3–300 characters, checked
     * by the controller): the sponsor reads it in their bell and on their profile. admin.errors.changed when the version
     * no longer waits (a newer text, the approved one typed again, another admin's decision) or the account was suspended.
     */
    public static function decide(User $admin, int $id, string $decision, ?string $reason, string $shownVersion): void
    {
        DB::transaction(function () use ($admin, $id, $decision, $reason, $shownVersion) {
            // Locked until the decision is saved (MySQL; SQLite takes the write lock at BEGIN, B106).
            $text = self::waitingQuery()->lockForUpdate()->with('profile.user')->find($id);
            $sponsor = $text?->profile?->user;
            if ($text === null || $sponsor === null || self::version($text) !== $shownVersion) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $approve = $decision === 'approve';
            $row = AdminDecision::record($admin, AdminDecision::SPONSOR_TEXT, $approve ? AdminDecision::APPROVED : AdminDecision::REFUSED, null, $sponsor, $approve ? null : $reason, $text);
            $approve ? $text->approve($admin, ['decision_id' => $row->id]) : $text->refuse($admin, ['decision_id' => $row->id]);
            $sponsor->notify($approve
                ? new AdminDecisionNotice('sponsor_text_approved', [], 'sponsors')
                : new AdminDecisionNotice('sponsor_text_refused', ['reason' => (string) $reason], 'sponsors'));
        });
    }

    /** The latest decisions of the tab, newest first, with Undo while possible. @return list<array<string, mixed>> */
    public static function decided(): array
    {
        return AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->with(['decider:id,name', 'user:id,name'])
            ->orderByDesc('id')->limit(self::MAX_DECIDED)->get()
            ->map(function (AdminDecision $d) {
                $text = SponsorText::find($d->subject_id);

                return [
                    'id' => $d->id,
                    'decision' => $d->decision,
                    'account' => TypedText::clean($d->user?->name) ?: null,
                    'name' => $text ? TypedText::clean($text->name) : null,
                    'offer' => $text ? TypedText::clean($text->offer) : null,
                    'on' => $d->created_at?->toIso8601String(),
                    'by' => TypedText::clean($d->decider?->name) ?: null,
                    'reason' => $d->reason,
                    'undo' => self::undoable($d, $text),
                ];
            })->values()->all();
    }

    /**
     * Undo: an approval or a refusal, the latest decision on the profile's texts, while the version is still as the
     * decision left it and the sponsor has sent no newer text.
     */
    private static function undoable(AdminDecision $d, ?SponsorText $text): bool
    {
        if ($text === null || ! in_array($d->decision, [AdminDecision::APPROVED, AdminDecision::REFUSED], true)) {
            return false;
        }
        $profile = $text->profile;

        return $profile !== null
            && $text->status === ($d->decision === AdminDecision::APPROVED ? SponsorText::APPROVED : SponsorText::REFUSED)
            && ! SponsorText::where('sponsor_profile_id', $profile->id)->where('id', '>', $text->id)->exists()
            && (int) self::decisions($profile)->value('id') === $d->id;
    }

    /** Takes a decision back: the version waits again; the sponsor gets a bell. admin.errors.changed when no longer possible. */
    public static function undo(User $admin, int $decisionId): void
    {
        DB::transaction(function () use ($admin, $decisionId) {
            $d = AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->lockForUpdate()->find($decisionId);
            $text = $d ? SponsorText::lockForUpdate()->find($d->subject_id) : null;
            if ($d === null || ! self::undoable($d, $text)) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $sponsor = $text->profile?->user;
            $row = AdminDecision::record($admin, AdminDecision::SPONSOR_TEXT, AdminDecision::UNDONE, null, $sponsor, null, $text);
            $text->reopen($admin, ['decision_id' => $row->id, 'undone_id' => $d->id]);
            $sponsor?->notify(new AdminDecisionNotice('sponsor_text_reset', [], 'sponsors'));
        });
    }
}
