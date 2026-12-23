<?php

namespace App\Console\Commands;

use App\Domain\Account\Notifier;
use Illuminate\Console\Command;

class DeliverNotices extends Command
{
    protected $signature = 'nexis:deliver-notices';

    protected $description = 'Send queued and retryable email, push and SMS notices';

    public function handle(Notifier $notifier): int
    {
        $this->info($notifier->process().' deliveries sent');

        return self::SUCCESS;
    }
}
