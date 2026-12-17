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

    public function __construct(public Conversation $conversation, public string $from, public ?string $ward = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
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
