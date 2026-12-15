<?php

namespace App\Services\Duitku;

use App\Jobs\GenerateInternetPurchaseCouponJob;
use App\Jobs\ProvisionCustomerJob;
use App\Jobs\SendPaymentSuccessWaJob;
use App\Models\InternetCustomerPurchase;
use App\Models\SettingCompany;
use App\Models\User;
use App\Schemas\ParamSchema;
use App\Schemas\RoleSchema;
use App\Services\DuitkuService;
use App\Services\Fonnte\FonnteService;
use App\Services\Weblas\Message as WablasMessage;
use App\Services\Weblas\WablasClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Memproses callback Duitku untuk pembayaran pelanggan internet.
 *
 * process() selalu mengembalikan array ['result' => ..., 'message' => ...]
 * dan tidak bertanggung jawab atas HTTP status (controller selalu 200).
 */
class DuitkuCallbackProcessor
{
    public const PROCESSED         = 'processed';
    public const ALREADY_PROCESSED = 'already_processed';
    public const FAILED_PAYMENT    = 'payment_failed';
    public const IGNORED           = 'ignored';
    public const INVALID_PAYLOAD   = 'invalid_payload';
    public const INVALID_ORDER     = 'invalid_order_id';
    public const NOT_FOUND         = 'purchase_not_found';
    public const INVALID_SIGNATURE = 'invalid_signature';
    public const AMOUNT_MISMATCH   = 'amount_mismatch';

    /** company_id dari purchase yang terakhir diproses (untuk logging) */
    public ?string $companyId = null;

    public function process(array $data): array
    {
        $this->companyId = null;

        $orderId = $data['merchantOrderId'] ?? null;

        if (empty($orderId) || empty($data['signature']) || !isset($data['resultCode'])) {
            return $this->result(self::INVALID_PAYLOAD, 'merchantOrderId / signature / resultCode kosong');
        }

        $purchaseId = DuitkuService::parsePurchaseId($orderId);
        if (!$purchaseId) {
            return $this->result(self::INVALID_ORDER, "Format merchantOrderId tidak dikenali: {$orderId}");
        }

        $purchase = InternetCustomerPurchase::with(['customer.userCustomer'])->find($purchaseId);
        if (!$purchase || !$purchase->customer) {
            return $this->result(self::NOT_FOUND, "Purchase {$purchaseId} tidak ditemukan");
        }

        $internetCustomer = $purchase->customer;
        $this->companyId  = $internetCustomer->company_id;

        $service = $this->makeService($internetCustomer->company_id);
        if (!$service->verifyCallback($data)) {
            Log::warning('Duitku callback invalid signature', ['order_id' => $orderId, 'company_id' => $this->companyId]);
            return $this->result(self::INVALID_SIGNATURE, 'Signature tidak valid');
        }

        if ($purchase->duitku_paid_at) {
            return $this->result(self::ALREADY_PROCESSED, 'Pembayaran sudah diproses sebelumnya');
        }

        $resultCode = (string) $data['resultCode'];

        if ($resultCode === DuitkuService::RESULT_SUCCESS) {
            $expected = (int) round((float) $purchase->amount_paid);
            $paid     = (int) round((float) $data['amount']);
            if ($expected > 0 && $expected !== $paid) {
                Log::warning('Duitku callback amount mismatch', [
                    'order_id' => $orderId, 'expected' => $expected, 'paid' => $paid,
                ]);
                $purchase->update(['duitku_raw_response' => $data]);
                return $this->result(self::AMOUNT_MISMATCH, "Nominal tidak sesuai (expected {$expected}, paid {$paid})");
            }

            return $this->handleSuccess($purchase, $data);
        }

        if ($resultCode === DuitkuService::RESULT_FAILED) {
            $purchase->update([
                'duitku_raw_response'     => $data,
                'confirmation_finance_at' => null,
                'user_finance_id'         => null,
            ]);
            return $this->result(self::FAILED_PAYMENT, 'Pembayaran gagal / dibatalkan');
        }

        $purchase->update(['duitku_raw_response' => $data]);
        return $this->result(self::IGNORED, "resultCode {$resultCode} tidak diproses");
    }

    protected function makeService(string $companyId): DuitkuService
    {
        return new DuitkuService($companyId);
    }

