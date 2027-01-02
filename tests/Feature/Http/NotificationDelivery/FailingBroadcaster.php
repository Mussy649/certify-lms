<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FailingBroadcaster extends NullBroadcaster
{
    public array $attempts = [];

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        $this->attempts[] = [$event, $payload['id'], DB::transactionLevel()];

        throw new RuntimeException($payload['body'].' probe@example.invalid SYNTHETIC_SECRET_504');
    }
}
