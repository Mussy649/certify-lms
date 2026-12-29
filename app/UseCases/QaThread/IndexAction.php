<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Enums\UserRole;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 閲覧者の範囲に絞った質問一覧と、資格フィルタの選択候補を取得するユースケース。
 * 質問は新着順(同一日時は id の降順)。キーワードは質問本文のみを部分一致で検索する。
 */
final class IndexAction
{
    private const PER_PAGE = 20;

    /**
     * @param array{keyword: ?string, certification_id: ?string, status: ?string} $filters
     *
     * @return array{threads: LengthAwarePaginator, certifications: Collection<int, Certification>}
     */
    public function __invoke(User $viewer, array $filters): array
    {
        $threads = QaThread::query()
            ->visibleTo($viewer)
            ->when(
                $filters['keyword'] !== null,
                fn (Builder $q) => $q->where('body', 'like', '%'.addcslashes($filters['keyword'], '%_\\').'%'),
            )
            ->when(
                $filters['certification_id'] !== null,
                fn (Builder $q) => $q->where('certification_id', $filters['certification_id']),
            )
            ->when(
                $filters['status'] !== null,
                fn (Builder $q) => $q->where('status', $filters['status']),
            )
            ->with(['user', 'certification'])
            ->withCount('replies')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return [
            'threads' => $threads,
            'certifications' => $this->selectableCertifications($viewer),
        ];
    }

    /**
     * @return Collection<int, Certification>
     */
    private function selectableCertifications(User $viewer): Collection
    {
        return Certification::query()
            ->when($viewer->role !== UserRole::Admin, fn (Builder $q) => $q->published())
            ->when($viewer->role === UserRole::Coach, fn (Builder $q) => $q->assignedTo($viewer))
            ->orderBy('name')
            ->get();
    }
}
