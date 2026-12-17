<?php

namespace App\Jobs;

use App\Exceptions\SmartOltRateLimitException;
use App\Models\SmartOltWebhookEvent;
use App\Services\OnuSignalReadingHandler;
use App\Services\OnuStatusChangedHandler;
use App\Services\OnuUpdatedHandler;
use App\Services\MissingOnuDetailsHandler;
use App\Services\UnconfiguredOnuDetectedHandler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessSmartOltWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [10, 30];

    public function __construct(public int $eventId) {}

    public function handle(
        UnconfiguredOnuDetectedHandler $unconfiguredOnuHandler,
        OnuStatusChangedHandler $onuStatusChangedHandler,
        OnuSignalReadingHandler $onuSignalReadingHandler,
        OnuUpdatedHandler $onuUpdatedHandler,
        ?MissingOnuDetailsHandler $missingOnuDetailsHandler = null,
    ): void {
        $event = SmartOltWebhookEvent::findOrFail($this->eventId);

        if (! in_array($event->event_type, [
            'onu.unconfigured_detected',
            'onu.status_changed',
            'onu.signal_reading',
            'onu.rx1490_reading',
            'onu.signal_changed',
            'onu.updated',
        ], true)) {
            return;
        }

        try {
            DB::transaction(function () use ($event, $unconfiguredOnuHandler, $onuStatusChangedHandler, $onuSignalReadingHandler, $onuUpdatedHandler): void {
                if ($event->event_type === 'onu.unconfigured_detected') {
                    $unconfiguredOnuHandler->handle($event);
                } elseif ($event->event_type === 'onu.status_changed') {
                    $onuStatusChangedHandler->handle($event);
                } elseif ($event->event_type === 'onu.updated') {
                    $onuUpdatedHandler->handle($event);
                } elseif (in_array($event->event_type, [
                    'onu.signal_reading',
                    'onu.rx1490_reading',
                    'onu.signal_changed',
                ], true)) {
                    $onuSignalReadingHandler->handle($event);
                }

                $event->forceFill([
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                    'error_message' => null,
                ])->save();
            });
        } catch (SmartOltRateLimitException $exception) {
            $event->forceFill([
                'processing_status' => 'pending',
                'processed_at' => null,
                'error_message' => $exception->getMessage(),
            ])->save();

            $this->release($exception->retryAfter);
        }
    }

    public function failed(Throwable $exception): void
    {
        SmartOltWebhookEvent::whereKey($this->eventId)->update([
            'processing_status' => 'failed',
            'error_message' => $exception->getMessage(),
        ]);
    }
}
