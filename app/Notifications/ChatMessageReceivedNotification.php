<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ChatMessage;

/**
 * チャットの新着を知らせる通知。メッセージの本文はアプリ内通知にもメールにも載せない。
 */
final class ChatMessageReceivedNotification extends BusinessNotification
{
    public function __construct(private readonly ChatMessage $chatMessage) {}

    public function notificationType(): string
    {
        return 'chat_message_received';
    }

    protected function title(): string
    {
        return ($this->chatMessage->sender?->name ?? 'ユーザー').'さんから新着メッセージがあります';
    }

    protected function message(): string
    {
        return '新着メッセージが届いています。';
    }

    protected function resourceId(): string
    {
        return $this->chatMessage->chat_room_id;
    }

    protected function url(): string
    {
        return route('chat.show', $this->resourceId());
    }
}
