<?php

namespace App\Http\Livewire\InternetCustomer\Admin;

use App\Jobs\GenerateInternetPurchaseCouponJob;
use App\Jobs\ProvisionCustomerJob;
use App\Jobs\SyncInstalledCustomersJob;
use App\Models\AddressPool;
use App\Models\City;
use App\Models\CoverageService;
use App\Models\District;
use App\Models\InternetCustomer;
use App\Models\InternetCustomerGroup;
use App\Models\InternetCustomerInstallation;
use App\Models\InternetCustomerPurchase;
use App\Models\InternetPackage;
use App\Models\JobsProvisioning;
use App\Models\OpticalDistribution;
use App\Models\Province;
use App\Models\Role;
use App\Models\Router;
use App\Models\Subdistrict;
use App\Models\UserCustomer;
use App\Schemas\ParamSchema;
use App\Schemas\RoleSchema;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Registrasi pelanggan internet langsung oleh admin.
 *
 * Satu form: data administrasi pelanggan + akun PPPoE dibuat bersamaan.
 * Tanpa approval & tanpa tahap instalasi terpisah — pelanggan langsung
 * berstatus INSTALLED dan secret PPPoE langsung diprovision ke router.
 *
 * Tagihan:
 *  - Paket dengan promo free_months aktif → tidak ada tagihan, billing mulai setelah promo.
 *  - Tanpa promo → langsung dibuat tagihan (purchase). Opsional langsung ditandai lunas.
 *
 * Tidak mengirim notifikasi WA (yang mendaftarkan adalah admin sendiri).
 */
class InternetCustomerDirectCreate extends Component
{
    // ── Wilayah & paket ───────────────────────────────────────────────────
    public $customer_type = 'rumah';
    public $province_id;
    public $city_id;
    public $district_id;
    public $subdistrict_id;
    public $internet_package_id;

    // ── Data pelanggan (minimal) ──────────────────────────────────────────
    public $name;
    public $phone_number;
    public $address;

    // ── Jaringan / PPPoE ─────────────────────────────────────────────────
    public $optical_distribution_id;
    public $group_id;
    public $grouping_id;
    public $router_id;
    public $override_pool_id;
    public $local_address;
    public $username;
    public $pppoe_password;
    public $device_serial_number;
    public $notes;

    // ── Pembayaran (non-promo) ───────────────────────────────────────────
    public $payment_months = 1;
    public $mark_as_paid = false;

    // Username mengikuti grouping ID selama admin belum mengubahnya manual
    public bool $usernameAuto = true;

    // ══ Cascading wilayah ═════════════════════════════════════════════════
    public function updatedCustomerType(): void
    {
        $this->internet_package_id = null;
    }

    public function updatedProvinceId(): void
    {
        $this->city_id = $this->district_id = $this->subdistrict_id = null;
        $this->internet_package_id = null;
    }

    public function updatedCityId(): void
    {
        $this->district_id = $this->subdistrict_id = null;
        $this->internet_package_id = null;
    }

    public function updatedDistrictId(): void
    {
        $this->subdistrict_id = null;
        $this->internet_package_id = null;
    }

    public function updatedSubdistrictId(): void
    {
        $this->internet_package_id = null;
    }

    // ══ ODP → Group → Grouping ID → Username ═════════════════════════════
    public function updatedOpticalDistributionId(): void
    {
        $this->group_id = null;
        $this->grouping_id = null;
        $this->syncUsernameFromGrouping();
    }

    public function updatedGroupId(): void
    {
        $this->grouping_id = $this->group_id ? $this->nextGroupingId($this->group_id) : null;
        $this->syncUsernameFromGrouping();
    }

    public function updatedGroupingId(): void
    {
        $this->syncUsernameFromGrouping();
    }

    public function updatedUsername($value): void
    {
        // Admin mengetik username sendiri → berhenti mengikuti grouping ID
        $this->usernameAuto = blank($value) || $value === $this->grouping_id;
    }

