<?php

namespace App\Services;

use App\Models\SettingCompany;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Integrasi Duitku Payment Gateway (Duitku POP / createInvoice).
 *
 * Referensi: https://docs.duitku.com/api/en/ & https://github.com/duitkupg/duitku-php
 *
 * Setting per company (menu: duitku_internet_customer):
 *  - merchant_code_duitku
 *  - api_key_duitku
 *  - environment_duitku      : sandbox | production
 *  - expiry_period_duitku    : menit (default 1440 = 24 jam)
 */
class DuitkuService
{
    public const MENU = 'duitku_internet_customer';
    public const ORDER_PREFIX = 'DTK';

    public const RESULT_SUCCESS = '00';
    public const RESULT_FAILED  = '01';

    protected ?string $companyId;
    protected array $settings;

    /**
     * @param string|null $companyId
     * @param array|null  $settings  override setting (dipakai di testing)
     */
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

    public function merchantCode(): ?string
    {
        return $this->settings['merchant_code_duitku'] ?? null;
    }

    public function apiKey(): ?string
    {
        return $this->settings['api_key_duitku'] ?? null;
    }

    public function isProduction(): bool
    {
        return ($this->settings['environment_duitku'] ?? 'sandbox') === 'production';
    }

    public function expiryPeriod(): int
    {
        $expiry = (int) ($this->settings['expiry_period_duitku'] ?? 1440);
        return $expiry > 0 ? $expiry : 1440;
    }

    public function isActive(): bool
    {
        return !empty($this->merchantCode()) && !empty($this->apiKey());
    }

    /** Base URL Duitku POP */
    public function popBaseUrl(): string
    {
        return $this->isProduction()
            ? 'https://api-prod.duitku.com'
            : 'https://api-sandbox.duitku.com';
    }

    /** Base URL Duitku API v2 (passport) */
    public function apiBaseUrl(): string
    {
        return $this->isProduction()
            ? 'https://passport.duitku.com'
            : 'https://sandbox.duitku.com';
    }

    // ─────────────────────────────────────────────────────────────────────
    // Signature helpers
    // ─────────────────────────────────────────────────────────────────────

    /** Signature header POP: sha256(merchantCode + timestamp + apiKey) */
    public static function popSignature(string $merchantCode, string $timestamp, string $apiKey): string
    {
        return hash('sha256', $merchantCode . $timestamp . $apiKey);
    }

    /** Signature callback: md5(merchantCode + amount + merchantOrderId + apiKey) */
    public static function callbackSignature(string $merchantCode, string $amount, string $merchantOrderId, string $apiKey): string
    {
        return md5($merchantCode . $amount . $merchantOrderId . $apiKey);
    }

    /** Signature transactionStatus: md5(merchantCode + merchantOrderId + apiKey) */
    public static function statusSignature(string $merchantCode, string $merchantOrderId, string $apiKey): string
    {
        return md5($merchantCode . $merchantOrderId . $apiKey);
    }

    /**
     * Verifikasi callback dari Duitku.
     */
    public function verifyCallback(array $data): bool
    {
        if (!$this->isActive()) {
            return false;
        }

        $merchantCode = (string) ($data['merchantCode'] ?? '');
        $amount       = (string) ($data['amount'] ?? '');
        $orderId      = (string) ($data['merchantOrderId'] ?? '');
        $signature    = (string) ($data['signature'] ?? '');

        if ($merchantCode === '' || $amount === '' || $orderId === '' || $signature === '') {
            return false;
        }

        if ($merchantCode !== (string) $this->merchantCode()) {
            return false;
        }

        $expected = self::callbackSignature($merchantCode, $amount, $orderId, (string) $this->apiKey());

        return hash_equals($expected, strtolower($signature));
    }

    // ─────────────────────────────────────────────────────────────────────
    // Order ID
    // ─────────────────────────────────────────────────────────────────────

    /** Format: DTK-{purchaseId}-{customerCode}-{firstName}-{timestamp} (maks 50 byte) */
    public static function buildOrderId($purchaseId, ?string $customerCode = null, ?string $customerName = null): string
    {
        $prefix = self::ORDER_PREFIX . '-' . $purchaseId . '-';
        $timestamp = (string) time();
        $codeLimit = 50 - strlen($prefix) - strlen($timestamp) - 1;
        $code = mb_strcut(trim($customerCode ?? ''), 0, $codeLimit, 'UTF-8');

        if ($code === '') {
            return $prefix . $timestamp;
        }

        $prefix .= $code . '-';
        $firstName = preg_split('/\s+/u', trim($customerName ?? ''), 2)[0] ?? '';
        $firstName = strtoupper(Str::slug($firstName));
        if ($firstName !== '' && strlen($prefix . $firstName . '-' . $timestamp) <= 50) {
            $prefix .= $firstName . '-';
        }

        return $prefix . $timestamp;
    }

    /** Ambil purchase id dari merchantOrderId, null jika format tidak valid */
    public static function parsePurchaseId(?string $merchantOrderId): ?string
    {
        if (!$merchantOrderId) {
            return null;
        }

        $parts = explode('-', $merchantOrderId);
        if (count($parts) < 3 || $parts[0] !== self::ORDER_PREFIX || !ctype_digit($parts[1])) {
            return null;
        }

        return $parts[1];
    }

