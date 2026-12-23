<?php

namespace App\Jobs;

use App\Domain\Ai\AiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunAiRequest implements ShouldQueue
{
    use Queueable;

    // Never retried automatically: a retry would call the paid provider again.
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $requestId) {}

    public function handle(AiService $ai): void
    {
        $ai->execute($this->requestId);
    }
}
