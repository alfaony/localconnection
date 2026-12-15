<?php

namespace App\Events;

use App\Models\FonnteLog;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dipicu setiap ada pesan masuk dari webhook Fonnte.
 * Buat listener jika ingin auto-reply / memproses perintah dari pelanggan.
 */
class FonnteMessageReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public ?string $companyId,
        public array $payload,
        public ?FonnteLog $log = null
    ) {}
}
