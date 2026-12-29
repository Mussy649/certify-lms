<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Exceptions\QaThread\QaThreadNotDeletableException;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 質問者本人が回答のない質問を物理削除するユースケース。回答がある質問を削除する管理者用の操作には使わない。
 *
 * 回答は CASCADE で削除されるため、質問の行をロックして回答の登録を待たせてから、回答がないことを確認する。
 */
final class DestroyAction
{
    use LocksQaThread;

    /**
     * @throws ModelNotFoundException 質問が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない
     * @throws AuthorizationException 操作の権限がない
     * @throws QaThreadNotDeletableException 回答がある
     */
    public function __invoke(User $actor, QaThread $thread): void
    {
        DB::transaction(function () use ($actor, $thread): void {
            $locked = $this->lockThread($thread);

            // トランザクション開始時点ではなく最新の回答を確認するため、ロック読み取りにする
            if ($locked->replies()->lockForUpdate()->first(['id']) !== null) {
                throw new QaThreadNotDeletableException;
            }

            Gate::forUser($actor)->authorize('delete', $locked);

            $locked->delete();
        });
    }
}
