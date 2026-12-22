<?php

namespace App\Services;

use App\Models\BunkerPickupReport;
use App\Models\Counterparty;
use App\Models\User;
use App\Models\Work;
use App\Models\WorkCounterpartyChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkCounterpartyChangeService
{
    public function change(Work $work, User $actor, int $targetId, string $reason, string $expectedName, ?int $expectedInvoiceId, ?int $reportId = null): void
    {
        abort_unless($actor->canWriteAdminPanel(), 403);
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Укажите причину, до 2000 символов.']);
        }
        DB::transaction(function () use ($work, $actor, $targetId, $reason, $expectedName, $expectedInvoiceId, $reportId): void {
            // Same lock order as volume corrections and delivery: report, then work.
            $report = $reportId ? BunkerPickupReport::query()->lockForUpdate()->findOrFail($reportId) : ($work->pickup_submission_key ? BunkerPickupReport::query()
                ->where('submission_key', $work->pickup_submission_key)->lockForUpdate()->first() : null);
            $work = Work::query()->lockForUpdate()->findOrFail($work->id);
            if ($report && app(PickupVolumeCorrectionService::class)->linkedWork($report)?->id !== $work->id) {
                throw ValidationException::withMessages(['counterparty_id' => 'Привязка фотоотчёта к работе изменилась.']);
            }
            $target = Counterparty::query()->findOrFail($targetId);
            if ($work->counterparty_name !== $expectedName || $work->invoice_id !== $expectedInvoiceId
                || $work->volume_sync_pending || ($report && $report->sheets_status !== 'sent')) {
                throw ValidationException::withMessages(['counterparty_id' => 'Данные изменились или предыдущая корректировка ещё доставляется. Обновите страницу.']);
            }
            if (! trim((string) $target->short_name) || $target->short_name === $work->counterparty_name) {
                throw ValidationException::withMessages(['counterparty_id' => 'Выберите другого контрагента с коротким именем.']);
            }
            if ($report && ($report->sheet_row['Контрагент'] ?? '') !== $work->counterparty_name) {
                throw ValidationException::withMessages(['counterparty_id' => 'Контрагент фотоотчёта не совпадает с работой. Требуется проверка.']);
            }
            WorkCounterpartyChange::query()->create([
                'work_id' => $work->id, 'report_id' => $report?->id, 'user_id' => $actor->id,
                'to_counterparty_id' => $target->id, 'from_name' => $work->counterparty_name,
                'to_name' => $target->short_name, 'from_row_hash' => $work->sheet_row_hash,
                'financial_snapshot' => json_encode(['revenue' => $work->revenue, 'tariff' => $work->tariff], JSON_THROW_ON_ERROR),
                'reason' => trim($reason), 'created_at' => now(), 'next_attempt_at' => now(),
            ]);
            $work->volume_sync_pending = true;
            if ($report) { $work->pickup_submission_key = $report->submission_key; }
            if ($work->invoice_id !== null) {
                $work->invoice_review_required = true;
                $details = $work->invoice_review_details ?? [];
                $details['invoice_id'] = $work->invoice_id;
                $details['counterparty_before'] = $work->counterparty_name;
                $details['counterparty_after'] = $target->short_name;
                $work->invoice_review_details = $details;
                $work->invoice_review_signature = hash('sha256', json_encode($details));
            }
            $work->save();
        });
    }

    public function resolve(Work $work, User $actor, string $reason, ?string $signature): void
    {
        abort_unless($actor->canWriteAdminPanel(), 403);
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['resolution' => 'Опишите выполненную сверку, до 2000 символов.']);
        }
        DB::transaction(function () use ($work, $actor, $reason, $signature): void {
            $work = Work::query()->lockForUpdate()->findOrFail($work->id);
            if ($work->volume_sync_pending || ! $work->invoice_review_required || $work->invoice_review_signature !== $signature) {
                throw ValidationException::withMessages(['resolution' => 'Дождитесь доставки и обновите страницу: данные сверки изменились.']);
            }
            $work->invoice_review_required = false;
            $work->invoice_review_resolved_at = now();
            $work->invoice_review_resolved_by = $actor->id;
            $work->invoice_review_resolution = trim($reason);
            $work->save();
        });
    }
}
