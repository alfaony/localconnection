<?php

namespace Tests\Feature;

use App\Services\DuitkuService;
use App\Services\Fonnte\FonnteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Test service Duitku & Fonnte (tanpa request ke server asli).
 */
class DuitkuFonnteServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function duitku(array $extra = []): DuitkuService
    {
        return new DuitkuService(null, array_merge([
            'merchant_code_duitku' => 'DTEST01',
            'api_key_duitku'       => 'test-api-key-123',
            'environment_duitku'   => 'sandbox',
        ], $extra));
    }

    // ── Duitku ────────────────────────────────────────────────────────────

    public function test_duitku_order_id_roundtrip(): void
    {
        $orderId = DuitkuService::buildOrderId(42);

        $this->assertMatchesRegularExpression('/^DTK-42-\d+$/', $orderId);
        $this->assertLessThanOrEqual(50, strlen($orderId));
        $this->assertSame('42', DuitkuService::parsePurchaseId($orderId));
        $this->assertNull(DuitkuService::parsePurchaseId('INT-42-123'));
        $this->assertNull(DuitkuService::parsePurchaseId('DTK-abc-123'));
        $this->assertNull(DuitkuService::parsePurchaseId(null));
    }

    public function test_duitku_order_id_truncates_only_customer_code(): void
    {
        $orderId = DuitkuService::buildOrderId(349, str_repeat('A', 50));

        $this->assertSame(50, strlen($orderId));
        $this->assertMatchesRegularExpression('/^DTK-349-A{31}-\d{10}$/', $orderId);
        $this->assertSame('349', DuitkuService::parsePurchaseId($orderId));
    }

    public function test_duitku_order_id_includes_first_name_only_when_it_fits(): void
    {
        $exact = DuitkuService::buildOrderId(349, 'CUST001', str_repeat('A', 23) . ' Santono');
        $overflow = DuitkuService::buildOrderId(349, 'CUST001', str_repeat('A', 24));

        $this->assertSame(50, strlen($exact));
        $this->assertMatchesRegularExpression('/^DTK-349-CUST001-A{23}-\d{10}$/', $exact);
        $this->assertMatchesRegularExpression('/^DTK-349-CUST001-\d{10}$/', $overflow);
        $this->assertSame('349', DuitkuService::parsePurchaseId($exact));
    }

    public function test_duitku_verify_callback(): void
    {
        $service = $this->duitku();
        $data = [
            'merchantCode'    => 'DTEST01',
            'amount'          => '150000',
            'merchantOrderId' => 'DTK-1-1700000000',
        ];
        $data['signature'] = md5('DTEST01' . '150000' . 'DTK-1-1700000000' . 'test-api-key-123');

        $this->assertTrue($service->verifyCallback($data));
        $this->assertFalse($service->verifyCallback(array_merge($data, ['amount' => '1'])));
        $this->assertFalse($service->verifyCallback(array_merge($data, ['merchantCode' => 'LAIN'])));
        $this->assertFalse($service->verifyCallback([]));
        $this->assertFalse((new DuitkuService(null, []))->verifyCallback($data));
    }

    public function test_duitku_environment_urls(): void
    {
        $this->assertSame('https://api-sandbox.duitku.com', $this->duitku()->popBaseUrl());
        $this->assertSame('https://api-prod.duitku.com', $this->duitku(['environment_duitku' => 'production'])->popBaseUrl());
    }

    public function test_duitku_create_invoice_sends_signed_request(): void
    {
        Http::fake([
            'api-sandbox.duitku.com/*' => Http::response([
                'merchantCode'  => 'DTEST01',
                'reference'     => 'DTEST01REF123',
                'paymentUrl'    => 'https://sandbox.duitku.com/topup/v2/TopUpCreditCardPayment.aspx?ref=X',
                'statusCode'    => '00',
                'statusMessage' => 'SUCCESS',
            ], 200),
        ]);

        $purchase = (object) ['id' => 7];
        $customer = (object) [
            'name'            => 'Budi Santoso',
            'code'            => 'CUST007',
            'internetPackage' => (object) ['name' => 'Paket 20 Mbps'],
            'userCustomer'    => (object) ['email' => 'budi@example.com', 'phone_number' => '08123456789'],
        ];

        $result = $this->duitku()->createInvoice($purchase, $customer, ['payment_months' => 1, 'total_amount' => 150000]);

        $this->assertTrue($result['success']);
        $this->assertSame('DTEST01REF123', $result['reference']);
        $this->assertMatchesRegularExpression('/^DTK-7-CUST007-BUDI-\d+$/', $result['order_id']);

        Http::assertSent(function (Request $request) use ($result) {
            $ts = $request->header('x-duitku-timestamp')[0] ?? '';
            return $request->url() === 'https://api-sandbox.duitku.com/api/merchant/createInvoice'
                && $request->header('x-duitku-merchantcode')[0] === 'DTEST01'
                && $request->header('x-duitku-signature')[0] === hash('sha256', 'DTEST01' . $ts . 'test-api-key-123')
                && $request['paymentAmount'] === 150000
                && $request['merchantOrderId'] === $result['order_id']
                && $request['itemDetails'][0]['price'] === 150000
                && $request['callbackUrl'] === route('duitku.callback');
        });
    }

    public function test_duitku_create_invoice_handles_error_response(): void
    {
        Http::fake(['*' => Http::response(['Message' => 'Merchant not found'], 400)]);

        $result = $this->duitku()->createInvoice((object) ['id' => 1], (object) [
            'name' => 'X', 'code' => 'C', 'internetPackage' => null, 'userCustomer' => null,
        ], ['total_amount' => 10000]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Merchant not found', $result['message']);
    }

    // ── Fonnte ────────────────────────────────────────────────────────────

    public function test_fonnte_normalize_phone(): void
    {
        $this->assertSame('628123456789', FonnteService::normalizePhone('08123456789'));
        $this->assertSame('628123456789', FonnteService::normalizePhone('+62 812-3456-789'));
        $this->assertSame('628123456789', FonnteService::normalizePhone('628123456789'));
        $this->assertSame('', FonnteService::normalizePhone(null));
    }

    public function test_fonnte_send_uses_token_and_logs_message(): void
    {
        Http::fake([
            'api.fonnte.com/send' => Http::response([
                'detail' => 'success! message in queue',
                'id'     => ['80367170'],
                'process'=> 'pending',
                'status' => true,
                'target' => ['628123456789'],
            ], 200),
        ]);

        $service = new FonnteService(null, ['token_fonnte' => 'TEST-TOKEN']);
        $result  = $service->send('08123456789', 'Halo', ['source' => 'test']);

        $this->assertTrue($result['status']);

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.fonnte.com/send'
                && $request->header('Authorization')[0] === 'TEST-TOKEN'
                && $request['target'] === '628123456789'
                && $request['message'] === 'Halo';
        });

        $this->assertDatabaseHas('fonnte_logs', [
            'phone'      => '628123456789',
            'message_id' => '80367170',
            'source'     => 'test',
            'direction'  => 'outbound',
        ]);
    }

    public function test_fonnte_send_without_token_does_not_call_api(): void
    {
        Http::fake();

        $result = (new FonnteService(null, []))->send('08123456789', 'Halo');

        $this->assertFalse($result['status']);
        Http::assertNothingSent();
    }
}
