<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Http\Requests\NormalizesBodyLineEndings;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 質問の編集リクエスト。タイトルと本文のみ更新でき、資格は変更できない。
 */
class UpdateRequest extends FormRequest
{
    use NormalizesBodyLineEndings;

    public function authorize(): bool
    {
        $thread = $this->route('thread');

        return $thread instanceof QaThread
            && $this->user()?->can('update', $thread) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'タイトル',
            'body' => '本文',
        ];
    }
}
