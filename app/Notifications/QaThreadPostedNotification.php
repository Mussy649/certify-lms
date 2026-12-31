<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\QaThread;

/**
 * 担当資格に新しい質問が投稿されたことをコーチへ知らせる通知。載せるのは質問タイトルの抜粋まで。
 */
final class QaThreadPostedNotification extends BusinessNotification
{
    public function __construct(private readonly QaThread $thread) {}

    public function notificationType(): string
    {
        return 'qa_thread_posted';
    }

    protected function title(): string
    {
        return ($this->thread->user?->name ?? 'ユーザー').'さんが質問を投稿しました';
    }

    protected function message(): string
    {
        return $this->excerpt($this->thread->title);
    }

    protected function mailLines(): array
    {
        return ['質問タイトル：'.$this->message()];
    }

    protected function resourceId(): string
    {
        return $this->thread->id;
    }

    protected function url(): string
    {
        return route('qa-board.show', $this->resourceId());
    }
}
