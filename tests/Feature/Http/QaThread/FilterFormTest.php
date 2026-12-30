<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 質問一覧の絞り込みフォームと資格チップが検索条件を引き継ぐことを、描画した HTML から検証する。
 * 実際のキー操作はブラウザでの確認対象で、ここでは HTML の暗黙の送信規則(最初の送信ボタンを使う)を前提にする。
 */
class FilterFormTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('keywords')]
    public function test_certification_chips_keep_keyword_and_status(string $keyword): void
    {
        $certification = Certification::factory()->published()->create();

        $xpath = $this->render(['keyword' => $keyword, 'status' => 'resolved']);

        $this->assertSame(
            ['status' => 'resolved', 'keyword' => $keyword],
            $this->chipQuery($xpath, 'すべての資格'),
        );
        $this->assertEqualsCanonicalizing(
            ['certification_id' => $certification->id, 'status' => 'resolved', 'keyword' => $keyword],
            $this->chipQuery($xpath, $certification->name),
        );
    }

    public static function keywords(): array
    {
        return ['zero' => ['0'], 'word' => ['検索語']];
    }

    public function test_certification_chips_omit_empty_conditions(): void
    {
        Certification::factory()->published()->create();

        $xpath = $this->render([]);

        $this->assertSame([], $this->chipQuery($xpath, 'すべての資格'));
    }

    #[DataProvider('statuses')]
    public function test_implicit_submission_keeps_all_conditions(string $status): void
    {
        $certification = Certification::factory()->published()->create();
        $query = ['certification_id' => $certification->id, 'keyword' => '0', 'status' => $status, 'page' => 2];

        $xpath = $this->render($query);
        $defaultButton = $xpath->query('//form[@id="qa-board-filter-form"]//button[@type="submit"]')->item(0);

        $this->assertSame(
            ['certification_id' => $certification->id, 'keyword' => '0', 'status' => $status],
            $this->submittedData($xpath, $defaultButton),
        );
    }

    public static function statuses(): array
    {
        return ['all' => [''], 'unresolved' => ['unresolved'], 'resolved' => ['resolved']];
    }

    #[DataProvider('segments')]
    public function test_status_button_changes_only_status(string $label, string $expected): void
    {
        $certification = Certification::factory()->published()->create();

        $xpath = $this->render(['certification_id' => $certification->id, 'keyword' => '0', 'status' => 'resolved']);
        $button = $xpath->query('//button[@role="tab"][normalize-space()="'.$label.'"]')->item(0);

        $this->assertSame(
            ['certification_id' => $certification->id, 'keyword' => '0', 'status' => $expected],
            $this->submittedData($xpath, $button),
        );
    }

    public static function segments(): array
    {
        return ['all' => ['すべて', ''], 'unresolved' => ['未解決', 'unresolved']];
    }

    private function render(array $query): DOMXPath
    {
        $html = $this->actingAs(User::factory()->student()->create())
            ->get(route('qa-board.index', $query))
            ->assertOk()
            ->getContent();

        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($document);
    }

    /**
     * 押したボタンと各入力欄を文書順に並べ、同名の値は後勝ちにして送信内容を組み立てる(PHP の受け取り方と同じ)。
     *
     * @return array<string, string>
     */
    private function submittedData(DOMXPath $xpath, DOMElement $submitter): array
    {
        $data = [];

        foreach ($xpath->query('//form[@id="qa-board-filter-form"]//*[self::input or self::button]') as $control) {
            if ($control->nodeName === 'button' && ! $control->isSameNode($submitter)) {
                continue;
            }

            $data[$control->getAttribute('name')] = $control->getAttribute('value');
        }

        ksort($data);

        return $data;
    }

    /**
     * @return array<string, string>
     */
    private function chipQuery(DOMXPath $xpath, string $label): array
    {
        $link = $xpath->query('//a[@aria-pressed][contains(normalize-space(), "'.$label.'")]')->item(0);
        $this->assertNotNull($link, $label);
        parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);

        return $query;
    }
}
