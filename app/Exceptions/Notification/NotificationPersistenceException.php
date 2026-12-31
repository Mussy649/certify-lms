<?php

declare(strict_types=1);

namespace App\Exceptions\Notification;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
     * HTML では入力内容を保持して、操作した業務画面へ戻す。
     *
     * @return RedirectResponse|false false の場合は共通の例外処理(500 の JSON)に任せる
     */
    public function render(Request $request): RedirectResponse|false
    {
        if ($request->expectsJson()) {
            return false;
        }

        return redirect()->to($this->returnUrl($request))->withInput()->with('error', $this->getMessage());
    }

    /**
     * 戻り先はサーバー側でルートから組み立てる。Referer / セッションの直前 URL は、クエリを除いて
     * その画面と一致する場合だけ使う(絞り込み条件を保つため)。外部や別画面の URL には移動しない。
     */
    private function returnUrl(Request $request): string
    {
        $screen = $this->operationScreen($request);
        $previous = url()->previous($screen);

        return Str::before($previous, '?') === $screen ? $previous : $screen;
    }

    private function operationScreen(Request $request): string
    {
        return match ($request->route()?->getName()) {
            'chat.storeMessage' => route('chat.show', $request->route('room')),
            'qa-board.store' => route('qa-board.create'),
            'qa-board.replies.store' => route('qa-board.show', $request->route('thread')),
            'meetings.store' => route('meetings.create', $request->route('enrollment')),
            'meetings.cancel' => route('meetings.show', $request->route('meeting')),
            default => route('dashboard.index'),
        };
    }
}
