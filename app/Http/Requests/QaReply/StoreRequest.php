<?php

declare(strict_types=1);

namespace App\Http\Requests\QaReply;

use App\Http\Requests\NormalizesBodyLineEndings;
use App\Models\QaReply;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 回答の新規投稿リクエスト。親質問はルートから、投稿者はサーバー側で設定する。
 */
class StoreRequest extends FormRequest
{
    use NormalizesBodyLineEndings;

    public function authorize(): bool
    {
        $thread = $this->route('thread');

        return $thread instanceof QaThread
            && $this->user()?->can('create', [QaReply::class, $thread]) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'body' => '回答本文',
        ];
    }
}
