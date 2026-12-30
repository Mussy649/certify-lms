<?php

declare(strict_types=1);

namespace Tests\Feature\View;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 共通の 403 画面に表示する説明文を、テスト専用ルートで機能から独立して検証する。
 */
class ForbiddenPageTest extends TestCase
{
    private const DEFAULT_DESCRIPTION = 'このページを表示する権限がありません。';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::get('_test/forbidden/policy', fn () => throw new AuthorizationException);
            Route::get('_test/forbidden/empty', fn () => abort(403));
            Route::get('_test/forbidden/custom', fn () => abort(403, request()->query('message')));
        });
    }

    #[DataProvider('defaultMessageUrls')]
    public function test_shows_japanese_default_description(string $url): void
    {
        $this->get($url)
            ->assertForbidden()
            ->assertSee('アクセス権限がありません')
            ->assertSee(self::DEFAULT_DESCRIPTION)
            ->assertDontSee('This action is unauthorized.');
    }

    public static function defaultMessageUrls(): array
    {
        return [
            'framework default message' => ['_test/forbidden/policy'],
            'empty message' => ['_test/forbidden/empty'],
        ];
    }

    #[DataProvider('customMessages')]
    public function test_keeps_custom_message(string $message): void
    {
        $this->get('_test/forbidden/custom?'.http_build_query(['message' => $message]))
            ->assertForbidden()
            ->assertSee($message)
            ->assertDontSee(self::DEFAULT_DESCRIPTION);
    }

    public static function customMessages(): array
    {
        return [
            'japanese' => ['受講中または修了済の資格のみ模試を表示できます。'],
            'other english' => ['This action is unauthorized for your plan.'],
        ];
    }

    public function test_json_response_is_unchanged(): void
    {
        $this->getJson('_test/forbidden/policy')
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');
    }
}
