<?php

namespace App\Console\Commands;

use App\Jobs\SendFonnteMessageJob;
use App\Models\InternetCustomer;
use App\Services\Fonnte\FonnteService;
use Illuminate\Console\Command;

/**
 * WA Blast via Fonnte.
 *
 * Contoh:
 *   php artisan fonnte:blast {company_id} "Halo {name}, kode pelanggan Anda {var1}" --target=08123456789
 *   php artisan fonnte:blast {company_id} "Info gangguan..." --all-customers --status=active --dry-run
 *
 * Variabel pesan (fitur Fonnte): {name} = nama pelanggan, {var1} = kode pelanggan.
 */
class FonnteBlastCommand extends Command
{
    protected $signature = 'fonnte:blast
        {company_id : ID company pengirim}
        {message : Isi pesan. Dukung variabel name dan var1 (kode pelanggan) dalam kurung kurawal}
        {--target=* : Nomor tujuan (boleh berulang)}
        {--all-customers : Kirim ke semua pelanggan internet milik company}
        {--status= : Filter status pelanggan (dipakai bersama --all-customers)}
        {--delay=5-15 : Jeda antar nomor (detik), contoh 5 atau 5-15}
        {--chunk=100 : Jumlah nomor per request Fonnte}
        {--dry-run : Tampilkan target tanpa mengirim}';

    protected $description = 'Kirim WA blast via Fonnte';

    public function handle()
    {
        $companyId = $this->argument('company_id');
        $message   = $this->argument('message');

        $service = new FonnteService($companyId);
        if (!$service->isActive() && !$this->option('dry-run')) {
            $this->error('Token Fonnte belum dikonfigurasi untuk company ini.');
            return Command::FAILURE;
        }

        $targets = [];

        foreach ((array) $this->option('target') as $phone) {
            $targets[] = FonnteService::normalizePhone($phone, $service->countryCode());
        }

        if ($this->option('all-customers')) {
            $query = InternetCustomer::with('userCustomer')->where('company_id', $companyId);
            if ($status = $this->option('status')) {
                $query->where('status', $status);
            }

            foreach ($query->cursor() as $customer) {
                $phone = FonnteService::normalizePhone($customer->userCustomer->phone_number ?? null, $service->countryCode());
                if ($phone === '') {
                    continue;
                }
                // format variabel Fonnte: nomor|name|var1  (hapus "|" dan "," dari data agar tidak merusak format)
                $name = str_replace(['|', ','], ' ', (string) $customer->name);
                $code = str_replace(['|', ','], ' ', (string) $customer->code);
                $targets[] = "{$phone}|{$name}|{$code}";
            }
        }

        // unik berdasarkan nomor
        $unique = [];
        foreach (array_filter($targets) as $t) {
            $unique[explode('|', $t)[0]] = $t;
        }
        $targets = array_values($unique);

        if (empty($targets)) {
            $this->warn('Tidak ada target. Gunakan --target=... atau --all-customers.');
            return Command::FAILURE;
        }

        $this->info('Total target: ' . count($targets));

        if ($this->option('dry-run')) {
            $this->table(['Target'], array_map(fn ($t) => [$t], $targets));
            $this->comment('Dry run: tidak ada pesan yang dikirim.');
            return Command::SUCCESS;
        }

        $chunkSize = max(1, (int) $this->option('chunk'));
        foreach (array_chunk($targets, $chunkSize) as $chunk) {
            SendFonnteMessageJob::dispatch($companyId, $chunk, $message, [
                'delay'  => (string) $this->option('delay'),
                'source' => 'blast',
            ]);
        }

        $this->info('Blast masuk antrian (queue). Lihat hasil di tabel fonnte_logs.');
        return Command::SUCCESS;
    }
}
