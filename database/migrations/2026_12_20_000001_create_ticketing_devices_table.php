<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local copy of the SN devices (modem / ONT) Ticketing records at its customers (GET /devices), and two counters
 * on each sync run. A device is never deleted in Ticketing, only marked removed; the same goes for this copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticketing_devices', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number', 100);
            // The SN compared across apps (App\Support\OntSerial::key): upper case, no separators, hex vendor decoded.
            $table->string('sn_key', 100)->unique();
            $table->string('mac', 30)->nullable();
            $table->string('item_code', 50)->nullable();
            $table->string('item_name')->nullable();
            $table->string('ticketing_customer_id', 50)->nullable();
            $table->boolean('is_installed')->default(true);
            $table->date('installed_at')->nullable();
            $table->string('technician')->nullable();
            $table->string('ticket_number', 30)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->string('removed_reason')->nullable();
            $table->timestamp('remote_updated_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index(['ticketing_customer_id', 'is_installed']);
        });

        Schema::table('ticketing_sync_runs', function (Blueprint $table) {
            $table->unsignedInteger('devices_fetched')->default(0)->after('customers_updated');
            $table->unsignedInteger('serials_filled')->default(0)->after('devices_fetched');
        });
    }

    public function down(): void
    {
        Schema::table('ticketing_sync_runs', function (Blueprint $table) {
            $table->dropColumn(['devices_fetched', 'serials_filled']);
        });
        Schema::dropIfExists('ticketing_devices');
    }
};
