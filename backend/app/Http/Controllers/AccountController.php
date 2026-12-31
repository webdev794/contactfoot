<?php

namespace App\Http\Controllers;

use App\Models\AdminDecision;
use App\Models\AdminTwoFactor;
use App\Models\CareerConfirmation;
use App\Models\CareerEntry;
use App\Models\ContractConfirmation;
use App\Models\ConversationParticipant;
use App\Models\EmailCheck;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\MessageAttachment;
use App\Models\Scholarship;
use App\Models\SponsorText;
use App\Models\TrialDayCareerCheck;
use App\Services\ProfilePhoto;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * "My data" in the account dialog: JSON export of the signed-in user's own data.
 * (Erasing uses the starter kit's DELETE settings/profile, which checks the password.)
 */
class AccountController extends Controller
{
    /** Relations exported when the User model has them: relation => nested relations to load. */
    private const RELATIONS = [
        'playerProfile' => ['careerEntries'],
        // My career for coaches (2026-12-24): the coaching career goes with the passport (erased with it: foreign key).
        // Diplomas (2026-12-30): title, issuer, year, the document's name, the team's decision and reason (never the stored
        // path or who decided); erased with the passport, their documents by the User deleting hook.
        'coachProfile' => ['careerEntries', 'diplomas'],
        'agentProfile' => [],
        'photographerProfile' => [],
        // Photographers: portfolio (decisions.md 2026-12-31): caption, dates, the team's reason when hidden (never the stored
        // path or who hid it); the photos themselves are deleted with the account (User deleting hook).
        'portfolioItems' => [],
        'photoBookingsMade' => [],
        'photoBookingsReceived' => [],
        'sponsorProfile' => [],
        'sponsorApplicationsMade' => [],
        'sponsorApplicationsReceived' => [],
        'planRequest' => [],
        'planGifts' => [],
        'communityPosts' => [],
        'communityPostLikes' => [],
        'media' => [],
        'applications' => [],
        'virtualTrialSubmissions' => ['videos'],
        'trialDayRegistrations' => ['trialDay'],
        'valueSetting' => [],
        'savedOffers' => [],
        'trainingCompletions' => [],
        'scholarshipApplications' => [],
        'reportsMade' => [],
        'clubs' => [],
    ];

    /**
     * B322: columns naming the Contactfoot team member who checked, verified, reviewed or decided something (the licence
     * and profile checks, a club's verification, a Community review…): left out of every exported row and of the rows
     * loaded with it, as Administration's "never who decided" (the dates stay). B325: also `created_by`, the account that
     * typed a row (the admin who wrote a saved web offer, the club staff member who posted an offer).
     */
    private const TEAM_COLUMNS = ['checked_by', 'licence_checked_by', 'verified_by', 'reviewed_by', 'handled_by', 'decided_by', 'hidden_by', 'undone_by', 'created_by'];

    public function export(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = [
            'exported_at' => now()->toIso8601String(),
            // data_saver is hidden from every other serialization (shown to its owner only), so it is added here.
            'user' => [...$user->attributesToArray(), 'data_saver' => $user->data_saver],
        ];

        // Loaded one by one and defensively: the data model is still growing.
        foreach (self::RELATIONS as $relation => $nested) {
            if (! method_exists($user, $relation)) {
                continue;
            }
            try {
                $value = $user->{$relation}()->get();
                foreach ($nested as $child) {
                    $value->each(function ($model) use ($child) {
                        if (method_exists($model, $child)) {
                            $model->load($child);
                        }
                    });
                }
                $value->each(fn (Model $model) => self::withoutTeamColumns($model));
                $data[$relation] = $user->{$relation}() instanceof HasOne
                    ? $value->first()?->toArray()
                    : $value->toArray();
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Guardian link (Q20): links on either side (the other account's name only, never its email or phone), the
        // invitations this child sent and those waiting for this account's email.
        $data['guardian_links'] = Guardian::where('minor_user_id', $user->id)->orWhere('guardian_user_id', $user->id)
            ->with('minor', 'guardian')->orderBy('id')->get()
            ->map(fn (Guardian $l) => [
                'my_side' => $l->minor_user_id === $user->id ? 'child' : 'guardian',
                'other' => $l->minor_user_id === $user->id ? $l->guardian?->name : $l->minor?->name,
                'consent_at' => $l->consent_at?->toIso8601String(),
                'on_hold_at' => $l->on_hold_at?->toIso8601String(),
                'counts_now' => $l->counts(),
            ])->all();
        $data['guardian_invitations_sent'] = $user->guardianInvitationsSent()->orderBy('id')->get()
            ->map(fn (GuardianInvitation $i) => ['email' => $i->email, 'declined_at' => $i->declined_at?->toIso8601String(), 'sent_at' => $i->updated_at?->toIso8601String()])->all();
        // As on the panel (B97): never to an account under 18, the child's name only if it passes the contact checker.
        $data['guardian_invitations_received'] = GuardianInvitation::shownTo($user)->with('minor.playerProfile', 'minor.coachProfile')->orderBy('id')->get()
            ->map(fn (GuardianInvitation $i) => ['from' => GuardianInvitation::shownName($i->minor), 'sent_at' => $i->updated_at?->toIso8601String()])->all();
        // Email check (Q21): the address this account must still confirm and when its link was last sent (null: nothing
        // to confirm). Its own address only; the row goes once the address is confirmed.
        $check = EmailCheck::where('user_id', $user->id)->first();
        $data['email_check'] = $check ? [
            'email' => $check->email,
            'link_sent_at' => $check->sent_at?->toIso8601String(),
            'started_at' => $check->created_at?->toIso8601String(),
        ] : null;

        // Data › Free agents: the club's decision on the contract status this player declared (the club's name, never who
        // decided), and the decisions this account took for its club (no player data: the players' own exports have it).
        $confirmation = $user->contractConfirmation()->with('club')->first();
        $data['contract_confirmation'] = $confirmation ? [
            'club' => $confirmation->club?->name ?? $confirmation->club_name,
            // Administration part 3b: decided by the Contactfoot team for a club that is not on Contactfoot.
            'by_team' => $confirmation->by_team,
            'status' => $confirmation->status,
            'contract_months' => $confirmation->contract_months,
            'declared_on' => $confirmation->declared_on?->toDateString(),
            'contract_ends_on' => $confirmation->contract_ends_on?->toDateString(),
            'decided_at' => $confirmation->decided_at?->toIso8601String(),
        ] : null;
        $data['contract_decisions_made'] = ContractConfirmation::where('decided_by', $user->id)->with('club')->orderBy('id')->get()
            ->map(fn (ContractConfirmation $c) => ['club' => $c->club?->name, 'status' => $c->status, 'decided_at' => $c->decided_at?->toIso8601String()])->all();

        // Administration part 3c (decisions.md 2026-12-28): the clubs' decisions on this player's career entries (the club's
        // name, never who decided; the level and the team's check are on the entries above), and the decisions this account
        // took for its club (no player data: the players' own exports have it).
        $data['career_confirmations'] = CareerConfirmation::whereIn('career_entry_id', CareerEntry::whereIn('player_profile_id', $user->playerProfile()->select('id'))->select('id'))
            ->with('club:id,name')->orderBy('id')->get()
            ->map(fn (CareerConfirmation $c) => ['career_entry_id' => $c->career_entry_id, 'club' => $c->club?->name, 'status' => $c->status, 'decided_at' => $c->decided_at?->toIso8601String()])->all();
        $data['career_decisions_made'] = CareerConfirmation::where('decided_by', $user->id)->with('club:id,name')->orderBy('id')->get()
            ->map(fn (CareerConfirmation $c) => ['club' => $c->club?->name, 'status' => $c->status, 'decided_at' => $c->decided_at?->toIso8601String()])->all();

        // Trial days: attendance (decisions.md 2026-12-30): the organising clubs' checks of this player's entries at their
        // trial days (the club and the event, never who checked; undone = the team undid it), and the checks this account
        // made for its club (no player data). The attendance itself is on trialDayRegistrations above.
        $data['trial_day_career_checks'] = TrialDayCareerCheck::whereIn('career_entry_id', CareerEntry::whereIn('player_profile_id', $user->playerProfile()->select('id'))->select('id'))
            ->with('registration.trialDay.club:id,name')->orderBy('id')->get()
            ->map(fn (TrialDayCareerCheck $c) => [
                'career_entry_id' => $c->career_entry_id, 'club' => $c->registration?->trialDay?->club?->name, 'trial_day' => $c->registration?->trialDay?->title,
                'event_date' => $c->registration?->trialDay?->event_date?->toDateString(), 'checked_at' => $c->checked_at?->toIso8601String(), 'undone_at' => $c->undone_at?->toIso8601String(),
            ])->all();
        $data['trial_day_checks_made'] = TrialDayCareerCheck::where('checked_by', $user->id)->with('registration.trialDay.club:id,name')->orderBy('id')->get()
            ->map(fn (TrialDayCareerCheck $c) => ['club' => $c->registration?->trialDay?->club?->name, 'trial_day' => $c->registration?->trialDay?->title, 'checked_at' => $c->checked_at?->toIso8601String()])->all();

        // Administration (decisions.md 2026-12-23): the Contactfoot team's decisions about this account, its profile and
        // its clubs, with the reason shown to the member (never who decided); and, for the team, the decisions this
        // account took (no member data: the members' own exports have it).
        $data['admin_decisions'] = AdminDecision::where('user_id', $user->id)
            ->orWhereIn('club_id', $user->clubs()->pluck('clubs.id'))
            ->with('club:id,name')->orderBy('id')->get()
            ->map(fn (AdminDecision $d) => [
                'about' => $d->kind,
                'club' => $d->club?->name,
                'decision' => $d->decision,
                'reason' => $d->reason,
                // B33 follow-up: a date of birth corrected by the team ({from, to}: the member's own dates).
                'details' => $d->details,
                'decided_at' => $d->created_at?->toIso8601String(),
            ])->all();
        $data['admin_decisions_made'] = AdminDecision::where('decided_by', $user->id)->orderBy('id')->get()
            ->map(fn (AdminDecision $d) => ['about' => $d->kind, 'decision' => $d->decision, 'decided_at' => $d->created_at?->toIso8601String()])
            ->all();

        // Admin two-factor sign-in (decisions.md 2026-12-30): whether it is set up and when, the recovery codes left; never the
        // key or the codes' hashes. The row goes with the account.
        $twoFactor = AdminTwoFactor::where('user_id', $user->id)->first();
        $data['admin_two_factor'] = $twoFactor ? [
            'set_up' => $twoFactor->isConfirmed(),
            'confirmed_at' => $twoFactor->confirmed_at?->toIso8601String(),
            'last_used_at' => $twoFactor->last_used_at?->toIso8601String(),
            'recovery_codes_left' => $twoFactor->recoveryCodesLeft(),
        ] : null;

        // My space › Scholarships (2026-12-23): the scholarships this account's clubs posted. They belong to the club and
        // stay when the account is erased; no tracker data (players' own exports have their lines).
        $data['club_scholarships'] = Scholarship::whereIn('club_id', $user->clubs()->pluck('clubs.id'))
            ->with('club:id,name')->orderBy('id')->get()
            ->map(fn (Scholarship $s) => [
                'club' => $s->club?->name,
                'institution' => $s->institution,
                'country' => $s->country,
                'level' => $s->level,
                'funding' => $s->funding,
                'deadline' => $s->deadline?->toDateString(),
                'age_min' => $s->age_min,
                'age_max' => $s->age_max,
                'description' => $s->description,
                'how_to_apply' => $s->how_to_apply,
                'is_womens' => $s->is_womens,
                'closed_at' => $s->closed_at?->toIso8601String(),
                // published | hidden (while Contactfoot checks a report) | removed (by Contactfoot); the team's reasons are
                // in admin_decisions (decisions.md 2026-12-29).
                'status' => $s->status,
                'posted_at' => $s->created_at?->toIso8601String(),
            ])->all();

        // Administration part 2b (B84): every version of the sponsor's public texts and where it stands (waiting, approved,
        // refused, replaced); the reason of a refusal is in admin_decisions, never who decided.
        $data['sponsor_texts'] = SponsorText::whereIn('sponsor_profile_id', $user->sponsorProfile()->select('id'))->orderBy('id')->get()
            ->map(fn (SponsorText $t) => [
                'name' => $t->name,
                'offer' => $t->offer,
                'status' => $t->status,
                'sent_at' => $t->created_at?->toIso8601String(),
                'decided_at' => $t->decided_at?->toIso8601String(),
            ])->all();

        $data['notifications'] = $user->notifications()->latest()->get()
            ->map(fn ($n) => ['type' => $n->type, 'data' => $n->data, 'read_at' => $n->read_at, 'created_at' => $n->created_at])
            ->all();

        // My space › Messages: every conversation the user takes part in, with its messages (theirs and the
        // other side's, as shown in the inbox). Authors are "me", a name, or null (erased account). As in the
        // inbox, the club side is the club's name for the other side (B52), never its staff members' names.
        $data['conversations'] = $user->conversationParticipants()
            ->with(['conversation.club', 'conversation.participants.user', 'conversation.messages.user', 'conversation.messages.attachment'])->get()
            ->filter(fn ($p) => $p->conversation !== null)
            ->map(function ($p) use ($user) {
                $c = $p->conversation;
                $asClub = fn ($o) => $o?->role === ConversationParticipant::CLUB && $c->club && $p->role !== ConversationParticipant::CLUB;
                $byUser = $c->participants->keyBy('user_id');
                $others = $c->participants->where('user_id', '!=', $user->id);
                $participants = $others->reject($asClub)->map(fn ($o) => ['name' => $o->user?->name, 'role' => $o->role])->values();
                if ($others->contains($asClub)) {
                    $participants->prepend(['name' => $c->club->name, 'role' => ConversationParticipant::CLUB]);
                }

                return [
                    'id' => $p->conversation_id,
                    'club' => $c->club?->name,
                    'participants' => $participants->all(),
                    'my_role' => $p->role,
                    'blocked_by_me' => $p->blocked_at !== null,
                    'messages' => $c->messages->map(fn ($m) => [
                        'from' => match (true) {
                            $m->user_id === $user->id => 'me',
                            $m->user === null => null,
                            $asClub($byUser->get($m->user_id)) => $c->club->name,
                            default => $m->user->name,
                        },
                        'body' => $m->body,
                        // Its photo or PDF, if any (decisions.md 2026-12-31): kind, name and size, never where it is stored.
                        ...($m->attachment ? ['file' => self::fileData($m->attachment)] : []),
                        // Written by a parent or guardian in the child's conversation (decisions.md 2026-12-30).
                        'by_parent_or_guardian' => (bool) $m->by_guardian,
                        'sent_at' => $m->created_at?->toIso8601String(),
                    ])->all(),
                ];
            })->values()->all();

        // Messages: attachments (decisions.md 2026-12-31): every file this account sent (name, size, date, which
        // conversation), never the stored path; "deleted" ones only once the files were removed.
        $data['message_files_sent'] = MessageAttachment::whereIn('message_id', $user->messages()->select('id'))
            ->with('message:id,conversation_id')->orderBy('id')->get()
            ->map(fn (MessageAttachment $a) => [
                'conversation_id' => $a->message?->conversation_id,
                ...self::fileData($a),
                'sent_at' => $a->created_at?->toIso8601String(),
            ])->all();

        // Shareable player card (decisions.md 2026-12-28): whether sharing is on and since when, never the link's token (a
        // copy of this file must not open the card; the player sees the link on My passport).
        if ($user->isPlayer()) {
            $card = $user->playerProfile()->first();
            $shared = $card?->card_token !== null;
            $data['player_card'] = ['shared' => $shared, 'shared_since' => $shared ? $card->card_shared_at?->toIso8601String() : null];
        }

        // Coach CV (decisions.md 2026-12-30): whether sharing is on and since when, never the link's token.
        if ($user->isCoach()) {
            $cv = $user->coachProfile()->first();
            $shared = $cv?->cv_token !== null;
            $data['coach_cv'] = ['shared' => $shared, 'shared_since' => $shared ? $cv->cv_shared_at?->toIso8601String() : null];
        }

        // Profile photo (decisions.md 2026-12-29): a short-lived link to the saved copy, for this account only (it expires
        // like the page's links; the row itself is under "media"). The file is deleted with the account.
        $photo = ProfilePhoto::of($user);
        $data['profile_photo'] = $photo ? [
            'link' => ProfilePhoto::url($photo, $user),
            'link_expires_in_minutes' => max(1, (int) config('photos.link_minutes', 60)),
            'visibility' => $photo->visibility,
            'uploaded_at' => $photo->created_at?->toIso8601String(),
        ] : null;

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="contactfoot-my-data.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** B322: hides TEAM_COLUMNS on $model and on the rows loaded with it (careers, diplomas, videos…). */
    private static function withoutTeamColumns(Model $model): void
    {
        $model->makeHidden(self::TEAM_COLUMNS);
        foreach ($model->getRelations() as $related) {
            foreach ($related instanceof EloquentCollection ? $related : [$related] as $row) {
                if ($row instanceof Model) {
                    self::withoutTeamColumns($row);
                }
            }
        }
    }

    /** @return array{kind: string, name: string|null, size: int|null, deleted: bool} a message's file without its stored place */
    private static function fileData(MessageAttachment $a): array
    {
        return ['kind' => $a->kind, 'name' => $a->name, 'size' => $a->size, 'deleted' => $a->isRemoved()];
    }
}
