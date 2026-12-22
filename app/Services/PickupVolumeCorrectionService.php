<?php

namespace App\Services;

use App\Models\BunkerPickupReport;
use App\Models\BunkerPickupVolumeCorrection;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PickupVolumeCorrectionService
{
    public function linkedWork(BunkerPickupReport $report): ?Work
    {
        if (! $report->submission_key || ! $report->sheet_row) { return null; }
        $work = Work::query()->where('pickup_submission_key', $report->submission_key)->first();
        if ($work || ! $report->submission_key || ! $report->sheet_row) { return $work; }
        $row = $report->sheet_row;
        $note = trim(($row['Примечание'] ?? '').' [ВЫВОЗ:'.$report->submission_key.']');
        $values = [$row['Дата'] ?? '', $row['Контрагент'] ?? '', $note,
            $row['Структура'] ?? '', $row['Операция'] ?? '', $row['Объект'] ?? '1'];
        $values = array_map(fn ($value) => trim(preg_replace('/[\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', '', str_replace("\u{00A0}", ' ', (string) $value))), $values);
        return Work::query()->where('sheet_row_hash', hash('sha256', implode('|', $values)))->first();
    }

    public function correct(BunkerPickupReport $report, User $actor, string $volume, string $reason, int $expectedRevision, ?int $expectedInvoiceId = null): void
    {
        abort_unless($actor->canWriteAdminPanel(), 403);
        $volume = str_replace(',', '.', trim($volume));
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/D', $volume) || (float) $volume < 0.01 || (float) $volume > 100000) {
            throw ValidationException::withMessages(['volume' => 'Введите объём от 0,01 до 100000 м³, не более двух знаков после запятой.']);
        }
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Укажите причину, до 2000 символов.']);
        }
        DB::transaction(function () use ($report, $actor, $volume, $reason, $expectedRevision, $expectedInvoiceId): void {
            $report = BunkerPickupReport::query()->lockForUpdate()->findOrFail($report->id);
            if (! $report->supportsVolumeCorrection()
                || $report->cash_income !== null || $report->sheets_status !== 'sent'
                || (int) $report->volume_revision !== $expectedRevision) {
                throw ValidationException::withMessages(['volume' => 'Обновите страницу. Корректировать можно доставленный отчёт о ходках или бункерах, после завершения предыдущей корректировки.']);
            }
            $linked = $this->linkedWork($report);
            if (! $linked) {
                throw ValidationException::withMessages(['volume' => 'Сначала синхронизируйте работу из таблицы, начиная с даты отчёта.']);
            }
            $work = Work::query()->lockForUpdate()->findOrFail($linked->id);
            if ($work->volume_sync_pending) {
                throw ValidationException::withMessages(['volume' => 'Дождитесь доставки предыдущей корректировки работы.']);
            }
            if ($work->invoice_id !== $expectedInvoiceId) {
                throw ValidationException::withMessages(['volume' => 'Привязка к счёту изменилась. Откройте форму заново и подтвердите корректировку с учётом счёта.']);
            }
            if ($work->pickup_submission_key && $work->pickup_submission_key !== $report->submission_key) {
                throw ValidationException::withMessages(['volume' => 'Работа связана с другим отчётом. Нужна проверка данных.']);
            }
            $previous = $report->corrected_volume_m3 ?? $report->reportedVolumeM3();
            if (round((float) $previous, 2) === round((float) $volume, 2)) {
                throw ValidationException::withMessages(['volume' => 'Новый объём совпадает с текущим.']);
            }
            $row = $report->sheet_row;
            $row['Объём, м³'] = number_format((float) $volume, 2, '.', '');
            $report->volume_revision++;
            $report->corrected_volume_m3 = $volume;
            $report->sheet_row = $row;
            $report->sheets_status = 'pending';
            $report->sheets_next_attempt_at = now();
            $report->sheets_delivery_token = null;
            $report->sheets_error = null;
            $report->save();
            BunkerPickupVolumeCorrection::query()->create([
                'report_id' => $report->id, 'revision' => $report->volume_revision,
                'from_volume' => $previous, 'to_volume' => $volume,
                'user_id' => $actor->id, 'reason' => trim($reason), 'created_at' => now(),
            ]);
            $work->pickup_submission_key = $report->submission_key;
            $work->volume_sync_pending = true;
            if ($work->invoice_id !== null) {
                $work->invoice_review_required = true;
                $work->invoice_review_details = ['invoice_id' => $work->invoice_id, 'volume_before' => $work->volume,
                    'volume_after' => $row['Объём, м³'], 'revenue_before' => $work->revenue,
                    'revenue_after' => $report->report_type === 'bunker' ? $work->revenue
                        : number_format(round((float) $volume * (float) $work->tariff, 2), 2, '.', '')];
            }
            $work->save();
        });
    }

    public function resolve(BunkerPickupReport $report, User $actor, string $reason, ?string $expectedSignature = null): void
    {
        abort_unless($actor->canWriteAdminPanel(), 403);
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['resolution' => 'Опишите выполненную сверку, до 2000 символов.']);
        }
        DB::transaction(function () use ($report, $actor, $reason, $expectedSignature): void {
            $work = Work::query()->where('pickup_submission_key', $report->submission_key)->lockForUpdate()->firstOrFail();
            if ($work->invoice_review_signature !== $expectedSignature) {
                throw ValidationException::withMessages(['resolution' => 'Данные сверки изменились. Обновите страницу и проверьте новую разницу.']);
            }
            if ($work->volume_sync_pending || ! $work->invoice_review_required) {
                throw ValidationException::withMessages(['resolution' => 'Дождитесь доставки корректировки и обновите страницу.']);
            }
            $work->invoice_review_required = false;
            $work->invoice_review_resolved_at = now();
            $work->invoice_review_resolved_by = $actor->id;
            $work->invoice_review_resolution = trim($reason);
            $work->save();
        });
    }
}
