<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;

/**
 * 本人宛の未読通知をまとめて既読にするユースケース。
 */
final class MarkAllAsReadAction
{
    /**
     * @return int 既読にした件数
     */
    public function __invoke(User $user): int
    {
        return $user->unreadNotifications()->update(['read_at' => now()]);
    }
}
