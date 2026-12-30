<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 質問掲示板の質問に対する認可ポリシー。
 *
 * - admin: 非公開資格を含む全質問の閲覧と削除のみ(投稿 / 編集 / 解決状態の変更は不可)
 * - coach(受講中): 担当する公開資格の質問の閲覧のみ
 * - student(受講中): 公開資格の質問の閲覧と投稿、自分の質問の編集 / 解決状態の変更 / 回答 0 件時の削除
 *
 * 受講中(in_progress)の判定は Middleware に依存せず本 Policy でも行う。
 * 一覧に含める行の絞り込みは本 Policy ではなく取得側のクエリで行う。
 */
class QaThreadPolicy
{
    public function viewAny(User $auth): bool
    {
        return match ($auth->role) {
            UserRole::Admin => true,
            UserRole::Coach, UserRole::Student => $auth->status === UserStatus::InProgress,
        };
    }

    /**
     * @throws ModelNotFoundException 質問の取得後に資格が削除された(質問がある資格は削除できないため、質問も消えている)
     */
    public function view(User $auth, QaThread $thread): bool
    {
        if ($auth->role === UserRole::Admin) {
            return true;
        }

        if ($auth->status !== UserStatus::InProgress) {
            return false;
        }

        $certification = $thread->certification ?? throw (new ModelNotFoundException)->setModel(Certification::class);

        if ($certification->status !== CertificationStatus::Published) {
            return false;
        }

        return $auth->role === UserRole::Student
            || $certification->coaches->contains('id', $auth->id);
    }

    public function create(User $auth): bool
    {
        return $auth->role === UserRole::Student && $auth->status === UserStatus::InProgress;
    }

    public function update(User $auth, QaThread $thread): bool
    {
        return $this->isOwnThread($auth, $thread);
    }

    /**
     * 回答件数は読み込み済みの値を使わず、判定の都度 DB に問い合わせる。
     */
    public function delete(User $auth, QaThread $thread): bool
    {
        if ($auth->role === UserRole::Admin) {
            return true;
        }

        return $this->isOwnThread($auth, $thread) && ! $thread->replies()->exists();
    }

    public function resolve(User $auth, QaThread $thread): bool
    {
        return $this->isOwnThread($auth, $thread);
    }

    public function unresolve(User $auth, QaThread $thread): bool
    {
        return $this->isOwnThread($auth, $thread);
    }

    private function isOwnThread(User $auth, QaThread $thread): bool
    {
        return $auth->role === UserRole::Student
            && $thread->user_id === $auth->id
            && $this->view($auth, $thread);
    }
}
