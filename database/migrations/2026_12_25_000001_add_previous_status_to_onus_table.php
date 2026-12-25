<?php

use App\Models\Onu;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers the status before the current one, so a short hiccup (down → Online for a few minutes → down, or
 * LOS → Offline → LOS) keeps the start of the outage instead of showing it as new (see Onu::moveStatus()).
 * The start time of every ONU is rebuilt from its recorded events with that rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onus', function (Blueprint $table) {
            $table->unsignedTinyInteger('previous_code')->nullable()->after('status_changed_at');
            $table->timestamp('previous_changed_at')->nullable()->after('previous_code');
        });

        $onuIds = DB::table('onu_events')->distinct()->pluck('onu_id');
        foreach ($onuIds->chunk(500) as $chunk) {
            $events = DB::table('onu_events')->whereIn('onu_id', $chunk)->orderBy('detected_at')->orderBy('id')
                ->get(['onu_id', 'from_code', 'to_code', 'detected_at'])->groupBy('onu_id');

            foreach ($events as $onuId => $list) {
                // Before its first event the ONU's start is unknown: it was seen first in that status.
                $onu = new Onu;
                foreach ($list as $e) {
                    $onu->moveStatus((int) $e->from_code, (int) $e->to_code, Carbon::parse($e->detected_at));
                }
                DB::table('onus')->where('id', $onuId)->update([
                    'status_changed_at' => $onu->status_changed_at,
                    'previous_code' => $onu->previous_code,
                    'previous_changed_at' => $onu->previous_changed_at,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('onus', function (Blueprint $table) {
            $table->dropColumn(['previous_code', 'previous_changed_at']);
        });
    }
};
