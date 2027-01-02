<?php

namespace App\Services;

use App\Models\SettingCompany;
use App\Services\Fonnte\FonnteService;
use App\Services\Weblas\Message;
use App\Services\Weblas\WablasClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class WhatsApp
{
    public static function send(
        string $companyId,
        Collection $settings,
        string $phone,
        string $message,
        string $source,
        ?string $sourceId = null,
        bool $checkDevice = true,
    ): array {
        if ($companyId === '') {
            return ['status' => false, 'error' => 'ID perusahaan kosong.'];
        }
        $fonnte = new FonnteService($companyId);
        if ($fonnte->isActive()) {
            return $fonnte->send($phone, $message, ['source' => $source, 'source_id' => $sourceId]);
        }

        if (empty($settings['server_wablas']) || empty($settings['token_wablas'])) {
            return ['status' => false, 'error' => 'Token Fonnte dan konfigurasi Wablas belum lengkap.'];
        }
        $client = new WablasClient(
            $settings['server_wablas'],
            $settings['token_wablas'],
            $settings['webhook_key_wablas'] ?? null
        );
        if ($checkDevice && !$client->status()) {
            return ['status' => false, 'error' => 'Perangkat Wablas tidak terhubung.'];
        }

        return (new Message($client))->single_text($phone, $message) ?? [];
    }

    public static function sendToOffice(string $companyId, string $message, string $source = 'internet_office'): void
    {
        try {
            if ($companyId === '') {
                return;
            }
            $settings = SettingCompany::byCompany($companyId)->get()->pluck('field_value', 'field_title');
            $phone = $settings['internet_phone'] ?? null;
            if (!$phone) {
                return;
            }

            $response = self::send($companyId, $settings, $phone, $message, $source, checkDevice: false);
            if (($response['status'] ?? false) !== true) {
                Log::warning('Gagal kirim WA ke kantor', ['company_id' => $companyId, 'source' => $source]);
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal kirim WA ke kantor', [
                'company_id' => $companyId, 'source' => $source, 'exception' => get_class($e),
            ]);
        }
    }
}
