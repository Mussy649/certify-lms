<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaThread;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 管理者がモデレーションとして質問を物理削除するユースケース。回答は CASCADE で削除される。
 * 認可は呼び出し側(role:admin Middleware と QaThreadPolicy::delete)で行う。
 *
 * 削除の可否は資格の公開状態や回答の有無に依存しないため、ロックするのは質問の行だけにする。
 */
final class DestroyAsAdminAction
{
    /**
     * @throws ModelNotFoundException 質問が削除されている
     */
    public function __invoke(QaThread $thread): void
    {
        DB::transaction(function () use ($thread): void {
            // 削除済みの質問を成功扱いにしないよう、最新の行をロックして取得する
            QaThread::query()->lockForUpdate()->findOrFail($thread->id)->delete();
        });
    }
}
