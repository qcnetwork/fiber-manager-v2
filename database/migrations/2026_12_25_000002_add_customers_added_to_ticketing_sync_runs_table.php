<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many FiberMap customers a Ticketing sync created from Ticketing customers FiberMap did not have yet. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticketing_sync_runs', function (Blueprint $table) {
            $table->unsignedInteger('customers_added')->default(0)->after('customers_updated');
        });
    }

    public function down(): void
    {
        Schema::table('ticketing_sync_runs', function (Blueprint $table) {
            $table->dropColumn('customers_added');
        });
    }
};
