<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Notification\IndexRequest;
use App\UseCases\Notification\IndexAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use App\View\Composers\NotificationBadgeComposer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 受講生 / コーチが自分宛の通知を閲覧・既読化する Controller。
 *
 * 通知 ID はモデル結合せず文字列で受け取り、Action が本人宛の通知から検索する
 * (他人の通知は 404、管理者は対象の有無にかかわらず 403)。
 */
class NotificationController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View
    {
        $data = $action($request->user(), $request->tab());

        // ヘッダの未読バッジで同じ件数を数え直さないように引き渡す。
        // FormRequest は別インスタンスのため、$request ではなく request() の属性に設定する
        request()->attributes->set(NotificationBadgeComposer::UNREAD_COUNT_ATTRIBUTE, $data['unreadCount']);

        return view('notifications.index', $data);
    }

    public function markAsRead(Request $request, string $notification, MarkAsReadAction $action): RedirectResponse
    {
        $url = $action($request->user(), $notification);

        if ($url === null) {
            return redirect()
                ->route('notifications.index')
                ->with('error', '対象が削除されたか、閲覧権限がないため表示できません。');
        }

        return redirect()->to($url);
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): RedirectResponse
    {
        $action($request->user());

        return redirect()->route('notifications.index');
    }
}
