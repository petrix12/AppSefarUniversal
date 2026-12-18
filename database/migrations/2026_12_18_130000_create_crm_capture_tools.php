<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_capture_assets',function (Blueprint $t) {
            $t->id();$t->uuid('slug')->unique();$t->string('type',12);$t->string('name');$t->string('title');$t->text('body')->nullable();
            $t->string('button')->default('Enviar');$t->text('thank_you')->nullable();$t->json('fields')->nullable();$t->text('target_url')->nullable();
            $t->unsignedBigInteger('form_id')->nullable();$t->unsignedBigInteger('owner_id')->nullable();$t->boolean('is_active')->default(false);
            $t->unsignedBigInteger('updated_by')->nullable();$t->timestamps();
        });
        Schema::create('crm_capture_contacts',function (Blueprint $t) {
            $t->id();$t->string('email')->unique();$t->unsignedBigInteger('client_id')->nullable();$t->unsignedBigInteger('lead_id')->nullable();$t->timestamps();
        });
        Schema::create('crm_capture_events',function (Blueprint $t) {
            $t->id();$t->unsignedBigInteger('asset_id')->index();$t->uuid('request_id');$t->string('kind',24);$t->string('payload_hash',64);
            $t->unsignedBigInteger('client_id')->nullable()->index();$t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->longText('data');$t->longText('field_snapshot')->nullable();$t->timestamp('dispatched_at')->nullable()->index();
            $t->string('error_code',64)->nullable();$t->timestamps();$t->unique(['asset_id','request_id']);
        });
    }
    public function down(): void { Schema::dropIfExists('crm_capture_events');Schema::dropIfExists('crm_capture_contacts');Schema::dropIfExists('crm_capture_assets'); }
};
