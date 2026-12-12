<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('works')) {
            $columns = [
                'pickup_submission_key' => fn (Blueprint $t) => $t->string('pickup_submission_key', 36)->nullable(),
                'volume_sync_pending' => fn (Blueprint $t) => $t->boolean('volume_sync_pending')->default(false),
                'invoice_review_required' => fn (Blueprint $t) => $t->boolean('invoice_review_required')->default(false),
                'invoice_review_details' => fn (Blueprint $t) => $t->text('invoice_review_details')->nullable(),
                'invoice_review_signature' => fn (Blueprint $t) => $t->string('invoice_review_signature', 64)->nullable(),
                'invoice_review_resolved_at' => fn (Blueprint $t) => $t->dateTime('invoice_review_resolved_at')->nullable(),
                'invoice_review_resolved_by' => fn (Blueprint $t) => $t->unsignedBigInteger('invoice_review_resolved_by')->nullable(),
                'invoice_review_resolution' => fn (Blueprint $t) => $t->text('invoice_review_resolution')->nullable(),
            ];
            foreach ($columns as $name => $definition) {
                if (! Schema::hasColumn('works', $name)) { Schema::table('works', $definition); }
            }
            if (! Schema::hasIndex('works', 'uq_works_pickup_submission')) {
                Schema::table('works', fn (Blueprint $t) => $t->unique('pickup_submission_key', 'uq_works_pickup_submission'));
            }
            if (! Schema::hasIndex('works', 'idx_works_invoice_ready')) {
                Schema::table('works', fn (Blueprint $t) => $t->index(['invoice_id', 'volume_sync_pending', 'counterparty_name', 'date'], 'idx_works_invoice_ready'));
            }
            if (! Schema::hasIndex('works', 'idx_works_invoice_review')) {
                Schema::table('works', fn (Blueprint $t) => $t->index('invoice_review_required', 'idx_works_invoice_review'));
            }
        }
        if (! Schema::hasColumn('bunker_pickup_reports', 'volume_revision')) {
            Schema::table('bunker_pickup_reports', function (Blueprint $t): void {
                $t->unsignedInteger('volume_revision')->default(0);
            });
        }
        if (! Schema::hasColumn('bunker_pickup_reports', 'corrected_volume_m3')) {
            Schema::table('bunker_pickup_reports', fn (Blueprint $t) => $t->decimal('corrected_volume_m3', 12, 2)->nullable());
        }
        if (! Schema::hasTable('bunker_pickup_volume_corrections')) {
            Schema::create('bunker_pickup_volume_corrections', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('report_id');
                $t->unsignedInteger('revision');
                $t->decimal('from_volume', 12, 2);
                $t->decimal('to_volume', 12, 2);
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('source', 20)->default('admin');
                $t->text('reason');
                $t->dateTime('created_at');
                $t->dateTime('delivered_at')->nullable();
                $t->unique(['report_id', 'revision'], 'uq_pickup_volume_revision');
            });
        }
    }

    public function down(): void
    {
        // Correction history and review flags must survive a code rollback.
    }
};
