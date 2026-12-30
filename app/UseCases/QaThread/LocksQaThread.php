<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\CertificationStatus;
use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\Certification;
use App\Models\QaThread;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 受講生 / コーチが質問を書き換えるユースケース用の trait。トランザクション内で呼び出し、資格 → 質問の順にロックする。
 *
 * デッドロックを避けるため、受講生 / コーチの操作は 資格 → 質問 → 担当割当(必要時) → 回答(必要時) の順にロックする。
 * 管理者の削除は資格の公開状態に依存しないためこの trait を使わず、質問 → 回答(必要時) の順にロックする。
 */
trait LocksQaThread
{
    /**
     * 資格の公開停止をコミットまで待たせ、最新の質問と資格を返す。
     *
     * @throws ModelNotFoundException 質問が削除されている
     * @throws QaThreadCertificationUnavailableException 資格が公開中でない
     */
    private function lockThread(QaThread $thread): QaThread
    {
        $certification = Certification::query()
            ->whereKey($thread->certification_id)
            ->sharedLock()
            ->first();

        $locked = QaThread::query()
            ->where('certification_id', $thread->certification_id)
            ->lockForUpdate()
            ->findOrFail($thread->id);

        // 質問がある資格は削除できないため、質問を取得できた場合は資格も存在する
        if ($certification?->status !== CertificationStatus::Published) {
            throw $this->unavailableCertification();
        }

        return $locked->setRelation('certification', $certification);
    }

    /**
     * 資格が公開中でない場合の例外。回答の操作では LocksThreadForReply が上書きする。
     */
    private function unavailableCertification(): QaThreadCertificationUnavailableException
    {
        return QaThreadCertificationUnavailableException::forOperation();
    }
}
