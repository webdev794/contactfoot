<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\ScamSignals;
use App\Services\TypedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * One entry of a coach's coaching career (My space › My career for coach accounts, decisions.md 2026-12-24): the club or
 * team, the coach's role there (a coach speciality: head coach, assistant coach…), the team (men's, women's or a youth
 * team with its age group), its country and level, the years (from, to, or still held: is_current) and optional short
 * achievements. Declared by the coach; the coach may ask for a check ("Request a check": verification_requested_at) and
 * the Contactfoot team marks the entry "Checked by Contactfoot" (verification_level "team_checked", team_checked_at) or
 * back to "Declared" on Administration › Career checks (markCheckedByTeam / backToDeclared: audit_log; decisions.md
 * 2026-12-30). Any change to what the coach declared makes it "declared" again and drops the request and the check.
 *
 * Shown to others only on Network › Coaches, with the coach's passport when the coach chose to show it there (never an
 * under-18: CoachProfile::inDirectory), with "declared" wording only (publicData()).
 *
 * Every save, whatever the path (page, demo seed, a later admin screen), cleans the two typed texts (TypedText::clean:
 * no invisible or direction-control characters, one line) and refuses them when the rule-based checker reads a request
 * for money, a "guaranteed" contract or visa, or an outside contact (ScamSignals, the rule of trial days and scholarships).
 * Errors are translation keys (coach_career.errors.*, scripts/i18n/specs/73-coach-career.json).
 */
class CoachCareerEntry extends Model
{
    use ValidatesCodes;

    public const MAX_CLUB = 120;

    public const MAX_ACHIEVEMENTS = 200;

    /** What the coach declares: changing any of it makes a checked entry "declared" again. */
    public const DECLARED_FIELDS = [
        'start_year', 'end_year', 'is_current', 'club_name', 'role', 'team_category', 'age_group', 'country', 'level',
        'achievements',
    ];

    /** ScamSignals flags that refuse a text (as on trial days and scholarships): payment, "guaranteed" visa or contract. */
    public const BLOCKED_FLAGS = ['asks_for_money' => 'asks_for_money', 'guaranteed_visa' => 'guarantee', 'guaranteed_contract' => 'guarantee'];

    protected $fillable = [
        'start_year', 'end_year', 'is_current', 'club_name', 'role', 'team_category', 'age_group', 'country', 'level',
        'achievements',
    ];

    protected $attributes = ['is_current' => false, 'verification_level' => 'declared'];

    protected array $codeFields = [
        'role' => 'positions',
        'team_category' => 'coach_team_categories',
        'age_group' => 'youth_age_groups',
        'country' => 'countries',
        'level' => 'offer_levels',
    ];

    /** The levels of a coach entry: declared by the coach, or checked by the Contactfoot team. */
    public const LEVELS = ['declared', 'team_checked'];

