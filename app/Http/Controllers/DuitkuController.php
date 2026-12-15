<?php

namespace App\Http\Controllers;

use App\Models\WebhookLog;
use App\Services\Duitku\DuitkuCallbackProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DuitkuController extends Controller
{
    /**
     * Callback (webhook) Duitku — POST application/x-www-form-urlencoded.
     *
     * Selalu membalas HTTP 200 supaya Duitku tidak melakukan retry tanpa henti;
     * hasil sebenarnya dicatat di tabel webhook_logs dan di body response.
     */
    public function callback(Request $request, DuitkuCallbackProcessor $processor)
    {
        $data = $request->all();

        Log::info('Duitku callback received', $data);

        try {
            $outcome = $processor->process($data);
        } catch (\Throwable $e) {
            Log::error('Duitku callback processing error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'data'  => $data,
            ]);
            $outcome = ['result' => 'error', 'message' => $e->getMessage()];
        }

        WebhookLog::record(
            'duitku',
            'callback',
            $data,
            $outcome['result'] ?? null,
            $outcome['message'] ?? null,
            $processor->companyId,
            $data['merchantOrderId'] ?? null,
            $request->ip()
        );

        return response()->json([
            'status'  => 'ok',
            'result'  => $outcome['result'] ?? null,
            'message' => $outcome['message'] ?? null,
        ], 200);
    }

    /**
     * Return URL setelah pelanggan selesai di halaman Duitku.
     * Duitku menambahkan ?merchantOrderId=&resultCode=&reference=
     * Status akhir tetap ditentukan oleh callback, bukan oleh return URL.
     */
    public function return(Request $request, string $code)
    {
        $resultCode = (string) $request->query('resultCode', '');

        $status = match ($resultCode) {
            '00'    => 'success',
            '02'    => 'failed',
            default => 'pending',
        };

        return redirect()->route('internet-customer.customer.show', [
            'code'   => $code,
            'status' => $status,
        ]);
    }
}
