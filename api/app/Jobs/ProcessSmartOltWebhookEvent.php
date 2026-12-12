<?php

namespace App\Jobs;

use App\Models\SmartOltWebhookEvent;
use App\Services\OnuStatusChangedHandler;
use App\Services\UnconfiguredOnuDetectedHandler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessSmartOltWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [10, 30];

    public function __construct(public int $eventId)
    {
    }

    public function handle(
        UnconfiguredOnuDetectedHandler $unconfiguredOnuHandler,
        OnuStatusChangedHandler $onuStatusChangedHandler,
    ): void
    {
        $event = SmartOltWebhookEvent::findOrFail($this->eventId);

        if (! in_array($event->event_type, ['onu.unconfigured_detected', 'onu.status_changed'], true)) {
            return;
        }

        DB::transaction(function () use ($event, $unconfiguredOnuHandler, $onuStatusChangedHandler): void {
            if ($event->event_type === 'onu.unconfigured_detected') {
                $unconfiguredOnuHandler->handle($event);
            } else {
                $onuStatusChangedHandler->handle($event);
            }

            $event->forceFill([
                'processing_status' => 'processed',
                'processed_at' => now(),
                'error_message' => null,
            ])->save();
        });
    }

    public function failed(Throwable $exception): void
    {
        SmartOltWebhookEvent::whereKey($this->eventId)->update([
            'processing_status' => 'failed',
            'error_message' => $exception->getMessage(),
        ]);

        Log::error('SmartOLT webhook event processing failed.', [
            'event_id' => $this->eventId,
            'error' => $exception->getMessage(),
        ]);
    }
}
