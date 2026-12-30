<?php

declare(strict_types=1);

namespace App\Exceptions\QaThread;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 認可や入力検証の後に対象の資格が公開停止 / 削除され、質問を書き込めなくなった際の例外（HTTP 409）。
 * `QaThread\StoreAction`(投稿)、`QaThread\LocksQaThread`(投稿済みの質問の操作)、
 * `QaReply\LocksThreadForReply`(回答の操作。コーチの担当解除を含む)が throw する。
 */
final class QaThreadCertificationUnavailableException extends ConflictHttpException
{
    public function __construct(string $message = 'この資格は現在公開されていないため、質問を投稿できません。')
    {
        parent::__construct($message);
    }

    public static function forOperation(): self
    {
        return new self('この資格は現在公開されていないため、質問を操作できません。');
    }

    public static function forReplyOperation(): self
    {
        return new self('この資格は現在公開されていないため、回答を操作できません。');
    }

    public static function forUnassignedCoach(): self
    {
        return new self('担当資格から外れたため、回答を操作できません。');
    }

    /**
     * 直前の詳細 / 編集画面は閲覧できなくなっているため、HTML では共通の「直前ページへ戻す」処理を使わず一覧へ戻す。
     * 投稿時の競合は Controller が捕捉して投稿画面へ戻すため、ここには到達しない。
     *
     * @return RedirectResponse|false false の場合は共通の例外処理(409 の JSON)に任せる
     */
    public function render(Request $request): RedirectResponse|false
    {
        if ($request->expectsJson()) {
            return false;
        }

        return redirect()->route('qa-board.index')->with('error', $this->getMessage());
    }
}
