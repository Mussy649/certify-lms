<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FormRedisplayTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function arrayInputs(): array
    {
        return [
            'タイトル' => ['title', ['不正な値']],
            '本文' => ['body', ['不正な値']],
            '資格' => ['certification_id', ['不正な値']],
            '資格(入れ子)' => ['certification_id', [['不正な値']]],
        ];
    }

    #[DataProvider('arrayInputs')]
    public function test_create_form_is_redisplayed_after_array_input(string $field, mixed $value): void
    {
        $certification = Certification::factory()->published()->create();
        $valid = ['certification_id' => $certification->id, 'title' => '正常なタイトル', 'body' => '正常な本文'];

        $this->actingAs(User::factory()->student()->create())
            ->from(route('qa-board.create'))
            ->post(route('qa-board.store'), [...$valid, $field => $value])
            ->assertRedirect(route('qa-board.create'))
            ->assertSessionHasErrors($field);

        $response = $this->get(route('qa-board.create'))->assertOk()->assertDontSee('不正な値');
        foreach (['title' => '正常なタイトル', 'body' => '正常な本文'] as $name => $text) {
            if ($name !== $field) {
                $response->assertSee($text);
            }
        }
        $this->assertDatabaseCount('qa_threads', 0);
    }

    /**
     * 編集で受け付ける項目のみ。資格は更新に使わないため対象外。
     *
     * @return array<string, array{string, mixed}>
     */
    public static function arrayEditInputs(): array
    {
        return array_intersect_key(self::arrayInputs(), ['タイトル' => true, '本文' => true]);
    }

    #[DataProvider('arrayEditInputs')]
    public function test_edit_form_shows_the_stored_value_after_array_input(string $field, mixed $value): void
    {
        $thread = QaThread::factory()->create(['title' => '保存済みタイトル', 'body' => '保存済み本文']);

        $this->actingAs($thread->user)
            ->from(route('qa-board.edit', $thread))
            ->patch(route('qa-board.update', $thread), ['title' => '入力タイトル', 'body' => '入力本文', $field => $value])
            ->assertRedirect(route('qa-board.edit', $thread));

        $this->get(route('qa-board.edit', $thread))
            ->assertOk()
            ->assertDontSee('不正な値')
            ->assertSee($field === 'title' ? '保存済みタイトル' : '保存済み本文')
            ->assertSee($field === 'title' ? '入力本文' : '入力タイトル');
        $this->assertSame(['保存済みタイトル', '保存済み本文'], [$thread->fresh()->title, $thread->fresh()->body]);
    }

    public function test_operation_buttons_are_shown_only_to_the_owner(): void
    {
        $thread = QaThread::factory()->create();

        $this->actingAs($thread->user)->get(route('qa-board.show', $thread))
            ->assertSee(route('qa-board.edit', $thread))
            ->assertSee('この質問を削除しますか')
            ->assertSee(route('qa-board.resolve', $thread));

        $this->actingAs(User::factory()->student()->create())->get(route('qa-board.show', $thread))
            ->assertOk()
            ->assertDontSee(route('qa-board.edit', $thread))
            ->assertDontSee('この質問を削除しますか')
            ->assertDontSee(route('qa-board.resolve', $thread));
    }
}
