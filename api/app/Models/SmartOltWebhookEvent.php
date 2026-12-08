<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmartOltWebhookEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'event_id',
        'event_type',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
