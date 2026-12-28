<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\WhatsAppBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessIncomingWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 30;

    public function __construct(
        public int $tenantId,
        public string $fromPhone,
        public string $text,
        public ?string $interactiveId = null,
        public ?string $wamid = null,
        public ?string $contactName = null,
        public string $messageType = 'text'
    ) {}

    public function handle(WhatsAppBotService $botService): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (!$tenant) {
            Log::warning("[WhatsApp Bot Job] Tenant #{$this->tenantId} no encontrado.");
            return;
        }

        $botService->handleIncomingMessage(
            tenant: $tenant,
            fromPhone: $this->fromPhone,
            text: $this->text,
            interactiveId: $this->interactiveId,
            wamid: $this->wamid,
            contactName: $this->contactName,
            messageType: $this->messageType
        );
    }
}
