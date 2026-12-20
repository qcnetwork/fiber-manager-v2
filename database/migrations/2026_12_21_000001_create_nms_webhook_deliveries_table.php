<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ids of the Provolt webhook deliveries already processed: Provolt retries a failed delivery with the same id,
 * so each is handled once. Kept for a week (pruned by nms:sinkron).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nms_webhook_deliveries', function (Blueprint $table) {
            $table->string('id', 100)->primary();
            $table->unsignedInteger('events')->default(0);
            $table->timestamp('received_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nms_webhook_deliveries');
    }
};
