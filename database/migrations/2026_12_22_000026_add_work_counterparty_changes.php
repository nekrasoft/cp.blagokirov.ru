<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('work_counterparty_changes')) { return; }
        Schema::create('work_counterparty_changes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('work_id')->index();
            $t->unsignedBigInteger('report_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedInteger('to_counterparty_id');
            $t->string('from_name');
            $t->string('to_name');
            $t->string('from_row_hash', 64)->index();
            $t->string('to_row_hash', 64)->nullable()->index();
            $t->text('reason');
            $t->text('financial_snapshot');
            $t->string('status', 20)->default('pending');
            $t->string('delivery_token', 32)->nullable();
            $t->dateTime('next_attempt_at');
            $t->text('error')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('delivered_at')->nullable();
            $t->index(['status', 'next_attempt_at', 'id'], 'idx_cp_change_delivery');
            $t->index(['to_name', 'status'], 'idx_cp_change_target');
            $t->index(['report_id', 'status'], 'idx_cp_change_report');
        });
    }

    public function down(): void
    {
        // Keep the audit trail and queued changes when rolling back application code.
    }
};
