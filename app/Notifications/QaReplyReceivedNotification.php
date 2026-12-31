<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\QaReply;

/**
 * 質問に回答が付いたことを質問者へ知らせる通知。
 * アプリ内通知には回答の抜粋を載せ、メールには質問タイトルだけを載せて回答本文は含めない。
 */
final class QaReplyReceivedNotification extends BusinessNotification
{
    public function __construct(private readonly QaReply $reply) {}

    public function notificationType(): string
    {
        return 'qa_reply_received';
    }

    protected function title(): string
    {
        return 'あなたの質問に回答がありました';
    }

    protected function message(): string
    {
        return $this->excerpt($this->reply->body);
    }

    protected function mailLines(): array
    {
        return ['質問「'.$this->excerpt($this->reply->thread->title).'」に回答がありました。'];
    }

    protected function resourceId(): string
    {
        return $this->reply->qa_thread_id;
    }

    protected function url(): string
    {
        return route('qa-board.show', $this->resourceId());
    }
}
