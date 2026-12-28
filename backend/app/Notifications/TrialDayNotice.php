<?php

namespace App\Notifications;

use App\Models\TrialDay;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Bell notifications of Football › Trial days (database only, sent right away), in the bell's format {"key", "params"};
 * the bell links them to the event through `trial_day_id` (NotificationController builds the base-aware link).
 * Kinds: registered (to the club's members; no player data), ward_registered (to a consented guardian: their child
 * registered), cancelled (to a registered player), ward_cancelled (to their guardians); removed and ward_removed when the
 * Contactfoot team removed the event (Administration part 2b; never the reason); back and ward_back when the team put a
 * removed event back on the list (B240); part 2 (decisions.md 2026-12-28): changed and ward_changed when the club changed
 * the date, time or place, reminder and ward_reminder the day before the event (trial-days:remind). Guardian bells carry ward_id, so they go when the child's account is erased.
 */
class TrialDayNotice extends Notification
{
    public const KINDS = ['registered', 'ward_registered', 'cancelled', 'ward_cancelled', 'removed', 'ward_removed', 'back', 'ward_back', 'changed', 'ward_changed', 'reminder', 'ward_reminder'];

    public function __construct(public string $kind, public TrialDay $day, public ?User $ward = null) {}

    public static function typeFor(string $kind): string
    {
        return 'notifications.trial_day_'.$kind;
    }

    /** @return list<string> */
    public static function wardTypes(): array
    {
        return [self::typeFor('ward_registered'), self::typeFor('ward_cancelled'), self::typeFor('ward_removed'), self::typeFor('ward_back'), self::typeFor('ward_changed'), self::typeFor('ward_reminder')];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::typeFor($this->kind);
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $params = [
            'title' => $this->day->title,
            'club' => (string) $this->day->club?->name,
            'city' => $this->day->city,
            'date' => $this->day->event_date?->toDateString(),
        ];
        if ($this->ward) {
            $params['name'] = $this->ward->playerProfile?->name ?: $this->ward->name;
        }

        return array_filter([
            'key' => self::typeFor($this->kind),
            'params' => $params,
            'trial_day_id' => $this->day->id,
            'ward_id' => $this->ward?->id,
        ], fn ($v) => $v !== null);
    }
}
