<?php

namespace App\Portal;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/** The notifications a person has not read yet, as the bell in the portal's top bar shows them. */
final class NotificationBell
{
    /** The most notifications the bell lists; the badge still counts them all. */
    public const LIMIT = 15;

    /**
     * @return array{unread: int, items: list<array{id: string, title: string, body: string, at: string, open_url: string}>}
     */
    public function for(User $user): array
    {
        $notifications = $user->unreadNotifications()->latest()->limit(self::LIMIT)->get();

        return [
            'unread' => $notifications->count() < self::LIMIT ? $notifications->count() : $user->unreadNotifications()->count(),
            'items' => $notifications->map(fn (DatabaseNotification $notification): array => [
                'id' => (string) $notification->id,
                'title' => (string) ($notification->data['title'] ?? 'Notification'),
                'body' => (string) ($notification->data['body'] ?? ''),
                'at' => $notification->created_at?->diffForHumans() ?? '',
                'open_url' => route('portal.notifications.open', $notification->id),
            ])->values()->all(),
        ];
    }
}
