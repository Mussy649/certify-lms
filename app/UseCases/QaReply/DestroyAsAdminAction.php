<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Models\QaReply;
use App\Models\QaThread;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 管理者がモデレーションとして回答を物理削除するユースケース。親質問と解決状態は変更しない。
 * 認可は呼び出し側(role:admin Middleware と QaReplyPolicy::delete)で行う。
 */
final class DestroyAsAdminAction
{
    /**
     * @throws ModelNotFoundException 質問または回答が削除されている
     */
    public function __invoke(QaThread $thread, QaReply $reply): void
    {
        DB::transaction(function () use ($thread, $reply): void {
            // 受講生 / コーチの操作とロックの順序を揃え、質問 → 回答 の順にロックする
            $locked = QaThread::query()->lockForUpdate()->findOrFail($thread->id);
            $locked->replies()->lockForUpdate()->findOrFail($reply->id)->delete();
        });
    }
}
