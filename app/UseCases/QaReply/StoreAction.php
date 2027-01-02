<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Services\NotificationDispatchService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 質問に回答を投稿するユースケース。質問の解決状態は変更しない。
 */
final class StoreAction
{
    use LocksThreadForReply;

    public function __construct(
        private readonly NotificationDispatchService $notificationDispatcher,
    ) {}

    /**
     * @param array{body: string} $validated
     *
     * @throws ModelNotFoundException 質問が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない、またはコーチが担当から外れた
     * @throws AuthorizationException 操作の権限がない
     */
    public function __invoke(User $actor, QaThread $thread, array $validated): QaReply
    {
        return DB::transaction(function () use ($actor, $thread, $validated): QaReply {
            $locked = $this->lockThreadForReply($actor, $thread);
            Gate::forUser($actor)->authorize('create', [QaReply::class, $locked]);

            $reply = $locked->replies()->create([
                'user_id' => $actor->id,
                'body' => $validated['body'],
            ]);

            $this->notificationDispatcher->qaReplyPosted($reply);

            return $reply;
        });
    }
}
