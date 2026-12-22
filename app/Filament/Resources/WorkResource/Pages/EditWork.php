<?php

namespace App\Filament\Resources\WorkResource\Pages;

use App\Filament\Resources\Concerns\RedirectsToResourceList;
use App\Filament\Resources\WorkResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use App\Filament\Support\WorkCounterpartyActions;

class EditWork extends EditRecord
{
    use RedirectsToResourceList;

    protected static string $resource = WorkResource::class;

    protected function getHeaderActions(): array
    {
        return [
            WorkCounterpartyActions::change(fn () => $this->getRecord()->refresh()),
            WorkCounterpartyActions::history(fn () => $this->getRecord()),
            WorkCounterpartyActions::review(fn () => $this->getRecord()->refresh()),
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // A disabled input is not a security boundary: do not accept forged form values.
        unset($data['counterparty_name']);
        return $data;
    }
}
