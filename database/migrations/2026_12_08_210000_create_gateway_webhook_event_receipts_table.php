<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_webhook_event_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 64);
            $table->string('tenant_scope', 64)->default('platform');
            $table->string('account_scope', 128)->default('default');
            $table->string('idempotency_key', 64);
            $table->string('event_key', 255);
            $table->string('status', 24)->default('processing');
            $table->unsignedInteger('attempt_count')->default(1);
            $table->timestamp('processing_until')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(
                ['gateway', 'tenant_scope', 'account_scope', 'idempotency_key'],
                'gw_receipts_scope_idem_unique'
            );
            $table->index(['status', 'processing_until'], 'gw_receipts_status_lease_idx');
            $table->index(['completed_at'], 'gw_receipts_completed_at_idx');
            $table->index(['gateway', 'created_at'], 'gw_receipts_gateway_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_webhook_event_receipts');
    }
};
