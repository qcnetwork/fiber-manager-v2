<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ONU status from the Provolt NMS. nms_olts are Provolt's OLTs (id = Provolt's id), mapped to FiberMap's OLTs
 * through olts.provolt_olt_id. onus are a copy of Provolt's ONU list, keyed like Provolt (OLT + PON port + ONU id),
 * with the FiberMap customer each one belongs to. onu_events keep the changes between stable statuses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nms_olts', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('model', 50)->nullable();
            $table->boolean('online')->default(false);
            $table->unsignedInteger('onu_count')->default(0);
            // active, degraded or unsupported: whether Provolt's status poller works for this OLT.
            $table->string('watcher', 20)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('olts', function (Blueprint $table) {
            $table->unsignedBigInteger('provolt_olt_id')->nullable()->unique()->after('ip_address');
        });

        Schema::create('onus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('nms_olt_id');
            $table->string('pon_port', 20);
            $table->unsignedInteger('onu_number');
            $table->string('serial_number', 64)->nullable();
            // App\Support\OntSerial::key() of serial_number, to match FiberMap and Ticketing SNs.
            $table->string('sn_key', 100)->nullable()->index();
            $table->string('pppoe_username', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('status', 20);
            $table->unsignedTinyInteger('status_code')->default(0);
            // Last stable status (not Logging / Sync), the one changes are measured against.
            $table->unsignedTinyInteger('stable_code')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->decimal('rx_power', 6, 2)->nullable();
            $table->decimal('tx_power', 6, 2)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            // How the customer was found: sn (FiberMap ONT SN), perangkat (SN in Ticketing), nama ("1/1/5:13 Nama").
            $table->string('matched_by', 10)->nullable();
            // The customer's area, else the area of the FiberMap OLT; null = visible to everyone.
            $table->foreignId('area_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('polled_at')->nullable();
            $table->timestamps();

            $table->unique(['nms_olt_id', 'pon_port', 'onu_number']);
            $table->index('status_code');
        });

        Schema::create('onu_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('onu_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('from_code')->nullable();
            $table->unsignedTinyInteger('to_code');
            $table->decimal('rx_power', 6, 2)->nullable();
            // sinkron (2-minute pull), refresh (button) or webhook.
            $table->string('source', 10);
            $table->timestamp('detected_at');
            $table->timestamps();

            $table->index('detected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onu_events');
        Schema::dropIfExists('onus');
        Schema::table('olts', function (Blueprint $table) {
            $table->dropUnique(['provolt_olt_id']);
            $table->dropColumn('provolt_olt_id');
        });
        Schema::dropIfExists('nms_olts');
    }
};
