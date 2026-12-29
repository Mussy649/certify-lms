<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 質問のタイトルと本文を更新するユースケース。資格・投稿者・解決状態は変更しない。
 */
final class UpdateAction
{
    use LocksQaThread;

    /**
     * @param array{title: string, body: string} $validated
     *
     * @throws ModelNotFoundException 質問が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない
     * @throws AuthorizationException 操作の権限がない
     */
    public function __invoke(User $actor, QaThread $thread, array $validated): void
    {
        DB::transaction(function () use ($actor, $thread, $validated): void {
            $locked = $this->lockThread($thread);
            Gate::forUser($actor)->authorize('update', $locked);

            $locked->update([
                'title' => $validated['title'],
                'body' => $validated['body'],
            ]);
        });
    }
}
