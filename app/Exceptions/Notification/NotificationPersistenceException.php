<?php

declare(strict_types=1);

namespace App\Exceptions\Notification;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * アプリ内通知を保存できなかった場合の例外（HTTP 500）。呼び出し元の業務トランザクションはロールバックされる。
 *
 * 元の例外は SQL のバインド値(通知の本文など)を含むため連結しない。
 * 原因の記録は throw する側の NotificationDispatchService が行う。
 */
final class NotificationPersistenceException extends HttpException
{
    public function __construct()
    {
        parent::__construct(500, '処理を完了できませんでした。しばらく時間をおいて、もう一度お試しください。');
    }

    /**
     * HTML では入力内容を保持して直前の画面へ戻す。
     *
     * @return RedirectResponse|false false の場合は共通の例外処理(500 の JSON)に任せる
     */
    public function render(Request $request): RedirectResponse|false
    {
        if ($request->expectsJson()) {
            return false;
        }

        return redirect()->back()->withInput()->with('error', $this->getMessage());
    }
}
