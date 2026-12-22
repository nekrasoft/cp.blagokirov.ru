<?php

namespace App\Filament\Support;

use App\Models\Counterparty;
use App\Models\User;
use App\Models\Work;
use App\Models\WorkCounterpartyChange;
use App\Services\WorkCounterpartyChangeService;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Schema;

class WorkCounterpartyActions
{
    private static function allowed(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && Filament::auth()->user() instanceof User && Filament::auth()->user()->canWriteAdminPanel()
            && Schema::hasTable('work_counterparty_changes');
    }

    public static function change(Closure $resolveWork, ?Closure $resolveReport = null): Action
    {
        return Action::make('changeCounterparty')->label('Сменить контрагента')
            ->visible(fn (): bool => self::allowed() && $resolveWork() instanceof Work)
            ->modalDescription(function () use ($resolveWork): string {
                $work = $resolveWork();
                return 'Изменятся работа, фотоотчёт и существующая строка Google-таблицы. Объём, тариф, сумма и файлы сохранятся. До доставки в таблицу работа заблокирована для нового счёта.'
                    .($work?->invoice_id ? ' ВНИМАНИЕ: уже выставлен счёт №'.($work->invoice?->invoice_number ?? $work->invoice_id).'. Его потребуется сверить вручную.' : '');
            })
            ->schema([
                Hidden::make('previous_name')->default(fn () => $resolveWork()?->counterparty_name),
                Hidden::make('invoice_id')->default(fn () => $resolveWork()?->invoice_id),
                Select::make('counterparty_id')->label('Новый контрагент')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Counterparty::query()->where('short_name', 'like', $search.'%')->orderBy('short_name')->limit(50)->pluck('short_name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Counterparty::find($value)?->short_name),
                Textarea::make('reason')->label('Причина смены')->required()->maxLength(2000),
            ])
            ->modalSubmitActionLabel('Подтвердить смену')
            ->action(function (array $data) use ($resolveWork, $resolveReport): void {
                abort_unless(self::allowed(), 403);
                app(WorkCounterpartyChangeService::class)->change($resolveWork(), Filament::auth()->user(),
                    (int) $data['counterparty_id'], $data['reason'], $data['previous_name'], isset($data['invoice_id']) ? (int) $data['invoice_id'] : null, $resolveReport ? $resolveReport()->id : null);
                Notification::make()->title('Смена контрагента ожидает доставки в Google-таблицу')->warning()->send();
            });
    }

    public static function review(Closure $resolveWork): Action
    {
        return Action::make('resolveCounterpartyInvoiceReview')->label('Отметить сверку счёта выполненной')
            ->visible(fn (): bool => self::allowed() && ($resolveWork()?->invoice_review_required ?? false))
            ->schema([Hidden::make('signature')->default(fn () => $resolveWork()?->invoice_review_signature),
                Textarea::make('resolution')->label('Что сверено и исправлено')->required()->maxLength(2000)])
            ->action(function (array $data) use ($resolveWork): void {
                abort_unless(self::allowed(), 403);
                app(WorkCounterpartyChangeService::class)->resolve($resolveWork(), Filament::auth()->user(), $data['resolution'], $data['signature'] ?? null);
                Notification::make()->title('Сверка отмечена выполненной')->success()->send();
            });
    }

    public static function history(Closure $resolveWork): Action
    {
        return Action::make('counterpartyHistory')->label('История смены контрагента')
            ->visible(fn (): bool => self::allowed() && $resolveWork() instanceof Work)
            ->modalContent(fn () => view('filament.work-counterparty-history', [
                'changes' => WorkCounterpartyChange::query()->where('work_id', $resolveWork()->id)->orderByDesc('id')->get(),
            ]))->modalSubmitAction(false)->modalCancelActionLabel('Закрыть');
    }
}
