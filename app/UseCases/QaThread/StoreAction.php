<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\QaThreadStatus;
use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use App\Services\NotificationDispatchService;
use Illuminate\Support\Facades\DB;

/**
 * 質問を未解決の状態で投稿するユースケース。
 */
final class StoreAction
{
    public function __construct(
        private readonly NotificationDispatchService $notificationDispatcher,
    ) {}

    /**
     * @param array{certification_id: string, title: string, body: string} $validated
     *
     * @throws QaThreadCertificationUnavailableException 対象の資格が公開中でない
     */
    public function __invoke(User $author, array $validated): QaThread
    {
        return DB::transaction(function () use ($author, $validated): QaThread {
            // 登録が終わるまで資格の公開停止と削除を待たせる
            $certification = Certification::query()
                ->published()
                ->whereKey($validated['certification_id'])
                ->sharedLock()
                ->first(['id']);

            if ($certification === null) {
                throw new QaThreadCertificationUnavailableException;
            }

            $thread = QaThread::create([
                'certification_id' => $certification->id,
                'user_id' => $author->id,
                'title' => $validated['title'],
                'body' => $validated['body'],
                'status' => QaThreadStatus::Open,
            ]);

            $this->notificationDispatcher->qaThreadPosted($thread);

            return $thread;
        });
    }
}