    protected function handleSuccess(InternetCustomerPurchase $purchase, array $data): array
    {
        $systemUser = User::whereHas('role', function ($q) {
            $q->whereIn('name', [RoleSchema::SYSTEM_BOS, RoleSchema::ROOT]);
        })->first();

        $processed = DB::transaction(function () use ($purchase, $data, $systemUser) {
            // Lock baris supaya callback ganda tidak diproses dua kali
            $locked = InternetCustomerPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (!$locked || $locked->duitku_paid_at) {
                return false;
            }

            $userCustomer = $purchase->customer->userCustomer;
            $months       = (int) ($purchase->payment_months ?: 1);

            $periodStart = InternetCustomerPurchase::billingPeriodStart($purchase, $userCustomer);
            $periodEnd   = $periodStart->copy()->addMonths($months)->subDay();

            $gracePeriod      = config('services.internet_custom.end_billing_of_days', 5);
            $startBillingDate = $periodStart->copy()->addMonths($months);
            $endBillingDate   = $startBillingDate->copy()->addDays($gracePeriod);

            $locked->update([
                'period_start'            => $periodStart,
                'period_end'              => $periodEnd,
                'payment_method'          => 'duitku',
                'duitku_reference'        => $data['reference'] ?? $locked->duitku_reference,
                'duitku_payment_code'     => $data['paymentCode'] ?? null,
                'duitku_paid_at'          => now(),
                'duitku_raw_response'     => $data,
                'user_finance_id'         => $systemUser->id ?? null,
                'confirmation_finance_at' => now(),
            ]);

            if ($userCustomer) {
                $userCustomer->update([
                    'start_billing_date' => $startBillingDate->format('Y-m-d'),
                    'end_billing_date'   => $endBillingDate->format('Y-m-d'),
                ]);
            }

            return true;
        });

        if (!$processed) {
            return $this->result(self::ALREADY_PROCESSED, 'Pembayaran sudah diproses sebelumnya');
        }

        $purchase->refresh();
        $this->afterPayment($purchase);

        Log::info('Duitku payment confirmed', [
            'company_id'  => $this->companyId,
            'purchase_id' => $purchase->id,
            'reference'   => $data['reference'] ?? null,
        ]);

        return $this->result(self::PROCESSED, 'Pembayaran berhasil dikonfirmasi');
    }

    /**
     * Aksi setelah bayar — sama dengan alur Midtrans.
     */
    protected function afterPayment(InternetCustomerPurchase $purchase): void
    {
        $customer = $purchase->customer;

        GenerateInternetPurchaseCouponJob::dispatch($customer->id, $purchase->id, $purchase->payment_months);

        if (!$customer->installation) {
            $customer->update(['status' => ParamSchema::PROCESS_INSTALLATION]);

            $message = "🔧 *Notifikasi Pemasangan*\n\n"
                . "Pelanggan dengan kode *{$customer->code}* telah berhasil melakukan pembayaran (Duitku) dan siap untuk proses pemasangan.\n\n"
                . "Mohon segera dijadwalkan untuk instalasi. Terima kasih. 🙏";

            $this->notifyOffice($customer->company_id, $message);
        } else {
            $customer->update(['status' => ParamSchema::REACTIVATED]);
            dispatch(new ProvisionCustomerJob($customer->id));
        }

        SendPaymentSuccessWaJob::dispatch($purchase->id);
    }

    /** Kirim WA ke kantor: pakai Fonnte jika aktif, fallback ke Wablas. */
    protected function notifyOffice(string $companyId, string $message): void
    {
        try {
            $settings    = SettingCompany::byCompany($companyId)->get()->pluck('field_value', 'field_title');
            $officePhone = $settings['internet_phone'] ?? null;
            if (!$officePhone) {
                return;
            }

            $fonnte = new FonnteService($companyId);
            if ($fonnte->isActive()) {
                $fonnte->send($officePhone, $message, ['source' => 'payment_duitku']);
                return;
            }

            if (!empty($settings['server_wablas']) && !empty($settings['token_wablas'])) {
                $client = new WablasClient($settings['server_wablas'], $settings['token_wablas'], $settings['webhook_key_wablas'] ?? null);
                (new WablasMessage($client))->single_text($officePhone, $message);
            }
        } catch (\Throwable $e) {
            Log::warning('[DuitkuCallbackProcessor::notifyOffice] ' . $e->getMessage());
        }
    }

    protected function result(string $result, string $message): array
    {
        return ['result' => $result, 'message' => $message];
    }
}
