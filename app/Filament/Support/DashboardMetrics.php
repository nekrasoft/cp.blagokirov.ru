<?php

namespace App\Filament\Support;

use App\Models\Bunker;
use App\Models\BunkerFillRequest;
use App\Models\CounterpartyUser;
use App\Models\Invoice;
use App\Models\Work;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use Throwable;

final class DashboardMetrics
{
    public const STALE_BUNKER_PICKUP_DAYS = 14;
    public const DAILY_PROFIT_CLOSED_DELAY_DAYS = 1;

    private const DAILY_PROFIT_PAST_MONTH_MIN_WORK_DAYS = 25;
    private const PROFIT_FUEL_EXPENSE_CODE = '183';
    private const PROFIT_LANDFILL_EXPENSE_CODE = '185';

    private const DRIVER_WORK_TIME_MACHINE_COUNT = 2;

    private const BUNKER_FILL_BUCKET_LABELS = ['0-49%', '50-69%', '70-99%', '100%'];

    private const BUNKER_FILL_BUCKET_CHART_COLORS = [
        '#12b76a',
        '#0ba5ec',
        '#f79009',
        '#f04438',
    ];

    private const BUNKER_FILL_BUCKET_BADGE_COLORS = [
        'success',
        'info',
        'warning',
        'danger',
    ];

    private const MONTH_NAMES = [
        1 => 'январь',
        2 => 'февраль',
        3 => 'март',
        4 => 'апрель',
        5 => 'май',
        6 => 'июнь',
        7 => 'июль',
        8 => 'август',
        9 => 'сентябрь',
        10 => 'октябрь',
        11 => 'ноябрь',
        12 => 'декабрь',
    ];

    /** @var array<string, bool> */
    private static array $tableCache = [];

    /** @var array<string, bool> */
    private static array $columnCache = [];

    public static function hasTable(string $table): bool
    {
        if (array_key_exists($table, self::$tableCache)) {
            return self::$tableCache[$table];
        }

        try {
            return self::$tableCache[$table] = SchemaFacade::hasTable($table);
        } catch (Throwable) {
            return self::$tableCache[$table] = false;
        }
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";

        if (array_key_exists($key, self::$columnCache)) {
            return self::$columnCache[$key];
        }

        try {
            return self::$columnCache[$key] = SchemaFacade::hasColumn($table, $column);
        } catch (Throwable) {
            return self::$columnCache[$key] = false;
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    public static function hasColumns(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (! self::hasColumn($table, $column)) {
                return false;
            }
        }

        return true;
    }

    public static function currentCounterpartyUser(): ?CounterpartyUser
    {
        $user = Filament::auth()->user();

        return $user instanceof CounterpartyUser ? $user : null;
    }

    public static function currentCounterpartyId(): ?int
    {
        $counterpartyUser = self::currentCounterpartyUser();
        $counterpartyId = (int) ($counterpartyUser?->counterparty_id ?? 0);

        return $counterpartyId > 0 ? $counterpartyId : null;
    }

    public static function bunkersQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        if (! self::hasTable('bunkers')) {
            return null;
        }

        $query = Bunker::query();
        $counterpartyUser ??= self::currentCounterpartyUser();

        if (! $counterpartyUser) {
            return $query;
        }

        if (! self::hasColumn('bunkers', 'counterparty_id')) {
            return $query->whereRaw('1 = 0');
        }

        $counterpartyId = (int) $counterpartyUser->counterparty_id;

        if ($counterpartyId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('counterparty_id', $counterpartyId);

        return self::applyDistrictScopeToBunkersQuery($query, $counterpartyUser);
    }

    public static function fillRequestsQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        if (! self::hasTable('bunker_fill_requests')) {
            return null;
        }

        $query = BunkerFillRequest::query();
        $counterpartyUser ??= self::currentCounterpartyUser();

        if (! $counterpartyUser) {
            return $query;
        }

        if (! self::hasColumn('bunker_fill_requests', 'counterparty_id')) {
            return $query->whereRaw('1 = 0');
        }

        $counterpartyId = (int) $counterpartyUser->counterparty_id;

        if ($counterpartyId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('counterparty_id', $counterpartyId);

        return self::applyDistrictScopeToFillRequestsQuery($query, $counterpartyUser);
    }

    public static function staleBunkersQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        $query = self::bunkersQuery($counterpartyUser);

        if (! $query || ! self::canBuildStaleBunkersReport()) {
            return $query?->whereRaw('1 = 0');
        }

        return self::applyStaleBunkerPickupScope($query);
    }

    public static function canBuildStaleBunkersReport(): bool
    {
        return self::hasColumn('bunkers', 'id')
            && self::hasColumns('bunker_fill_requests', ['bunker_id', 'executed_at']);
    }

    public static function applyStaleBunkerPickupScope(Builder $query): Builder
    {
        $cutoff = CarbonImmutable::now()
            ->subDays(self::STALE_BUNKER_PICKUP_DAYS)
            ->toDateTimeString();

        return $query->whereNotExists(function ($subquery) use ($cutoff): void {
            $subquery
                ->selectRaw('1')
                ->from('bunker_fill_requests')
                ->whereColumn('bunker_fill_requests.bunker_id', 'bunkers.id')
                ->where('bunker_fill_requests.executed_at', '>=', $cutoff);
        });
    }

    public static function invoicesQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        if (! self::hasTable('invoices')) {
            return null;
        }

        $query = Invoice::query();
        $counterpartyUser ??= self::currentCounterpartyUser();

        if (! $counterpartyUser) {
            return $query;
        }

        if (! self::hasColumn('invoices', 'counterparty_id')) {
            return $query->whereRaw('1 = 0');
        }

        $counterpartyId = (int) $counterpartyUser->counterparty_id;

        if ($counterpartyId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('counterparty_id', $counterpartyId);
    }

    public static function worksQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        if (! self::hasTable('works')) {
            return null;
        }

        $query = Work::query();
        $counterpartyUser ??= self::currentCounterpartyUser();

        if (! $counterpartyUser) {
            return $query;
        }

        $counterpartyId = (int) $counterpartyUser->counterparty_id;

