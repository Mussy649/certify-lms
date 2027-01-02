<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use App\Services\NotificationLinkResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Notifications\DatabaseNotification;

/**
 * 本人宛の通知を既読にし、遷移先を返すユースケース。チャットの既読状態は変更しない。
 */
final class MarkAsReadAction
{
    public function __construct(
        private readonly NotificationLinkResolver $linkResolver,
    ) {}

    /**
     * @return ?string 遷移先の URL。対象を閲覧できない場合は null
     *
     * @throws ModelNotFoundException 本人宛の通知に該当がない
     */
    public function __invoke(User $user, string $notificationId): ?string
    {
        /** @var DatabaseNotification $notification */
        $notification = $user->notifications()->findOrFail($notificationId);

        // 既読済みの場合は read_at を変えない
        $notification->markAsRead();

        return $this->linkResolver->resolve($user, $notification);
    }
}
