<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\AuthorizesAdminWrites;
use App\Filament\Resources\Concerns\PreservesNavigationSearch;
use App\Filament\Resources\CounterpartyResource\Pages\CreateCounterparty;
use App\Filament\Resources\CounterpartyResource\Pages\EditCounterparty;
use App\Filament\Resources\CounterpartyResource\Pages\ListCounterparties;
use App\Models\Counterparty;
use App\Models\CounterpartyUser;
use App\Rules\EmailList;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use Throwable;
use UnitEnum;

class CounterpartyResource extends Resource
{
    use AuthorizesAdminWrites;
    use PreservesNavigationSearch;

    protected static ?string $model = Counterparty::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $navigationLabel = 'Контрагенты';

    protected static ?string $modelLabel = 'Контрагент';

    protected static ?string $pluralModelLabel = 'Контрагенты';

    protected static string|UnitEnum|null $navigationGroup = 'Клиенты';

    protected static array $hasColumnCache = [];

    private const OPERATION_TYPE_CONTAINER_PICKUP = 'container_pickup';

    private const OPERATION_TYPE_TRIP_REMOVAL = 'trip_removal';

    public static function form(Schema $schema): Schema
    {
        $components = [
            TextInput::make('short_name')
                ->label('Краткое название')
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true),
            TextInput::make('name')
                ->label('Полное название')
                ->required()
                ->maxLength(255),
        ];

        if (static::hasColumn('inn')) {
            $components[] = TextInput::make('inn')
                ->label('ИНН')
                ->maxLength(12);
        }

        if (static::hasColumn('kpp')) {
            $components[] = TextInput::make('kpp')
                ->label('КПП')
                ->maxLength(9);
        }

        if (static::hasColumn('email')) {
            $components[] = TextInput::make('email')
                ->label('Email')
                ->rule(new EmailList)
                ->maxLength(255);
        }

        if (static::hasColumn('email_accountant')) {
            $components[] = TextInput::make('email_accountant')
                ->label('Email бухгалтера')
                ->rule(new EmailList)
                ->maxLength(255);
        }

        if (static::hasColumn('phone')) {
            $components[] = TextInput::make('phone')
                ->label('Телефон')
                ->tel()
                ->maxLength(20);
        }

        if (static::hasColumn('note')) {
            $components[] = TextInput::make('note')
                ->label('Примечание')
                ->maxLength(255);
        }

        if (static::hasColumn('contract')) {
            $components[] = TextInput::make('contract')
                ->label('Договор')
                ->maxLength(255);
        }

        if (static::hasColumn('bitrix_company_id')) {
            $components[] = TextInput::make('bitrix_company_id')
                ->label('ID компании в Bitrix24')
                ->numeric()
                ->rule('integer');
        }

        if (static::hasColumn('invoice_schedule')) {
            $components[] = TextInput::make('invoice_schedule')
                ->label('График счетов')
                ->maxLength(255);
        }

        if (static::hasColumn('operation_type')) {
            $components[] = Select::make('operation_type')
                ->label('Тип операции')
                ->options(static::operationTypeOptions())
                ->default(self::OPERATION_TYPE_CONTAINER_PICKUP)
                ->afterStateHydrated(function (Select $component, ?string $state): void {
                    $component->state(static::normalizeOperationType($state));
                })
                ->dehydrateStateUsing(fn (?string $state): string => static::normalizeOperationType($state))
                ->rule('in:'.implode(',', array_keys(static::operationTypeOptions())))
                ->required();
        }

        if (static::hasColumn('requires_container_waybill')) {
            $components[] = Toggle::make('requires_container_waybill')
                ->label('Требовать подписанный талон при вывозе бункеров')
                ->default(false);
        }

        if (static::hasColumn('status')) {
            $components[] = TextInput::make('status')
                ->label('Статус')
                ->default('active')
                ->required()
                ->maxLength(64);
        }

