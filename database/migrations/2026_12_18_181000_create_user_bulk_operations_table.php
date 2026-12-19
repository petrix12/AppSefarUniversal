<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_bulk_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Audit survives deletion of any of the accounts involved.
            $table->unsignedBigInteger('actor_id')->index();
            $table->string('action', 30);
            $table->string('entity_type', 20);
            $table->json('target_ids');
            $table->string('payload_hash', 64);
            $table->longText('details')->nullable();
            $table->json('result')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('user_bulk_operations'); }
};
