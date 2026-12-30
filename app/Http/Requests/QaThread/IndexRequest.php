<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * 質問一覧の絞り込みリクエスト。受講生 / コーチ / admin 共通で利用する。
 *
 * 指定できる資格はロールの閲覧範囲に限る。資格の指定がない場合の一覧の絞り込みは取得側で行う。
 */
class IndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', QaThread::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'keyword' => ['nullable', 'string', 'max:100'],
            'certification_id' => ['nullable', 'ulid', $this->viewableCertification()],
            'status' => ['nullable', Rule::enum(QaThreadStatus::class)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'keyword' => 'キーワード',
            'certification_id' => '資格',
            'status' => '解決状態',
        ];
    }

    /**
     * @return array{keyword: ?string, certification_id: ?string, status: ?string}
     */
    public function filters(): array
    {
        return [
            'keyword' => $this->validated('keyword'),
            'certification_id' => $this->validated('certification_id'),
            'status' => $this->validated('status'),
        ];
    }

    private function viewableCertification(): Exists
    {
        $rule = Rule::exists('certifications', 'id');
        $user = $this->user();

        if ($user->role === UserRole::Admin) {
            return $rule;
        }

        $rule->where('status', CertificationStatus::Published->value);

        if ($user->role === UserRole::Coach) {
            $rule->whereIn('id', $user->coachingCertificationIds());
        }

        return $rule;
    }
}
