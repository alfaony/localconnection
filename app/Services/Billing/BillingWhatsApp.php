<?php

namespace App\Services\Billing;

use App\Jobs\SendFonnteBillingJob;
use App\Models\SettingCompany;
use App\Models\WablasLog;
use App\Services\Fonnte\FonnteService;
use App\Services\Weblas\Message;
use App\Services\Weblas\WablasClient;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class BillingWhatsApp
{
    public static function nextFonnteSendAt(string $companyId): Carbon
    {
        $key = "billing:fonnte:send-at:{$companyId}";

        return Cache::lock($key.':lock', 10)->block(5, function () use ($key) {
            $now = now();
            $previous = max($now->timestamp, (int) Cache::get($key));
            $sendAt = $now->setTimestamp($previous + random_int(30, 180));
            Cache::put($key, $sendAt->timestamp, $sendAt);

            return $sendAt;
        });
    }

    public static function send(Collection $customers, string $templateKey): void
    {
        $companyId = $customers->first()->internetCustomer->company_id;
        $settings = SettingCompany::byCompany($companyId)->get()->pluck('field_value', 'field_title');
        $template = html_to_wa($settings[$templateKey] ?? '');
        if (trim($template) === '') {
            return;
        }

        if ((new FonnteService($companyId))->isActive()) {
            SendFonnteBillingJob::dispatch($companyId, $customers->pluck('id')->all(), $templateKey)
                ->delay(self::nextFonnteSendAt($companyId));
            return;
        }

        $client = new WablasClient(
            $settings['server_wablas'] ?? null,
            $settings['token_wablas'] ?? null,
            $settings['webhook_key_wablas'] ?? null
        );
        if (!$client->status()) {
            return;
        }

        $message = BillingReminderMessage::build($customers, $template);
        $response = (new Message($client))->single_text($customers->first()->phone_number, $message);
        self::record($customers, $message, $response ?? [], $templateKey);
    }

    public static function record(Collection $customers, string $message, array $response, string $templateKey): void
    {
        foreach ($customers as $customer) {
            WablasLog::record(
                source: 'internet_customer',
                sourceId: $customer->internetCustomer->id,
                phone: $customer->phone_number,
                message: $message,
                response: $response,
                type: 'text',
                companyId: $customer->internetCustomer->company_id,
                templateKey: $templateKey,
            );
        }
    }
}
