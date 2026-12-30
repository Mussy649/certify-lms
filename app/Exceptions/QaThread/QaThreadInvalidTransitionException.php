<?php

declare(strict_types=1);

namespace App\Exceptions\QaThread;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 質問の解決状態を、現在と同じ状態へ変更しようとした際の例外（HTTP 409）。二重送信などで発生する。
 * `QaThread\ResolveAction` / `QaThread\UnresolveAction` が throw する。
 */
final class QaThreadInvalidTransitionException extends ConflictHttpException
{
    public static function alreadyResolved(): self
    {
        return new self('この質問はすでに解決済みです。');
    }

    public static function alreadyOpen(): self
    {
        return new self('この質問はすでに未解決です。');
    }
}
