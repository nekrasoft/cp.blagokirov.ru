<?php

namespace Tests\Unit;

use App\Filament\Support\DashboardMetrics;
use App\Models\CounterpartyUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

class DashboardMetricsMonthlyWorkSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->resetDashboardMetricsCache();
        Schema::dropIfExists('works');
        Schema::dropIfExists('invoices');

        Schema::create('invoices', function ($table): void {
            $table->id();
            $table->unsignedInteger('counterparty_id');
            $table->decimal('paid_amount', 12, 2)->nullable();
            $table->dateTime('paid_at')->nullable();
        });

        Schema::create('works', function ($table): void {
            $table->id();
            $table->date('date')->nullable();
            $table->string('structure')->nullable();
            $table->string('operation')->nullable();
            $table->string('object_count')->nullable();
            $table->decimal('volume', 12, 2)->nullable();
            $table->decimal('revenue', 12, 2)->nullable();
            $table->unsignedInteger('invoice_id')->nullable();
        });

        $this->resetDashboardMetricsCache();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('works');
        Schema::dropIfExists('invoices');
        $this->resetDashboardMetricsCache();

        parent::tearDown();
    }

    public function test_monthly_work_summary_aggregates_works_and_received_money_by_category(): void
    {
        DB::table('invoices')->insert([
            ['id' => 1, 'counterparty_id' => 10, 'paid_amount' => 1200, 'paid_at' => '2026-04-10 12:00:00'],
            ['id' => 2, 'counterparty_id' => 10, 'paid_amount' => 300, 'paid_at' => '2026-04-11 12:00:00'],
            ['id' => 3, 'counterparty_id' => 10, 'paid_amount' => 999, 'paid_at' => '2026-05-01 12:00:00'],
            ['id' => 4, 'counterparty_id' => 20, 'paid_amount' => 500, 'paid_at' => '2026-04-12 12:00:00'],
            ['id' => 5, 'counterparty_id' => 10, 'paid_amount' => 150, 'paid_at' => '2026-05-02 12:00:00'],
        ]);

        DB::table('works')->insert([
            ['id' => 1, 'date' => '2026-04-03', 'structure' => 'Контейнер', 'operation' => null, 'object_count' => '10,5', 'volume' => 120.5, 'revenue' => 900, 'invoice_id' => 1],
            ['id' => 2, 'date' => '2026-04-04', 'structure' => 'Ломовоз', 'operation' => 'ходка', 'object_count' => '2', 'volume' => null, 'revenue' => 300, 'invoice_id' => 1],
            ['id' => 3, 'date' => '2026-03-20', 'structure' => 'Контейнер', 'operation' => null, 'object_count' => '7', 'volume' => null, 'revenue' => 700, 'invoice_id' => 2],
            ['id' => 4, 'date' => '2026-04-05', 'structure' => 'Контейнер', 'operation' => null, 'object_count' => '1', 'volume' => null, 'revenue' => 100, 'invoice_id' => 3],
            ['id' => 5, 'date' => '2026-04-06', 'structure' => 'Контейнер', 'operation' => null, 'object_count' => '100', 'volume' => null, 'revenue' => 10000, 'invoice_id' => 4],
            ['id' => 6, 'date' => '2026-04-07', 'structure' => 'ФЛ - Вывоз мусора', 'operation' => null, 'object_count' => '3', 'volume' => null, 'revenue' => 150, 'invoice_id' => 5],
        ]);

        $summary = DashboardMetrics::monthlyWorkSummary('2026-04', $this->counterpartyUser());

        $container = $this->rowByName($summary['rows'], 'Контейнер');
        $truck = $this->rowByName($summary['rows'], 'Ломовоз (ходка)');
        $wasteRemoval = $this->rowByName($summary['rows'], 'ФЛ - Вывоз мусора');

        $this->assertSame(11.5, $container['quantity']);
        $this->assertSame(128.5, $container['volume']);
        $this->assertSame(1000.0, $container['revenue']);
        $this->assertSame(1200.0, $container['received']);

        $this->assertSame(2.0, $truck['quantity']);
        $this->assertSame(60.0, $truck['volume']);
        $this->assertSame(300.0, $truck['revenue']);
        $this->assertSame(300.0, $truck['received']);

        $this->assertSame(3.0, $wasteRemoval['quantity']);
        $this->assertSame(90.0, $wasteRemoval['volume']);
        $this->assertSame(150.0, $wasteRemoval['revenue']);
        $this->assertSame(150.0, $wasteRemoval['received']);

        $this->assertSame(16.5, $summary['totals']['quantity']);
        $this->assertSame(278.5, $summary['totals']['volume']);
        $this->assertSame(1450.0, $summary['totals']['revenue']);
        $this->assertSame(1650.0, $summary['totals']['received']);
    }

    public function test_monthly_work_summary_uses_fixed_category_order(): void
    {
        DB::table('works')->insert([
            ['id' => 1, 'date' => '2026-06-01', 'structure' => 'Тендеры - Вывоз мусора', 'operation' => null, 'object_count' => '1', 'volume' => 154, 'revenue' => 400, 'invoice_id' => null],
            ['id' => 2, 'date' => '2026-06-02', 'structure' => 'ФЛ - Вывоз мусора', 'operation' => null, 'object_count' => '2', 'volume' => null, 'revenue' => 200, 'invoice_id' => null],
            ['id' => 3, 'date' => '2026-06-03', 'structure' => 'ЮЛ - Контейнеры', 'operation' => null, 'object_count' => '3', 'volume' => null, 'revenue' => 300, 'invoice_id' => null],
            ['id' => 4, 'date' => '2026-06-04', 'structure' => 'ЮЛ - Вывоз мусора', 'operation' => null, 'object_count' => '4', 'volume' => null, 'revenue' => 500, 'invoice_id' => null],
        ]);

        $summary = DashboardMetrics::monthlyWorkSummary('2026-06');

        $this->assertSame([
            'ЮЛ - Контейнеры',
            'ЮЛ - Вывоз мусора',
            'ФЛ - Вывоз мусора',
            'Тендеры - Вывоз мусора',
        ], array_column($summary['rows'], 'name'));
    }

    public function test_year_summary_respects_year_boundaries_payment_dates_and_counterparty_scope(): void
    {
        DB::table('invoices')->insert([
            ['id' => 1, 'counterparty_id' => 10, 'paid_amount' => 1200, 'paid_at' => '2026-01-15 12:00:00'],
            ['id' => 2, 'counterparty_id' => 10, 'paid_amount' => 100, 'paid_at' => '2026-12-31 23:59:59'],
            ['id' => 3, 'counterparty_id' => 10, 'paid_amount' => 300, 'paid_at' => '2027-01-01 00:00:00'],
            ['id' => 4, 'counterparty_id' => 20, 'paid_amount' => 900, 'paid_at' => '2026-06-01 12:00:00'],
        ]);
        DB::table('works')->insert([
            ['date' => '2025-12-31', 'structure' => 'ЮЛ - Контейнеры', 'object_count' => '1', 'revenue' => 1200, 'invoice_id' => 1],
            ['date' => '2026-01-01', 'structure' => 'ЮЛ - Контейнеры', 'object_count' => '2', 'revenue' => 200, 'invoice_id' => 2],
            ['date' => '2026-12-31', 'structure' => 'ЮЛ - Контейнеры', 'object_count' => '3', 'revenue' => 300, 'invoice_id' => 3],
            ['date' => '2027-01-01', 'structure' => 'ЮЛ - Контейнеры', 'object_count' => '4', 'revenue' => 400, 'invoice_id' => null],
            ['date' => '2026-06-01', 'structure' => 'ЮЛ - Контейнеры', 'object_count' => '9', 'revenue' => 900, 'invoice_id' => 4],
        ]);
        $user = $this->counterpartyUser();
        $summary = DashboardMetrics::yearlyWorkSummary('2026', $user);
        $this->assertSame('2026 год', $summary['period_label']);
        $this->assertSame('ИТОГО ЗА 2026 ГОД', $summary['totals']['name']);
        $this->assertSame(500.0, $summary['totals']['revenue']);
        $this->assertSame(1300.0, $summary['totals']['received']);
        $this->assertSame(5.0, $summary['totals']['quantity']);
        $this->assertSame(40.0, $summary['totals']['volume']);
        $totals = array_fill_keys(['quantity', 'volume', 'revenue', 'received'], 0.0);
        for ($month = 1; $month <= 12; $month++) {
            $monthly = DashboardMetrics::monthlyWorkSummary(sprintf('2026-%02d', $month), $user);
            foreach ($totals as $field => $value) { $totals[$field] += $monthly['totals'][$field]; }
        }
        foreach ($totals as $field => $value) { $this->assertEqualsWithDelta($value, $summary['totals'][$field], 0.01); }
    }

    public function test_year_summary_includes_cash_receipts_and_has_an_empty_state(): void
    {
        DB::table('works')->insert([
            'date' => '2026-07-01', 'structure' => 'ФЛ - Вывоз мусора', 'object_count' => '1', 'revenue' => 500,
        ]);
        $summary = DashboardMetrics::yearlyWorkSummary('2026');
        $this->assertSame(500.0, $summary['totals']['revenue']);
        $this->assertSame(500.0, $summary['totals']['received']);
        $this->assertFalse(DashboardMetrics::yearlyWorkSummary('2025')['has_data']);
    }

    public function test_year_options_include_historical_works_and_payment_years(): void
    {
        \Carbon\CarbonImmutable::setTestNow('2026-12-25');
        try {
            DB::table('invoices')->insert(['counterparty_id' => 10, 'paid_amount' => 10, 'paid_at' => '2024-12-31 23:59:59']);
            DB::table('works')->insert(['date' => '2025-06-13', 'structure' => 'ЮЛ - Контейнеры', 'revenue' => 20]);
            $this->assertSame([2026 => '2026', 2025 => '2025', 2024 => '2024'], DashboardMetrics::yearlyWorkSummaryYearOptions());
            $this->assertSame(2026, DashboardMetrics::yearlyWorkSummary('bad')['year']);
        } finally { \Carbon\CarbonImmutable::setTestNow(); }
    }

    /**
     * @param  array<int, array{name: string}>  $rows
     * @return array<string, mixed>
     */
    public function test_old_and_new_rental_structures_share_one_summary_category(): void
    {
        DB::table('works')->insert([
            ['date'=>'2026-12-11','structure'=>'ЮЛ - Почасовая работа','object_count'=>'2.5','revenue'=>10000],
            ['date'=>'2026-12-12','structure'=>'ЮЛ - Аренда техники','object_count'=>'1.5','revenue'=>6000],
        ]);
        $summary = DashboardMetrics::monthlyWorkSummary('2026-12');
        $this->assertCount(1, $summary['rows']);
        $this->assertSame('ЮЛ - Аренда техники', $summary['rows'][0]['name']);
        $this->assertSame(4.0, $summary['rows'][0]['quantity']);
        $this->assertSame(16000.0, $summary['totals']['revenue']);
    }

    private function rowByName(array $rows, string $name): array
    {
        foreach ($rows as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }

        $this->fail("Row [{$name}] was not found.");
    }

    private function counterpartyUser(): CounterpartyUser
    {
        $user = new CounterpartyUser([
            'counterparty_id' => 10,
            'district_scope' => null,
        ]);

        $user->setRelation('counterparty', null);

        return $user;
    }

    private function resetDashboardMetricsCache(): void
    {
        $reflection = new ReflectionClass(DashboardMetrics::class);

        foreach (['tableCache', 'columnCache'] as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $property->setValue(null, []);
        }
    }
}