    protected function casts(): array
    {
        return [
            'start_year' => 'integer',
            'end_year' => 'integer',
            'is_current' => 'boolean',
            'verification_requested_at' => 'datetime',
            'team_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CoachCareerEntry $entry) {
            if (! in_array($entry->role, Codes::positionsFor('coach'), true)) {
                throw ValidationException::withMessages(['role' => 'career.errors.invalid_choice']);
            }
            // Only a youth team has an age group, and it needs one.
            if ($entry->team_category !== 'youth') {
                $entry->age_group = null;
            } elseif ($entry->age_group === null) {
                throw ValidationException::withMessages(['age_group' => 'coach_career.errors.age_group']);
            }
            // A role still held has no end year; an end year equal to the start is a single year.
            if ($entry->is_current || $entry->end_year === $entry->start_year) {
                $entry->end_year = null;
            }
            if ($entry->end_year !== null && $entry->end_year < $entry->start_year) {
                throw ValidationException::withMessages(['end_year' => 'career.errors.end_before_start']);
            }

            $entry->club_name = TypedText::clean($entry->club_name);
            $achievements = TypedText::clean($entry->achievements);
            $entry->achievements = $achievements === '' ? null : $achievements; // "0" is a text, not "nothing"
            if (! preg_match('/[\p{L}\p{N}]/u', $entry->club_name)) {
                throw ValidationException::withMessages(['club_name' => 'career.errors.required']);
            }
            $errors = [];
            foreach (['club_name', 'achievements'] as $field) {
                if ($reason = self::textBlockReason($entry->{$field}, $field === 'achievements')) {
                    $errors[$field] = 'coach_career.errors.'.$reason;
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            // What was checked is no longer what is shown: "declared" again.
            // The coach's check request and the team's check were about the old version: they go too.
            if ($entry->exists && $entry->isDirty(self::DECLARED_FIELDS)) {
                $entry->forceFill(['verification_level' => 'declared', 'verification_requested_at' => null, 'team_checked_at' => null]);
            }
        });
    }

    public function coachProfile(): BelongsTo
    {
        return $this->belongsTo(CoachProfile::class);
    }

    /** The coach asks the team to check the entry (once; not for an entry already checked). */
    public function requestCheck(): void
    {
        if ($this->verification_requested_at === null && $this->team_checked_at === null) {
            $this->forceFill(['verification_requested_at' => now()])->save();
        }
    }

    /** The Contactfoot team checked the entry (Administration › Career checks). Active admins only; audit_log. */
    public function markCheckedByTeam(User $admin): void
    {
        $this->teamDecision($admin, true);
    }

    /** The team's check taken away, or a request answered "not checked": "Declared". Active admins only; audit_log. */
    public function backToDeclared(User $admin): void
    {
        $this->teamDecision($admin, false);
    }

    private function teamDecision(User $admin, bool $checked): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin checks coaching career entries.');
        }
        $this->forceFill([
            'team_checked_at' => $checked ? now() : null,
            'verification_level' => $checked ? 'team_checked' : 'declared',
            // A request answered either way is no longer waiting.
            'verification_requested_at' => null,
        ])->save();
        AuditLog::record($admin, $checked ? 'coach_career.checked' : 'coach_career.declared', $this);
    }

    /** Short hash of what the team decides on (the declared facts and the check): a decision applies only to that version. */
    public function checkVersion(): string
    {
        return substr(sha1(json_encode([
            $this->id, ...array_map(fn (string $f) => $this->getAttribute($f), self::DECLARED_FIELDS),
            $this->team_checked_at?->getTimestamp(),
        ]) ?: ''), 0, 16);
    }

    /** Roles still held first (the latest started first), then the latest years, then the newest entry. */
    public function scopeInCareerOrder(Builder $query): Builder
    {
        return $query->orderByDesc('is_current')
            ->orderByRaw('COALESCE(end_year, start_year) DESC')
            ->orderByDesc('start_year')
            ->orderByDesc('id');
    }

    /**
     * The rule-based checker on a typed text (not AI, not a guarantee): asking for money (fees, payment), a
     * "guaranteed" contract or visa, or an outside contact (phone, email, link, app handle). Codes: asks_for_money,
     * guarantee, outside_contact; null when the text passes (or is empty).
     */
    public static function textBlockReason(?string $text, bool $achievements = false): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $check = ScamSignals::check($achievements ? self::withoutRecordPhrases($text) : $text);
        foreach (self::BLOCKED_FLAGS as $flag => $reason) {
            if (in_array($flag, $check['flags'], true)) {
                return $reason;
            }
        }

        return $check['outsideContact'] || in_array('private_contact', $check['flags'], true) ? 'outside_contact' : null;
    }

    /**
     * Phrases of a past football record that the checker reads as money or an outside contact on purpose (B85, B90:
     * a warning elsewhere), but that only describe what happened in an achievement (B245, decisions.md 2026-12-24): a
     * record transfer or transfer fee, prize money / a cash prize, a competition named after a mobile-money sponsor
     * ("Orange Money Cup"), fees paid by the federation or the club, and a WhatsApp group or Facebook page named
     * without a number, handle or link. Each phrase is replaced by a neutral word and the rest of the text is checked
     * as usual, so a request written next to it ("Orange Money Cup: Momo me 20k") and any real contact detail are
     * still refused.
     */
    public static function withoutRecordPhrases(string $text): string
    {
        $money = '(?:orange\s*money|mtn\s*(?:mobile\s*)?mo(?:ney|mo)|momo|moov\s*money|airtel\s*money|free\s*money|wave|wari|cash)';
        $competition = '(?:cup|league|trophy|tournament|championship|challenge|coupe|ligue|troph[ée]e|tournoi|championnat|copa|liga|torneo|torneio|pokal|turnier|кубок|лига|كأس|دوري|杯|联赛)';
        // Apps also in Arabic, Cyrillic and Chinese script, with their case endings ("в ватсапе") (B247).
        $apps = '(?:whats\s*app|facebook|fb|instagram|insta|telegram|tik\s*tok|youtube|twitter|snapchat|linked\s*in|signal|viber|wechat|واتساب|واتس\s*اب|وتساب|فيسبوك|فيس\s*بوك|انستغرام|انستقرام|تيليجرام|تلغرام|يوتيوب|ватсап\w*|вотсап\w*|вацап\w*|телеграм\w*|фейсбук\w*|инстаграм\w*|ютуб\w*|微信|脸书|臉書)';
        // Russian case forms ("группу", "странице") (B247).
        $places = '(?:groups?|pages?|channels?|accounts?|community|chat|groupe|cha[iî]ne|compte|communaut[ée]|grupo|p[aá]gina|canal|cuenta|conta|gruppe|seite|kanal|групп\w*|страниц\w*|канал\w*|مجموعة|صفحة|قناة|群|主页)';
        $payers = '(?:the\s+|our\s+|my\s+|la\s+|le\s+|l\'|notre\s+|mon\s+|ma\s+|el\s+|o\s+|a\s+|der\s+|den\s+|dem\s+|vom\s+)?(?:national\s+)?(?:federation|f[ée]d[ée]ration|federaci[oó]n|federa[cç][aã]o|verband|club|academy|acad[ée]mie|academia|league|ligue|liga|sponsor|ministry|minist[èe]re|university|universit[ée]|school|[ée]cole|caf|fifa|verein)';

        $patterns = [
            // "Orange Money Cup", "Coupe Orange Money", "Cash League"
            '/\b'.$money.'\s+'.$competition.'\b/iu' => 'Cup',
            '/\b'.$competition.'\s+'.$money.'\b/iu' => 'Cup',
            // "record transfer", "transfer fee(s)", "transfert record", "fichaje récord"
            '/\b(?:club\s+)?record\s+transfers?\b|\btransfer\s+(?:fees?|record)\b|\btransferts?\s+record\b|\bfichajes?\s+r[ée]cord\b|\btransfer[êe]ncias?\s+recorde\b|\brekordtransfer\b/iu' => 'record move',
            // "cash prize", "prize money", "prize fund"; "prix en espèces", "premio en efectivo", "Preisgeld" (B247)
            '/\bcash\s+prizes?\b|\bprize\s+(?:money|fund|pot)\b|\bprix\s+en\s+esp[èe]ces\b|\bpr[eê]mios?\s+(?:en\s+efectivo|em\s+dinheiro)\b|\bpreisgeld\b|денежн\w*\s+при\w*|جائزة\s+(?:مالية|نقدية)/iu' => 'award',
            // "Fees paid by the federation", "Frais payés par la fédération", "frais pris en charge par le club"
            '/\b(?:fees?|frais|costs?|gastos|custos|kosten|tuition)\b(?=[^.;!?\d]{0,40}\b(?:paid|covered|funded|sponsored|pay[ée]e?s?|pris\s+en\s+charge|financ[ée]e?s?|pagad[oa]s?|cubiert[oa]s?|bezahlt|übernommen)\s+(?:in\s+full\s+)?(?:by|par|por|pelo|pela|von|vom)\s+'.$payers.'\b)/iu' => 'course',
            // "WhatsApp group", "Facebook page", "groupe WhatsApp", "page Facebook du club"
            // Also "WhatsApp-Gruppe" and "微信群" (no space), "grupo de WhatsApp", "группу в ватсапе" (B247). Chinese has no
            // word boundary, so only a Latin, Cyrillic or Arabic letter or a digit right before the name stops it.
            '/(?<![\p{Latin}\p{Cyrillic}\p{Arabic}\d])'.$apps.'[\s\-]*'.$places.'(?![\p{Latin}\p{Cyrillic}\p{Arabic}\d])/iu' => 'online group',
            '/(?<![\p{Latin}\p{Cyrillic}\p{Arabic}\d])'.$places.'\s+(?:(?:on|sur|en|no|na|do|da|de|del|des|du|di|auf|в|во|على)\s+)?'.$apps.'(?![\p{Latin}\p{Arabic}\d])/iu' => 'online group',
        ];

        // An invitation to join a group or page stays an outside contact ("Join my WhatsApp group").
        if (preg_match('/\b(?:join|rejoin\w*|[uú]nete|unirse|entra|junte-se|beitreten|tritt|вступ\w*|присоедин\w*|انضم\w*)\b|加入/iu', $text)) {
            array_splice($patterns, -2);
        }

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? $text;
    }

    /**
     * What Network › Coaches shows of an entry: everything the coach declared, never an id or a check level (the
     * directory only ever says "declared" of a coach's career).
     *
     * @return array<string, mixed>
     */
    public function publicData(): array
    {
        return [
            'start_year' => $this->start_year,
            'end_year' => $this->end_year,
            'is_current' => (bool) $this->is_current,
            'club_name' => $this->club_name,
            'role' => $this->role,
            'team_category' => $this->team_category,
            'age_group' => $this->age_group,
            'country' => $this->country,
            'level' => $this->level,
            'achievements' => $this->achievements,
        ];
    }

    /**
     * The coach's own view (My career): the public data, the entry's id (edit / delete) and its check level.
     *
     * @return array<string, mixed>
     */
    public function ownerData(): array
    {
        return [
            'id' => $this->id, ...$this->publicData(), 'verification' => $this->verification_level ?? 'declared',
            'check_requested' => $this->verification_requested_at !== null,
        ];
    }
}
