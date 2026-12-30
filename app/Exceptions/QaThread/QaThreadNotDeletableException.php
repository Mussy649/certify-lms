<?php

declare(strict_types=1);

namespace App\Exceptions\QaThread;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 認可の確認後に回答が投稿され、質問者が質問を削除できなくなった際の例外（HTTP 409）。
 * `QaThread\DestroyAction` が throw する。
 */
final class QaThreadNotDeletableException extends ConflictHttpException
{
    public function __construct(string $message = '回答が投稿されたため、この質問は削除できません。')
    {
        parent::__construct($message);
    }
}
