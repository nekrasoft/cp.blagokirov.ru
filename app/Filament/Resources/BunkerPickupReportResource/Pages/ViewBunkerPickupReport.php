<?php

namespace App\Filament\Resources\BunkerPickupReportResource\Pages;

use App\Filament\Resources\BunkerPickupReportResource;
use App\Models\User;
use App\Services\BunkerPickupWaybillService;
use App\Services\PickupVolumeCorrectionService;
use App\Filament\Support\WorkCounterpartyActions;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewBunkerPickupReport extends ViewRecord
{
    protected static string $resource = BunkerPickupReportResource::class;

    public function getTitle(): string
    {
        return 'Отчёт о вывозе';
    }

    public function getBreadcrumb(): string
    {
        return 'Просмотр';
    }

    private function canManageCorrections(): bool
    {
        return BunkerPickupReportResource::correctionsAvailable()
            && Filament::auth()->user() instanceof User && Filament::auth()->user()->canWriteAdminPanel();
    }

    private function canCorrectVolume(): bool
    {
        return $this->canManageCorrections() && $this->getRecord()->supportsVolumeCorrection();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('correctVolume')
                ->label('Скорректировать объём')
                ->visible(fn (): bool => $this->canCorrectVolume())
                ->modalDescription(function (): string {
                    $work = app(PickupVolumeCorrectionService::class)->linkedWork($this->getRecord());
                    if ($this->getRecord()->report_type === 'bunker') {
                        return 'Изменится только учётный объём. Количество бункеров, тариф и стоимость сохранятся.'
                            .($work?->invoice_id ? ' Работа включена в счёт №'.($work->invoice?->invoice_number ?? $work->invoice_id).': потребуется сверить объём в документах.' : '');
                    }
                    return $work?->invoice_id
                        ? 'Работа включена в счёт №'.($work->invoice?->invoice_number ?? $work->invoice_id).'. После корректировки потребуется вручную сверить счёт и связанные документы. Выставленные суммы автоматически не изменятся.'
                        : 'Объём и выручка будут обновлены в Google-таблице и работе. До завершения доставки работа не попадёт в новый счёт.';
                })
                ->schema([
                    Hidden::make('invoice_id')->default(fn () => app(PickupVolumeCorrectionService::class)->linkedWork($this->getRecord())?->invoice_id),
                    Hidden::make('revision')->default(fn (): int => (int) $this->getRecord()->volume_revision),
                    TextInput::make('volume')->label('Итоговый объём, м³')->required()->numeric()->minValue(0.01)->maxValue(100000)
                        ->default(fn () => $this->getRecord()->corrected_volume_m3 ?? $this->getRecord()->reportedVolumeM3())
                        ->live(debounce: 400)
                        ->helperText(function (Get $get): string {
                            $work = app(PickupVolumeCorrectionService::class)->linkedWork($this->getRecord());
                            $volume = (float) str_replace(',', '.', (string) $get('volume'));
                            $previous = (float) ($this->getRecord()->corrected_volume_m3 ?? $this->getRecord()->reportedVolumeM3());
                            if ($this->getRecord()->report_type === 'bunker') {
                                return 'Изменение: '.number_format($volume - $previous, 2, ',', ' ').' м³. Стоимость сохраняется: '.number_format((float) $work?->revenue, 2, ',', ' ').' ₽.';
                            }
                            return 'Изменение: '.number_format($volume - $previous, 2, ',', ' ').' м³. Ожидаемая сумма: '.number_format($volume * (float) $work?->tariff, 2, ',', ' ').' ₽. Точный расчёт — по сохранённому тарифу строки таблицы.';
                        }),
                    Textarea::make('reason')->label('Причина корректировки')->required()->maxLength(2000),
                ])
                ->modalSubmitActionLabel('Подтвердить корректировку')
                ->action(function (array $data): void {
                    abort_unless($this->canCorrectVolume(), 403);
                    app(PickupVolumeCorrectionService::class)->correct($this->getRecord(), Filament::auth()->user(),
                        (string) $data['volume'], $data['reason'], (int) $data['revision'], isset($data['invoice_id']) ? (int) $data['invoice_id'] : null);
                    $this->getRecord()->refresh();
                    Notification::make()->title('Корректировка ожидает доставки в таблицу')->warning()->send();
                }),
            WorkCounterpartyActions::change(fn () => app(PickupVolumeCorrectionService::class)->linkedWork($this->getRecord()), fn () => $this->getRecord()),
            WorkCounterpartyActions::history(fn () => app(PickupVolumeCorrectionService::class)->linkedWork($this->getRecord())),
            Action::make('resolveInvoiceReview')
                ->label('Отметить сверку счёта выполненной')
                ->visible(fn (): bool => $this->canManageCorrections() && ($this->getRecord()->work?->invoice_review_required ?? false))
                ->schema([Hidden::make('signature')->default(fn () => $this->getRecord()->work?->invoice_review_signature),
                    Textarea::make('resolution')->label('Что сверено и исправлено')->required()->maxLength(2000)])
                ->action(function (array $data): void {
                    abort_unless($this->canManageCorrections(), 403);
                    app(PickupVolumeCorrectionService::class)->resolve($this->getRecord(), Filament::auth()->user(), $data['resolution'], $data['signature'] ?? null);
                    $this->getRecord()->refresh();
                    Notification::make()->title('Сверка отмечена выполненной')->success()->send();
                }),
            Action::make('attachWaybills')
                ->label('Добавить талоны')
                ->visible(fn (): bool => Filament::auth()->user() instanceof User
                    && Filament::auth()->user()->canWriteAdminPanel())
                ->schema([
                    FileUpload::make('waybills')
                        ->label('Подписанные талоны')
                        ->multiple()
                        ->maxFiles(5)
                        ->maxSize(10240)
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(Filament::auth()->user() instanceof User
                        && Filament::auth()->user()->canWriteAdminPanel(), 403);
                    app(BunkerPickupWaybillService::class)->attach($this->getRecord(), $data['waybills']);
                    $this->getRecord()->refresh();
                    Notification::make()->title('Талоны добавлены к отчёту')->success()->send();
                }),
        ];
    }
}
