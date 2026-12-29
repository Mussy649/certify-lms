<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 回答者本人が回答を物理削除するユースケース。親質問と解決状態は変更しない。
 */
final class DestroyAction
{
    use LocksThreadForReply;

    /**
     * @throws ModelNotFoundException 質問または回答が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない、またはコーチが担当から外れた
     * @throws AuthorizationException 操作の権限がない
     */
    public function __invoke(User $actor, QaThread $thread, QaReply $reply): void
    {
        DB::transaction(function () use ($actor, $thread, $reply): void {
            $locked = $this->lockThreadForReply($actor, $thread);
            // この質問に属する回答だけを取得する
            $target = $locked->replies()->lockForUpdate()->findOrFail($reply->id)->setRelation('thread', $locked);
            Gate::forUser($actor)->authorize('delete', $target);

            $target->delete();
        });
    }
}
