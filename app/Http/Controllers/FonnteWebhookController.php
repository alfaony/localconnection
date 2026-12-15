<?php

namespace App\Http\Controllers;

use App\Events\FonnteMessageReceived;
use App\Models\FonnteLog;
use App\Models\SettingCompany;
use App\Models\WebhookLog;
use App\Services\Fonnte\FonnteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook Fonnte. Satu endpoint menangani 3 jenis webhook
 * (boleh didaftarkan dengan URL yang sama di dashboard Fonnte):
 *
 *  - Pesan masuk     : device, sender, message, name, member, location, url, filename, inboxid ...
 *  - Status pesan    : device, id, stateid, status, state
 *  - Status device   : device, status (connect|disconnect), timestamp, reason
 *
 * Selalu membalas HTTP 200.
 */
class FonnteWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $data = $request->all();

        // Fonnte mengirim body JSON; antisipasi jika Content-Type tidak di-set
        if (empty($data) && $request->getContent()) {
            $decoded = json_decode($request->getContent(), true);
            $data    = is_array($decoded) ? $decoded : [];
        }

        $event     = $this->detectEvent($data);
        $companyId = null;
        $result    = 'ignored';
        $message   = null;

        try {
            $companyId = $this->resolveCompanyId($data['device'] ?? null);

            if (!$this->keyIsValid($companyId, $request->query('key'))) {
                $result  = 'invalid_key';
                $message = 'Webhook key tidak cocok';
            } else {
                [$result, $message] = match ($event) {
                    'message'        => $this->handleIncomingMessage($companyId, $data),
                    'message_status' => $this->handleMessageStatus($data),
                    'device_status'  => $this->handleDeviceStatus($companyId, $data),
                    default          => ['ignored', 'Payload tidak dikenali'],
                };
            }
        } catch (\Throwable $e) {
            Log::error('Fonnte webhook error', ['error' => $e->getMessage(), 'data' => $data]);
            $result  = 'error';
            $message = $e->getMessage();
        }

        WebhookLog::record(
            'fonnte',
            $event,
            $data,
            $result,
            $message,
            $companyId,
            $data['id'] ?? $data['sender'] ?? $data['device'] ?? null,
            $request->ip()
        );

        return response()->json([
            'status' => true,
            'event'  => $event,
            'result' => $result,
        ], 200);
    }

    protected function detectEvent(array $data): string
    {
        if (!empty($data['sender'])) {
            return 'message';
        }
        if (!empty($data['id']) && (isset($data['state']) || isset($data['stateid']) || isset($data['status']))) {
            return 'message_status';
        }
        if (isset($data['status']) && in_array(strtolower((string) $data['status']), ['connect', 'disconnect'], true)) {
            return 'device_status';
        }
        return 'unknown';
    }

    /** Cocokkan nomor device Fonnte dengan setting device_fonnte milik company. */
    protected function resolveCompanyId(?string $device): ?string
    {
        if (!$device) {
            return null;
        }

        $normalized = FonnteService::normalizePhone($device);

        $setting = SettingCompany::with('user')
            ->where('menu', FonnteService::MENU)
            ->where('field_title', 'device_fonnte')
            ->whereNotNull('field_value')
            ->get()
            ->first(fn ($s) => FonnteService::normalizePhone($s->field_value) === $normalized);

        return $setting?->user?->company_id;
    }

    /** Jika company mengisi webhook_key_fonnte, request wajib membawa ?key= yang sama. */
    protected function keyIsValid(?string $companyId, ?string $key): bool
    {
        if (!$companyId) {
            return true;
        }

        $expected = (new FonnteService($companyId))->getSettings()['webhook_key_fonnte'] ?? null;
        if (empty($expected)) {
            return true;
        }

        return is_string($key) && hash_equals((string) $expected, $key);
    }

    protected function handleIncomingMessage(?string $companyId, array $data): array
    {
        $log = FonnteLog::create([
            'company_id' => $companyId,
            'direction'  => 'inbound',
            'source'     => 'webhook',
            'device'     => $data['device'] ?? null,
            'phone'      => (string) $data['sender'],
            'message'    => $data['message'] ?? $data['text'] ?? null,
            'message_id' => isset($data['inboxid']) ? (string) $data['inboxid'] : null,
            'status'     => 'received',
            'response'   => $data,
        ]);

        event(new FonnteMessageReceived($companyId, $data, $log));

        return ['processed', 'Pesan masuk dicatat'];
    }

    protected function handleMessageStatus(array $data): array
    {
        $updated = FonnteLog::where('direction', 'outbound')
            ->where('message_id', (string) $data['id'])
            ->update([
                'status'     => (string) ($data['status'] ?? $data['state'] ?? 'unknown'),
                'state'      => isset($data['state']) ? (string) $data['state'] : (isset($data['stateid']) ? (string) $data['stateid'] : null),
                'updated_at' => now(),
            ]);

        return $updated
            ? ['processed', "Status {$updated} pesan diperbarui"]
            : ['ignored', 'message_id tidak ditemukan'];
    }

    protected function handleDeviceStatus(?string $companyId, array $data): array
    {
        $status = strtolower((string) $data['status']);

        if ($status === 'disconnect') {
            Log::warning('Fonnte device disconnected', [
                'company_id' => $companyId,
                'device'     => $data['device'] ?? null,
                'reason'     => $data['reason'] ?? null,
            ]);
        }

        return ['processed', "Device {$status}"];
    }
}
