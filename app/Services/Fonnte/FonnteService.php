<?php

namespace App\Services\Fonnte;

use App\Models\FonnteLog;
use App\Models\SettingCompany;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Integrasi WhatsApp via Fonnte (https://docs.fonnte.com).
 *
 * Setting per company (menu: fonnte):
 *  - token_fonnte        : token device Fonnte
 *  - device_fonnte       : nomor device (dipakai untuk mencocokkan webhook ke company)
 *  - webhook_key_fonnte  : (opsional) secret yang wajib ada di query ?key= pada URL webhook
 *  - country_code_fonnte : default 62
 */
class FonnteService
{
    public const MENU     = 'fonnte';
    public const BASE_URL = 'https://api.fonnte.com';
    public const DEFAULT_SETTINGS = [
        'token_fonnte' => '',
        'device_fonnte' => '',
        'country_code_fonnte' => '62',
        'webhook_key_fonnte' => '',
    ];

    protected ?string $companyId;
    protected array $settings;

    public function __construct(?string $companyId = null, ?array $settings = null)
    {
        $this->companyId = $companyId;
        $this->settings  = $settings ?? $this->loadSettings();
    }

    protected function loadSettings(): array
    {
        if (!$this->companyId) {
            return [];
        }

        return SettingCompany::byCompany($this->companyId)
            ->where('menu', self::MENU)
            ->get()
            ->pluck('field_value', 'field_title')
            ->toArray();
    }

    public function getSettings(): array
    {
        return $this->settings;
    }

    public function token(): ?string
    {
        return isset($this->settings['token_fonnte']) ? trim($this->settings['token_fonnte']) : null;
    }

    public function countryCode(): string
    {
        return (string) ($this->settings['country_code_fonnte'] ?? '62') ?: '62';
    }

    public function isActive(): bool
    {
        return !empty($this->token());
    }

    /** Normalisasi nomor: 08xx / +628xx / 628xx -> 628xx */
    public static function normalizePhone(?string $phone, string $countryCode = '62'): string
    {
        $phone = preg_replace('/[^0-9]/', '', (string) $phone);

        if ($phone === '') {
            return '';
        }
        if (str_starts_with($phone, '0')) {
            return $countryCode . substr($phone, 1);
        }

        return $phone;
    }

    /**
     * Kirim pesan teks (opsional lampiran URL) ke satu atau banyak nomor.
     *
     * @param string|array $target  nomor tunggal, array nomor, atau string "nomor|nama,nomor|nama"
     * @param array        $options url, filename, delay, schedule, typing, source, source_id
     */
    public function send($target, string $message, array $options = []): array
    {
        $targets = is_array($target) ? $target : [$target];
        $targets = array_values(array_filter(array_map(function ($t) {
            // dukung format variabel "nomor|nama|var1"
            $parts    = explode('|', (string) $t);
            $parts[0] = self::normalizePhone($parts[0], $this->countryCode());
            return $parts[0] === '' ? null : implode('|', $parts);
        }, $targets)));

        if (!$this->isActive()) {
            return ['status' => false, 'reason' => 'Fonnte token belum dikonfigurasi'];
        }
        if (empty($targets)) {
            return ['status' => false, 'reason' => 'target invalid'];
        }

        $params = [
            'target'      => implode(',', $targets),
            'message'     => $message,
            'countryCode' => $this->countryCode(),
        ];

        foreach (['url', 'filename', 'schedule', 'typing', 'inboxid'] as $key) {
            if (isset($options[$key]) && $options[$key] !== '') {
                $params[$key] = $options[$key];
            }
        }
        if (isset($options['delay'])) {
            // Fonnte mensyaratkan delay berupa string
            $params['delay'] = (string) $options['delay'];
        }

        try {
            $response = Http::asForm()
                ->withHeaders(['Authorization' => $this->token()])
                ->timeout(30)
                ->post(self::BASE_URL . '/send', $params);

            $result = $response->json();
            if (!is_array($result)) {
                $result = ['status' => false, 'reason' => 'Respons Fonnte tidak valid.'];
            }
            // Fonnte kadang mengembalikan "Status" (huruf besar)
            if (!array_key_exists('status', $result) && array_key_exists('Status', $result)) {
                $result['status'] = $result['Status'];
            }
        } catch (\Throwable $e) {
            Log::error('[FonnteService::send] ' . $e->getMessage(), ['company_id' => $this->companyId]);
            $result = ['status' => false, 'reason' => $e->getMessage()];
        }

        $result['provider'] = 'fonnte';
        if (isset($result['reason']) && !isset($result['error'])) {
            $result['error'] = $result['reason'];
        }
        $this->log($targets, $message, $result, $options);

        return $result;
    }

    /** Cek apakah nomor terdaftar di WhatsApp. */
    public function validateNumber($target): array
    {
        if (!$this->isActive()) {
            return ['status' => false, 'reason' => 'Fonnte token belum dikonfigurasi'];
        }

        $targets = is_array($target) ? implode(',', $target) : (string) $target;

        try {
            return Http::asForm()
                ->withHeaders(['Authorization' => $this->token()])
                ->timeout(30)
                ->post(self::BASE_URL . '/validate', [
                    'target'      => $targets,
                    'countryCode' => $this->countryCode(),
                ])->json() ?? ['status' => false];
        } catch (\Throwable $e) {
            return ['status' => false, 'reason' => $e->getMessage()];
        }
    }

    /** Profil device (status koneksi, kuota, masa aktif). */
    public function device(): array
    {
        if (!$this->isActive()) {
            return ['status' => false, 'reason' => 'Fonnte token belum dikonfigurasi'];
        }

        try {
            return Http::withHeaders(['Authorization' => $this->token()])
                ->timeout(30)
                ->post(self::BASE_URL . '/device')
                ->json() ?? ['status' => false];
        } catch (\Throwable $e) {
            return ['status' => false, 'reason' => $e->getMessage()];
        }
    }

    protected function log(array $targets, string $message, array $result, array $options): void
    {
        try {
            $ids     = array_values((array) ($result['id'] ?? []));
            $phones  = array_values((array) ($result['target'] ?? []));
            $success = ($result['status'] ?? false) === true;

            foreach ($targets as $i => $target) {
                $phone = explode('|', $target)[0];

                FonnteLog::create([
                    'company_id' => $this->companyId,
                    'direction'  => 'outbound',
                    'source'     => $options['source'] ?? 'manual',
                    'source_id'  => isset($options['source_id']) ? (string) $options['source_id'] : null,
                    'device'     => $this->settings['device_fonnte'] ?? null,
                    'phone'      => $phones[$i] ?? $phone,
                    'message'    => $message,
                    'message_id' => isset($ids[$i]) ? (string) $ids[$i] : null,
                    'status'     => $success ? ($result['process'] ?? 'pending') : 'failed',
                    'response'   => $result,
                    'sent_at'    => $success ? now() : null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('[FonnteService::log] ' . $e->getMessage());
        }
    }
}
