<?php

namespace App\Jobs;

use App\Models\UserCustomer;
use App\Models\InternetCustomerPurchase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Schemas\ParamSchema;
use App\Services\Billing\BillingWhatsApp;

class GenerateBillingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    protected $customer;

    public function __construct(UserCustomer $customer)
    {
        $this->customer = $customer;
    }

    public function handle()
    {
        $internetCustomer = $this->customer->internetCustomer;


        DB::beginTransaction();
        try {

            
            $check = InternetCustomerPurchase::where('internet_customer_id', $internetCustomer->id)
            // Tagihan terbit H-1 sebelum start_billing_date, jadi periode dihitung dari sehari sebelumnya
            ->where('created_at', '>=', Carbon::parse($this->customer->start_billing_date)->subDay()->startOfDay())
            ->orderBy('created_at', 'desc')
            ->first();

            $invoiceCreated = false;

            if (!$check || $check->payment_method == ParamSchema::EXPIRED) 
            {
                $invoiceCreated = true;
                $this->customer->internetCustomer->update([
                    'is_paid' => false,
                    'status' => ParamSchema::WAITING_PAYMENT_SUBSCRIPTION
                ]);

                $priceData = $internetCustomer->internetPackage->getPriceForRegion(
                    $internetCustomer->province_id,
                    $internetCustomer->city_id,
                    $internetCustomer->district_id,
                    $internetCustomer->subdistrict_id
                );

                $purchase = InternetCustomerPurchase::create([
                    'internet_package_id' => $internetCustomer->internetPackage->id,
                    'amount_paid' => $priceData['price_nett'] ?? 0,
                    'payment_months' => 1,
                    'total_before_discount' => $priceData['price_nett'] ?? 0,
                    'discount_amount' => 0,
                    'amount_before_tax' => $priceData['price_nett'] ?? 0,
                    'tax_rate' => 0,
                    'tax_amount' => 0,
                    'internet_customer_id' => $internetCustomer->id,
                ]);

                // Tagihan terbit H-1 (mis. 30 Nov untuk billing 1 Des). Tanggal tagihan
                // diset ke start_billing_date supaya bulan tagihan = bulan yang dituju (Des),
                // sama seperti createManualBilling.
                $billingDate = Carbon::parse($this->customer->start_billing_date)->startOfDay();
                if ($billingDate->isFuture()) {
                    $purchase->created_at = $billingDate;
                    $purchase->updated_at = $billingDate;
                    $purchase->save();
                }
            }else
            {
                if(!$internetCustomer->installation && $check->end_billing_date < Carbon::now()->format('Y-m-d') && ($check->xendit_paid_at || $check->confirmation_finance_at))
                {
                    $this->customer->internetCustomer->update([
                        'is_paid' => true,
                        'status' => ParamSchema::PROCESS_INSTALLATION
                    ]);
                }

                if($internetCustomer->installation && $check->end_billing_date < Carbon::now()->format('Y-m-d') && ($check->xendit_paid_at || $check->confirmation_finance_at))
                {
                    $this->customer->internetCustomer->update([
                        'is_paid' => true,
                        'status' => ParamSchema::REACTIVATED
                    ]);
                }
            }

            DB::commit();
        } catch (\Throwable $th) {
            DB::rollBack();
            \Log::error("Gagal buat tagihan otomatis: " . $th->getMessage());
            return;
        }

        if ($invoiceCreated) {
            try {
                BillingWhatsApp::send(collect([$this->customer]), 'internet_remainder_billing');
            } catch (\Throwable $th) {
                \Log::error('[GenerateBillingJob] sentWa error: ' . $th->getMessage());
            }
        }
    }
}
