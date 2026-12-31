<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

trait CreatesNotifications
{
    private function notification(
        User $user,
        string $type = 'qa_reply_received',
        ?string $resourceId = null,
        bool $read = false,
        ?string $id = null,
        ?\DateTimeInterface $createdAt = null,
    ): DatabaseNotification {
        $id ??= (string) Str::uuid();

        return $user->notifications()->create([
            'id' => $id,
            'type' => DatabaseNotification::class,
            'data' => [
                'notification_type' => $type,
                'title' => "件名-$id",
                'message' => "本文-$id",
                'resource_id' => $resourceId ?? (string) Str::ulid(),
            ],
            'created_at' => $createdAt ?? now()->subDays(2),
            'read_at' => $read ? now()->subDay()->startOfSecond() : null,
        ]);
    }
}
