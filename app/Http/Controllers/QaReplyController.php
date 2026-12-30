<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\QaReply\StoreRequest;
use App\Http\Requests\QaReply\UpdateRequest;
use App\Models\QaReply;
use App\Models\QaThread;
use App\UseCases\QaReply\DestroyAction;
use App\UseCases\QaReply\DestroyAsAdminAction;
use App\UseCases\QaReply\StoreAction;
use App\UseCases\QaReply\UpdateAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 質問掲示板の回答 Controller。投稿・編集は受講生 / コーチ用で、削除は本人用と管理者用でルートと Action を分ける。
 * URL の質問に属さない回答はルートの scopeBindings で 404 になる。
 */
class QaReplyController extends Controller
{
    public function store(QaThread $thread, StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $action($request->user(), $thread, $request->validated());

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '回答を投稿しました。');
    }

    public function edit(QaThread $thread, QaReply $reply): View
    {
        $this->authorize('update', $reply);

        return view('qa-thread.reply-edit', ['thread' => $thread, 'reply' => $reply]);
    }

    public function update(
        QaThread $thread,
        QaReply $reply,
        UpdateRequest $request,
        UpdateAction $action,
    ): RedirectResponse {
        $action($request->user(), $thread, $reply, $request->validated());

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '回答を更新しました。');
    }

    public function destroy(Request $request, QaThread $thread, QaReply $reply, DestroyAction $action): RedirectResponse
    {
        $this->authorize('delete', $reply);

        $action($request->user(), $thread, $reply);

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '回答を削除しました。');
    }

    public function destroyAsAdmin(QaThread $thread, QaReply $reply, DestroyAsAdminAction $action): RedirectResponse
    {
        $this->authorize('delete', $reply);

        $action($thread, $reply);

        return redirect()
            ->route('admin.qa-board.show', $thread)
            ->with('success', '回答を削除しました。');
    }
}
