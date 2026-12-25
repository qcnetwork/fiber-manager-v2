<?php

namespace App\Console\Commands;

use App\Services\TicketingSync;
use Illuminate\Console\Command;

/**
 * Pulls customers and their SN devices (modem / ONT) from the Ticketing app. Scheduled every 10 minutes (only changed customers);
 * --penuh fetches everything, e.g. the first time or after the token changed.
 */
class SyncTicketingCustomers extends Command
{
    protected $signature = 'ticketing:sinkron
        {--penuh : Ambil semua pelanggan dan SN, bukan hanya yang berubah sejak sinkron terakhir}
        {--if-configured : Diam saja kalau token belum diatur (dipakai penjadwal)}';

    protected $description = 'Sinkron pelanggan dari aplikasi Ticketing (nama, WA, alamat, lokasi, SN ONT)';

    public function handle(TicketingSync $sync): int
    {
        if (! $sync->configured()) {
            if ($this->option('if-configured')) {
                return self::SUCCESS;
            }
            $this->error('Token API Ticketing belum diatur. Isi TICKETING_API_TOKEN di .env lalu jalankan php artisan config:clear.');

            return self::FAILURE;
        }

        $run = $sync->run((bool) $this->option('penuh'));

        $this->table(['Mode', 'Diambil', 'Baru', 'Berubah', 'Pelanggan FiberMap diperbarui', 'Pelanggan FiberMap baru', 'SN diambil', 'SN diisi'], [[
            $run->mode, $run->fetched, $run->created, $run->changed, $run->customers_updated, $run->customers_added, $run->devices_fetched, $run->serials_filled,
        ]]);

        if ($run->error) {
            $this->error($run->error);

            return self::FAILURE;
        }

        $this->info('Sinkron selesai.');

        return self::SUCCESS;
    }
}
