<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;

/**
 * 面談の予約をコーチへ知らせる通知。相談内容と面談メモは載せない。
 */
final class MeetingReservedNotification extends BusinessNotification
{
    public function __construct(private readonly Meeting $meeting) {}

    public function notificationType(): string
    {
        return 'meeting_reserved';
    }

    protected function title(): string
    {
        return '面談が予約されました';
    }

    protected function message(): string
    {
        return ($this->meeting->student?->name ?? 'ユーザー').'さん / '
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
