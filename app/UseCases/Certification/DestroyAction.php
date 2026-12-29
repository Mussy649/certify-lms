<?php

declare(strict_types=1);

namespace App\UseCases\Certification;

use App\Enums\CertificationStatus;
use App\Exceptions\Certification\CertificationNotDeletableException;
use App\Models\Certification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 資格マスタを物理削除するユースケース。質問掲示板に投稿がない下書き状態の資格のみ削除可能。
 */
final class DestroyAction
{
    private const MYSQL_ROW_IS_REFERENCED = 1451;

    private const QA_THREAD_FOREIGN_KEY = 'qa_threads_certification_id_foreign';

    /**
     * @throws CertificationNotDeletableException 下書き状態以外、または質問掲示板に投稿がある資格は削除不可
     */
    public function __invoke(Certification $certification): void
    {
        if ($certification->status !== CertificationStatus::Draft) {
            throw new CertificationNotDeletableException;
        }

        if ($certification->qaThreads()->exists()) {
            throw CertificationNotDeletableException::forQaThreads();
        }

        try {
            DB::transaction(fn () => $certification->delete());
        } catch (QueryException $e) {
            // 存在確認の後に質問が投稿された場合は、外部キー制約の違反を業務エラーとして扱う
            if ($this->isQaThreadForeignKeyViolation($e)) {
                throw CertificationNotDeletableException::forQaThreads($e);
            }

            throw $e;
        }
    }

    private function isQaThreadForeignKeyViolation(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === self::MYSQL_ROW_IS_REFERENCED
            && str_contains($e->errorInfo[2] ?? '', 'CONSTRAINT `'.self::QA_THREAD_FOREIGN_KEY.'`');
    }
}
