<?php

namespace App\Jobs;

use App\Services\SMSService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendTenantWelcomeSms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $tenantName,
        public string $propertyName,
        public string $unitName,
        public string $phoneNumber,
    )
    {
        $this->afterCommit();
    }

    public function handle(SMSService $smsService): void
    {
        if (!$this->phoneNumber) {
            return;
        }

        $message = "Hello {$this->tenantName}, welcome! Your tenancy at {$this->propertyName} (Unit {$this->unitName}) is now active.";

        $smsService->sendSms($this->phoneNumber, $message);
    }
}