    public function updatedRouterId(): void
    {
        $this->override_pool_id = null;
    }

    public function regeneratePassword(): void
    {
        $this->pppoe_password = $this->generatePassword();
    }

    protected function syncUsernameFromGrouping(): void
    {
        if ($this->usernameAuto) {
            $this->username = $this->grouping_id;
        }
    }

    protected function generatePassword(): string
    {
        // Hindari karakter ambigu (0/O, 1/l/I)
        $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }

    protected function nextGroupingId(string $groupId): ?string
    {
        $group = InternetCustomerGroup::find($groupId);
        if (!$group) {
            return null;
        }

        $prefix     = $group->grouping_prefix ?? '';
        $lastNumber = (int) $group->last_number;

        if ($lastNumber === 0) {
            $lastNumber = (int) InternetCustomer::where('group_id', $group->id)
                ->whereNotNull('grouping_id')
                ->pluck('grouping_id')
                ->map(fn ($gid) => InternetCustomerGroup::parseSequence(substr($gid, strlen($prefix))))
                ->max();
        }

        // Lewati nomor yang ternyata sudah dipakai
        do {
            $lastNumber++;
            $candidate = $prefix . InternetCustomerGroup::formatSequence($lastNumber);
        } while (InternetCustomer::withTrashed()->where('grouping_id', $candidate)->exists());

        return $candidate;
    }

    // ══ Data turunan ══════════════════════════════════════════════════════
    protected function selectedPackage(): ?InternetPackage
    {
        return $this->internet_package_id
            ? InternetPackage::with('regions')->find($this->internet_package_id)
            : null;
    }

    protected function activePromo(?InternetPackage $package)
    {
        $promo = $package?->promo_active;
        return ($promo && $promo->type === ParamSchema::PROMO_FREE_MONTH) ? $promo : null;
    }

    /**
     * Tanggal billing untuk paket promo free_months (sama dengan form publik).
     */
    protected function promoBillingDates($promo): array
    {
        $grace = config('services.internet_custom.end_billing_of_days', 30);
        $registerDate = Carbon::parse($promo->register_date);

        $start = now()->lt($registerDate)
            ? now()->addMonths((int) $promo->value)->firstOfMonth()
            : now()->addMonths((int) $promo->value + 1)->firstOfMonth();

        return [$start->copy(), $start->copy()->addDays($grace)];
    }

    protected function pricing(?InternetPackage $package): ?array
    {
        if (!$package) {
            return null;
        }

        $priceData = $package->getPriceForRegion(
            $this->province_id,
            $this->city_id,
            $this->district_id,
            $this->subdistrict_id
        );

        $months = max(1, min(InternetCustomerPurchase::MAX_MONTHS, (int) $this->payment_months));
        $calc   = InternetCustomerPurchase::calculateTotal($priceData['price'], $months);

        return [
            'monthly'         => $priceData['price'],
            'months'          => $months,
            'subtotal'        => $calc['subtotal'],
            'discount_amount' => $calc['discount_amount'],
            'total'           => round($calc['total']),
            'period_start'    => now()->startOfDay(),
            'period_end'      => now()->startOfDay()->addMonths($months)->subDay(),
        ];
    }

    // ══ Simpan ════════════════════════════════════════════════════════════
    protected function rules(): array
    {
        return [
            'customer_type'           => 'required|in:rumah,bisnis',
            'province_id'             => 'required|exists:provinces,id',
            'city_id'                 => 'required|exists:cities,id',
            'district_id'             => 'required|exists:districts,id',
            'subdistrict_id'          => 'required|exists:subdistricts,id',
            'internet_package_id'     => 'required|exists:internet_packages,id',
            'name'                    => 'required|string|min:3|max:255',
            'phone_number'            => ['required', 'string', 'regex:/^[0-9]+$/', 'max:20'],
            'address'                 => 'required|string|min:5',
            'optical_distribution_id' => 'required|exists:optical_distributions,id',
            'group_id'                => 'required|exists:internet_customer_groups,id',
            'grouping_id'             => 'required|string|max:50|unique:internet_customers,grouping_id',
            'router_id'               => 'required|exists:routers,id',
            'override_pool_id'        => 'nullable|exists:address_pools,id',
            'local_address'           => 'nullable|ip|unique:internet_customers,local_address',
            'username'                => 'required|string|min:3|max:255|unique:internet_customers,username',
            'pppoe_password'          => 'required|string|min:6|max:64',
            'device_serial_number'    => 'nullable|string|max:255',
            'notes'                   => 'nullable|string|max:1000',
            'payment_months'          => 'required|integer|min:1|max:' . InternetCustomerPurchase::MAX_MONTHS,
            'mark_as_paid'            => 'boolean',
        ];
    }

