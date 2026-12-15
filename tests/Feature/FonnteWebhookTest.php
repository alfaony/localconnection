<?php

namespace Tests\Feature;

use App\Events\FonnteMessageReceived;
use App\Models\FonnteLog;
use App\Models\SettingCompany;
use App\Models\User;
use App\Services\Fonnte\FonnteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Test webhook Fonnte (pesan masuk, status pesan, status device).
 * Semua skenario WAJIB mengembalikan HTTP 200.
 *
 * Jalankan: php artisan test --filter=FonnteWebhookTest
 */
class FonnteWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private const DEVICE = '6289900001111';

    /** Buat setting Fonnte untuk satu company (di-rollback setelah test). */
    private function configureCompany(?string $webhookKey = null): string
    {
        $user = User::whereNotNull('company_id')->first();
        if (!$user) {
            $this->markTestSkipped('Tidak ada user dengan company_id untuk fixture.');
        }

        // Pastikan device test tidak bentrok dengan setting lain
        SettingCompany::where('field_title', 'device_fonnte')
            ->where('field_value', self::DEVICE)->delete();

        foreach ([
            'token_fonnte'       => 'TEST-TOKEN',
            'device_fonnte'      => self::DEVICE,
            'webhook_key_fonnte' => $webhookKey,
        ] as $title => $value) {
            SettingCompany::byCompany($user->company_id)->where('field_title', $title)->forceDelete();

            $s = new SettingCompany();
            $s->menu        = FonnteService::MENU;
            $s->user_id     = $user->id;
            $s->field_title = $title;
            $s->field_value = $value;
            $s->save();
        }

        return $user->company_id;
    }

    public function test_empty_payload_returns_200(): void
    {
        $this->post('/fonnte/webhook', [])
            ->assertStatus(200)
            ->assertJson(['status' => true, 'event' => 'unknown']);
    }

    public function test_get_request_returns_200(): void
    {
        // beberapa provider melakukan GET untuk verifikasi URL
        $this->get('/fonnte/webhook')->assertStatus(200);
    }

    public function test_incoming_message_returns_200_and_is_logged(): void
    {
        Event::fake([FonnteMessageReceived::class]);
        $companyId = $this->configureCompany();

        $this->postJson('/fonnte/webhook', [
            'device'  => self::DEVICE,
            'sender'  => '6281234567890',
            'message' => 'Halo, internet saya mati',
            'name'    => 'Budi',
            'inboxid' => 98765,
        ])->assertStatus(200)->assertJson(['event' => 'message', 'result' => 'processed']);

        $this->assertDatabaseHas('fonnte_logs', [
            'company_id' => $companyId,
            'direction'  => 'inbound',
            'phone'      => '6281234567890',
            'message_id' => '98765',
        ]);

        Event::assertDispatched(FonnteMessageReceived::class, fn ($e) => $e->companyId === $companyId);
    }

    public function test_incoming_message_from_unknown_device_still_returns_200(): void
    {
        $this->postJson('/fonnte/webhook', [
            'device'  => '6200000000000',
            'sender'  => '6281234567890',
            'message' => 'test',
        ])->assertStatus(200)->assertJson(['event' => 'message']);
    }

    public function test_raw_json_without_content_type_returns_200(): void
    {
        $body = json_encode(['device' => self::DEVICE, 'status' => 'connect']);

        $this->call('POST', '/fonnte/webhook', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body)
            ->assertStatus(200)
            ->assertJson(['event' => 'device_status', 'result' => 'processed']);
    }

    public function test_message_status_returns_200_and_updates_log(): void
    {
        $log = FonnteLog::create([
            'direction'  => 'outbound',
            'phone'      => '6281234567890',
            'message'    => 'tagihan',
            'message_id' => 'MSG-TEST-001',
            'status'     => 'pending',
        ]);

        $this->postJson('/fonnte/webhook', [
            'device'  => self::DEVICE,
            'id'      => 'MSG-TEST-001',
            'stateid' => 'abc',
            'status'  => 'sent',
            'state'   => 'read',
        ])->assertStatus(200)->assertJson(['event' => 'message_status', 'result' => 'processed']);

        $this->assertSame('sent', $log->fresh()->status);
        $this->assertSame('read', $log->fresh()->state);
    }

    public function test_message_status_unknown_id_returns_200(): void
    {
        $this->postJson('/fonnte/webhook', [
            'device' => self::DEVICE,
            'id'     => 'TIDAK-ADA',
            'status' => 'sent',
        ])->assertStatus(200)->assertJson(['result' => 'ignored']);
    }

    public function test_device_disconnect_returns_200(): void
    {
        $this->postJson('/fonnte/webhook', [
            'device'    => self::DEVICE,
            'status'    => 'disconnect',
            'timestamp' => time(),
            'reason'    => 'logout',
        ])->assertStatus(200)->assertJson(['event' => 'device_status']);
    }

    public function test_wrong_webhook_key_returns_200_but_not_processed(): void
    {
        $this->configureCompany('rahasia');

        $this->postJson('/fonnte/webhook?key=salah', [
            'device'  => self::DEVICE,
            'sender'  => '6281234567890',
            'message' => 'spoof',
        ])->assertStatus(200)->assertJson(['result' => 'invalid_key']);

        $this->assertDatabaseMissing('fonnte_logs', ['message' => 'spoof']);
    }

    public function test_correct_webhook_key_is_processed(): void
    {
        Event::fake([FonnteMessageReceived::class]);
        $this->configureCompany('rahasia');

        $this->postJson('/fonnte/webhook?key=rahasia', [
            'device'  => self::DEVICE,
            'sender'  => '6281234567890',
            'message' => 'asli',
        ])->assertStatus(200)->assertJson(['result' => 'processed']);
    }

    public function test_listener_exception_still_returns_200(): void
    {
        Event::listen(FonnteMessageReceived::class, function () {
            throw new \RuntimeException('Listener rusak');
        });

        $this->postJson('/fonnte/webhook', [
            'device'  => self::DEVICE,
            'sender'  => '6281234567890',
            'message' => 'trigger error',
        ])->assertStatus(200)->assertJson(['result' => 'error']);

        $this->assertDatabaseHas('webhook_logs', ['provider' => 'fonnte', 'result' => 'error']);
    }
}
