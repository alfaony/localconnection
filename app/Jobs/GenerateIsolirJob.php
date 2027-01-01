<?php

namespace App\Jobs;

use App\Models\UserCustomer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use App\Schemas\ParamSchema;
use App\Services\Billing\BillingWhatsApp;

class GenerateIsolirJob implements ShouldQueue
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
            $internetCustomer->update([
                'is_paid' => false,
                'status' => ParamSchema::SUSPENDED
            ]);

            DB::commit();
        } catch (\Throwable $th) {
            DB::rollBack();
            \Log::error("Gagal isolir otomatis: " . $th->getMessage());
            return;
        }

        dispatch(new ProvisionCustomerJob($internetCustomer->id));

        try {
            BillingWhatsApp::send(collect([$this->customer]), 'internet_remainder_billing_isolir');
        } catch (\Throwable $th) {
            \Log::error('[GenerateIsolirJob] sentWa error: ' . $th->getMessage());
        }
    }
}
