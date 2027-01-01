<?php

namespace App\Jobs;

use App\Models\UserCustomer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use App\Schemas\ParamSchema;
use App\Services\Billing\BillingWhatsApp;

class SendBillingReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $customer;
    protected $daysBeforeDue;
    protected array $siblingIds;

    /**
     * @param UserCustomer $customer
     * @param array $siblingIds ID UserCustomer lain dengan nomor HP yang sama, digabung dalam 1 pesan
     */
    public function __construct(UserCustomer $customer, $daysBeforeDue, array $siblingIds = [])
    {
        $this->customer = $customer;
        $this->daysBeforeDue = $daysBeforeDue;
        $this->siblingIds = $siblingIds;
    }

    /**
     * Execute the job.
     * Mengirim peringatan WhatsApp 1 hari sebelum jatuh tempo pembayaran
     */
    public function handle()
    {
        try {
            $customers = $this->eligibleCustomers();

            if ($customers->isEmpty()) {
                return;
            }

            $settingKey = match ((int) $this->daysBeforeDue) {
                0 => 'internet_remainder_billing_0',
                1 => 'internet_remainder_billing_1',
                3 => 'internet_remainder_billing_3',
                default => null,
            };

            if ($settingKey !== null) {
                BillingWhatsApp::send($customers, $settingKey);
            }
        } catch (\Throwable $th) {
            Log::error("Failed to send billing reminder: " . $th->getMessage(), [
                'customer_id' => $this->customer->id ?? null,
                'trace' => $th->getTraceAsString()
            ]);
        }
    }

    /**
     * Customer utama + sibling yang masih perlu diingatkan (belum bayar, status WAITING_PAYMENT).
     */
    private function eligibleCustomers()
    {
        $all = collect([$this->customer]);

        if ($this->siblingIds) {
            $all = $all->concat(
                UserCustomer::whereIn('id', $this->siblingIds)
                    ->with(['internetCustomer.internetPackage', 'internetCustomer.purchases'])
                    ->get()
            );
        }

        return $all->filter(function ($c) {
            $internetCustomer = $c->internetCustomer;

            if (!$internetCustomer) {
                Log::warning("Internet customer not found for UserCustomer ID: {$c->id}");
                return false;
            }

            if ($internetCustomer->is_paid) {
                Log::info("Customer {$internetCustomer->code} sudah bayar, skip reminder");
                return false;
            }

            if ($internetCustomer->status != ParamSchema::WAITING_PAYMENT_SUBSCRIPTION) {
                Log::info("Customer {$internetCustomer->code} status tidak waiting payment, skip reminder");
                return false;
            }

            return true;
        })->values();
    }

    /**
     * Get the tags that should be assigned to the job.
     *
     * @return array
     */
    public function tags()
    {
        return ['billing-reminder', 'customer:' . $this->customer->id];
    }
}
