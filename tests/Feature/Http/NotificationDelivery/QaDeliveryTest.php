<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class QaDeliveryTest extends DeliveryTestCase
{
    private User $owner;

    private User $coach;

    private Certification $certification;

    private array $question;

    private const REPLY = ['body' => '解説の図を参照してください'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->student()->create();
        $this->certification = Certification::factory()->published()->create();
        $this->coach = $this->assignCoach($this->certification);
        $this->question = [
            'certification_id' => $this->certification->id,
            'title' => '計算方法について',
            'body' => '途中式を確認したいです',
        ];
    }

    private function thread(): QaThread
    {
        return QaThread::factory()->for($this->owner)->for($this->certification)->create();
    }

    #[DataProvider('mailOutcomes')]
    public function test_question_reaches_only_current_coaches_once(bool $failure): void
    {
        $this->failMail = $failure;
        $second = $this->assignCoach($this->certification);
        $this->assignCoach($this->certification, former: true);
        $this->assignCoach(Certification::factory()->published()->create());
        Enrollment::factory()->for($this->certification)->for(User::factory()->student())->create();

        $response = $this->actingAs($this->owner)->post(route('qa-board.store'), $this->question);
        $thread = QaThread::sole();
        $response->assertRedirect(route('qa-board.show', $thread))->assertSessionHas('success', '質問を投稿しました。');
        $this->assertDatabaseHas('qa_threads', [...$this->question, 'user_id' => $this->owner->id]);
        $this->assertDelivered('qa_thread_posted', $thread->id, $this->coach, $second);
    }

    public static function authors(): array
    {
        return [['coach', false], ['student', false], ['owner', false], ['coach', true]];
    }

    #[DataProvider('authors')]
    public function test_reply_only_notifies_another_author_of_the_question(string $role, bool $failure): void
    {
        $this->failMail = $failure;
        $thread = $this->thread();
        $actor = match ($role) {
            'coach' => $this->coach,
            'student' => User::factory()->student()->create(),
            'owner' => $this->owner,
        };
        $this->actingAs($actor)->post(route('qa-board.replies.store', $thread), self::REPLY)
            ->assertRedirect(route('qa-board.show', $thread))->assertSessionHas('success', '回答を投稿しました。');
        $this->assertDatabaseCount('qa_replies', 1);
        $this->assertDatabaseHas('qa_replies', [...self::REPLY, 'user_id' => $actor->id, 'qa_thread_id' => $thread->id]);
        if ($role === 'owner') {
            $this->assertSilent();

            return;
        }
        $this->assertDelivered('qa_reply_received', $thread->id, $this->owner);
    }

    public function test_json_save_failure_returns_only_the_public_error_without_redirect(): void
    {
        config(['app.debug' => false]);
        $this->failSave = true;
        $this->actingAs($this->owner)->postJson(route('qa-board.store'), $this->question)
            ->assertStatus(500)
            ->assertHeaderMissing('Location')
            ->assertExactJson(['message' => self::ERROR]);
        $this->assertDatabaseCount('qa_threads', 0);
        $this->assertNoDelivery();
    }

    #[DataProvider('navigationContexts')]
    public function test_question_failure_restores_the_selected_certification_title_and_body(string $context): void
    {
        $this->failSave = true;
        Certification::factory()->published()->create();
        $back = route('qa-board.create');
        $this->actingAs($this->owner);
        $this->prepareNavigation($context, $back);
        $response = $this->postWithNavigation($context, route('qa-board.store'), $this->question);
        $this->assertDatabaseCount('qa_threads', 0);
        $this->assertSaveFailure($response, $back, $this->question);
    }

    #[DataProvider('resourceNavigationContexts')]
    public function test_reply_failure_restores_body_and_keeps_question(string $context): void
    {
        $this->failSave = true;
        $thread = $this->thread();
        $back = route('qa-board.show', $thread);
        $this->actingAs($this->coach);
        $this->prepareNavigation($context, $back, $thread->id);
        $response = $this->postWithNavigation($context, route('qa-board.replies.store', $thread), self::REPLY);
        $this->assertDatabaseCount('qa_replies', 0);
        $this->assertModelExists($thread);
        $this->assertSaveFailure($response, $back, self::REPLY);
    }

    public static function rejections(): array
    {
        return [['thread', false], ['thread', true], ['reply', false], ['reply', true]];
    }

    #[DataProvider('rejections')]
    public function test_rejected_post_does_not_notify(string $kind, bool $forbidden): void
    {
        $reply = $kind === 'reply';
        $url = $reply ? route('qa-board.replies.store', $this->thread()) : route('qa-board.store');
        $input = $reply ? self::REPLY : $this->question;
        if ($forbidden) {
            $this->actingAs(User::factory()->coach()->create())->post($url, $input)->assertForbidden();
        } else {
            $this->actingAs($reply ? $this->coach : $this->owner)->post($url, [...$input, 'body' => ''])
                ->assertSessionHasErrors('body');
        }
        $this->assertDatabaseCount($reply ? 'qa_replies' : 'qa_threads', 0);
        $this->assertSilent();
    }

    public static function nonPostingOperations(): array
    {
        return [
            ['patch', 'qa-board.update'],
            ['delete', 'qa-board.destroy'],
            ['patch', 'qa-board.replies.update'],
            ['delete', 'qa-board.replies.destroy'],
            ['post', 'qa-board.resolve'],
            ['post', 'qa-board.unresolve'],
            ['delete', 'admin.qa-board.destroy'],
            ['delete', 'admin.qa-board.replies.destroy'],
        ];
    }

    #[DataProvider('nonPostingOperations')]
    public function test_non_posting_operation_succeeds_without_delivery(string $method, string $route): void
    {
        $thread = $route === 'qa-board.unresolve'
            ? QaThread::factory()->for($this->owner)->for($this->certification)->resolved()->create()
            : $this->thread();
        $actor = $this->owner;
        $parameters = [$thread];
        $input = ['title' => '変更したタイトル', 'body' => '変更した本文'];
        if (str_contains($route, '.replies.')) {
            $actor = $this->coach;
            $parameters[] = QaReply::factory()->for($thread, 'thread')->for($actor)->create();
            unset($input['title']);
        }
        if (str_starts_with($route, 'admin.')) {
            $actor = User::factory()->admin()->create();
        }
        $this->actingAs($actor)->{$method}(route($route, $parameters), $method === 'patch' ? $input : [])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSilent();
    }
}
