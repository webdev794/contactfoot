<?php

namespace App\Notifications;

use App\Models\CommunityPost;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for the author when their Network › Community post is hidden pending review (reported, or by a
 * moderator). Stored in the database only; the bell links to /community (NotificationController). No reporter data.
 */
class CommunityPostHidden extends Notification
{
    public function __construct(public CommunityPost $post) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'notifications.community_post_hidden';
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'key' => 'notifications.community_post_hidden',
            'params' => [],
            'community_post_id' => $this->post->id,
        ];
    }
}
