<?php

namespace App\Jobs;

use App\Models\SettingCompany;
use App\Models\UserCustomer;
use App\Schemas\ParamSchema;
use App\Services\Billing\BillingReminderMessage;
use App\Services\Billing\BillingWhatsApp;
use App\Services\Fonnte\FonnteService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SendFonnteBillingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(
        private string $companyId,
        private array $customerIds,
        private string $templateKey,
    ) {
    }

    public function handle(): void
    {
        $accounts = UserCustomer::whereIn('id', $this->customerIds)
            ->with('internetCustomer.internetPackage')
            ->get()
            ->keyBy('id');
        $customers = collect($this->customerIds)
            ->map(fn ($id) => $accounts->get($id))
            ->filter(function (?UserCustomer $customer) {
                $account = $customer?->internetCustomer;
                if (!$account || $account->company_id !== $this->companyId || $account->is_paid) {
                    return false;
                }

                return $this->templateKey !== 'internet_remainder_billing_isolir'
                    || $account->status === ParamSchema::SUSPENDED;
            })
            ->values();

        if ($customers->isEmpty()) {
            return;
        }

        $settings = SettingCompany::byCompany($this->companyId)
            ->where('field_title', $this->templateKey)
            ->get()->pluck('field_value', 'field_title');
        $template = html_to_wa($settings[$this->templateKey] ?? '');
        if (trim($template) === '') {
            return;
        }

        $first = $customers->first();
        $message = BillingReminderMessage::build($customers, $template);
        $response = (new FonnteService($this->companyId))->send($first->phone_number, $message, [
            'source' => 'internet_customer',
            'source_id' => $first->internetCustomer->id,
        ]);
        $response['provider'] = 'fonnte';
        if (isset($response['reason']) && !isset($response['error'])) {
            $response['error'] = $response['reason'];
        }
        BillingWhatsApp::record($customers, $message, $response, $this->templateKey);
    }
}
