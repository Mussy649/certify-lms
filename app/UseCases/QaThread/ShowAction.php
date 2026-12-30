<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaReply;
use App\Models\QaThread;

/**
 * 質問詳細の表示に必要な関連を読み込むユースケース。回答は投稿の古い順(同一日時は id の昇順)。
 */
final class ShowAction
{
    public function __invoke(QaThread $thread): QaThread
    {
        $thread->loadMissing(['user', 'certification.coaches']);
        $thread->load([
            'replies' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
            'replies.user',
        ]);
        $thread->loadCount('replies');

        // 回答ごとの認可判定で親質問を再取得しないよう、この質問の回答にだけ読み込み済みの親を設定する
        $thread->replies->each(fn (QaReply $reply) => $reply->setRelation('thread', $thread));

        return $thread;
    }
}
