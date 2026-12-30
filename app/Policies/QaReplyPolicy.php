<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 質問掲示板の回答に対する認可ポリシー。回答の閲覧可否は親質問の QaThreadPolicy::view に従う。
 *
 * - admin: 任意の回答の削除のみ(投稿 / 編集は不可)
 * - coach / student: 親質問を閲覧できる場合に回答を投稿でき、自分の回答のみ編集 / 削除できる
 */
class QaReplyPolicy
{
    public function __construct(private readonly QaThreadPolicy $threadPolicy) {}

    public function create(User $auth, QaThread $thread): bool
    {
        return $auth->role !== UserRole::Admin && $this->threadPolicy->view($auth, $thread);
    }

    public function update(User $auth, QaReply $reply): bool
    {
        return $this->isOwnReply($auth, $reply);
    }

    public function delete(User $auth, QaReply $reply): bool
    {
        return $auth->role === UserRole::Admin || $this->isOwnReply($auth, $reply);
    }

    /**
     * 他人の回答では親質問を読み込まないよう、投稿者の判定を先に行う。
     * 親質問は読み込み済みなら再利用する。
     *
     * @throws ModelNotFoundException 回答の取得後に親質問が削除された(403 ではなく 404 にする)
     */
    private function isOwnReply(User $auth, QaReply $reply): bool
    {
        if ($reply->user_id !== $auth->id || $auth->role === UserRole::Admin) {
            return false;
        }

        $thread = $reply->thread ?? throw (new ModelNotFoundException)->setModel(QaThread::class);

        return $this->threadPolicy->view($auth, $thread);
    }
}
