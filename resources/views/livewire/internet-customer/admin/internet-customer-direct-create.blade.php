<div class="rd-page pt-3">
@canAccess('register_direct', 'internet_customers')
    @include('components.alert')

    {{-- ══ HEADER ═══════════════════════════════════════════════════════ --}}
    <div class="rd-header mb-4">
        <div class="d-flex align-items-center">
            <div class="rd-header-icon mr-3"><i class="fas fa-bolt"></i></div>
            <div>
                <h4 class="mb-0 font-weight-bold">Registrasi Pelanggan Langsung</h4>
                <div class="text-muted small">Administrasi & akun PPPoE dibuat sekaligus — tanpa approval, langsung aktif di router.</div>
            </div>
        </div>
        <a href="{{ route('internet-customer.index') }}" class="btn btn-light btn-sm rd-btn">
            <i class="fas fa-arrow-left mr-1"></i> Kembali
        </a>
    </div>

    <form wire:submit.prevent="save" autocomplete="off">
        <div class="row">
            {{-- ══ KIRI: FORM ═══════════════════════════════════════════ --}}
            <div class="col-xl-8 col-lg-7">

                {{-- 1. Data Pelanggan --}}
                <div class="card rd-card">
                    <div class="rd-card-head">
                        <span class="rd-step">1</span>
                        <div>
                            <div class="rd-card-title">Data Pelanggan</div>
                            <div class="rd-card-sub">Identitas & kontak pelanggan</div>
                        </div>
                    </div>
                    <div class="card-body pt-2">
                        <div class="form-group">
                            <label class="rd-label">Tipe Pelanggan</label>
                            <div class="rd-segment">
                                <button type="button" wire:click="$set('customer_type', 'rumah')"
                                        class="rd-segment-btn {{ $customer_type === 'rumah' ? 'active' : '' }}">
                                    <i class="fas fa-home mr-1"></i> Rumah
                                </button>
                                <button type="button" wire:click="$set('customer_type', 'bisnis')"
                                        class="rd-segment-btn {{ $customer_type === 'bisnis' ? 'active' : '' }}">
                                    <i class="fas fa-building mr-1"></i> Bisnis
                                </button>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-6">
                                <label class="rd-label">Nama Lengkap <span class="text-danger">*</span></label>
                                <input type="text" class="form-control rd-input @error('name') is-invalid @enderror"
                                       wire:model.defer="name" placeholder="Nama pelanggan">
                                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="form-group col-md-6">
                                <label class="rd-label">No. HP / WhatsApp <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <div class="input-group-prepend"><span class="input-group-text rd-addon"><i class="fas fa-phone-alt"></i></span></div>
                                    <input type="text" inputmode="numeric" class="form-control rd-input @error('phone_number') is-invalid @enderror"
                                           wire:model.defer="phone_number" placeholder="08xxxxxxxxxx">
                                    @error('phone_number') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                            </div>
                        </div>
                        <div class="form-group mb-0">
                            <label class="rd-label">Alamat Lengkap <span class="text-danger">*</span></label>
                            <textarea rows="2" class="form-control rd-input @error('address') is-invalid @enderror"
                                      wire:model.defer="address" placeholder="Nama jalan, nomor rumah, RT/RW, patokan"></textarea>
                            @error('address') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>
                </div>

                {{-- 2. Wilayah & Paket --}}
                <div class="card rd-card">
                    <div class="rd-card-head">
                        <span class="rd-step">2</span>
                        <div>
                            <div class="rd-card-title">Wilayah & Paket</div>
                            <div class="rd-card-sub">Hanya wilayah ber-coverage & paket PPPoE yang tersedia</div>
                        </div>
                    </div>
                    <div class="card-body pt-2">
                        <div class="form-row">
                            <div class="form-group col-md-6" wire:key="f-province">
                                <label class="rd-label">Provinsi <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('province_id') is-invalid @enderror" data-model="province_id" data-placeholder="Pilih provinsi">
                                    <option value=""></option>
                                    @foreach($provinces as $p)
                                        <option value="{{ $p->id }}" @selected($province_id == $p->id)>{{ $p->name }}</option>
                                    @endforeach
                                </select>
                                @error('province_id') <div class="rd-error">{{ $message }}</div> @enderror
                            </div>
                            <div class="form-group col-md-6" wire:key="f-city-{{ $province_id }}">
                                <label class="rd-label">Kota / Kabupaten <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('city_id') is-invalid @enderror" data-model="city_id"
                                        data-placeholder="{{ $province_id ? 'Pilih kota/kabupaten' : 'Pilih provinsi dulu' }}" @disabled(!$province_id)>
                                    <option value=""></option>
                                    @foreach($cities as $c)
                                        <option value="{{ $c->id }}" @selected($city_id == $c->id)>{{ $c->name }}</option>
                                    @endforeach
                                </select>
                                @error('city_id') <div class="rd-error">{{ $message }}</div> @enderror
                            </div>
                            <div class="form-group col-md-6" wire:key="f-district-{{ $city_id }}">
                                <label class="rd-label">Kecamatan <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('district_id') is-invalid @enderror" data-model="district_id"
                                        data-placeholder="{{ $city_id ? 'Pilih kecamatan' : 'Pilih kota dulu' }}" @disabled(!$city_id)>
                                    <option value=""></option>
                                    @foreach($districts as $d)
                                        <option value="{{ $d->id }}" @selected($district_id == $d->id)>{{ $d->name }}</option>
                                    @endforeach
                                </select>
                                @error('district_id') <div class="rd-error">{{ $message }}</div> @enderror
                            </div>
                            <div class="form-group col-md-6" wire:key="f-subdistrict-{{ $district_id }}">
                                <label class="rd-label">Kelurahan <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('subdistrict_id') is-invalid @enderror" data-model="subdistrict_id"
                                        data-placeholder="{{ $district_id ? 'Pilih kelurahan' : 'Pilih kecamatan dulu' }}" @disabled(!$district_id)>
                                    <option value=""></option>
                                    @foreach($subdistricts as $s)
                                        <option value="{{ $s->id }}" @selected($subdistrict_id == $s->id)>{{ $s->name }}</option>
                                    @endforeach
                                </select>
                                @error('subdistrict_id') <div class="rd-error">{{ $message }}</div> @enderror
                            </div>
                        </div>

                        <div class="form-group mb-0" wire:key="f-package-{{ $subdistrict_id }}-{{ $customer_type }}">
                            <label class="rd-label">Paket Internet <span class="text-danger">*</span></label>
                            <select class="form-control js-s2 @error('internet_package_id') is-invalid @enderror" data-model="internet_package_id"
                                    data-placeholder="{{ $subdistrict_id ? 'Pilih paket' : 'Pilih kelurahan dulu' }}" @disabled(!$subdistrict_id)>
                                <option value=""></option>
                                @foreach($packages as $pkg)
                                    @php($pr = $pkg->getPriceForRegion($province_id, $city_id, $district_id, $subdistrict_id))
                                    <option value="{{ $pkg->id }}" @selected($internet_package_id == $pkg->id)>
                                        {{ $pkg->name }} — Rp {{ number_format($pr['price'], 0, ',', '.') }}/bln
                                    </option>
                                @endforeach
                            </select>
                            @error('internet_package_id') <div class="rd-error">{{ $message }}</div> @enderror
                            @if($subdistrict_id && $packages->isEmpty())
                                <div class="rd-hint text-warning"><i class="fas fa-exclamation-circle mr-1"></i>Tidak ada paket PPPoE aktif untuk wilayah & tipe pelanggan ini.</div>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- 3. Jaringan & PPPoE --}}
                <div class="card rd-card">
                    <div class="rd-card-head">
                        <span class="rd-step">3</span>
                        <div>
                            <div class="rd-card-title">Jaringan & Akun PPPoE</div>
                            <div class="rd-card-sub">Grouping ID, username & password terisi otomatis — tetap bisa diubah</div>
                        </div>
                    </div>
                    <div class="card-body pt-2">
                        <div class="form-row">
                            <div class="form-group col-md-6" wire:key="f-odp">
                                <label class="rd-label">ODP <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('optical_distribution_id') is-invalid @enderror" data-model="optical_distribution_id" data-placeholder="Pilih ODP">
                                    <option value=""></option>
                                    @foreach($odps as $o)
                                        <option value="{{ $o->id }}" @selected($optical_distribution_id == $o->id)>{{ $o->name }}</option>
                                    @endforeach
                                </select>
                                @error('optical_distribution_id') <div class="rd-error">{{ $message }}</div> @enderror
                            </div>
                            <div class="form-group col-md-6" wire:key="f-group-{{ $optical_distribution_id }}">
                                <label class="rd-label">Group <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('group_id') is-invalid @enderror" data-model="group_id"
                                        data-placeholder="{{ $optical_distribution_id ? 'Pilih group' : 'Pilih ODP dulu' }}" @disabled(!$optical_distribution_id)>
                                    <option value=""></option>
                                    @foreach($groups as $g)
                                        <option value="{{ $g->id }}" @selected($group_id == $g->id)>{{ $g->name }}</option>
                                    @endforeach
                                </select>
                                @error('group_id') <div class="rd-error">{{ $message }}</div> @enderror
                                @if($optical_distribution_id && $groups->isEmpty())
                                    <div class="rd-hint text-warning"><i class="fas fa-exclamation-circle mr-1"></i>ODP ini belum terhubung ke group.</div>
                                @endif
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group col-md-6" wire:key="f-router">
                                <label class="rd-label">Router <span class="text-danger">*</span></label>
                                <select class="form-control js-s2 @error('router_id') is-invalid @enderror" data-model="router_id" data-placeholder="Pilih router">
                                    <option value=""></option>
                                    @foreach($routers as $r)
                                        <option value="{{ $r->id }}" @selected($router_id == $r->id)>
                                            {{ $r->name }} ({{ $r->host }}:{{ $r->port }}){{ $r->is_online ? '' : ' • OFFLINE' }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('router_id') <div class="rd-error">{{ $message }}</div> @enderror
                                @if($router_id && ($sel = $routers->firstWhere('id', (int) $router_id)) && !$sel->is_online)
                                    <div class="rd-hint text-warning"><i class="fas fa-exclamation-triangle mr-1"></i>Router offline — provisioning akan dicoba ulang otomatis.</div>
                                @endif
                            </div>
                            <div class="form-group col-md-6" wire:key="f-pool-{{ $router_id }}">
                                <label class="rd-label">Override Pool <span class="rd-optional">opsional</span></label>
                                <select class="form-control js-s2 @error('override_pool_id') is-invalid @enderror" data-model="override_pool_id" data-clear="1"
                                        data-placeholder="{{ $router_id ? 'Ikuti mapping paket' : 'Pilih router dulu' }}" @disabled(!$router_id)>
                                    <option value=""></option>
                                    @foreach($pools as $pool)
                                        <option value="{{ $pool->id }}" @selected($override_pool_id == $pool->id)>{{ $pool->name }} — {{ $pool->cidr }}</option>
                                    @endforeach
                                </select>
                                @error('override_pool_id') <div class="rd-error">{{ $message }}</div> @enderror
                            </div>
                        </div>

                        <div class="rd-pppoe-box">
                            <div class="form-row">
                                <div class="form-group col-md-4">
                                    <label class="rd-label">Grouping ID <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend"><span class="input-group-text rd-addon"><i class="fas fa-tag"></i></span></div>
                                        <input type="text" class="form-control rd-input font-weight-bold @error('grouping_id') is-invalid @enderror"
                                               wire:model.lazy="grouping_id" placeholder="Otomatis dari group">
                                        @error('grouping_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                    </div>
                                </div>
                                <div class="form-group col-md-4">
                                    <label class="rd-label">Username PPPoE <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend"><span class="input-group-text rd-addon"><i class="fas fa-user"></i></span></div>
                                        <input type="text" class="form-control rd-input @error('username') is-invalid @enderror"
                                               wire:model.lazy="username" placeholder="Ikut grouping ID">
                                        @error('username') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                    </div>
                                </div>
                                <div class="form-group col-md-4">
                                    <label class="rd-label">Password PPPoE <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend"><span class="input-group-text rd-addon"><i class="fas fa-key"></i></span></div>
                                        <input type="text" class="form-control rd-input rd-mono @error('pppoe_password') is-invalid @enderror"
                                               wire:model.lazy="pppoe_password" placeholder="Isi atau klik generate">
                                        <div class="input-group-append">
                                            <button type="button" class="btn rd-addon-btn" wire:click="regeneratePassword" title="Generate password acak">
                                                <i class="fas fa-sync-alt" wire:loading.class="fa-spin" wire:target="regeneratePassword"></i>
                                            </button>
                                        </div>
                                        @error('pppoe_password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                    </div>
                                </div>
                            </div>
                            <div class="rd-hint mt-n2"><i class="fas fa-info-circle mr-1"></i>Password PPPoE juga dipakai untuk login portal pelanggan.</div>
                        </div>

                        <div class="form-row mt-3">
                            <div class="form-group col-md-6 mb-md-0">
                                <label class="rd-label">Local Address <span class="rd-optional">opsional</span></label>
                                <input type="text" class="form-control rd-input @error('local_address') is-invalid @enderror"
                                       wire:model.lazy="local_address" placeholder="cth. 10.10.10.1">
                                @error('local_address') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="form-group col-md-6 mb-0">
                                <label class="rd-label">Serial Number Perangkat <span class="rd-optional">opsional</span></label>
                                <input type="text" class="form-control rd-input @error('device_serial_number') is-invalid @enderror"
                                       wire:model.defer="device_serial_number" placeholder="SN ONT / modem">
                                @error('device_serial_number') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                        </div>
                        <div class="form-group mt-3 mb-0">
                            <label class="rd-label">Catatan <span class="rd-optional">opsional</span></label>
                            <textarea rows="2" class="form-control rd-input" wire:model.defer="notes" placeholder="Catatan instalasi / keterangan tambahan"></textarea>
                        </div>
                    </div>
                </div>
            </div>

            {{-- ══ KANAN: RINGKASAN ═════════════════════════════════════ --}}
            <div class="col-xl-4 col-lg-5">
                <div class="rd-sticky">
                    <div class="card rd-card rd-summary">
                        <div class="rd-summary-head">
                            <div class="small text-uppercase rd-summary-kicker">Ringkasan</div>
                            <div class="rd-summary-name">{{ $name ?: 'Pelanggan baru' }}</div>
                            <div class="small rd-summary-kicker">{{ ucfirst($customer_type) }}</div>
                        </div>
                        <div class="card-body">
                            <div class="rd-sum-row">
                                <span>Paket</span>
                                <strong class="text-right">{{ $package->name ?? '—' }}</strong>
                            </div>
                            @if($package && $promo)
                                <div class="rd-sum-row">
                                    <span>Promo</span>
                                    <span class="badge badge-success rd-badge"><i class="fas fa-gift mr-1"></i>{{ $promo->name ?? 'Gratis ' . $promo->value . ' bulan' }}</span>
                                </div>
                            @endif
                            <div class="rd-sum-row">
                                <span>Grouping ID</span>
                                <strong>{{ $grouping_id ?: '—' }}</strong>
                            </div>
                            <div class="rd-sum-row">
                                <span>Username</span>
                                <strong class="rd-mono">{{ $username ?: '—' }}</strong>
                            </div>
                            <div class="rd-sum-row">
                                <span>Router</span>
                                <strong class="text-right">{{ optional($routers->firstWhere('id', (int) $router_id))->name ?? '—' }}</strong>
                            </div>

                            {{-- Tagihan: hanya tampil jika paket menghasilkan tagihan (non-promo) --}}
                            @if($package && !$promo && $pricing)
                                <div class="rd-bill mt-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="rd-label mb-0"><i class="fas fa-file-invoice-dollar mr-1"></i>Tagihan Awal</span>
                                        <div style="width:120px" wire:key="f-months">
                                            <select class="form-control js-s2" data-model="payment_months" data-nosearch="1">
                                                @for($m = 1; $m <= \App\Models\InternetCustomerPurchase::MAX_MONTHS; $m++)
                                                    <option value="{{ $m }}" @selected((int) $payment_months === $m)>{{ $m }} bulan</option>
                                                @endfor
                                            </select>
                                        </div>
                                    </div>
                                    <div class="rd-sum-row small">
                                        <span>Harga / bulan</span>
                                        <span>Rp {{ number_format($pricing['monthly'], 0, ',', '.') }}</span>
                                    </div>
                                    <div class="rd-sum-row small">
                                        <span>Periode</span>
                                        <span>{{ $pricing['period_start']->format('d M Y') }} – {{ $pricing['period_end']->format('d M Y') }}</span>
                                    </div>
                                    @if($pricing['discount_amount'] > 0)
                                        <div class="rd-sum-row small text-success">
                                            <span>Diskon</span>
                                            <span>- Rp {{ number_format($pricing['discount_amount'], 0, ',', '.') }}</span>
                                        </div>
                                    @endif
                                    <div class="rd-total">
                                        <span>Total</span>
                                        <span>Rp {{ number_format($pricing['total'], 0, ',', '.') }}</span>
                                    </div>
                                    <label class="rd-paid-toggle {{ $mark_as_paid ? 'active' : '' }}">
                                        <div class="custom-control custom-switch">
                                            <input type="checkbox" class="custom-control-input" id="mark_as_paid" wire:model="mark_as_paid">
                                            <span class="custom-control-label">Pembayaran sudah diterima</span>
                                        </div>
                                        <small class="d-block text-muted mt-1">
                                            {{ $mark_as_paid ? 'Tagihan langsung dikonfirmasi lunas.' : 'Tagihan dibuat belum dibayar — dikonfirmasi finance.' }}
                                        </small>
                                    </label>
                                </div>
                            @endif

                            <button type="submit" class="btn btn-primary btn-block rd-submit mt-3"
                                    wire:loading.attr="disabled" wire:target="save">
                                <span wire:loading.remove wire:target="save"><i class="fas fa-rocket mr-1"></i> Simpan & Aktifkan PPPoE</span>
                                <span wire:loading wire:target="save"><i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...</span>
                            </button>
                            <a href="{{ route('internet-customer.index') }}" class="btn btn-link btn-block text-muted btn-sm mt-1">Batal</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endcanAccess
</div>

@push('css')
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<style>
    .rd-page { position:relative; --rd-primary:#1a56db; --rd-primary-soft:#eef3ff; --rd-border:#e6e9ef; --rd-muted:#6b7280; --rd-radius:12px; }

    /* Header */
    .rd-header { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:.75rem; }
    .rd-header-icon { width:46px; height:46px; border-radius:12px; display:flex; align-items:center; justify-content:center;
        background:linear-gradient(135deg,#1a56db,#3b82f6); color:#fff; font-size:1.2rem; box-shadow:0 6px 14px rgba(26,86,219,.25); }
    .rd-btn { border:1px solid var(--rd-border); border-radius:8px; }

    /* Card */
    .rd-card { border:1px solid var(--rd-border); border-radius:var(--rd-radius); box-shadow:0 1px 3px rgba(16,24,40,.05); margin-bottom:1.25rem; overflow:hidden; }
    .rd-card-head { display:flex; align-items:center; gap:.85rem; padding:1rem 1.25rem .5rem; }
    .rd-step { width:30px; height:30px; flex:0 0 30px; border-radius:50%; background:var(--rd-primary-soft); color:var(--rd-primary);
        font-weight:700; display:flex; align-items:center; justify-content:center; font-size:.9rem; }
    .rd-card-title { font-weight:700; font-size:1rem; color:#111827; }
    .rd-card-sub { font-size:.8rem; color:var(--rd-muted); }

    /* Form */
    .rd-label { font-size:.8rem; font-weight:600; color:#374151; margin-bottom:.35rem; }
    .rd-optional { font-size:.7rem; font-weight:500; color:var(--rd-muted); background:#f3f4f6; border-radius:4px; padding:1px 6px; margin-left:4px; }
    .rd-input { border-radius:8px; border-color:#d9dee7; min-height:38px; }
    .rd-input:focus { border-color:var(--rd-primary); box-shadow:0 0 0 3px rgba(26,86,219,.12); }
    .input-group > .rd-input:not(:first-child) { border-top-left-radius:0; border-bottom-left-radius:0; }
    .input-group > .rd-input:not(:last-child) { border-top-right-radius:0; border-bottom-right-radius:0; }
    .rd-addon { background:#f8fafc; border-color:#d9dee7; color:var(--rd-muted); border-radius:8px 0 0 8px; }
    .rd-addon-btn { background:#f8fafc; border:1px solid #d9dee7; color:var(--rd-muted); border-radius:0 8px 8px 0; }
    .rd-addon-btn:hover { color:var(--rd-primary); }
    .rd-mono { font-family:SFMono-Regular,Menlo,Consolas,monospace; letter-spacing:.3px; }
    .rd-error { color:#dc3545; font-size:80%; margin-top:.25rem; }
    .rd-hint { font-size:.78rem; color:var(--rd-muted); margin-top:.3rem; }

    /* Segmented */
    .rd-segment { display:inline-flex; background:#f3f4f6; border-radius:10px; padding:4px; gap:4px; }
    .rd-segment-btn { border:0; background:transparent; padding:.4rem 1.1rem; border-radius:8px; font-size:.85rem; font-weight:600; color:var(--rd-muted); transition:.15s; }
    .rd-segment-btn.active { background:#fff; color:var(--rd-primary); box-shadow:0 1px 3px rgba(16,24,40,.12); }
    .rd-segment-btn:focus { outline:none; }

    .rd-pppoe-box { background:#f8fafc; border:1px dashed #d4dbe6; border-radius:10px; padding:1rem 1rem .75rem; }

    /* Select2 (tema default, dropdown di-attach ke .rd-page agar style terisolasi) */
    .rd-page .select2-container--default .select2-selection--single { height:38px; border:1px solid #d9dee7; border-radius:8px; background:#fff; }
    .rd-page .select2-container--default .select2-selection--single .select2-selection__rendered { line-height:36px; padding-left:.75rem; padding-right:2rem; color:#1f2937; }
    .rd-page .select2-container--default .select2-selection--single .select2-selection__placeholder { color:#9ca3af; }
    .rd-page .select2-container--default .select2-selection--single .select2-selection__arrow { height:36px; right:6px; }
    .rd-page .select2-container--default .select2-selection--single .select2-selection__clear { margin-right:.25rem; color:#9ca3af; }
    .rd-page .select2-container--default.select2-container--focus .select2-selection--single,
    .rd-page .select2-container--default.select2-container--open .select2-selection--single { border-color:var(--rd-primary); box-shadow:0 0 0 3px rgba(26,86,219,.12); }
    .rd-page .select2-container--default.select2-container--disabled .select2-selection--single { background:#f3f4f6; cursor:not-allowed; }
    .rd-page select.is-invalid + .select2-container .select2-selection--single { border-color:#dc3545; }

    .rd-page .select2-dropdown { background:#fff; border:1px solid #d9dee7; border-radius:8px; box-shadow:0 10px 24px rgba(16,24,40,.12); overflow:hidden; z-index:1060; }
    .rd-page .select2-search--dropdown { padding:.5rem; }
    .rd-page .select2-search--dropdown .select2-search__field { border:1px solid #d9dee7; border-radius:6px; padding:.35rem .6rem; color:#1f2937; background:#fff; outline:none; }
    .rd-page .select2-results__options { max-height:260px; }
    .rd-page .select2-container .select2-results__option { background:#fff; color:#1f2937; padding:.45rem .75rem; font-size:.9rem; }
    .rd-page .select2-container .select2-results__option[aria-selected="true"],
    .rd-page .select2-container .select2-results__option--selected { background:var(--rd-primary-soft); color:var(--rd-primary); font-weight:600; }
    .rd-page .select2-container .select2-results__option--highlighted,
    .rd-page .select2-container .select2-results__option--highlighted[aria-selected],
    .rd-page .select2-container .select2-results__option--highlighted.select2-results__option--selected { background:var(--rd-primary); color:#fff; }
    .rd-page .select2-container .select2-results__option[aria-disabled="true"] { background:#fff; color:#9ca3af; }
    .rd-page .select2-container .select2-results__message { color:#6b7280; }

    /* Summary */
    .rd-sticky { position:sticky; top:1rem; }
    .rd-summary-head { background:linear-gradient(135deg,#1a56db,#2563eb 60%,#3b82f6); color:#fff; padding:1.1rem 1.25rem; }
    .rd-summary-kicker { opacity:.75; letter-spacing:.5px; }
    .rd-summary-name { font-size:1.15rem; font-weight:700; margin:.15rem 0; word-break:break-word; }
    .rd-sum-row { display:flex; justify-content:space-between; align-items:center; gap:.75rem; padding:.45rem 0; border-bottom:1px solid #f1f3f6; font-size:.88rem; }
    .rd-sum-row > span:first-child { color:var(--rd-muted); white-space:nowrap; }
    .rd-badge { font-weight:600; padding:.35em .6em; border-radius:6px; }
    .rd-bill { background:#f8fafc; border:1px solid var(--rd-border); border-radius:10px; padding:.85rem; }
    .rd-bill .rd-sum-row { border-bottom-color:#eceff4; }
    .rd-total { display:flex; justify-content:space-between; font-weight:800; font-size:1.1rem; color:#111827; padding:.6rem 0 .2rem; }
    .rd-paid-toggle { display:block; margin:.6rem 0 0; padding:.6rem .75rem; border:1px solid var(--rd-border); border-radius:8px; background:#fff; cursor:pointer; font-weight:500; }
    .rd-paid-toggle.active { border-color:#0e9f6e; background:#f0fdf6; }
    .rd-submit { border-radius:10px; padding:.65rem; font-weight:700; background:var(--rd-primary); border-color:var(--rd-primary); box-shadow:0 6px 14px rgba(26,86,219,.25); }
</style>
@endpush

@push('js')
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
    document.addEventListener('livewire:load', function () {
        const component = @this;

        function initSelect2() {
            $('.rd-page .js-s2').each(function () {
                const $el = $(this);

                // Instance lama (sebelum re-render Livewire) dibersihkan oleh select2 sendiri
                $el.select2({
                    width: '100%',
                    dropdownParent: $('.rd-page'),
                    placeholder: $el.data('placeholder') || '',
                    allowClear: !!$el.data('clear'),
                    minimumResultsForSearch: $el.data('nosearch') ? Infinity : 6,
                    language: { noResults: () => 'Data tidak ditemukan' },
                });

                $el.off('change.rd').on('change.rd', function () {
                    const value = $el.val();
                    component.set($el.data('model'), value === '' ? null : value);
                });
            });
        }

        initSelect2();
        Livewire.hook('message.processed', () => initSelect2());
    });
</script>
@endpush