    protected $messages = [
        'phone_number.regex'   => 'Nomor telepon hanya boleh berisi angka.',
        'grouping_id.unique'   => 'Grouping ID sudah dipakai pelanggan lain.',
        'username.unique'      => 'Username PPPoE sudah digunakan.',
        'local_address.unique' => 'Alamat IP lokal sudah terdaftar.',
        'pppoe_password.min'   => 'Password PPPoE minimal 6 karakter.',
    ];

    protected $validationAttributes = [
        'province_id'             => 'provinsi',
        'city_id'                 => 'kota/kabupaten',
        'district_id'             => 'kecamatan',
        'subdistrict_id'          => 'kelurahan',
        'internet_package_id'     => 'paket',
        'name'                    => 'nama',
        'phone_number'            => 'nomor telepon',
        'address'                 => 'alamat',
        'optical_distribution_id' => 'ODP',
        'group_id'                => 'group',
        'router_id'               => 'router',
        'pppoe_password'          => 'password PPPoE',
    ];

    public function save()
    {
        $this->validate();

        $companyId = Auth::user()->company_id;

        if (!CoverageService::where('subdistrict_id', $this->subdistrict_id)->exists()) {
            $this->addError('subdistrict_id', 'Coverage layanan belum tersedia di kelurahan ini.');
            return;
        }

        $package = $this->selectedPackage();
        if (!$package || ($package->access_type ?? 'pppoe') !== 'pppoe') {
            $this->addError('internet_package_id', 'Paket tidak valid untuk PPPoE.');
            return;
        }

        $router = Router::where('company_id', $companyId)->find($this->router_id);
        if (!$router) {
            $this->addError('router_id', 'Router tidak ditemukan.');
            return;
        }

        if ($this->override_pool_id
            && !AddressPool::where('router_id', $router->id)->where('id', $this->override_pool_id)->exists()) {
            $this->addError('override_pool_id', 'Pool tidak ada di router yang dipilih.');
            return;
        }

        $promo   = $this->activePromo($package);
        $pricing = $promo ? null : $this->pricing($package);
        $grace   = config('services.internet_custom.end_billing_of_days', 5);

        DB::beginTransaction();
        try {
            // ── 1. Grouping: kunci group & majukan last_number ────────────
            $group = InternetCustomerGroup::lockForUpdate()->findOrFail($this->group_id);
            if (InternetCustomer::withTrashed()->where('grouping_id', $this->grouping_id)->exists()) {
                throw new \RuntimeException('Grouping ID baru saja dipakai pelanggan lain, silakan pilih ulang group.');
            }
            $prefix = $group->grouping_prefix ?? '';
            if ($prefix !== '' && Str::startsWith($this->grouping_id, $prefix)) {
                $seq = InternetCustomerGroup::parseSequence(substr($this->grouping_id, strlen($prefix)));
                if ($seq > (int) $group->last_number) {
                    $group->update(['last_number' => $seq]);
                }
            }

            // ── 2. Akun administrasi pelanggan ─────────────────────────────
            $userCustomer = UserCustomer::create([
                'name'         => $this->name,
                'phone_number' => $this->phone_number,
                'company_id'   => $companyId,
                'role_id'      => Role::where('name', RoleSchema::CUSTOMER_INTERNET)->value('id'),
                'password'     => Hash::make($this->pppoe_password),
            ]);

            // ── 3. Internet customer + PPPoE (langsung INSTALLED) ─────────
            $customer = InternetCustomer::create([
                'company_id'              => $companyId,
                'user_customer_id'        => $userCustomer->id,
                'province_id'             => $this->province_id,
                'city_id'                 => $this->city_id,
                'district_id'             => $this->district_id,
                'subdistrict_id'          => $this->subdistrict_id,
                'internet_package_id'     => $package->id,
                'customer_type'           => $this->customer_type,
                'access_type'             => 'pppoe',
                'name'                    => $this->name,
                'address'                 => $this->address,
                'promo_id'                => $promo?->id,
                'is_paid'                 => $promo ? false : (bool) $this->mark_as_paid,
                'status'                  => ParamSchema::INSTALLED,
                'router_id'               => $router->id,
                'username'                => $this->username,
                'pass_hash'               => $this->pppoe_password,
                'local_address'           => $this->local_address ?: null,
                'override_pool_id'        => $this->override_pool_id ?: null,
                'optical_distribution_id' => $this->optical_distribution_id,
                'group_id'                => $group->id,
                'grouping_id'             => $this->grouping_id,
                'action_user_id'          => Auth::id(),
            ]);

            // ── 4. Tagihan & tanggal billing ───────────────────────────────
            $purchase = null;
            $applyGroupDay = true;

            if ($promo) {
                [$startBilling, $endBilling] = $this->promoBillingDates($promo);
            } else {
                $purchase = InternetCustomerPurchase::create([
                    'internet_package_id'   => $package->id,
                    'internet_customer_id'  => $customer->id,
                    'amount_paid'           => $pricing['total'],
                    'payment_months'        => $pricing['months'],
                    'period_start'          => $pricing['period_start'],
                    'period_end'            => $pricing['period_end'],
                    'total_before_discount' => $pricing['subtotal'],
                    'discount_amount'       => $pricing['discount_amount'],
                    'amount_before_tax'     => $pricing['total'],
                    'tax_rate'              => 0,
                    'tax_amount'            => 0,
                    'payment_method'        => $this->mark_as_paid ? 'transfer' : null,
                    'transfer_notes'        => 'Registrasi langsung oleh admin',
                    'confirmation_finance_at' => $this->mark_as_paid ? now() : null,
                    'user_finance_id'       => $this->mark_as_paid ? Auth::id() : null,
                ]);

                if ($this->mark_as_paid) {
                    // Sudah lunas: tagihan berikutnya setelah periode yang dibayar
                    $startBilling = $pricing['period_start']->copy()->addMonths($pricing['months']);
                    $endBilling   = $startBilling->copy()->addDays($grace);
                } else {
                    // Belum dibayar: tagihan ini jatuh tempo mulai hari ini
                    $startBilling   = now()->startOfDay();
                    $endBilling     = $startBilling->copy()->addDays($grace);
                    $applyGroupDay  = false;
                }
            }

            // Ikuti siklus tanggal group (sama seperti proses instalasi biasa)
            if ($applyGroupDay && ($group->start_day || $group->end_day)) {
                $startBilling = Carbon::create($startBilling->year, $startBilling->month, $group->start_day ?? 1);
                $endBilling   = Carbon::create($startBilling->year, $startBilling->month, $group->end_day ?? 5);
            }

            $userCustomer->update([
                'start_billing_date' => $startBilling->format('Y-m-d'),
                'end_billing_date'   => $endBilling->format('Y-m-d'),
            ]);

            // ── 5. Record instalasi ────────────────────────────────────────
            InternetCustomerInstallation::create([
                'internet_customer_id' => $customer->id,
                'device_serial_number' => $this->device_serial_number ?: null,
                'notes'                => $this->notes ?: 'Registrasi langsung oleh admin',
                'installed_at'         => now(),
                'technical_user_id'    => Auth::id(),
            ]);

            // ── 6. Antrian provisioning PPPoE ──────────────────────────────
            JobsProvisioning::create([
                'type'                 => JobsProvisioning::TYPE_PROVISION,
                'internet_customer_id' => $customer->id,
                'router_id'            => $router->id,
                'status'               => JobsProvisioning::STATUS_QUEUED,
                'payload'              => ['initial_plain_password' => $this->pppoe_password],
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Direct register internet customer failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->dispatchBrowserEvent('show-notification', [
                'type'    => 'error',
                'message' => 'Gagal menyimpan pelanggan: ' . $e->getMessage(),
            ]);
            session()->flash('error', 'Gagal menyimpan pelanggan: ' . $e->getMessage());
            return;
        }

        // Dispatch setelah commit supaya job membaca data yang sudah tersimpan
        dispatch(new ProvisionCustomerJob($customer->id));
        SyncInstalledCustomersJob::dispatch([$customer->id]);

        if ($purchase && $this->mark_as_paid) {
            GenerateInternetPurchaseCouponJob::dispatch($customer->id, $purchase->id, $pricing['months']);
        }

        Log::info('Direct register internet customer', [
            'customer_id' => $customer->id,
            'code'        => $customer->code,
            'by'          => Auth::id(),
            'promo'       => (bool) $promo,
            'paid'        => (bool) $this->mark_as_paid,
        ]);

        session()->flash('message', "Pelanggan {$customer->code} berhasil dibuat & PPPoE sedang diprovision ke router {$router->name}.");
        return redirect()->route('internet-customer.show', $customer->id);
    }

    public function render()
    {
        $companyId = Auth::user()->company_id;
        $package   = $this->selectedPackage();
        $promo     = $this->activePromo($package);

        $promoStart = null;
        if ($promo) {
            [$promoStart] = $this->promoBillingDates($promo);
        }

        return view('livewire.internet-customer.admin.internet-customer-direct-create', [
            'provinces'    => Province::whereHas('provinceCoverages')->orderBy('name')->get(['id', 'name']),
            'cities'       => $this->province_id
                ? City::where('province_id', $this->province_id)->whereHas('cityCoverages')->orderBy('name')->get(['id', 'name'])
                : collect(),
            'districts'    => $this->city_id
                ? District::where('city_id', $this->city_id)->whereHas('districtCoverages')->orderBy('name')->get(['id', 'name'])
                : collect(),
            'subdistricts' => $this->district_id
                ? Subdistrict::where('district_id', $this->district_id)->whereHas('subdistrictCoverages')->orderBy('name')->get(['id', 'name'])
                : collect(),
            'packages'     => $this->subdistrict_id
                ? InternetPackage::where('company_id', $companyId)
                    ->where('is_active', true)
                    ->where('customer_type', $this->customer_type)
                    ->where(fn ($q) => $q->whereNull('access_type')->orWhere('access_type', 'pppoe'))
                    ->with('regions')
                    ->forRegion($this->province_id, $this->city_id, $this->district_id, $this->subdistrict_id)
                    ->orderBy('name')
                    ->get()
                : collect(),
            'odps'         => OpticalDistribution::byCompany($companyId)->orderBy('name')->get(['id', 'name']),
            'groups'       => $this->optical_distribution_id
                ? InternetCustomerGroup::byCompany($companyId)
                    ->whereHas('odps', fn ($q) => $q->where('optical_distributions.id', $this->optical_distribution_id))
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : collect(),
            'routers'      => Router::where('company_id', $companyId)
                ->whereHas('pppoeServers')
                ->withCount('pppoeServers')
                ->orderBy('name')
                ->get(),
            'pools'        => $this->router_id
                ? AddressPool::where('router_id', $this->router_id)->orderBy('name')->get(['id', 'name', 'cidr', 'gateway'])
                : collect(),
            'package'      => $package,
            'promo'        => $promo,
            'promoStart'   => $promoStart,
            'pricing'      => $promo ? null : $this->pricing($package),
        ])->extends('adminlte::page');
    }
}
