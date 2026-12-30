<?php

namespace App\Notifications;

use App\Models\CareerEntry;
use App\Models\TrialDay;
use App\Models\User;
use App\Services\TypedText;
use Illuminate\Notifications\Notification;

/**
 * Bells of Trial days: attendance (decisions.md 2026-12-30; database only, sent right away), in the bell's format
 * {"key", "params"}. Kinds: present / absent (to the player: the organising club marked them), ward_present /
 * ward_absent (to a parent or guardian whose link counts: their child was marked), entry_checked (to the player: the club
 * checked one of their career entries at the event). Attendance bells link to the event (`trial_day_id`); entry_checked
 * links to My career (`admin_page` career: the link NotificationController already builds for career bells). Guardian
 * bells carry ward_id, so they go when the child's account is erased or the link ends (wardTypes()). The club's name is
 * shown, never the staff member who marked it.
 */
class TrialDayAttendanceNotice extends Notification
{
    public const KINDS = ['present', 'absent', 'ward_present', 'ward_absent', 'entry_checked'];

    public function __construct(public string $kind, public TrialDay $day, public ?User $ward = null, public ?CareerEntry $entry = null) {}

    public static function typeFor(string $kind): string
    {
        return 'notifications.trial_day_attendance_'.$kind;
    }

    /** @return list<string> */
    public static function wardTypes(): array
    {
        return [self::typeFor('ward_present'), self::typeFor('ward_absent')];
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
        if ($this->entry) {
            $params['year'] = (string) $this->entry->year;
            $params['entry_club'] = TypedText::clean($this->entry->club_name);
        }

        return array_filter([
            'key' => self::typeFor($this->kind),
            'params' => $params,
            'trial_day_id' => $this->kind === 'entry_checked' ? null : $this->day->id,
            'admin_page' => $this->kind === 'entry_checked' ? 'career' : null,
            'ward_id' => $this->ward?->id,
        ], fn ($v) => $v !== null);
    }
}
