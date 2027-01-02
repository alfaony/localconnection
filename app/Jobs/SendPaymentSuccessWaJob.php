<?php

namespace App\Jobs;

use App\Models\InternetCustomerPurchase;
use App\Models\SettingCompany;
use App\Models\WablasLog;
use App\Services\WhatsApp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendPaymentSuccessWaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $purchaseId) {}

    public function handle(): void
    {
        try {
            $purchase = InternetCustomerPurchase::with([
                'customer.userCustomer',
                'customer.internetPackage',
            ])->findOrFail($this->purchaseId);

            $internetCustomer = $purchase->customer;
            $userCustomer     = $internetCustomer->userCustomer;

            if (!$userCustomer || !$userCustomer->phone_number) {
                Log::info('[SendPaymentSuccessWaJob] No phone number, skip', ['purchase_id' => $this->purchaseId]);
                return;
            }

            $companyId = $internetCustomer->company_id;

            $settings = SettingCompany::byCompany($companyId)->get();
            $internetSetting = $settings->where('menu', 'internet_customer_setting')->pluck('field_value', 'field_title');
            $template = html_to_wa($internetSetting['internet_message_success'] ?? '');

            if (empty($template)) {
                Log::info('[SendPaymentSuccessWaJob] Template kosong, skip kirim WA', ['purchase_id' => $this->purchaseId]);
                return;
            }

            $url = route('internet-customer.customer.show', $internetCustomer->code);

            $message = strtr($template, [
                '{{nama}}'    => $userCustomer->name,
                '{{kode}}'    => $internetCustomer->code,
                '{{paket}}'   => $internetCustomer->internetPackage?->name ?? '-',
                '{{tagihan}}' => 'Rp. ' . number_format($purchase->amount_paid ?? 0, 2, ',', '.'),
                '{{url}}'     => $url,
            ]);

            $response = WhatsApp::send(
                $companyId,
                $settings->pluck('field_value', 'field_title'),
                $userCustomer->phone_number,
                $message,
                'internet_customer',
                $internetCustomer->id
            );

            WablasLog::record(
                source: 'internet_customer',
                sourceId: $internetCustomer->id,
                phone: $userCustomer->phone_number,
                message: $message,
                response: $response,
                companyId: $companyId,
                templateKey: 'internet_message_success'
            );
        } catch (\Throwable $th) {
            Log::error('[SendPaymentSuccessWaJob] Error: ' . $th->getMessage(), [
                'purchase_id' => $this->purchaseId,
            ]);
        }
    }

    public function tags(): array
    {
        return ['payment-success-wa', 'purchase:' . $this->purchaseId];
    }
}
