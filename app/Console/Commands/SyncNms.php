<?php

namespace App\Console\Commands;

use App\Services\NmsSync;
use Illuminate\Console\Command;

/** Copies ONU status from the Provolt NMS. Scheduled every two minutes. */
class SyncNms extends Command
{
    protected $signature = 'nms:sinkron
        {--if-configured : Diam saja kalau API key belum diatur (dipakai penjadwal)}';

    protected $description = 'Sinkron status ONU dari NMS Provolt';

    public function handle(NmsSync $sync): int
    {
        if (! $sync->configured()) {
            if ($this->option('if-configured')) {
                return self::SUCCESS;
            }
            $this->error('API key NMS belum diatur. Isi PROVOLT_API_KEY di .env lalu jalankan php artisan config:clear.');

            return self::FAILURE;
        }

        $result = $sync->run();

        $this->table(['OLT', 'ONU', 'Perubahan status', 'Tertaut pelanggan', 'SN diisi', 'Pelanggan baru'], [[
            $result['olts'], $result['onus'], $result['events'], $result['matched'], $result['serials_filled'], $result['customers_added'],
        ]]);

        if ($result['error']) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        $this->info('Sinkron NMS selesai.');

        return self::SUCCESS;
    }
}
