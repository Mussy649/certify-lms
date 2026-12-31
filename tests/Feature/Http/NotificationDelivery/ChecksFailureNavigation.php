<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait ChecksFailureNavigation
{
    private ?string $expectedReferer = null;

    public static function navigationContexts(): array
    {
        return [
            'original referer' => ['referer'],
            'no referer or history' => ['none'],
            'previous GET only' => ['history'],
            'external referer without history' => ['external'],
            'different local screen' => ['otherScreen'],
        ];
    }

    public static function resourceNavigationContexts(): array
    {
        return [
            ...self::navigationContexts(),
            'same route with another resource' => ['otherResource'],
        ];
    }

    protected function prepareNavigation(string $context, string $back, ?string $resourceId = null): void
    {
        if ($context === 'history') {
            $this->get($back)->assertOk();
        } elseif ($context === 'referer') {
            $this->from($back);
        }
        $this->assertSame(in_array($context, ['history', 'referer'], true) ? $back : null, session()->previousUrl());

        $this->expectedReferer = match ($context) {
            'referer' => $back,
            'history', 'none' => null,
            'external' => 'https://outside.invalid/redirect',
            'otherScreen' => route('dashboard.index', ['page' => 2]),
            'otherResource' => $this->otherResourceUrl($back, $resourceId),
        };
        if ($this->expectedReferer !== null && $context !== 'referer') {
            $this->withHeader('Referer', $this->expectedReferer);
        }
    }

    private function otherResourceUrl(string $back, string $resourceId): string
    {
        $this->assertStringContainsString($resourceId, $back);

        return str_replace($resourceId, (string) Str::ulid(), $back).'?page=2';
    }

    protected function postWithNavigation(string $context, string $url, array $input = []): TestResponse
    {
        $response = $this->post($url, $input);
        $this->assertSame($this->expectedReferer, request()->headers->get('referer'), $context);

        return $response;
    }
}
