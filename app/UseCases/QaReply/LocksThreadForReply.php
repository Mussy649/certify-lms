<?php

declare(strict_types=1);

namespace App\UseCases\QaReply;

use App\Enums\UserRole;
use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\CertificationCoachAssignment;
use App\Models\QaThread;
use App\Models\User;
use App\UseCases\QaThread\LocksQaThread;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 回答を書き込むユースケース用の trait。トランザクション内で呼び出し、資格 → 質問 → 担当割当の順にロックする。
 * 回答の行は呼び出し側で最後にロックする。
 */
trait LocksThreadForReply
{
    use LocksQaThread;

    /**
     * @throws ModelNotFoundException 質問が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない、またはコーチが担当から外れた
     */
    private function lockThreadForReply(User $actor, QaThread $thread): QaThread
    {
        $locked = $this->lockThread($thread);

        // 担当解除は割当の行だけを更新し資格の行には触れないため、割当の行もロックする
        if ($actor->role === UserRole::Coach && CertificationCoachAssignment::query()
            ->where('certification_id', $locked->certification_id)
            ->where('user_id', $actor->id)
            ->whereNull('unassigned_at')
            ->sharedLock()
            ->first(['id']) === null) {
            throw QaThreadCertificationUnavailableException::forUnassignedCoach();
        }

        return $locked;
    }

    /**
     * LocksQaThread のメッセージを回答の操作向けに差し替える。
     */
    private function unavailableCertification(): QaThreadCertificationUnavailableException
    {
        return QaThreadCertificationUnavailableException::forReplyOperation();
    }
}
