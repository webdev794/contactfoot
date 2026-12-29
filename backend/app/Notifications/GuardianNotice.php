<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Bell notifications of the guardian link (Q20), stored in the database only; the bell links to My passport's
 * "Parent or guardian" panel (NotificationController). Keys: guardian_invited (to the invitee: "{name} asks you to be
 * their parent or guardian"), guardian_accepted / guardian_declined (to the child), guardian_ended (to the other side).
 * guardian_invited_unnamed is the text of a guardian_invited bell whose child name failed the contact checker (B97).
 * guardian_released (Administration › Guardian links, part 2a): to both sides when the team releases a link on hold (it
 * counts again), guardian_held_again to both when that release is undone (on hold again); an admin ending the link sends guardian_ended signed "Contactfoot" (Guardian::end).
 * guardian_dob_corrected (Administration › Accounts, 2026-12-29): to a parent or guardian whose link stopped counting
 * because the team corrected the child's date of birth to 18 or over (User::correctDateOfBirthBy; no date, no reason).
 * guardian_child_id / guardian_user_id let the account erase remove bells that name an erased account.
 */
class GuardianNotice extends Notification
{
    public const TYPE_PREFIX = 'notifications.';

    public const KEYS = ['guardian_invited', 'guardian_accepted', 'guardian_declined', 'guardian_ended', 'guardian_removed', 'guardian_released', 'guardian_held_again', 'guardian_dob_corrected'];

    /** @return list<string> */
    public static function types(): array
    {
        return array_map(fn ($k) => self::TYPE_PREFIX.$k, self::KEYS);
    }

    /** @param  array<string, string>  $params */
    public function __construct(
        public string $key,
        public array $params,
        public ?int $childId,
        public ?int $guardianId,
        public ?int $invitationId = null,
        /** Text key when it differs from the type's key (e.g. guardian_invited_unnamed). */
        public ?string $textKey = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::TYPE_PREFIX.$this->key;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return array_filter([
            'key' => self::TYPE_PREFIX.($this->textKey ?? $this->key),
            'params' => $this->params,
            'guardian' => true,
            'guardian_child_id' => $this->childId,
            'guardian_user_id' => $this->guardianId,
            'guardian_invitation_id' => $this->invitationId,
        ], fn ($v) => $v !== null);
    }
}
