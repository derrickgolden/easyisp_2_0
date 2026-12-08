<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmartOltWebhookEvent extends Model
{
    protected $table = 'smartolt_webhook_events';

    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'event_id',
        'event_type',
        'payload',
        'processing_status',
        'error_message',
        'received_at',
        'processed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}