<?php

namespace App\Models;

use App\Models\Concerns\AdminChecked;
use App\Models\Concerns\HiddenByTeam;
use App\Models\Concerns\ValidatesCodes;
use App\Services\TypedText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Network › Sponsors: a sponsor account's programme for players (brand, type, country, what players get). Everything
 * is declared by the sponsor; the page says "Profile declared, not checked" until the Contactfoot team checks it on the
 * Administration page: "Profile checked by Contactfoot" (checked_at) or "not confirmed" (not_confirmed_at), see
 * AdminChecked. Changing the name, type, country or text ("What players get") clears the check.
 * No email/phone is ever shown: players apply on the page and the sponsor answers in Messages (safety rules there).
 * pack / pack_requested_at: the sponsor asked for a sponsor pack (no payment system yet; Plans page later). The team marks
 * the request contacted or closed on Administration › Requests (pack_review_status / pack_reviewed_at, AdminRequests).
 *
 * Administration part 2b (B84, decisions.md 2026-12-24): `name` and `offer` are what the sponsor typed last (their form
 * and their own card). Players see the latest approved version of these texts (SponsorText, approvedText): a new or
 * changed text waits for the Contactfoot team on Administration › Sponsor texts, and a profile never approved is not on
 * the page (scopeInDirectory). Type and country are codes, shown as saved.
 *
 * is_womens (decisions.md 2026-12-31 "Women's football: sponsors mark their programme"): the sponsor ticks "Women's
 * football programme". A choice, not a typed text: shown as saved (no review) and not part of the check (the badge is about
 * the brand and the programme the team read; the mark is who it is for, like hide / show). It tags the card on Sponsors and
 * lists the programme on Football › Women's football (inDirectory only, with the approved texts).
 */
class SponsorProfile extends Model
{
    use AdminChecked, HiddenByTeam, ValidatesCodes;

    // AdminChecked: the team checks the brand and the account (its name) and reads the programme the page shows: type,
    // country and text (AdminChecks::version). A change of any of them clears the check (B149): a text the team never
    // read never sits under "Profile checked by Contactfoot" (the rule-based checker misses some money requests, B84,
    // B89; holding new texts until the team reads them is Administration part 2).
    public const CHECKED_AT = 'checked_at';

    public const CHECKED_BY = 'checked_by';

    public const NOT_CONFIRMED_AT = 'not_confirmed_at';

    public const CHECKED_FIELDS = ['name', 'kind', 'country', 'offer'];

    public const AUDIT_PREFIX = 'sponsor.';

    protected $fillable = ['user_id', 'name', 'kind', 'country', 'offer', 'listed', 'is_womens'];

    protected array $codeFields = [
        'kind' => 'sponsor_kinds',
        'country' => 'countries',
        'pack' => 'sponsor_packs',
    ];

    protected function casts(): array
    {
        return [
            'listed' => 'boolean',
            'is_womens' => 'boolean',
            'pack_requested_at' => 'datetime',
            'pack_reviewed_at' => 'datetime',
            'checked_at' => 'datetime',
            'not_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // An admin checked one profile: a new name, type, country or text must be checked again ("not confirmed" stays).
        static::saving(function (SponsorProfile $profile) {
            $profile->clearCheckWhenChanged();
            // Administration › Requests (2026-12-31): another pack, or a pack removed or asked again, waits for the team again.
            if ($profile->isDirty(['pack', 'pack_requested_at'])) {
                $profile->pack_review_status = null;
                $profile->pack_reviewed_at = null;
            }
        });
        // Part 2b: a new or changed name or text waits for the team before players see it.
        static::saved(function (SponsorProfile $profile) {
            if ($profile->wasRecentlyCreated || $profile->wasChanged(['name', 'offer'])) {
                $profile->syncTexts();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(SponsorApplication::class);
    }

    /** Every version of the public texts (SponsorText). */
    public function texts(): HasMany
    {
        return $this->hasMany(SponsorText::class);
    }

    /** The texts players see: the latest version the team approved (none: the profile is not on the page). */
    public function approvedText(): HasOne
    {
        return $this->hasOne(SponsorText::class)->ofMany(['id' => 'max'], fn (Builder $q) => $q->where('status', SponsorText::APPROVED));
    }

    /**
     * Profiles shown on the page: listed, by a sponsor account that is not suspended, with texts the Contactfoot team
     * approved (part 2b), not hidden by the team after a report (HiddenByTeam).
     */
    public function scopeInDirectory(Builder $query): Builder
    {
        return $query->where('listed', true)->whereNull('team_hidden_at')
            ->whereHas('user', fn (Builder $u) => $u->where('role', 'sponsor')->where('status', '!=', 'suspended'))
            ->whereHas('texts', fn (Builder $t) => $t->where('status', SponsorText::APPROVED));
    }

    public function isInDirectory(): bool
    {
        return self::inDirectory()->whereKey($this->id)->exists();
    }

    /**
     * Part 2b: the typed name and text as a version. Already the latest version (waiting, approved or refused): nothing to
     * do. Otherwise a version still waiting is withdrawn, and a new one waits for the team, unless the texts are the ones
     * players already see (the approved version typed again).
     */
    public function syncTexts(): void
    {
        $name = (string) $this->name;
        $offer = (string) $this->offer;
        $latest = SponsorText::where('sponsor_profile_id', $this->id)->where('status', '!=', SponsorText::WITHDRAWN)->latest('id')->first();
        if ($latest?->hasTexts($name, $offer)) {
            return;
        }
        SponsorText::where('sponsor_profile_id', $this->id)->where('status', SponsorText::PENDING)->get()
            ->each(fn (SponsorText $t) => $t->forceFill(['status' => SponsorText::WITHDRAWN])->save());
        $approved = $this->approvedText()->first();
        if ($approved?->hasTexts($name, $offer)) {
            return;
        }
        SponsorText::create(['sponsor_profile_id' => $this->id, 'name' => $name, 'offer' => $offer]);
    }

    /**
     * Part 2b: where the sponsor's typed texts stand (their form and "My sponsor profile"): approved (players see them),
     * pending (waiting for the team) or refused (with the reason the team gave), and the texts players see meanwhile.
     *
     * @return array{state: string, reason: ?string, sent_at: ?string, public: ?array{name: string, offer: string}}
     */
    public function textReview(): array
    {
        $approved = $this->approvedText()->first();
        $latest = SponsorText::where('sponsor_profile_id', $this->id)->where('status', '!=', SponsorText::WITHDRAWN)->latest('id')->first();
        $state = match (true) {
            (bool) $approved?->hasTexts($this->name, $this->offer) => SponsorText::APPROVED,
            $latest?->status === SponsorText::REFUSED && $latest->hasTexts($this->name, $this->offer) => SponsorText::REFUSED,
            default => SponsorText::PENDING,
        };
        $reason = $state === SponsorText::REFUSED
            ? AdminDecision::where('kind', AdminDecision::SPONSOR_TEXT)->where('subject_type', $latest->getMorphClass())
                ->where('subject_id', $latest->id)->where('decision', AdminDecision::REFUSED)->latest('id')->value('reason')
            : null;

        return [
            'state' => $state,
            'reason' => $reason,
            'sent_at' => $state === SponsorText::APPROVED ? null : $latest?->created_at?->toIso8601String(),
            'public' => $approved ? ['name' => TypedText::clean($approved->name), 'offer' => TypedText::clean($approved->offer)] : null,
        ];
    }

    /** "Profile checked by Contactfoot" (audit sponsor.checked); the Administration page goes through AdminChecks. */
    public function markChecked(User $admin): void
    {
        $this->markCheckedBy($admin);
    }
}
