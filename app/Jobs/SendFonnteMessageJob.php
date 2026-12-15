<?php

namespace App\Jobs;

use App\Services\Fonnte\FonnteService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Kirim pesan WhatsApp via Fonnte lewat queue.
 *
 * Contoh blast:
 *   SendFonnteMessageJob::dispatch($companyId, ['0812xxx', '0813xxx'], 'Halo!', ['delay' => '5-15', 'source' => 'blast']);
 */
class SendFonnteMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 60;

    /**
     * @param string|array $target
     */
    public function __construct(
        public string $companyId,
        public $target,
        public string $message,
        public array $options = []
    ) {}

    public function handle(): void
    {
        $service = new FonnteService($this->companyId);

        if (!$service->isActive()) {
            Log::warning('[SendFonnteMessageJob] Fonnte belum dikonfigurasi', ['company_id' => $this->companyId]);
            return;
        }

        $result = $service->send($this->target, $this->message, $this->options);

        if (empty($result['status'])) {
            Log::warning('[SendFonnteMessageJob] gagal kirim', [
                'company_id' => $this->companyId,
                'reason'     => $result['reason'] ?? null,
            ]);
        }
    }
}
