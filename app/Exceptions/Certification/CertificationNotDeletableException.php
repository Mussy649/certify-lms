<?php

declare(strict_types=1);

namespace App\Exceptions\Certification;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 削除条件を満たさない資格マスタを削除しようとした際の例外（HTTP 409）。
 * `Certification\DestroyAction` が「下書き状態のみ削除可」「質問掲示板に投稿がある資格は削除不可」のドメインルールから throw する。
 */
final class CertificationNotDeletableException extends ConflictHttpException
{
    public function __construct(?\Throwable $previous = null, string $message = '下書き状態の資格のみ削除できます。')
    {
        parent::__construct($message, $previous);
    }

    public static function forQaThreads(?\Throwable $previous = null): self
    {
        return new self($previous, '質問掲示板に投稿があるため、この資格は削除できません。');
    }
}
