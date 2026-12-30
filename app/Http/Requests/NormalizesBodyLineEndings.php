<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * 本文の改行(CRLF / CR)を検証前に LF へ統一し、改行 1 回を 1 文字として扱う FormRequest 用 trait。
 *
 * 文字列以外は変換せず、そのままバリデーションで拒否させる。
 */
trait NormalizesBodyLineEndings
{
    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        if (is_string($body)) {
            $this->merge(['body' => str_replace(["\r\n", "\r"], "\n", $body)]);
        }
    }
}