        return $schema->components($components);
    }

    public static function table(Table $table): Table
    {
        $columns = [
            TextColumn::make('id')
                ->label('ID')
                ->sortable(),
            TextColumn::make('short_name')
                ->label('Краткое название')
                ->searchable()
                ->sortable(),
            TextColumn::make('name')
                ->label('Полное название')
                ->searchable()
                ->sortable(),
        ];

        if (static::hasColumn('inn')) {
            $columns[] = TextColumn::make('inn')
                ->label('ИНН')
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true);
        }

        if (static::hasColumn('kpp')) {
            $columns[] = TextColumn::make('kpp')
                ->label('КПП')
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true);
        }

        if (static::hasColumn('email')) {
            $columns[] = TextColumn::make('email')
                ->label('Email')
                ->searchable()
                ->copyable()
                ->toggleable();
        }

        if (static::hasColumn('email_accountant')) {
            $columns[] = TextColumn::make('email_accountant')
                ->label('Email бухгалтера')
                ->searchable()
                ->copyable()
                ->toggleable(isToggledHiddenByDefault: true);
        }

        if (static::hasColumn('phone')) {
            $columns[] = TextColumn::make('phone')
                ->label('Телефон')
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true);
        }

        if (static::hasColumn('note')) {
            $columns[] = TextColumn::make('note')
                ->label('Примечание')
                ->searchable()
                ->limit(40)
                ->toggleable(isToggledHiddenByDefault: true);
        }

        if (static::hasColumn('contract')) {
            $columns[] = TextColumn::make('contract')
                ->label('Договор')
                ->searchable()
                ->limit(40)
                ->toggleable();
        }

        if (static::hasColumn('bitrix_company_id')) {
            $columns[] = TextColumn::make('bitrix_company_id')
                ->label('Bitrix24 ID')
                ->color(
                    fn (Counterparty $record): string => static::buildBitrixCompanyUrl($record->bitrix_company_id) ? 'primary' : 'gray'
                )
                ->icon(
                    fn (Counterparty $record): ?string => static::buildBitrixCompanyUrl($record->bitrix_company_id)
                        ? 'heroicon-m-arrow-top-right-on-square'
                        : null
                )
                ->iconPosition('after')
                ->url(
                    fn (Counterparty $record): ?string => static::buildBitrixCompanyUrl($record->bitrix_company_id),
                    shouldOpenInNewTab: true,
                )
                ->sortable()
                ->toggleable();
        }

        if (static::hasColumn('invoice_schedule')) {
            $columns[] = TextColumn::make('invoice_schedule')
                ->label('График счетов')
                ->searchable()
                ->toggleable();
        }

        if (static::hasColumn('operation_type')) {
            $columns[] = TextColumn::make('operation_type')
                ->label('Тип операции')
                ->formatStateUsing(fn (?string $state): string => static::operationTypeLabel($state))
                ->searchable()
                ->toggleable();
        }

        if (static::hasColumn('requires_container_waybill')) {
            $columns[] = TextColumn::make('requires_container_waybill')
                ->label('Талон')
                ->formatStateUsing(fn (bool $state): string => $state ? 'Обязателен' : 'Не требуется')
                ->badge()
                ->color(fn (bool $state): string => $state ? 'warning' : 'gray')
                ->toggleable();
        }

        if (static::hasColumn('status')) {
            $columns[] = TextColumn::make('status')
                ->label('Статус')
                ->badge()
                ->color(fn (?string $state): string => $state === 'active' ? 'success' : 'gray')
                ->sortable();
        }

        $filters = [];

        if (static::hasColumn('status')) {
            $filters[] = SelectFilter::make('status')
                ->label('Статус')
                ->options([
                    'active' => 'active',
                    'inactive' => 'inactive',
                ]);
        }

        if (static::hasColumn('operation_type')) {
            $filters[] = SelectFilter::make('operation_type')
                ->label('Тип операции')
                ->options(static::operationTypeOptions())
                ->query(fn (Builder $query, array $data): Builder => static::applyOperationTypeFilter($query, $data['value'] ?? null));
        }

        $recordActions = [];
        $toolbarActions = [];

        if (static::hasAdminWriteAccess()) {
            $recordActions = [
                EditAction::make(),
                DeleteAction::make(),
            ];

            $toolbarActions = [
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ];
        }

        return $table
            ->defaultSort('short_name')
            ->columns($columns)
            ->filters($filters)
            ->recordActions($recordActions)
            ->toolbarActions($toolbarActions);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCounterparties::route('/'),
            'create' => CreateCounterparty::route('/create'),
            'edit' => EditCounterparty::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        return ! static::isCounterpartyAuthenticated() && parent::canAccess();
    }

    public static function canCreate(): bool
    {
        return static::hasAdminWriteAccess()
            && ! static::isCounterpartyAuthenticated()
            && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return static::hasAdminWriteAccess()
            && ! static::isCounterpartyAuthenticated()
            && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return static::hasAdminWriteAccess()
            && ! static::isCounterpartyAuthenticated()
            && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return static::hasAdminWriteAccess()
            && ! static::isCounterpartyAuthenticated()
            && parent::canDeleteAny();
    }

    protected static function hasColumn(string $column): bool
    {
        if (array_key_exists($column, static::$hasColumnCache)) {
            return static::$hasColumnCache[$column];
        }

        try {
            static::$hasColumnCache[$column] = SchemaFacade::hasColumn('counterparties', $column);
        } catch (Throwable) {
            static::$hasColumnCache[$column] = false;
        }

        return static::$hasColumnCache[$column];
    }

    protected static function operationTypeOptions(): array
    {
        return [
            self::OPERATION_TYPE_CONTAINER_PICKUP => self::OPERATION_TYPE_CONTAINER_PICKUP,
            self::OPERATION_TYPE_TRIP_REMOVAL => self::OPERATION_TYPE_TRIP_REMOVAL,
            'hourly_work' => 'Почасовая работа',
        ];
    }

    protected static function normalizeOperationType(?string $operationType): string
    {
        $operationType = trim((string) $operationType);

        return $operationType === '' ? self::OPERATION_TYPE_CONTAINER_PICKUP : $operationType;
    }

    protected static function operationTypeLabel(?string $operationType): string
    {
        $operationType = static::normalizeOperationType($operationType);

        return static::operationTypeOptions()[$operationType] ?? $operationType;
    }

    protected static function applyOperationTypeFilter(Builder $query, ?string $operationType): Builder
    {
        $operationType = trim((string) $operationType);

        if ($operationType === '') {
            return $query;
        }

        if ($operationType === self::OPERATION_TYPE_CONTAINER_PICKUP) {
            return $query->where(function (Builder $query): void {
                $query
                    ->where('operation_type', self::OPERATION_TYPE_CONTAINER_PICKUP)
                    ->orWhereNull('operation_type')
                    ->orWhere('operation_type', '');
            });
        }

        return $query->where('operation_type', $operationType);
    }

    protected static function buildBitrixCompanyUrl(?int $companyId): ?string
    {
        if (! $companyId) {
            return null;
        }

        $baseUrl = static::bitrixBaseUrl();

        if ($baseUrl === '') {
            return null;
        }

        return sprintf('%s/crm/company/details/%d/', $baseUrl, $companyId);
    }

    protected static function bitrixBaseUrl(): string
    {
        return rtrim(trim((string) config('services.bitrix24.base_url', '')), '/');
    }

    protected static function isCounterpartyAuthenticated(): bool
    {
        return Filament::auth()->user() instanceof CounterpartyUser;
    }
}
