<?php

namespace App\Jobs;

use App\Models\UserCustomer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\Billing\BillingWhatsApp;

class ReBlastBillingReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $customer;
    protected array $siblingIds;

    /**
     * @param array $siblingIds ID UserCustomer lain dengan nomor HP & hari sisa yang sama, digabung dalam 1 pesan
     */
    public function __construct(UserCustomer $customer, array $siblingIds = [])
    {
        $this->customer = $customer;
        $this->siblingIds = $siblingIds;
    }

    public function handle()
    {
        try {
            $internetCustomer = $this->customer->internetCustomer;

            if (!$internetCustomer) {
                Log::warning("ReBlast: Internet customer not found for UserCustomer ID: {$this->customer->id}");
                return;
            }

            // Hitung daysBeforeDue dari end_billing_date (sama seperti sistem asli)
            $today         = Carbon::today();
            $endBillingDate = Carbon::parse($this->customer->end_billing_date)->startOfDay();
            $daysBeforeDue  = (int) $today->diffInDays($endBillingDate, false);
            $daysBeforeDue  = max(0, $daysBeforeDue);

            $settingKey = match ($daysBeforeDue) {
                0 => 'internet_remainder_billing_0',
                1 => 'internet_remainder_billing_1',
                3 => 'internet_remainder_billing_3',
                5 => 'internet_remainder_billing',
                default => null,
            };
            if (!$settingKey) {
                return;
            }

            $customers = collect([$this->customer]);
            if ($this->siblingIds) {
                $customers = $customers->concat(
                    UserCustomer::whereIn('id', $this->siblingIds)
                        ->with(['internetCustomer.internetPackage', 'internetCustomer.purchases'])
                        ->get()
                        ->filter(fn ($c) => $c->internetCustomer)
                );
            }

            BillingWhatsApp::send($customers, $settingKey);
        } catch (\Throwable $th) {
            Log::error("ReBlast: Gagal kirim WA: " . $th->getMessage(), [
                'customer_id' => $this->customer->id ?? null,
                'trace'       => $th->getTraceAsString(),
            ]);
        }
    }

    public function tags()
    {
        return ['re-blast-billing', 'customer:' . $this->customer->id];
    }
}
