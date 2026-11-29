<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Installation requests a user sent to the QCNet API; qcnet_id is the ID QCNet returned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('install_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('submitted_by_name');
            $table->unsignedBigInteger('qcnet_id')->unique();
            $table->string('name');
            $table->string('phone_wa');
            $table->text('address');
            $table->string('package_name');
            $table->string('note', 200)->nullable();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->string('status')->default('Pending');
            $table->text('status_note')->nullable();
            $table->string('status_updated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('install_requests');
    }
};
