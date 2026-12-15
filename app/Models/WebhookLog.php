<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

class WebhookLog extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'provider',
        'event',
        'company_id',
        'reference',
        'result',
        'message',
        'payload',
        'ip',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->{$model->getKeyName()} = Uuid::uuid4()->toString();
        });
    }

    /**
     * Catat webhook. Tidak pernah melempar exception supaya webhook tetap 200.
     */
    public static function record(
        string $provider,
        ?string $event,
        array $payload,
        ?string $result = null,
        ?string $message = null,
        ?string $companyId = null,
        ?string $reference = null,
        ?string $ip = null
    ): ?self {
        try {
            return self::create([
                'provider'   => $provider,
                'event'      => $event,
                'company_id' => $companyId,
                'reference'  => $reference ? mb_substr($reference, 0, 191) : null,
                'result'     => $result,
                'message'    => $message,
                'payload'    => $payload,
                'ip'         => $ip,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[WebhookLog] gagal menyimpan log: ' . $e->getMessage(), [
                'provider' => $provider,
                'event'    => $event,
            ]);
            return null;
        }
    }
}
