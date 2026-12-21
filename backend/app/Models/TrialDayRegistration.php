<?php

namespace App\Models;

use App\Exceptions\TrialDayRefused;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\TrialDayNotice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * One player's registration for one trial day (unique trial day + player, also in the database).
 * status: registered | withdrawn (the player may register again while the event is open and not full).
 *
 * Same rules as applying (User::trialDayBlockReason, checked on every insert and in register()): players only, an open
 * event, a date of birth, inside the event's age range (Q16), a consented guardian for under-18s (Guardian::scopeCounting),
 * and a free place. The club's members get a bell (no player data in it) and see the registration on the page (name,
 * age, position, country, as for applications); the player's consented guardians get a copy (bell).
 */
class TrialDayRegistration extends Model
{
    use ValidatesCodes;

    protected $fillable = ['trial_day_id', 'user_id'];

    protected array $codeFields = ['status' => 'trial_day_registration_statuses'];

    protected $attributes = ['status' => 'registered'];

    protected function casts(): array
    {
        return ['registered_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Rules on EVERY insert, not only in register().
        static::creating(function (TrialDayRegistration $registration) {
            $user = User::find($registration->user_id);
            $day = TrialDay::find($registration->trial_day_id);
            if (! $user || ! $day) {
                throw new TrialDayRefused('trial_day_closed');
            }
            if ($reason = $user->trialDayBlockReason($day)) {
                throw new TrialDayRefused($reason);
            }
            $registration->registered_at ??= now();
        });
    }

    public function trialDay(): BelongsTo
    {
        return $this->belongsTo(TrialDay::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Registers the player (or registers again after withdrawing). The places are counted inside a transaction, so
     * two players can't take the last place at the same time.
     *
     * @throws TrialDayRefused
     */
    public static function register(User $user, TrialDay $day): self
    {
        $registration = DB::transaction(function () use ($user, $day) {
            // A no-op write first: takes SQLite's write lock (MySQL: the event row's lock) until the end of the
            // transaction, so the places are counted by one registration at a time.
            DB::table('trial_days')->where('id', $day->id)->update(['capacity' => DB::raw('capacity')]);
            $day->refresh();
            if ($reason = $user->trialDayBlockReason($day)) {
                throw new TrialDayRefused($reason);
            }
            $existing = static::where('trial_day_id', $day->id)->where('user_id', $user->id)->first();
            if ($existing) {
                $existing->forceFill(['status' => 'registered', 'registered_at' => now(), 'withdrawn_at' => null])->save();

                return $existing;
            }

            return static::create(['trial_day_id' => $day->id, 'user_id' => $user->id]);
        });

        Notification::send($day->club?->members ?? [], new TrialDayNotice('registered', $day));
        Notification::send($user->countingGuardians()->get(), new TrialDayNotice('ward_registered', $day, $user));

        return $registration;
    }

    /** The player withdraws (the place is free again). */
    public function withdraw(): void
    {
        if ($this->status !== 'registered') {
            throw new TrialDayRefused('not_registered');
        }
        $this->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()])->save();
    }
}
