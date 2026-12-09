<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GatewayWebhookEventReceipt extends Model
{
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_RELEASED = 'released';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'gateway',
        'tenant_scope',
        'account_scope',
        'idempotency_key',
        'event_key',
        'status',
        'attempt_count',
        'processing_until',
        'completed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'processing_until' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
