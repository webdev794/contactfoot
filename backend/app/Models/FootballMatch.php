<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\TypedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Football › News and scores: one match on the Scores panel. Until the client chooses a scores data provider
 * (config/scores.php, notes/requirements.md), Contactfoot admins enter matches and scores here (source "admin") on
 * Administration › Scores (part 2b, Admin\ScoresController). A provider that imports matches later fills source and
 * external_id. Rows change ONLY through the methods below (they write audit_log).
 */
class FootballMatch extends Model
{
    use ValidatesCodes;

    /** Highest minute an admin may enter for a live match (extra time included). */
    public const MAX_MINUTE = 130;

    protected $fillable = ['competition', 'home_team', 'away_team', 'home_score', 'away_score', 'status', 'minute', 'kickoff_at'];

    protected array $codeFields = ['status' => 'match_statuses'];

    protected $attributes = ['status' => 'upcoming', 'source' => 'admin', 'is_example' => false];

    protected function casts(): array
    {
        return [
            'home_score' => 'integer',
            'away_score' => 'integer',
            'minute' => 'integer',
            'kickoff_at' => 'datetime',
            'is_example' => 'boolean',
        ];
    }

    // ---- Admin actions (each writes audit_log) ----------------------------

    public static function enter(User $admin, array $data): self
    {
        self::requireAdmin($admin);
        $match = new self(self::validated($data));
        $match->created_by = $admin->id;
        $match->updated_by = $admin->id;
        $match->save();
        AuditLog::record($admin, 'football_match.created', $match, ['status' => $match->status]);

        return $match;
    }

    /** An admin updates the match (score, status, minute, teams, kick-off). Missing keys keep their value. */
    public function edit(User $admin, array $data): void
    {
        self::requireAdmin($admin);
        $current = $this->only(['competition', 'home_team', 'away_team', 'home_score', 'away_score', 'status', 'minute']);
        $current['kickoff_at'] = $this->kickoff_at?->toIso8601String();
        // A new status drops what no longer applies (the minute after a live match, scores of a postponed one).
        $status = $data['status'] ?? $current['status'];
        if ($status !== 'live') {
            $current['minute'] = null;
        }
        if (! in_array($status, ['live', 'finished'], true)) {
            $current['home_score'] = $current['away_score'] = null;
        }
        $this->fill(self::validated([...$current, ...$data]));
        $this->updated_by = $admin->id;
        $changed = array_keys($this->getDirty());
        $this->save();
        AuditLog::record($admin, 'football_match.updated', $this, [
            'fields' => $changed, 'status' => $this->status, 'score' => [$this->home_score, $this->away_score],
        ]);
    }

    /** An admin removes a match entered by mistake (the audit row keeps teams and date). */
    public function remove(User $admin): void
    {
        self::requireAdmin($admin);
        AuditLog::record($admin, 'football_match.removed', $this, [
            'home_team' => $this->home_team, 'away_team' => $this->away_team, 'kickoff_at' => $this->kickoff_at?->toIso8601String(),
        ]);
        $this->delete();
    }

    private static function requireAdmin(User $user): void
    {
        if (! $user->isAdmin() || $user->isSuspended()) {
            throw new AuthorizationException('Only Contactfoot admins enter scores.');
        }
    }

    /**
     * Checks an admin's input: a kick-off time; live and finished matches have both scores (0 to 99); upcoming and
     * postponed ones have none; the minute (0 to MAX_MINUTE) only while live. Part 2b: the team and competition names are
     * cleaned first (TypedText: one line, no invisible or direction characters), and the two teams must differ whatever
     * the letter case.
     *
     * @return array<string, mixed>
     */
    public static function validated(array $data): array
    {
        foreach (['competition', 'home_team', 'away_team'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = TypedText::clean($data[$field]);
            }
        }
        $status = $data['status'] ?? 'upcoming';
        $scored = in_array($status, ['live', 'finished'], true);
        // B112: a match entered without a status is upcoming (as the column default), not refused.
        $v = Validator::make([...$data, 'status' => $status], [
            'competition' => ['nullable', 'string', 'max:120'],
            'home_team' => ['required', 'string', 'max:120'],
            'away_team' => ['required', 'string', 'max:120', 'different:home_team'],
            'status' => ['required', 'string', Codes::rule('match_statuses')],
            'home_score' => [Rule::requiredIf($scored), Rule::prohibitedIf(! $scored), 'nullable', 'integer', 'min:0', 'max:99'],
            'away_score' => [Rule::requiredIf($scored), Rule::prohibitedIf(! $scored), 'nullable', 'integer', 'min:0', 'max:99'],
            'minute' => [Rule::prohibitedIf($status !== 'live'), 'nullable', 'integer', 'min:0', 'max:'.self::MAX_MINUTE],
            'kickoff_at' => ['required', 'date'],
        ]);
        $valid = $v->validate();

        $clean = fn (?string $s) => ($s = trim((string) $s)) === '' ? null : $s;
        $out = [
            'competition' => $clean($valid['competition'] ?? null),
            'home_team' => $clean($valid['home_team']),
            'away_team' => $clean($valid['away_team']),
            'status' => $status,
            'home_score' => $scored ? (int) $valid['home_score'] : null,
            'away_score' => $scored ? (int) $valid['away_score'] : null,
            'minute' => $status === 'live' && isset($valid['minute']) ? (int) $valid['minute'] : null,
            'kickoff_at' => Carbon::parse($valid['kickoff_at']),
        ];
        if ($out['home_team'] === null || $out['away_team'] === null) {
            throw ValidationException::withMessages(['home_team' => 'Both teams are required.']);
        }
        if (mb_strtolower($out['home_team']) === mb_strtolower($out['away_team'])) {
            throw ValidationException::withMessages(['away_team' => 'The two teams must be different.']);
        }

        return $out;
    }
}
