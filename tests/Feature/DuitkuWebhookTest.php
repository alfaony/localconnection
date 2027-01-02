<?php

namespace Tests\Feature;

use App\Jobs\GenerateInternetPurchaseCouponJob;
use App\Jobs\GenerateIsolirJob;
use App\Jobs\SendBillingReminderJob;
use App\Jobs\SendFonnteBillingJob;
use App\Jobs\SendPaymentSuccessWaJob;
use App\Models\InternetCustomerPurchase;
use App\Models\SettingCompany;
use App\Models\User;
use App\Models\WebhookLog;
use App\Schemas\ParamSchema;
use App\Services\Duitku\DuitkuCallbackProcessor;
use App\Services\DuitkuService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Test webhook/callback Duitku.
 * Semua skenario WAJIB mengembalikan HTTP 200.
 *
 * Jalankan: php artisan test --filter=DuitkuWebhookTest
 */
class DuitkuWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private const MERCHANT = 'DTEST01';
    private const API_KEY  = 'test-api-key-123';

    protected function setUp(): void
    {
        parent::setUp();

        // Jangan jalankan job & HTTP sungguhan selama test
        Bus::fake();
        Http::preventStrayRequests();

        // Pakai kredensial test, bukan setting DB
        $this->app->bind(DuitkuCallbackProcessor::class, function () {
            return new class extends DuitkuCallbackProcessor {
                protected function makeService(string $companyId): DuitkuService
                {
                    return new DuitkuService($companyId, [
                        'merchant_code_duitku' => 'DTEST01',
                        'api_key_duitku'       => 'test-api-key-123',
                    ]);
                }
            };
        });
    }

    private function payload(string $orderId, int $amount, string $resultCode = '00', ?string $signature = null): array
    {
        return [
            'merchantCode'    => self::MERCHANT,
            'amount'          => (string) $amount,
            'merchantOrderId' => $orderId,
            'productDetail'   => 'Internet 1 bulan',
            'additionalParam' => '',
            'paymentCode'     => 'VC',
            'resultCode'      => $resultCode,
            'merchantUserId'  => '',
            'reference'       => 'DTEST-REF-' . uniqid(),
            'signature'       => $signature ?? DuitkuService::callbackSignature(self::MERCHANT, (string) $amount, $orderId, self::API_KEY),
            'publisherOrderId'=> 'PUB-' . uniqid(),
            'settlementDate'  => now()->toDateString(),
        ];
    }

    /** Ambil purchase yang ada di DB & siapkan sebagai "belum dibayar via Duitku" (di-rollback setelah test). */
    private function preparePurchase(int $amount = 150000): InternetCustomerPurchase
    {
        $purchase = InternetCustomerPurchase::whereHas('customer.userCustomer')->first();

        if (!$purchase) {
            $this->markTestSkipped('Tidak ada data InternetCustomerPurchase dengan customer untuk fixture.');
        }

        $purchase->update([
            'amount_paid'             => $amount,
            'payment_months'          => 1,
            'duitku_paid_at'          => null,
            'confirmation_finance_at' => null,
            'user_finance_id'         => null,
        ]);

        return $purchase->fresh();
    }

    private function postCallback(array $data)
    {
        // Duitku mengirim application/x-www-form-urlencoded
        return $this->post('/duitku/callback', $data);
    }

    // ── Payload tidak valid ───────────────────────────────────────────────

    public function test_empty_payload_returns_200(): void
    {
        $this->postCallback([])
            ->assertStatus(200)
            ->assertJson(['status' => 'ok', 'result' => DuitkuCallbackProcessor::INVALID_PAYLOAD]);

        $this->assertDatabaseHas('webhook_logs', [
            'provider' => 'duitku',
            'result'   => DuitkuCallbackProcessor::INVALID_PAYLOAD,
        ]);
    }

    public function test_json_body_is_accepted_and_returns_200(): void
    {
        $this->postJson('/duitku/callback', ['foo' => 'bar'])
            ->assertStatus(200)
            ->assertJson(['status' => 'ok']);
    }

    public function test_unknown_order_id_format_returns_200(): void
    {
        $this->postCallback($this->payload('INV-ABC-123', 10000))
            ->assertStatus(200)
            ->assertJson(['result' => DuitkuCallbackProcessor::INVALID_ORDER]);
    }

    public function test_purchase_not_found_returns_200(): void
    {
        $this->postCallback($this->payload('DTK-999999999-' . time(), 10000))
            ->assertStatus(200)
            ->assertJson(['result' => DuitkuCallbackProcessor::NOT_FOUND]);
    }

    public function test_internal_exception_still_returns_200(): void
    {
        $this->app->bind(DuitkuCallbackProcessor::class, function () {
            return new class extends DuitkuCallbackProcessor {
                public function process(array $data): array
                {
                    throw new \RuntimeException('Simulasi error database');
                }
            };
        });

        $this->postCallback($this->payload('DTK-1-' . time(), 10000))
            ->assertStatus(200)
            ->assertJson(['status' => 'ok', 'result' => 'error']);

        $this->assertDatabaseHas('webhook_logs', ['provider' => 'duitku', 'result' => 'error']);
    }

    // ── Dengan purchase nyata ─────────────────────────────────────────────

    public function test_invalid_signature_returns_200_and_does_not_mark_paid(): void
    {
        $purchase = $this->preparePurchase();
        $orderId  = DuitkuService::buildOrderId($purchase->id);

        $this->postCallback($this->payload($orderId, 150000, '00', md5('salah')))
            ->assertStatus(200)
            ->assertJson(['result' => DuitkuCallbackProcessor::INVALID_SIGNATURE]);

        $this->assertNull($purchase->fresh()->duitku_paid_at);
        Bus::assertNotDispatched(SendPaymentSuccessWaJob::class);
    }

    public function test_successful_payment_returns_200_and_confirms_purchase(): void
    {
        $purchase = $this->preparePurchase(150000);
        $orderId  = DuitkuService::buildOrderId($purchase->id);

        $this->postCallback($this->payload($orderId, 150000, '00'))
            ->assertStatus(200)
            ->assertJson(['result' => DuitkuCallbackProcessor::PROCESSED]);

        $fresh = $purchase->fresh();
        $this->assertNotNull($fresh->duitku_paid_at);
        $this->assertNotNull($fresh->confirmation_finance_at);
        $this->assertSame('duitku', $fresh->payment_method);
        $this->assertSame('VC', $fresh->duitku_payment_code);

        Bus::assertDispatched(GenerateInternetPurchaseCouponJob::class);
        Bus::assertDispatched(SendPaymentSuccessWaJob::class);
    }

    private function configureWhatsApp(InternetCustomerPurchase $purchase, string $token): void
    {
        $customer = $purchase->customer;
        $customer->userCustomer->update(['phone_number' => '08123456789']);
        $user = User::where('company_id', $customer->company_id)->firstOrFail();
        $settings = [
            'fonnte' => ['token_fonnte' => $token],
            'wablas_internet_customer' => ['server_wablas' => 'test', 'token_wablas' => 'TEST-WABLAS'],
            'internet_customer_setting' => [
                'internet_message_success' => '<p>*✅ Pembayaran Dikonfirmasi* {{kode}}</p>',
                'internet_remainder_billing_1' => 'Reminder {{kode}}',
                'internet_remainder_billing_isolir' => 'Isolir {{kode}}',
            ],
        ];
        foreach ($settings as $menu => $fields) {
            foreach ($fields as $title => $value) {
                SettingCompany::byCompany($customer->company_id)->where('field_title', $title)->forceDelete();
                $setting = new SettingCompany();
                $setting->user_id = $user->id;
                $setting->menu = $menu;
                $setting->field_title = $title;
                $setting->field_value = $value;
                $setting->save();
            }
        }
    }

    public function test_payment_confirmation_uses_fonnte_and_records_provider(): void
    {
        $purchase = $this->preparePurchase();
        $this->configureWhatsApp($purchase, 'TEST-FONNTE');
        Http::fake(['api.fonnte.com/send' => Http::response(['status' => true, 'id' => ['test-id']])]);
        $this->postCallback($this->payload(DuitkuService::buildOrderId($purchase->id), 150000))
            ->assertJson(['result' => DuitkuCallbackProcessor::PROCESSED]);

        $job = Bus::dispatched(SendPaymentSuccessWaJob::class)->first();
        $job->handle();
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.fonnte.com/send'
            && $request->hasHeader('Authorization', 'TEST-FONNTE')
            && $request['target'] === '628123456789'
            && $request['message'] === '*✅ Pembayaran Dikonfirmasi* ' . $purchase->customer->code);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'wablas.com'));
        $this->assertDatabaseHas('wablas_logs', [
            'source_id' => $purchase->customer->id,
            'template_key' => 'internet_message_success',
            'status' => 'success',
            'response->provider' => 'fonnte',
        ]);
    }

    public function test_fonnte_rejection_is_logged_without_duplicate_send(): void
    {
        $purchase = $this->preparePurchase();
        $this->configureWhatsApp($purchase, 'TEST-FONNTE');
        Http::fake(['api.fonnte.com/send' => Http::response(['status' => false, 'reason' => 'device offline'])]);
        (new SendPaymentSuccessWaJob($purchase->id))->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('wablas_logs', [
            'source_id' => $purchase->customer->id,
            'status' => 'failed',
            'response->provider' => 'fonnte',
            'response->error' => 'device offline',
        ]);
    }

    public function test_confirmation_uses_wablas_when_fonnte_is_inactive(): void
    {
        $purchase = $this->preparePurchase();
        $this->configureWhatsApp($purchase, '');
        Http::fake([
            'test.wablas.com/api/device/info*' => Http::response(['status' => true, 'data' => ['status' => 'connected']]),
            'test.wablas.com/api/send-message*' => Http::response(['status' => true]),
        ]);
        (new SendPaymentSuccessWaJob($purchase->id))->handle();
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'test.wablas.com/api/send-message'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'fonnte.com'));
    }

    public function test_reminder_and_isolir_send_through_fonnte(): void
    {
        $purchase = $this->preparePurchase();
        $this->configureWhatsApp($purchase, 'TEST-FONNTE');
        Http::fake(['api.fonnte.com/send' => Http::response(['status' => true])]);
        $customer = $purchase->customer;
        $customer->update(['status' => ParamSchema::WAITING_PAYMENT_SUBSCRIPTION, 'is_paid' => false]);
        $account = $customer->userCustomer->fresh();
        (new SendBillingReminderJob($account, 1))->handle();
        Bus::dispatched(SendFonnteBillingJob::class)->first()->handle();
        (new GenerateIsolirJob($account))->handle();
        Bus::dispatched(SendFonnteBillingJob::class)->last()->handle();
        Http::assertSentCount(2);
        foreach (['Reminder', 'Isolir'] as $type) {
            Http::assertSent(fn (Request $request) => $request->url() === 'https://api.fonnte.com/send'
                && $request['message'] === $type . ' ' . $customer->code);
        }
    }

    public function test_duplicate_callback_returns_200_and_is_idempotent(): void
    {
        $purchase = $this->preparePurchase(150000);
        $orderId  = DuitkuService::buildOrderId($purchase->id);
        $data     = $this->payload($orderId, 150000, '00');

        $this->postCallback($data)->assertStatus(200)->assertJson(['result' => DuitkuCallbackProcessor::PROCESSED]);
        $this->postCallback($data)->assertStatus(200)->assertJson(['result' => DuitkuCallbackProcessor::ALREADY_PROCESSED]);

        Bus::assertDispatchedTimes(SendPaymentSuccessWaJob::class, 1);
    }

    public function test_amount_mismatch_returns_200_and_does_not_mark_paid(): void
    {
        $purchase = $this->preparePurchase(150000);
        $orderId  = DuitkuService::buildOrderId($purchase->id);

        $this->postCallback($this->payload($orderId, 1000, '00'))
            ->assertStatus(200)
            ->assertJson(['result' => DuitkuCallbackProcessor::AMOUNT_MISMATCH]);

        $this->assertNull($purchase->fresh()->duitku_paid_at);
    }

    public function test_failed_payment_returns_200_and_does_not_mark_paid(): void
    {
        $purchase = $this->preparePurchase(150000);
        $orderId  = DuitkuService::buildOrderId($purchase->id);

        $this->postCallback($this->payload($orderId, 150000, '01'))
            ->assertStatus(200)
            ->assertJson(['result' => DuitkuCallbackProcessor::FAILED_PAYMENT]);

        $fresh = $purchase->fresh();
        $this->assertNull($fresh->duitku_paid_at);
        $this->assertNotNull($fresh->duitku_raw_response);
    }

    // ── Return URL ────────────────────────────────────────────────────────

    public function test_return_url_redirects_to_customer_page_with_status(): void
    {
        $this->get('/duitku/return/CUST001?merchantOrderId=DTK-1-1&resultCode=00&reference=X')
            ->assertRedirect(route('internet-customer.customer.show', ['code' => 'CUST001', 'status' => 'success']));

        $this->get('/duitku/return/CUST001?resultCode=02')
            ->assertRedirect(route('internet-customer.customer.show', ['code' => 'CUST001', 'status' => 'failed']));
    }
}
