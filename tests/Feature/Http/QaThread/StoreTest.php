<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_form_offers_published_certifications_only(): void
    {
        $published = Certification::factory()->published()->create();
        Certification::factory()->draft()->create();
        Certification::factory()->archived()->create();

        $response = $this->actingAs(User::factory()->student()->create())
            ->get(route('qa-board.create'))
            ->assertOk()
            ->assertSee($published->name)
            ->assertSee(route('qa-board.store'));

        $this->assertSame([$published->id], $response->viewData('certifications')->pluck('id')->all());
    }

    public function test_student_without_enrollment_can_post_and_server_sets_the_owner_and_state(): void
    {
        $student = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();

        $response = $this->actingAs($student)->post(route('qa-board.store'), [
            ...$this->payload($certification),
            'id' => '01hzzzzzzzzzzzzzzzzzzzzzzz',
            'user_id' => $other->id,
            'status' => QaThreadStatus::Resolved->value,
            'resolved_at' => '2000-01-01 00:00:00',
            'created_at' => '2000-01-01 00:00:00',
            'updated_at' => '2000-01-01 00:00:00',
        ]);

        $thread = QaThread::sole();
        $response->assertRedirect(route('qa-board.show', $thread));
        $response->assertSessionHas('success', '質問を投稿しました。');
        $this->assertNotSame('01hzzzzzzzzzzzzzzzzzzzzzzz', $thread->id);
        $this->assertSame($student->id, $thread->user_id);
        $this->assertSame($certification->id, $thread->certification_id);
        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->assertNull($thread->resolved_at);
        $this->assertGreaterThan(2000, $thread->created_at->year);
        $this->assertGreaterThan(2000, $thread->updated_at->year);
        $this->get(route('qa-board.show', $thread))->assertOk()->assertSee('タイトル');
    }

    public function test_body_line_endings_are_normalized_before_the_length_limit(): void
    {
        $certification = Certification::factory()->published()->create();
        $this->actingAs(User::factory()->student()->create());

        $this->post(route('qa-board.store'), $this->payload($certification, str_repeat('あ', 2000)."\r\n".str_repeat('い', 2999)))
            ->assertSessionHasNoErrors();

        $this->assertSame(str_repeat('あ', 2000)."\n".str_repeat('い', 2999), QaThread::sole()->body);

        $this->post(route('qa-board.store'), $this->payload($certification, str_repeat('あ', 2000)."\r\n".str_repeat('い', 3000)))
            ->assertSessionHasErrors('body');
        $this->assertDatabaseCount('qa_threads', 1);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidInputs(): array
    {
        return [
            '資格が未入力' => [['certification_id' => ''], 'certification_id'],
            'タイトルが未入力' => [['title' => ''], 'title'],
            'タイトルが201文字' => [['title' => str_repeat('a', 201)], 'title'],
            '本文が未入力' => [['body' => ''], 'body'],
        ];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected_with_old_values(array $override, string $field): void
    {
        $certification = Certification::factory()->published()->create();

        $this->actingAs(User::factory()->student()->create())
            ->from(route('qa-board.create'))
            ->post(route('qa-board.store'), [...$this->payload($certification), ...$override])
            ->assertRedirect(route('qa-board.create'))
            ->assertSessionHasErrors($field)
            ->assertSessionHasInput($field === 'body' ? 'title' : 'body');

        $this->assertDatabaseCount('qa_threads', 0);
    }

    public function test_unpublished_certification_is_rejected(): void
    {
        $this->actingAs(User::factory()->student()->create());

        foreach (['draft', 'archived'] as $state) {
            $certification = Certification::factory()->{$state}()->create();
            $this->post(route('qa-board.store'), $this->payload($certification))
                ->assertSessionHasErrors('certification_id');
        }

        $this->assertDatabaseCount('qa_threads', 0);
    }

    public function test_users_other_than_in_progress_students_cannot_post(): void
    {
        $certification = Certification::factory()->published()->create();
        $users = [
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->invited()->create(),
        ];

        foreach ($users as $user) {
            $this->actingAs($user);
            $this->assertForbiddenInJapanese($this->get(route('qa-board.create')));
            $this->assertForbiddenInJapanese($this->post(route('qa-board.store'), $this->payload($certification)));
        }

        $this->assertDatabaseCount('qa_threads', 0);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('qa-board.create'))->assertRedirect(route('login'));
        $this->post(route('qa-board.store'))->assertRedirect(route('login'));
    }

    private function assertForbiddenInJapanese(TestResponse $response): void
    {
        $response->assertForbidden()
            ->assertSee('このページを表示する権限がありません。')
            ->assertDontSee('This action is unauthorized.');
    }

    /**
     * @return array{certification_id: string, title: string, body: string}
     */
    private function payload(Certification $certification, string $body = '本文です。'): array
    {
        return ['certification_id' => $certification->id, 'title' => 'タイトル', 'body' => $body];
    }
}