    // ─────────────────────────────────────────────────────────────────────
    // API calls
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Buat invoice Duitku POP untuk pembayaran pelanggan internet.
     *
     * @param  \App\Models\InternetCustomerPurchase $purchase
     * @param  \App\Models\InternetCustomer         $customer
     * @param  array $options payment_months, total_amount, period_start, period_end
     * @return array{success:bool, message?:string, payment_url?:string, reference?:string, order_id?:string, raw_response?:array}
     */
    public function createInvoice($purchase, $customer, array $options = []): array
    {
        if (!$this->isActive()) {
            return ['success' => false, 'message' => 'Duitku payment is not active for this company'];
        }

        try {
            $paymentMonths = (int) ($options['payment_months'] ?? 1);
            $amount        = (int) round($options['total_amount'] ?? 0);

            if ($amount <= 0) {
                return ['success' => false, 'message' => 'Nominal pembayaran tidak valid'];
            }

            $orderId = self::buildOrderId($purchase->id, $customer->code ?? null, $customer->name ?? null);

            $productDetails = ($customer->internetPackage->name ?? 'Internet') . " ({$paymentMonths} bulan)";
            if (!empty($options['period_start']) && !empty($options['period_end'])) {
                $productDetails .= ' | ' . $options['period_start']->format('M Y') . ' - ' . $options['period_end']->format('M Y');
            }
            $productDetails = mb_substr($productDetails, 0, 255);

            $userCustomer = $customer->userCustomer ?? null;
            $email        = $userCustomer->email ?? null;
            $phone        = $userCustomer->phone_number ?? '';
            $name         = mb_substr($customer->name ?? 'Pelanggan', 0, 20);

            $payload = [
                'paymentAmount'   => $amount,
                'merchantOrderId' => $orderId,
                'productDetails'  => $productDetails,
                'additionalParam' => (string) $purchase->id,
                'merchantUserInfo'=> (string) ($customer->code ?? ''),
                'customerVaName'  => $name,
                'email'           => $email ?: 'noreply@example.com',
                'phoneNumber'     => $phone,
                'itemDetails'     => [[
                    'name'     => mb_substr($productDetails, 0, 50),
                    'price'    => $amount,
                    'quantity' => 1,
                ]],
                'customerDetail'  => [
                    'firstName'   => $customer->name ?? 'Pelanggan',
                    'lastName'    => '',
                    'email'       => $email ?: 'noreply@example.com',
                    'phoneNumber' => $phone,
                ],
                'callbackUrl'     => route('duitku.callback'),
                'returnUrl'       => route('duitku.return', ['code' => $customer->code]),
                'expiryPeriod'    => $this->expiryPeriod(),
            ];

            $timestamp = (string) round(microtime(true) * 1000);

            Log::info('Duitku createInvoice payload', [
                'company_id'  => $this->companyId,
                'purchase_id' => $purchase->id,
                'order_id'    => $orderId,
                'amount'      => $amount,
            ]);

            $response = Http::withHeaders([
                'Accept'                => 'application/json',
                'Content-Type'          => 'application/json',
                'x-duitku-signature'    => self::popSignature($this->merchantCode(), $timestamp, $this->apiKey()),
                'x-duitku-timestamp'    => $timestamp,
                'x-duitku-merchantcode' => $this->merchantCode(),
            ])->timeout(30)->post($this->popBaseUrl() . '/api/merchant/createInvoice', $payload);

            $result = $response->json() ?? [];

            if ($response->failed() || empty($result['paymentUrl'])) {
                $message = $result['Message'] ?? $result['statusMessage'] ?? $result['message'] ?? $response->body();

                Log::error('Duitku createInvoice failed', [
                    'company_id' => $this->companyId,
                    'status'     => $response->status(),
                    'body'       => $result ?: $response->body(),
                ]);

                return ['success' => false, 'message' => 'Gagal membuat invoice Duitku: ' . $message];
            }

            return [
                'success'      => true,
                'payment_url'  => $result['paymentUrl'],
                'reference'    => $result['reference'] ?? null,
                'order_id'     => $orderId,
                'raw_response' => $result,
            ];
        } catch (\Throwable $e) {
            Log::error('Duitku createInvoice exception', [
                'company_id'  => $this->companyId,
                'purchase_id' => $purchase->id ?? null,
                'error'       => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Cek status transaksi ke Duitku.
     * statusCode: 00 = sukses, 01 = pending, lainnya = gagal/expired
     */
    public function checkTransaction(string $merchantOrderId): array
    {
        if (!$this->isActive()) {
            return ['success' => false, 'message' => 'Duitku payment is not active for this company'];
        }

        try {
            $response = Http::asJson()->timeout(30)->post($this->apiBaseUrl() . '/webapi/api/merchant/transactionStatus', [
                'merchantCode'    => $this->merchantCode(),
                'merchantOrderId' => $merchantOrderId,
                'signature'       => self::statusSignature($this->merchantCode(), $merchantOrderId, $this->apiKey()),
            ]);

            return [
                'success' => $response->successful(),
                'data'    => $response->json() ?? [],
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}