        if ($counterpartyId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        $hasInvoiceScope = self::hasColumns('works', ['invoice_id'])
            && self::hasTable('invoices')
            && self::hasColumn('invoices', 'counterparty_id');
        $counterpartyNames = self::counterpartyNames($counterpartyUser);
        $hasNameScope = self::hasColumn('works', 'counterparty_name') && ($counterpartyNames !== []);

        if (! $hasInvoiceScope && ! $hasNameScope) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function (Builder $scopeQuery) use ($hasInvoiceScope, $hasNameScope, $counterpartyId, $counterpartyNames): void {
            if ($hasInvoiceScope) {
                $scopeQuery->whereHas('invoice', fn (Builder $invoiceQuery): Builder => $invoiceQuery->where('counterparty_id', $counterpartyId));
            }

            if ($hasNameScope) {
                $nameScope = function (Builder $nameQuery) use ($counterpartyNames): void {
                    if (self::hasColumn('works', 'invoice_id')) {
                        $nameQuery->whereNull('invoice_id');
                    }

                    $nameQuery->whereIn('counterparty_name', $counterpartyNames);
                };

                if ($hasInvoiceScope) {
                    $scopeQuery->orWhere($nameScope);
                } else {
                    $scopeQuery->where($nameScope);
                }
            }
        });

