<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * 本人宛の通知一覧と未読件数を取得するユースケース。
 */
final class IndexAction
{
    private const PER_PAGE = 20;

    /**
     * @param string $tab 'all' または 'unread'
     *
     * @return array{notifications: LengthAwarePaginator, unreadCount: int, tab: string}
     */
    public function __invoke(User $user, string $tab): array
    {
        $query = $tab === 'unread' ? $user->unreadNotifications() : $user->notifications();

        // 同時刻の通知があってもページ間で並びがぶれないように、ID を第 2 キーにする
        $notifications = $query
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        // 未読タブの総件数は未読件数そのものなので、数え直さない
        $unreadCount = $tab === 'unread'
            ? $notifications->total()
            : $user->unreadNotifications()->count();

        return [
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
            'tab' => $tab,
        ];
    }
}
