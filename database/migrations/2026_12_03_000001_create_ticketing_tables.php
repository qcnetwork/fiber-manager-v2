<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local copy of the Ticketing app's customers (master of name/phone/address) and a log of each sync.
 * A FiberMap customer is linked when its customer_code equals ticketing_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticketing_customers', function (Blueprint $table) {
            $table->id();
            $table->string('ticketing_id', 50)->unique();
            $table->string('name');
            $table->string('phone', 30)->nullable();
            $table->string('address')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            // As Ticketing has it (olt, odc, odp, odp_port, updated_at); FiberMap's own network data is the reference.
            $table->json('network')->nullable();
            $table->timestamp('remote_updated_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index('name');
        });

        Schema::create('ticketing_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mode', 10);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('fetched')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('changed')->default(0);
            $table->unsignedInteger('customers_updated')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticketing_sync_runs');
        Schema::dropIfExists('ticketing_customers');
    }
};