        return self::applyDistrictScopeToWorksQuery($query, $counterpartyUser);
    }

    public static function applyDistrictScopeToBunkersQuery(Builder $query, CounterpartyUser $counterpartyUser): Builder
    {
        return self::applyDirectDistrictScope($query, 'bunkers', $counterpartyUser);
    }

    public static function applyDistrictScopeToFillRequestsQuery(Builder $query, CounterpartyUser $counterpartyUser): Builder
    {
        return self::applyDirectDistrictScope($query, 'bunker_fill_requests', $counterpartyUser);
    }

    public static function applyDistrictScopeToWorksQuery(Builder $query, CounterpartyUser $counterpartyUser): Builder
    {
        $districts = self::districtScopeValues($counterpartyUser);

        if ($districts === []) {
            return $query;
        }

        if (! self::hasColumn('works', 'note')) {
            return $query->whereRaw('1 = 0');
        }

        return self::applyStringContainsScope($query, 'works.note', $districts);
    }

    public static function safeCount(?Builder $query): int
    {
        if (! $query) {
            return 0;
        }

        try {
            return (int) $query->count();
        } catch (Throwable) {
            return 0;
        }
    }

    public static function safeSum(?Builder $query, string $column): float
    {
        if (! $query) {
            return 0.0;
        }

        try {
            return (float) $query->sum($column);
        } catch (Throwable) {
            return 0.0;
        }
    }

    public static function unpaidInvoicesQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        $query = self::invoicesQuery($counterpartyUser);

        if (! $query || ! self::hasColumn('invoices', 'status')) {
            return $query;
        }

        return $query->where(function (Builder $statusQuery): void {
            $statusQuery
                ->whereIn('status', ['issued', 'pending'])
                ->orWhereNull('status');
        });
    }

    public static function canBuildUnpaidInvoiceDebtorsReport(): bool
    {
        return self::hasColumns('invoices', ['counterparty_id', 'status'])
            && (
                self::hasColumns('invoice_items', ['invoice_id', 'price', 'amount'])
                || self::hasColumn('invoices', 'paid_amount')
            );
    }

    public static function unpaidInvoiceDebtorsQuery(): ?Builder
    {
        if (! self::canBuildUnpaidInvoiceDebtorsReport()) {
            return null;
        }

        $query = Invoice::query()
            ->selectRaw('COALESCE(invoices.counterparty_id, 0) as id')
            ->addSelect('invoices.counterparty_id')
            ->selectRaw('COUNT(*) as unpaid_invoices_count')
            ->groupBy('invoices.counterparty_id');

        if (self::hasColumns('invoice_items', ['invoice_id', 'price', 'amount'])) {
            $invoiceTotals = DB::table('invoice_items')
                ->select('invoice_id')
                ->selectRaw('COALESCE(SUM(price * amount), 0) as invoice_total')
                ->groupBy('invoice_id');

            $query
                ->leftJoinSub($invoiceTotals, 'invoice_totals', function ($join): void {
                    $join->on('invoice_totals.invoice_id', '=', 'invoices.id');
                })
                ->selectRaw('COALESCE(SUM(invoice_totals.invoice_total), 0) as unpaid_total');
        } else {
            $query->selectRaw('COALESCE(SUM(invoices.paid_amount), 0) as unpaid_total');
        }

        if (self::hasColumn('invoices', 'due_date')) {
            $query
                ->selectRaw(
                    'SUM(CASE WHEN invoices.due_date IS NOT NULL AND invoices.due_date < ? THEN 1 ELSE 0 END) as overdue_invoices_count',
                    [now()->toDateString()],
                )
                ->selectRaw('MIN(invoices.due_date) as oldest_due_date');
        } else {
            $query
                ->selectRaw('0 as overdue_invoices_count')
                ->selectRaw('NULL as oldest_due_date');
        }

        self::applyUnpaidInvoiceStatusScope($query);

        if (self::hasTable('counterparties')) {
            $query->with('counterparty');
        }

        return $query;
    }

    public static function unbilledWorksQuery(?CounterpartyUser $counterpartyUser = null): ?Builder
    {
        $query = self::worksQuery($counterpartyUser);

        if (! $query || ! self::hasColumn('works', 'invoice_id')) {
            return $query?->whereRaw('1 = 0');
        }

        return $query->whereNull('invoice_id');
    }

    public static function unpaidWorksRevenue(?CounterpartyUser $counterpartyUser = null): float
    {
        if (! self::hasColumns('works', ['invoice_id', 'revenue']) || ! self::hasColumn('invoices', 'status')) {
            return 0.0;
        }

        $query = self::worksQuery($counterpartyUser);

        if (! $query) {
            return 0.0;
        }

        $query->whereHas('invoice', function (Builder $invoiceQuery): void {
            $invoiceQuery
                ->whereIn('status', ['issued', 'pending'])
                ->orWhereNull('status');
        });

        return self::safeSum($query, 'revenue');
    }

    public static function applyUnpaidInvoiceStatusScope(Builder $query): Builder
    {
        return $query->where(function (Builder $statusQuery): void {
            $statusQuery
                ->whereIn('invoices.status', ['issued', 'pending'])
                ->orWhereNull('invoices.status');
        });
    }

    /**
     * @return array{labels: array<int, string>, data: array<int, int>}
     */
    public static function fillRequestsTrend(int $days = 14, ?CounterpartyUser $counterpartyUser = null): array
    {
        return self::dateCountTrend(
            query: self::fillRequestsQuery($counterpartyUser),
            table: 'bunker_fill_requests',
            column: 'filled_at',
            days: $days,
        );
    }

    public static function fillRequestsAveragePerWorkDay(int $days = 7, ?CounterpartyUser $counterpartyUser = null): float
    {
        $start = CarbonImmutable::now()->startOfDay()->subDays($days - 1);
        $end = CarbonImmutable::now()->endOfDay();
        $workDates = self::workDatesBetween($start, $end);

        if ($workDates === [] || ! self::hasColumn('bunker_fill_requests', 'filled_at')) {
            return 0.0;
        }

        $count = self::safeCount(
            self::fillRequestsQuery($counterpartyUser)?->where(function (Builder $dateQuery) use ($workDates): void {
                foreach ($workDates as $workDate) {
                    $date = CarbonImmutable::parse($workDate);

                    $dateQuery->orWhereBetween('filled_at', [
                        $date->startOfDay()->toDateTimeString(),
                        $date->endOfDay()->toDateTimeString(),
                    ]);
                }
            }),
        );

        return $count / count($workDates);
    }

    /**
     * @return array{average_hours_per_machine: float, work_days: int, total_minutes: int}
     */
    public static function driverWorkTimeMachineLoadForCurrentMonth(): array
    {
        if (! self::canBuildDriverWorkTimeLoad()) {
            return [
                'average_hours_per_machine' => 0.0,
                'work_days' => 0,
                'total_minutes' => 0,
            ];
        }

        $start = CarbonImmutable::now()->startOfMonth();
        $end = CarbonImmutable::now()->endOfDay();
        $workDates = self::workDatesBetween($start, $end);
        $totalMinutes = self::driverWorkTimeTotalMinutes($start, $end);
        $workDays = count($workDates);

        return [
            'average_hours_per_machine' => $workDays > 0
                ? ($totalMinutes / 60) / $workDays / self::DRIVER_WORK_TIME_MACHINE_COUNT
                : 0.0,
            'work_days' => $workDays,
            'total_minutes' => $totalMinutes,
        ];
    }

    /**
     * @return array{labels: array<int, string>, data: array<int, float>}
     */
    public static function driverWorkTimeMachineLoadTrend(int $days = 7): array
    {
        $labels = [];
        $buckets = [];
        $start = CarbonImmutable::now()->startOfDay()->subDays($days - 1);
        $end = CarbonImmutable::now()->endOfDay();

        for ($i = 0; $i < $days; $i++) {
            $date = $start->addDays($i);
            $key = $date->toDateString();
            $labels[] = $date->format('d.m');
            $buckets[$key] = 0.0;
        }

        if (! self::canBuildDriverWorkTimeLoad()) {
            return ['labels' => $labels, 'data' => array_values($buckets)];
        }

        try {
            DB::table('driver_work_time')
                ->select('work_date')
                ->selectRaw('COALESCE(SUM(duration_minutes), 0) as total_minutes')
                ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
                ->groupBy('work_date')
                ->get()
                ->each(function ($row) use (&$buckets): void {
                    $key = CarbonImmutable::parse($row->work_date)->toDateString();

                    if (array_key_exists($key, $buckets)) {
                        $buckets[$key] = ((float) $row->total_minutes / 60) / self::DRIVER_WORK_TIME_MACHINE_COUNT;
                    }
                });
        } catch (Throwable) {
            //
        }

        return ['labels' => $labels, 'data' => array_values($buckets)];
    }

    /**
     * @return array{labels: array<int, string>, data: array<int, float>}
     */
    public static function revenueByMonth(int $months = 6, ?CounterpartyUser $counterpartyUser = null): array
    {
        $labels = [];
        $buckets = [];
        $start = CarbonImmutable::now()->startOfMonth()->subMonths($months - 1);
        $end = CarbonImmutable::now()->endOfMonth();

        for ($i = 0; $i < $months; $i++) {
            $date = $start->addMonths($i);
            $key = $date->format('Y-m');
            $labels[] = $date->format('m.Y');
            $buckets[$key] = 0.0;
        }

        if (! self::hasColumns('works', ['date', 'revenue'])) {
            return ['labels' => $labels, 'data' => array_values($buckets)];
        }

        $query = self::worksQuery($counterpartyUser);

        if (! $query) {
            return ['labels' => $labels, 'data' => array_values($buckets)];
        }

        try {
            $query
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->get(['date', 'revenue'])
                ->each(function (Work $work) use (&$buckets): void {
                    $date = $work->date;

                    if (! $date) {
                        return;
                    }

                    $key = CarbonImmutable::parse($date)->format('Y-m');

                    if (array_key_exists($key, $buckets)) {
                        $buckets[$key] += (float) $work->revenue;
                    }
                });
        } catch (Throwable) {
            //
        }

        return ['labels' => $labels, 'data' => array_values($buckets)];
    }

    public static function canBuildDailyProfit(): bool
    {
        return self::hasColumns('works', ['date', 'revenue'])
            && self::hasColumns('daily_expense_allocations', ['expense_date', 'expense_code', 'amount']);
    }

    /**
     * @return array{
     *     labels: array<int, string>,
     *     revenue: array<int, float>,
     *     fuel_expense: array<int, float>,
     *     landfill_expense: array<int, float>,
     *     total_expense: array<int, float>,
     *     profit: array<int, float>,
     *     rows: array<int, array{date: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float}>
     * }
     */
    public static function dailyProfitByDay(int $days = 14): array
    {
        $days = max(1, min($days, 90));
        $end = CarbonImmutable::now()->subDays(self::DAILY_PROFIT_CLOSED_DELAY_DAYS)->startOfDay();
        $start = $end->subDays($days - 1);

        return self::dailyProfitReport($start, $end, 'day');
    }

    /**
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     group_by: string,
     *     labels: array<int, string>,
     *     revenue: array<int, float>,
     *     fuel_expense: array<int, float>,
     *     landfill_expense: array<int, float>,
     *     total_expense: array<int, float>,
     *     profit: array<int, float>,
     *     rows: array<int, array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, revenue_formatted: string, fuel_expense_formatted: string, landfill_expense_formatted: string, total_expense_formatted: string, profit_formatted: string}>,
     *     totals: array{label: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, revenue_formatted: string, fuel_expense_formatted: string, landfill_expense_formatted: string, total_expense_formatted: string, profit_formatted: string},
     *     has_data: bool
     * }
     */
    public static function dailyProfitReport(
        CarbonInterface|string|null $dateFrom = null,
        CarbonInterface|string|null $dateTo = null,
        string $groupBy = 'day',
    ): array {
        $groupBy = $groupBy === 'month' ? 'month' : 'day';
        [$start, $end] = self::dailyProfitPeriod($dateFrom, $dateTo);
        $buckets = [];

        self::fillDailyProfitBuckets($buckets, $start, $end, $groupBy);

        if (! self::canBuildDailyProfit()) {
            return self::formatDailyProfitReport($buckets, $start, $end, $groupBy);
        }

        try {
            DB::table('works')
                ->select('date')
                ->selectRaw('SUM(revenue) as total')
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->groupBy('date')
                ->get()
                ->each(function ($row) use (&$buckets): void {
                    $key = CarbonImmutable::parse($row->date)->toDateString();

                    self::addDailyProfitBucketValue($buckets, $key, 'revenue', (float) $row->total);
                });

            DB::table('daily_expense_allocations')
                ->select('expense_date', 'expense_code')
                ->selectRaw('SUM(amount) as total')
                ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
                ->whereIn('expense_code', [self::PROFIT_FUEL_EXPENSE_CODE, self::PROFIT_LANDFILL_EXPENSE_CODE])
                ->groupBy('expense_date', 'expense_code')
                ->get()
                ->each(function ($row) use (&$buckets): void {
                    $key = CarbonImmutable::parse($row->expense_date)->toDateString();
                    $column = $row->expense_code === self::PROFIT_FUEL_EXPENSE_CODE
                        ? 'fuel_expense'
                        : 'landfill_expense';

                    self::addDailyProfitBucketValue($buckets, $key, $column, (float) $row->total);
                });
        } catch (Throwable) {
            //
        }

        foreach ($buckets as &$bucket) {
            $bucket['total_expense'] = $bucket['fuel_expense'] + $bucket['landfill_expense'];
            $bucket['profit'] = $bucket['revenue'] - $bucket['total_expense'];
        }
        unset($bucket);

        if ($groupBy === 'month') {
            self::addDailyProfitWorkDays($buckets, $start, $end);
        }

        return self::formatDailyProfitReport($buckets, $start, $end, $groupBy);
    }

    public static function canBuildMonthlyWorkSummary(): bool
    {
        return self::hasTable('works')
            && self::hasColumn('works', 'date')
            && (self::hasColumn('works', 'structure') || self::hasColumn('works', 'operation'));
    }

    /**
     * @return array{
     *     month: CarbonImmutable,
     *     month_key: string,
     *     month_label: string,
     *     month_label_upper: string,
     *     rows: array<int, array{
     *         key: string,
     *         name: string,
     *         quantity: float,
     *         volume: float,
     *         revenue: float,
     *         received: float,
     *         quantity_formatted: string,
     *         volume_formatted: string,
     *         revenue_formatted: string,
     *         received_formatted: string
     *     }>,
     *     totals: array{
     *         name: string,
     *         quantity: float,
     *         volume: float,
     *         revenue: float,
     *         received: float,
     *         quantity_formatted: string,
     *         volume_formatted: string,
     *         revenue_formatted: string,
     *         received_formatted: string
     *     },
     *     has_data: bool
     * }
     */
    public static function monthlyWorkSummary(CarbonInterface|string|null $month = null, ?CounterpartyUser $counterpartyUser = null): array
    {
        $month = self::monthlyWorkSummaryMonth($month);
        return [
            'month' => $month,
            'month_key' => $month->format('Y-m'),
            'month_label' => self::monthName($month).' '.$month->format('Y'),
            'month_label_upper' => self::monthName($month, uppercase: true),
            'period_label' => self::monthName($month).' '.$month->format('Y'),
            ...self::workSummaryBetween($month->startOfMonth(), $month->endOfMonth(),
                'ИТОГО ЗА '.self::monthName($month, uppercase: true), $counterpartyUser),
        ];
    }

    public static function yearlyWorkSummary(?string $year = null, ?CounterpartyUser $counterpartyUser = null): array
    {
        $year = is_string($year) && preg_match('/^\d{4}$/D', $year) && (int) $year >= 1900 && (int) $year <= 9998
            ? (int) $year : CarbonImmutable::now()->year;
        $start = CarbonImmutable::create($year, 1, 1)->startOfDay();
        return [
            'year' => $year,
            'period_label' => $year.' год',
            ...self::workSummaryBetween($start, $start->endOfYear(), 'ИТОГО ЗА '.$year.' ГОД', $counterpartyUser),
        ];
    }

    public static function yearlyWorkSummaryYearOptions(?CounterpartyUser $counterpartyUser = null): array
    {
        $current = CarbonImmutable::now()->year;
        $first = self::firstMonthlyWorkSummaryMonth($counterpartyUser)?->year ?? $current;
        $years = range($current, min($first, $current));
        return array_combine($years, array_map(strval(...), $years));
    }

    private static function workSummaryBetween(CarbonImmutable $start, CarbonImmutable $end, string $totalLabel, ?CounterpartyUser $counterpartyUser): array
    {
        $rows = [];

        if (self::canBuildMonthlyWorkSummary()) {
            self::addMonthlySummaryWorks($rows, $start, $end, $counterpartyUser);
            self::addMonthlySummaryReceipts($rows, $start, $end, $counterpartyUser);
        }

        uasort($rows, self::sortMonthlySummaryRows(...));

        $rows = array_values(array_map(self::formatMonthlySummaryRow(...), $rows));
        $totals = self::formatMonthlySummaryRow([
            'key' => 'total',
            'name' => $totalLabel,
            'quantity' => array_sum(array_column($rows, 'quantity')),
            'volume' => array_sum(array_column($rows, 'volume')),
            'revenue' => array_sum(array_column($rows, 'revenue')),
            'received' => array_sum(array_column($rows, 'received')),
        ]);

        return [
            'rows' => $rows,
            'totals' => $totals,
            'has_data' => $rows !== [],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function monthlyWorkSummaryMonthOptions(int $fallbackMonths = 24, ?CounterpartyUser $counterpartyUser = null): array
    {
        $current = CarbonImmutable::now()->startOfMonth();
        $oldest = $current->subMonths($fallbackMonths - 1);
        $firstDataMonth = self::firstMonthlyWorkSummaryMonth($counterpartyUser);
        $options = [];

        if ($firstDataMonth && $firstDataMonth->lessThan($oldest)) {
            $oldest = $firstDataMonth;
        }

        for ($month = $current; $month->greaterThanOrEqualTo($oldest); $month = $month->subMonth()) {
            $options[$month->format('Y-m')] = self::monthName($month).' '.$month->format('Y');
        }

        return $options;
    }

    public static function monthlyWorkSummaryMonth(CarbonInterface|string|null $month = null): CarbonImmutable
    {
        if ($month instanceof CarbonInterface) {
            return CarbonImmutable::instance($month)->startOfMonth();
        }

        $month = trim((string) $month);

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
            return CarbonImmutable::createFromFormat('Y-m-d', "{$month}-01")->startOfMonth();
        }

        try {
            return CarbonImmutable::parse($month !== '' ? $month : 'now')->startOfMonth();
        } catch (Throwable) {
            return CarbonImmutable::now()->startOfMonth();
        }
    }

    public static function formatSummaryQuantity(int|float $value): string
    {
        return self::formatSummaryDecimal($value, 1);
    }

    public static function formatSummaryVolume(int|float $value): string
    {
        return self::formatSummaryDecimal($value, 1);
    }

    public static function formatSummaryMoney(int|float $value): string
    {
        return number_format((float) $value, 2, ',', ' ');
    }

    /**
     * @return array{labels: array<int, string>, data: array<int, int>}
     */
    public static function bunkerFillBuckets(?CounterpartyUser $counterpartyUser = null): array
    {
        $labels = self::bunkerFillBucketLabels();
        $buckets = array_fill(0, count($labels), 0);

        if (! self::hasColumn('bunkers', 'fill_level')) {
            return ['labels' => $labels, 'data' => $buckets];
        }

        $query = self::bunkersQuery($counterpartyUser);

        if (! $query) {
            return ['labels' => $labels, 'data' => $buckets];
        }

        try {
            $query->get(['fill_level'])->each(function (Bunker $bunker) use (&$buckets): void {
                $buckets[self::bunkerFillLevelBucketIndex($bunker->fill_level)]++;
            });
        } catch (Throwable) {
            //
        }

        return ['labels' => $labels, 'data' => $buckets];
    }

    /**
     * @return array<int, string>
     */
    public static function bunkerFillBucketLabels(): array
    {
        return self::BUNKER_FILL_BUCKET_LABELS;
    }

    /**
     * @return array<int, string>
     */
    public static function bunkerFillBucketChartColors(): array
    {
        return self::BUNKER_FILL_BUCKET_CHART_COLORS;
    }

    public static function bunkerFillLevelBucketIndex(mixed $fillLevel): int
    {
        $fillLevel = (int) ($fillLevel ?? 0);

        return match (true) {
            $fillLevel >= 100 => 3,
            $fillLevel >= 70 => 2,
            $fillLevel >= 50 => 1,
            default => 0,
        };
    }

    public static function bunkerFillLevelColor(mixed $fillLevel): string
    {
        return self::BUNKER_FILL_BUCKET_BADGE_COLORS[self::bunkerFillLevelBucketIndex($fillLevel)];
    }

    public static function formatInteger(int|float $value): string
    {
        return number_format((float) $value, 0, ',', ' ');
    }

    public static function formatMoney(int|float $value): string
    {
        return number_format((float) $value, 0, ',', ' ').' ₽';
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function dailyProfitPeriod(CarbonInterface|string|null $dateFrom, CarbonInterface|string|null $dateTo): array
    {
        $defaultEnd = CarbonImmutable::now()->subDays(self::DAILY_PROFIT_CLOSED_DELAY_DAYS)->startOfDay();
        $defaultStart = $defaultEnd->startOfMonth();
        $start = self::parseDailyProfitDate($dateFrom, $defaultStart);
        $end = self::parseDailyProfitDate($dateTo, $defaultEnd);

        if ($start->greaterThan($end)) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end];
    }

    private static function parseDailyProfitDate(CarbonInterface|string|null $date, CarbonImmutable $fallback): CarbonImmutable
    {
        if ($date instanceof CarbonInterface) {
            return CarbonImmutable::instance($date)->startOfDay();
        }

        try {
            $date = trim((string) $date);

            return CarbonImmutable::parse($date !== '' ? $date : $fallback)->startOfDay();
        } catch (Throwable) {
            return $fallback;
        }
    }

    /**
     * @param  array<string, array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float}>  $buckets
     */
    private static function fillDailyProfitBuckets(array &$buckets, CarbonImmutable $start, CarbonImmutable $end, string $groupBy): void
    {
        if ($groupBy === 'month') {
            for ($month = $start->startOfMonth(); $month->lessThanOrEqualTo($end); $month = $month->addMonth()) {
                $bucketStart = $month->greaterThan($start) ? $month : $start;
                $bucketEnd = $month->endOfMonth()->lessThan($end) ? $month->endOfMonth() : $end;
                $key = $month->format('Y-m');

                $buckets[$key] = self::emptyDailyProfitBucket(
                    key: $key,
                    label: $month->format('m.Y'),
                    start: $bucketStart,
                    end: $bucketEnd,
                );
            }

            return;
        }

        for ($date = $start; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $key = $date->toDateString();
            $buckets[$key] = self::emptyDailyProfitBucket(
                key: $key,
                label: $date->format('d.m'),
                start: $date,
                end: $date,
            );
        }
    }

    /**
     * @return array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float}
     */
    private static function emptyDailyProfitBucket(string $key, string $label, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'revenue' => 0.0,
            'fuel_expense' => 0.0,
            'landfill_expense' => 0.0,
            'total_expense' => 0.0,
            'profit' => 0.0,
            'work_days' => 0,
            'avg_profit_per_work_day' => 0.0,
        ];
    }

    /**
     * @param  array<string, array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float}>  $buckets
     */
    private static function addDailyProfitBucketValue(array &$buckets, string $date, string $column, float $value): void
    {
        $date = CarbonImmutable::parse($date);

        foreach ($buckets as &$bucket) {
            if ($date->betweenIncluded($bucket['date_from'], $bucket['date_to'])) {
                $bucket[$column] += $value;

                return;
            }
        }
        unset($bucket);
    }

    /**
     * @param  array<string, array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float}>  $buckets
     */
    private static function addDailyProfitWorkDays(array &$buckets, CarbonImmutable $start, CarbonImmutable $end): void
    {
        if (! self::hasColumn('driver_work_time', 'work_date')) {
            return;
        }

        foreach (self::workDatesBetween($start, $end) as $workDate) {
            $date = CarbonImmutable::parse($workDate);

            foreach ($buckets as &$bucket) {
                if ($date->betweenIncluded($bucket['date_from'], $bucket['date_to'])) {
                    $bucket['work_days']++;
                    unset($bucket);

                    continue 2;
                }
            }
            unset($bucket);
        }

        $currentMonthStart = CarbonImmutable::now()->startOfMonth();

        foreach ($buckets as &$bucket) {
            if (CarbonImmutable::parse($bucket['date_to'])->lessThan($currentMonthStart)
                && $bucket['work_days'] < self::DAILY_PROFIT_PAST_MONTH_MIN_WORK_DAYS) {
                $bucket['work_days'] = self::DAILY_PROFIT_PAST_MONTH_MIN_WORK_DAYS;
            }

            $bucket['avg_profit_per_work_day'] = $bucket['work_days'] > 0
                ? $bucket['profit'] / $bucket['work_days']
                : 0.0;
        }
        unset($bucket);
    }

    /**
     * @param  array<string, array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float}>  $buckets
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     group_by: string,
     *     labels: array<int, string>,
     *     revenue: array<int, float>,
     *     fuel_expense: array<int, float>,
     *     landfill_expense: array<int, float>,
     *     total_expense: array<int, float>,
     *     profit: array<int, float>,
     *     rows: array<int, array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float, revenue_formatted: string, fuel_expense_formatted: string, landfill_expense_formatted: string, total_expense_formatted: string, profit_formatted: string, avg_profit_per_work_day_formatted: string}>,
     *     totals: array{label: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float, revenue_formatted: string, fuel_expense_formatted: string, landfill_expense_formatted: string, total_expense_formatted: string, profit_formatted: string, avg_profit_per_work_day_formatted: string},
     *     has_data: bool
     * }
     */
    private static function formatDailyProfitReport(
        array $buckets,
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $groupBy,
    ): array {
        $rows = array_map(self::formatDailyProfitRow(...), array_values($buckets));

        $totals = self::formatDailyProfitRow([
            'key' => 'total',
            'label' => 'Итого',
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'revenue' => array_sum(array_column($rows, 'revenue')),
            'fuel_expense' => array_sum(array_column($rows, 'fuel_expense')),
            'landfill_expense' => array_sum(array_column($rows, 'landfill_expense')),
            'total_expense' => array_sum(array_column($rows, 'total_expense')),
            'profit' => array_sum(array_column($rows, 'profit')),
            'work_days' => array_sum(array_column($rows, 'work_days')),
            'avg_profit_per_work_day' => 0.0,
        ]);
        $totals['avg_profit_per_work_day'] = $totals['work_days'] > 0
            ? $totals['profit'] / $totals['work_days']
            : 0.0;
        $totals['avg_profit_per_work_day_formatted'] = self::formatSummaryMoney($totals['avg_profit_per_work_day']);

        return [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'group_by' => $groupBy,
            'labels' => array_column($rows, 'label'),
            'revenue' => array_column($rows, 'revenue'),
            'fuel_expense' => array_column($rows, 'fuel_expense'),
            'landfill_expense' => array_column($rows, 'landfill_expense'),
            'total_expense' => array_column($rows, 'total_expense'),
            'profit' => array_column($rows, 'profit'),
            'rows' => $rows,
            'totals' => $totals,
            'has_data' => $totals['revenue'] !== 0.0 || $totals['total_expense'] !== 0.0,
        ];
    }

    /**
     * @param  array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float}  $row
     * @return array{key: string, label: string, date_from: string, date_to: string, revenue: float, fuel_expense: float, landfill_expense: float, total_expense: float, profit: float, work_days: int, avg_profit_per_work_day: float, revenue_formatted: string, fuel_expense_formatted: string, landfill_expense_formatted: string, total_expense_formatted: string, profit_formatted: string, avg_profit_per_work_day_formatted: string}
     */
    private static function formatDailyProfitRow(array $row): array
    {
        return [
            ...$row,
            'revenue_formatted' => self::formatSummaryMoney($row['revenue']),
            'fuel_expense_formatted' => self::formatSummaryMoney($row['fuel_expense']),
            'landfill_expense_formatted' => self::formatSummaryMoney($row['landfill_expense']),
            'total_expense_formatted' => self::formatSummaryMoney($row['total_expense']),
            'profit_formatted' => self::formatSummaryMoney($row['profit']),
            'avg_profit_per_work_day_formatted' => self::formatSummaryMoney($row['avg_profit_per_work_day']),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function counterpartyNames(CounterpartyUser $counterpartyUser): array
    {
        $names = [
            $counterpartyUser->counterparty?->short_name,
            $counterpartyUser->counterparty?->name,
        ];

        $normalized = [];

        foreach ($names as $name) {
            $name = trim((string) $name);

            if ($name !== '') {
                $normalized[$name] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * @return array<int, string>
     */
    public static function districtScopeValues(CounterpartyUser $counterpartyUser): array
    {
        $scope = trim((string) $counterpartyUser->district_scope);

        if ($scope === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('trim', preg_split('/[;,\n]+/u', $scope) ?: []),
            fn (string $district): bool => $district !== '',
        )));
    }

    private static function applyDirectDistrictScope(Builder $query, string $table, CounterpartyUser $counterpartyUser): Builder
    {
        $districts = self::districtScopeValues($counterpartyUser);

        if ($districts === []) {
            return $query;
        }

        if (! self::hasColumn($table, 'district')) {
            return $query->whereRaw('1 = 0');
        }

        return self::applyStringContainsScope($query, "{$table}.district", $districts);
    }

    private static function firstMonthlyWorkSummaryMonth(?CounterpartyUser $counterpartyUser): ?CarbonImmutable
    {
        $dates = [];

        if (self::hasColumn('works', 'date')) {
            $query = self::worksQuery($counterpartyUser);

            try {
                $date = $query?->min('date');

                if ($date) {
                    $dates[] = CarbonImmutable::parse($date);
                }
            } catch (Throwable) {
                //
            }
        }

        if (self::hasColumn('invoices', 'paid_at')) {
            $query = self::invoicesQuery($counterpartyUser);

            try {
                $date = $query?->min('paid_at');

                if ($date) {
                    $dates[] = CarbonImmutable::parse($date);
                }
            } catch (Throwable) {
                //
            }
        }

        if ($dates === []) {
            return null;
        }

        usort($dates, fn (CarbonImmutable $left, CarbonImmutable $right): int => $left->getTimestamp() <=> $right->getTimestamp());

        return $dates[0]->startOfMonth();
    }

    /**
     * @param  array<string, array{key: string, name: string, quantity: float, volume: float, revenue: float, received: float}>  $rows
     */
    private static function addMonthlySummaryWorks(array &$rows, CarbonImmutable $start, CarbonImmutable $end, ?CounterpartyUser $counterpartyUser): void
    {
        if (! self::hasColumn('works', 'date')) {
            return;
        }

        $query = self::worksQuery($counterpartyUser);

        if (! $query) {
            return;
        }

        try {
            $query
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->get(self::monthlySummaryWorkColumns())
                ->each(function (Work $work) use (&$rows): void {
                    $name = self::monthlySummaryCategoryName($work);
                    $key = self::monthlySummaryCategoryKey($name);
                    $quantity = self::parseSummaryNumber($work->object_count ?? null);

                    self::ensureMonthlySummaryRow($rows, $key, $name);

                    $rows[$key]['quantity'] += $quantity;
                    $rows[$key]['volume'] += self::monthlySummaryWorkVolume($work, $name, $quantity);
                    $revenue = (float) ($work->revenue ?? 0);

                    $rows[$key]['revenue'] += $revenue;

                    if (self::isMonthlySummaryCashWasteRemovalCategory($name)) {
                        $rows[$key]['received'] += $revenue;
                    }
                });
        } catch (Throwable) {
            //
        }
    }

    /**
     * @param  array<string, array{key: string, name: string, quantity: float, volume: float, revenue: float, received: float}>  $rows
     */
    private static function addMonthlySummaryReceipts(array &$rows, CarbonImmutable $start, CarbonImmutable $end, ?CounterpartyUser $counterpartyUser): void
    {
        if (! self::hasColumns('works', ['invoice_id', 'revenue'])
            || ! self::hasColumns('invoices', ['paid_amount', 'paid_at'])) {
            return;
        }

        $query = self::worksQuery($counterpartyUser);

        if (! $query) {
            return;
        }

        try {
            $query
                ->whereNotNull('invoice_id')
                ->whereHas('invoice', function (Builder $invoiceQuery) use ($start, $end): void {
                    $invoiceQuery
                        ->whereBetween('paid_at', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
                        ->where('paid_amount', '>', 0);
                })
                ->with(['invoice' => fn ($invoiceQuery) => $invoiceQuery->select(['id', 'paid_amount'])])
                ->get(self::monthlySummaryWorkColumns(includeInvoiceId: true))
                ->groupBy('invoice_id')
                ->each(function ($invoiceWorks) use (&$rows): void {
                    /** @var Work|null $firstWork */
                    $firstWork = $invoiceWorks->first();
                    $invoice = $firstWork?->invoice;
                    $paidAmount = (float) ($invoice?->paid_amount ?? 0);

                    if ($paidAmount <= 0) {
                        return;
                    }

                    $weights = [];
                    $fallbackWeights = [];
                    $cashRevenue = 0.0;

                    foreach ($invoiceWorks as $work) {
                        $name = self::monthlySummaryCategoryName($work);
                        $key = self::monthlySummaryCategoryKey($name);
                        $revenue = (float) ($work->revenue ?? 0);

                        if (self::isMonthlySummaryCashWasteRemovalCategory($name)) {
                            $cashRevenue += max(0.0, $revenue);

                            continue;
                        }

                        self::ensureMonthlySummaryRow($rows, $key, $name);

                        $weights[$key] = ($weights[$key] ?? 0.0) + max(0.0, $revenue);
                        $fallbackWeights[$key] = ($fallbackWeights[$key] ?? 0.0) + 1.0;
                    }

                    $paidAmount = max(0.0, $paidAmount - $cashRevenue);

                    $totalWeight = array_sum($weights);

                    if ($totalWeight <= 0.0) {
                        $weights = $fallbackWeights;
                        $totalWeight = array_sum($weights);
                    }

                    if ($totalWeight <= 0.0) {
                        return;
                    }

                    foreach ($weights as $key => $weight) {
                        $rows[$key]['received'] += $paidAmount * ($weight / $totalWeight);
                    }
                });
        } catch (Throwable) {
            //
        }
    }

    /**
     * @return array<int, string>
     */
    private static function monthlySummaryWorkColumns(bool $includeInvoiceId = false): array
    {
        $columns = [];

        foreach (['id', 'date', 'structure', 'operation', 'object_count', 'volume', 'revenue'] as $column) {
            if (self::hasColumn('works', $column)) {
                $columns[] = $column;
            }
        }

        if ($includeInvoiceId && self::hasColumn('works', 'invoice_id')) {
            $columns[] = 'invoice_id';
        }

        return array_values(array_unique($columns));
    }

    private static function monthlySummaryCategoryName(Work $work): string
    {
        $structure = trim((string) ($work->structure ?? ''));
        if ($structure === 'ЮЛ - Почасовая работа') {
            $structure = 'ЮЛ - Аренда техники';
        }
        $operation = trim((string) ($work->operation ?? ''));

        if ($structure !== '') {
            if ($operation !== ''
                && str_contains(mb_strtolower($structure), 'ломовоз')
                && ! str_contains(mb_strtolower($structure), mb_strtolower($operation))) {
                return "{$structure} ({$operation})";
            }

            return $structure;
        }

        if ($operation !== '') {
            return $operation;
        }

        return 'Без категории';
    }

    private static function monthlySummaryCategoryKey(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    private static function isMonthlySummaryCashWasteRemovalCategory(string $name): bool
    {
        $name = self::monthlySummaryCategoryKey($name);

        return preg_match('/(^|[^\pL\pN])фл([^\pL\pN]|$)/u', $name) === 1
            && str_contains($name, 'вывоз мусора');
    }

    /**
     * @param  array<string, array{key: string, name: string, quantity: float, volume: float, revenue: float, received: float}>  $rows
     */
    private static function ensureMonthlySummaryRow(array &$rows, string $key, string $name): void
    {
        $rows[$key] ??= [
            'key' => $key,
            'name' => $name,
            'quantity' => 0.0,
            'volume' => 0.0,
            'revenue' => 0.0,
            'received' => 0.0,
        ];
    }

    private static function monthlySummaryVolume(string $categoryName, float $quantity): float
    {
        $categoryName = mb_strtolower($categoryName);

        if (str_contains($categoryName, 'ломовоз') || str_contains($categoryName, 'вывоз мусора')) {
            return $quantity * 30;
        }

        if (str_contains($categoryName, 'контейнер')) {
            return $quantity * 8;
        }

        return 0.0;
    }

    private static function monthlySummaryWorkVolume(Work $work, string $categoryName, float $quantity): float
    {
        $volume = self::parseNullableSummaryNumber($work->getAttribute('volume'));

        if ($volume !== null) {
            return $volume;
        }

        return self::monthlySummaryVolume($categoryName, $quantity);
    }

    private static function parseSummaryNumber(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $value = str_replace(["\xc2\xa0", ' '], '', (string) $value);
        $value = str_replace(',', '.', $value);

        if (preg_match('/-?\d+(?:\.\d+)?/', $value, $matches) !== 1) {
            return 0.0;
        }

        return (float) $matches[0];
    }

    private static function parseNullableSummaryNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $value = str_replace(["\xc2\xa0", ' '], '', (string) $value);
        $value = str_replace(',', '.', $value);

        if ($value === '' || preg_match('/-?\d+(?:\.\d+)?/', $value, $matches) !== 1) {
            return null;
        }

        return (float) $matches[0];
    }

    /**
     * @param  array{key: string, name: string, quantity: float, volume: float, revenue: float, received: float}  $row
     * @return array{key: string, name: string, quantity: float, volume: float, revenue: float, received: float, quantity_formatted: string, volume_formatted: string, revenue_formatted: string, received_formatted: string}
     */
    private static function formatMonthlySummaryRow(array $row): array
    {
        return [
            ...$row,
            'quantity_formatted' => self::formatSummaryQuantity($row['quantity']),
            'volume_formatted' => self::formatSummaryVolume($row['volume']),
            'revenue_formatted' => self::formatSummaryMoney($row['revenue']),
            'received_formatted' => self::formatSummaryMoney($row['received']),
        ];
    }

    private static function sortMonthlySummaryRows(array $left, array $right): int
    {
        $leftPriority = self::monthlySummaryCategoryPriority($left['name']);
        $rightPriority = self::monthlySummaryCategoryPriority($right['name']);

        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }

        return strnatcasecmp($left['name'], $right['name']);
    }

    private static function monthlySummaryCategoryPriority(string $name): int
    {
        $name = self::monthlySummaryCategoryKey($name);
        $isWasteRemoval = str_contains($name, 'вывоз мусора');

        return match (true) {
            preg_match('/(^|[^\pL\pN])юл([^\pL\pN]|$)/u', $name) === 1
                && str_contains($name, 'контейнер') => 10,
            preg_match('/(^|[^\pL\pN])юл([^\pL\pN]|$)/u', $name) === 1
                && $isWasteRemoval => 20,
            preg_match('/(^|[^\pL\pN])фл([^\pL\pN]|$)/u', $name) === 1
                && $isWasteRemoval => 30,
            str_contains($name, 'тендер')
                && $isWasteRemoval => 40,
            str_contains($name, 'контейнер') => 50,
            str_contains($name, 'ломовоз') => 60,
            default => 100,
        };
    }

    private static function formatSummaryDecimal(int|float $value, int $decimals): string
    {
        $value = round((float) $value, $decimals);

        if (abs($value - round($value)) < 0.00001) {
            return number_format($value, 0, ',', ' ');
        }

        return number_format($value, $decimals, ',', ' ');
    }

    private static function monthName(CarbonImmutable $month, bool $uppercase = false): string
    {
        $name = self::MONTH_NAMES[(int) $month->format('n')] ?? $month->format('m');

        return $uppercase ? mb_strtoupper($name) : mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * @param  array<int, string>  $values
     */
    private static function applyStringContainsScope(Builder $query, string $column, array $values): Builder
    {
        return $query->where(function (Builder $scopeQuery) use ($column, $values): void {
            foreach ($values as $value) {
                $scopeQuery->orWhereLike($column, "%{$value}%");
            }
        });
    }

    /**
     * @return array{labels: array<int, string>, data: array<int, int>}
     */
    private static function dateCountTrend(?Builder $query, string $table, string $column, int $days): array
    {
        $labels = [];
        $buckets = [];
        $start = CarbonImmutable::now()->startOfDay()->subDays($days - 1);
        $end = CarbonImmutable::now()->endOfDay();

        for ($i = 0; $i < $days; $i++) {
            $date = $start->addDays($i);
            $key = $date->toDateString();
            $labels[] = $date->format('d.m');
            $buckets[$key] = 0;
        }

        if (! $query || ! self::hasColumn($table, $column)) {
            return ['labels' => $labels, 'data' => array_values($buckets)];
        }

        try {
            $query
                ->whereBetween($column, [$start->toDateTimeString(), $end->toDateTimeString()])
                ->get([$column])
                ->each(function ($record) use (&$buckets, $column): void {
                    $value = $record->{$column};

                    if (! $value) {
                        return;
                    }

                    $key = CarbonImmutable::parse($value)->toDateString();

                    if (array_key_exists($key, $buckets)) {
                        $buckets[$key]++;
                    }
                });
        } catch (Throwable) {
            //
        }

        return ['labels' => $labels, 'data' => array_values($buckets)];
    }

    /**
     * @return array<int, string>
     */
    private static function workDatesBetween(CarbonImmutable $start, CarbonImmutable $end): array
    {
        if (! self::hasColumn('driver_work_time', 'work_date')) {
            return [];
        }

        try {
            return DB::table('driver_work_time')
                ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
                ->distinct()
                ->pluck('work_date')
                ->map(fn ($workDate): string => (string) $workDate)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    private static function canBuildDriverWorkTimeLoad(): bool
    {
        return self::hasColumns('driver_work_time', ['work_date', 'duration_minutes']);
    }

    private static function driverWorkTimeTotalMinutes(CarbonImmutable $start, CarbonImmutable $end): int
    {
        if (! self::canBuildDriverWorkTimeLoad()) {
            return 0;
        }

        try {
            return (int) DB::table('driver_work_time')
                ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
                ->sum('duration_minutes');
        } catch (Throwable) {
            return 0;
        }
    }
}
