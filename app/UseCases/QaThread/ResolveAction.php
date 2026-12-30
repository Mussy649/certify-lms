<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\QaThreadStatus;
use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Exceptions\QaThread\QaThreadInvalidTransitionException;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 未解決の質問を解決済みにするユースケース。status と resolved_at は対で更新する。
 */
final class ResolveAction
{
    use LocksQaThread;

    /**
     * @throws ModelNotFoundException 質問が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない
     * @throws AuthorizationException 操作の権限がない
     * @throws QaThreadInvalidTransitionException すでに解決済み
     */
    public function __invoke(User $actor, QaThread $thread): void
    {
        DB::transaction(function () use ($actor, $thread): void {
            $locked = $this->lockThread($thread);
            Gate::forUser($actor)->authorize('resolve', $locked);

            // ロックした行の状態を確認し、二重送信で解決日時が上書きされないようにする
            if ($locked->status === QaThreadStatus::Resolved) {
                throw QaThreadInvalidTransitionException::alreadyResolved();
            }

            $locked->update([
                'status' => QaThreadStatus::Resolved,
                'resolved_at' => now(),
            ]);
        });
    }
}
