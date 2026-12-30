<?php

declare(strict_types=1);

namespace App\Http\Requests\QaReply;

use App\Http\Requests\NormalizesBodyLineEndings;
use App\Models\QaReply;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 回答の編集リクエスト。URL の質問に属さない回答は編集できない。
 */
class UpdateRequest extends FormRequest
{
    use NormalizesBodyLineEndings;

    public function authorize(): bool
    {
        $thread = $this->route('thread');
        $reply = $this->route('reply');

        return $thread instanceof QaThread
            && $reply instanceof QaReply
            && $reply->qa_thread_id === $thread->id
            && $this->user()?->can('update', $reply) === true;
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
