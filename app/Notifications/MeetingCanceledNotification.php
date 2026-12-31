<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;

/**
 * 面談のキャンセルを相手方へ知らせる通知。相談内容と面談メモは載せない。
 */
final class MeetingCanceledNotification extends BusinessNotification
{
    public function __construct(private readonly Meeting $meeting) {}

    public function notificationType(): string
    {
        return 'meeting_canceled';
    }

    protected function title(): string
    {
        return '面談がキャンセルされました';
    }

    protected function message(): string
    {
        return ($this->meeting->canceledBy?->name ?? 'ユーザー').'さん / '
            .$this->meeting->scheduled_at->format('Y/m/d H:i');
    }

    protected function resourceId(): string
    {
        return $this->meeting->id;
    }

    protected function url(): string
    {
        return route('meetings.show', $this->resourceId());
    }
}
