<?php

namespace App\Notifications;

use App\Models\Conversation;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for a new message (My space › Messages). Sent by Conversation::send() only for the first
 * unread message of a conversation. Guardians get "ward_message" ("{name} wrote to {ward}": who wrote to their child,
 * or, when the child wrote, {ward} is whom the child wrote to). No message text
 * in it: the text stays in the protected inbox. Database only; the bell links it through `conversation_id`.
 */
class NewMessage extends Notification
{
    public const TYPE = 'notifications.new_message';

    public const WARD_TYPE = 'notifications.ward_message';

    /** A parent or guardian wrote in their child's conversation: "New message from {name}, parent or guardian of {ward}". */
    public const GUARDIAN_TYPE = 'notifications.guardian_message';

    /** Every bell type of a new message (read with the conversation, removed with a guardian's copy). */
    public const TYPES = [self::TYPE, self::WARD_TYPE, self::GUARDIAN_TYPE];

    public function __construct(public Conversation $conversation, public string $from, public ?string $ward = null, public bool $byGuardian = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        if ($this->byGuardian && $this->ward !== null) {
            return self::GUARDIAN_TYPE;
        }

        return $this->ward !== null ? self::WARD_TYPE : self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'key' => $this->databaseType($notifiable),
            'params' => array_filter(['name' => $this->from, 'ward' => $this->ward], fn ($v) => $v !== null),
            'conversation_id' => $this->conversation->id,
        ];
    }
}
