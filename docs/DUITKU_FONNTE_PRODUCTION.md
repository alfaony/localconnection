# Panduan Deploy Production: Duitku & Fonnte

Panduan ini untuk menaikkan fitur **Duitku (payment gateway)** dan **Fonnte (WhatsApp / WA blast)** ke server production.
Fitur lama (Midtrans, Xendit, Wablas) tidak berubah dan tetap berjalan seperti biasa.

---

## 0. Ringkasan cepat

```bash
# di server production, folder aplikasi
php artisan down                      # opsional, maintenance mode
git pull                              # ambil kode terbaru
composer install --no-dev --optimize-autoloader
php artisan migrate --force           # 3 migration baru
php artisan generate:setting-duitku-to-all-company
php artisan generate:setting-fonnte-to-all-company
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
php artisan queue:restart             # jika memakai queue worker
php artisan up
```

Lalu isi kredensial di **Setting Company** (langkah 3) dan daftarkan URL webhook (langkah 4).

---

## 1. Prasyarat

| Item | Keterangan |
|---|---|
| Domain HTTPS publik | Duitku & Fonnte harus bisa memanggil server. `localhost`/IP privat tidak bisa. |
| `APP_URL` di `.env` | **Wajib** benar (mis. `https://app.domainanda.com`). Callback URL & return URL Duitku dibuat dari `APP_URL`. |
| Akun Duitku | Merchant Code & API Key dari [dashboard.duitku.com](https://dashboard.duitku.com) → Proyek. Akun production harus sudah diverifikasi Duitku. |
| Akun Fonnte | Device sudah terhubung (scan QR) di [md.fonnte.com](https://md.fonnte.com), ambil **Token** device. |
| Queue worker | Job pembayaran, WA dan blast dikirim lewat queue. Lihat langkah 5. |
| Firewall / WAF | Jangan blokir `POST /duitku/callback` dan `POST /fonnte/webhook` (Cloudflare bot fight, ModSecurity, dsb). |

Cek `APP_URL`:

```bash
php artisan tinker --execute="echo route('duitku.callback');"
# harus keluar: https://app.domainanda.com/duitku/callback
```

---

## 2. Deploy kode & database

### 2.1 Backup dulu

```bash
mysqldump -u USER -p NAMA_DB > backup_sebelum_duitku_$(date +%F).sql
```

### 2.2 Migration

```bash
php artisan migrate --force
```

Migration yang akan jalan:

| File | Isi |
|---|---|
| `2026_12_15_000001_add_duitku_fields_to_internet_customer_purchases_table` | Kolom `duitku_*` di `internet_customer_purchases` (hanya menambah kolom) |
| `2026_12_15_000002_create_webhook_logs_table` | Tabel log semua webhook masuk |
| `2026_12_15_000003_create_fonnte_logs_table` | Tabel log pesan WA Fonnte (keluar & masuk) |

### 2.3 Generate setting untuk semua company

Halaman Setting Company **hanya bisa mengubah field yang sudah ada**, jadi field baru harus dibuat dulu:

```bash
php artisan generate:setting-duitku-to-all-company
php artisan generate:setting-fonnte-to-all-company
```

- Aman dijalankan berulang kali; field yang sudah ada **tidak ditimpa**.
- **Company baru** yang dibuat setelah deploy: jalankan lagi kedua perintah ini.
- Jika muncul `No Admin or Root user found for company X`, company tersebut belum punya user Admin/Root, jadi setting-nya dilewati.

### 2.4 Clear & cache

```bash
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
```

> Catatan: `php artisan route:cache` / `route:list` saat ini gagal karena masalah lama (`CompanyController` tidak ada). Ini bukan dari fitur baru; jangan pakai `route:cache` sampai itu dibereskan.

---

## 3. Isi kredensial di aplikasi

Login sebagai Admin/Root → **Setting Company** → buka accordion:

### 3.1 Duitku Payment (Internet Customer)

| Field | Isi |
|---|---|
| Merchant Code | dari Duitku Dashboard → Proyek (mis. `D1234`) |
| API Key (Merchant Key) | dari Duitku Dashboard → Proyek |
| Environment | **Sandbox** untuk uji coba, **Production** untuk transaksi asli |
| Masa Berlaku Invoice (menit) | default `1440` (24 jam) |

Setelah Merchant Code & API Key terisi, tombol/kartu **Duitku** otomatis muncul di pilihan metode bayar halaman pelanggan. Kosongkan salah satunya untuk menyembunyikan Duitku.

> Merchant Code & API Key **sandbox dan production berbeda**. Saat pindah ke Production, ganti keduanya sekaligus.

### 3.2 Fonnte WhatsApp Credential

| Field | Isi |
|---|---|
| Token Device Fonnte | dari Fonnte → Device → Token |
| Nomor Device | nomor WA device, format `628xxxxxxxxxx` (dipakai untuk mengenali company dari webhook) |
| Kode Negara | `62` |
| Webhook Secret Key | **disarankan diisi** string acak, mis. hasil `openssl rand -hex 16` |

Halaman setting menampilkan **URL webhook lengkap** (sudah termasuk `?key=`) untuk disalin ke Fonnte.

---

## 4. Daftarkan webhook

### 4.1 Duitku

Callback URL **dikirim otomatis** di setiap transaksi, jadi tidak wajib didaftarkan. Agar konsisten, daftarkan juga di Duitku Dashboard → Proyek:

```
Callback URL : https://app.domainanda.com/duitku/callback
```

Return URL tidak perlu didaftarkan (dibuat otomatis per pelanggan).

### 4.2 Fonnte

Fonnte → Device → **Edit**, isi URL yang sama untuk ketiga kolom:

```
https://app.domainanda.com/fonnte/webhook?key=SECRET_ANDA
```

- **Webhook** (pesan masuk)
- **Webhook Connect** (status device connect/disconnect)
- **Webhook Message Status** (status terkirim/dibaca)

Aktifkan juga **Auto Read**. Jika Secret Key dikosongkan di aplikasi, hilangkan `?key=...` dari URL.

---

## 5. Queue worker

Pembayaran Duitku men-dispatch job (kupon, provisioning, WA sukses bayar), dan WA blast mengirim lewat `SendFonnteMessageJob`.

Cek `.env`:

- `QUEUE_CONNECTION=sync`: job langsung jalan, tidak perlu worker. Blast besar akan membuat perintah `fonnte:blast` menunggu sampai selesai.
- `QUEUE_CONNECTION=database` / `redis`: **wajib** ada worker yang jalan. Contoh Supervisor:

```ini
[program:internet-customer-worker]
command=php /path/ke/app/artisan queue:work --sleep=3 --tries=3 --timeout=120
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/path/ke/app/storage/logs/worker.log
```

Setiap selesai deploy:

```bash
php artisan queue:restart
```

---

## 6. Uji coba di production (smoke test)

### 6.1 Webhook hidup & selalu 200

Perintah ini aman: tidak mengubah data apa pun, hanya tercatat di `webhook_logs`.

```bash
curl -i -X POST https://app.domainanda.com/duitku/callback
# HTTP/1.1 200 ... {"status":"ok","result":"invalid_payload",...}

curl -i -X POST https://app.domainanda.com/fonnte/webhook
# HTTP/1.1 200 ... {"status":true,...}
```

Jika hasilnya **419** artinya CSRF: pastikan kode terbaru ter-deploy dan jalankan `php artisan optimize:clear`. Jika **403/blocked**, cek firewall/WAF.

### 6.2 Transaksi Duitku sandbox

1. Set Environment = **Sandbox** + kredensial sandbox.
2. Buka halaman pelanggan → Bayar → pilih **Duitku** → diarahkan ke halaman Duitku.
3. Bayar memakai simulator sandbox Duitku.
4. Cek hasil:

```sql
SELECT id, payment_method, duitku_merchant_order_id, duitku_reference, duitku_paid_at, confirmation_finance_at
FROM internet_customer_purchases
WHERE payment_method = 'duitku' ORDER BY updated_at DESC LIMIT 5;

SELECT created_at, event, result, message, reference
FROM webhook_logs WHERE provider = 'duitku' ORDER BY created_at DESC LIMIT 10;
```

`result = processed` berarti pembayaran sudah dikonfirmasi otomatis.

5. Jika lancar, ganti ke **Production** + kredensial production, lalu lakukan 1 transaksi nominal kecil.

### 6.3 Fonnte

```bash
# Dry run: tampilkan target tanpa mengirim
php artisan fonnte:blast COMPANY_ID "Tes {name}" --target=08xxxxxxxxxx --dry-run

# Kirim sungguhan ke 1 nomor milik sendiri
php artisan fonnte:blast COMPANY_ID "Tes Fonnte dari production" --target=08xxxxxxxxxx
```

Cek log:

```sql
SELECT created_at, direction, phone, status, state, message_id
FROM fonnte_logs ORDER BY created_at DESC LIMIT 10;

SELECT created_at, event, result FROM webhook_logs
WHERE provider = 'fonnte' ORDER BY created_at DESC LIMIT 10;
```

Balas pesan WA tersebut, lalu harus muncul baris `direction = inbound`.

---

## 7. WA Blast

```bash
php artisan fonnte:blast COMPANY_ID "PESAN" [opsi]
```

| Opsi | Fungsi |
|---|---|
| `--target=08xx` | Nomor tujuan, boleh diulang (`--target=08a --target=08b`) |
| `--all-customers` | Semua pelanggan internet milik company |
| `--status=...` | Filter status pelanggan (bersama `--all-customers`) |
| `--delay=5-15` | Jeda acak antar nomor (detik). **Jangan terlalu kecil** agar nomor tidak diblokir WhatsApp |
| `--chunk=100` | Jumlah nomor per request ke Fonnte |
| `--dry-run` | Tampilkan daftar target tanpa mengirim |

Variabel di pesan: `{name}` = nama pelanggan, `{var1}` = kode pelanggan.

```bash
php artisan fonnte:blast COMPANY_ID "Halo {name}, tagihan internet kode {var1} jatuh tempo besok." --all-customers --dry-run
```

**Selalu jalankan `--dry-run` dulu** sebelum blast ke semua pelanggan. Untuk blast besar, jalankan di `screen`/`tmux`, atau pastikan memakai queue worker.

Cara mendapatkan `COMPANY_ID`:

```bash
php artisan tinker --execute="App\Models\Company::all(['id','name'])->each(fn(\$c)=>print(\$c->id.'  '.\$c->name.PHP_EOL));"
```

---

## 8. Monitoring & troubleshooting

| Gejala | Cek |
|---|---|
| Kartu Duitku tidak muncul | Merchant Code & API Key sudah terisi? Setting sudah di-generate (ada peringatan kuning di halaman setting)? |
| Gagal membuat invoice | `storage/logs/laravel.log` (cari `Duitku`). Biasanya kredensial salah atau environment tidak cocok (sandbox vs production). |
| Sudah bayar tapi belum lunas | `webhook_logs` provider `duitku`: `invalid_signature` (API key salah/beda env), `amount_mismatch` (nominal tidak sama), `purchase_not_found`. Tidak ada log sama sekali = callback tidak sampai (cek APP_URL, HTTPS, firewall). |
| WA tidak terkirim | `fonnte_logs.status` / `response`; device Fonnte masih connect? Token benar? Queue worker jalan? |
| Webhook Fonnte `invalid_key` | `?key=` di URL Fonnte tidak sama dengan Webhook Secret Key di setting. |
| Webhook Fonnte tidak dikenali company | Nomor Device di setting harus sama persis dengan nomor device Fonnte (format `628...`). |

Semua webhook **selalu membalas HTTP 200**, termasuk saat error, agar Duitku/Fonnte tidak mengirim ulang terus-menerus. Penyebab sebenarnya selalu ada di `webhook_logs.result` dan `message`.

---

## 9. Rollback

Untuk mematikan fitur **tanpa** rollback database:

- Duitku: kosongkan Merchant Code/API Key di setting, maka kartu Duitku hilang.
- Fonnte: kosongkan Token, maka tidak ada pesan terkirim.

Rollback penuh (setelah kode dikembalikan ke versi lama):

```bash
php artisan migrate:rollback --path=database/migrations/2026_12_15_000003_create_fonnte_logs_table.php --force
php artisan migrate:rollback --path=database/migrations/2026_12_15_000002_create_webhook_logs_table.php --force
php artisan migrate:rollback --path=database/migrations/2026_12_15_000001_add_duitku_fields_to_internet_customer_purchases_table.php --force
```

> Rollback migration 000001 **menghapus data** kolom `duitku_*` (riwayat referensi Duitku). Backup dulu.

Baris setting `duitku_internet_customer` dan `fonnte` di `setting_companies` boleh dibiarkan; tidak berpengaruh ke fitur lain.

---

## 10. Test otomatis (sebelum deploy, di staging/lokal)

```bash
php artisan test --filter='DuitkuWebhookTest|FonnteWebhookTest|DuitkuFonnteServiceTest'
```

Test memakai database yang terkonfigurasi tetapi semua perubahan di-rollback, dan HTTP/job di-fake. **Jangan jalankan di server production.**
