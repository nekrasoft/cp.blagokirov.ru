<?php

namespace Tests\Unit;

use App\Models\BunkerPickupReport;
use App\Models\User;
use App\Models\Work;
use App\Services\PickupVolumeCorrectionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PickupVolumeCorrectionTest extends TestCase
{
    private PickupVolumeCorrectionService $service;
    private BunkerPickupReport $report;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('works', function (Blueprint $t): void {
            $t->id(); $t->string('counterparty_name')->nullable(); $t->date('date')->nullable(); $t->string('sheet_row_hash')->unique(); $t->unsignedBigInteger('invoice_id')->nullable();
            $t->decimal('volume',12,2); $t->decimal('tariff',12,2)->nullable(); $t->decimal('revenue',14,2);
        });
        Schema::create('bunker_pickup_reports', function (Blueprint $t): void {
            $t->id(); $t->string('submission_key')->unique(); $t->string('report_type');
            $t->decimal('trip_volume_m3',12,2); $t->decimal('cash_income',12,2)->nullable();
            $t->text('sheet_row'); $t->string('sheets_status'); $t->dateTime('sheets_next_attempt_at')->nullable();
            $t->string('sheets_delivery_token')->nullable(); $t->text('sheets_error')->nullable();
        });
        Schema::create('bunker_pickup_items', function (Blueprint $t): void { $t->id(); $t->unsignedBigInteger('report_id'); $t->decimal('estimated_volume_m3',12,2); });
        $migration = require database_path('migrations/2026_12_12_000025_add_pickup_volume_corrections.php');
        $migration->up(); $migration->up();
        $this->service = new PickupVolumeCorrectionService;
        $this->actor = new User(['role'=>'admin','is_active'=>true]); $this->actor->id=7;
        $key='12345678-1234-1234-1234-123456789abc';
        $this->report = BunkerPickupReport::create(['submission_key'=>$key,'report_type'=>'trip','trip_volume_m3'=>30,'sheets_status'=>'sent',
            'sheet_row'=>['Дата'=>'12.12.2026','Контрагент'=>'Клиент','Примечание'=>'Площадка','Структура'=>'ЮЛ - Вывоз мусора',
                'Операция'=>'Поступление по основной деятельности','Объект'=>'1','Единица тарифа'=>'м³','Объём, м³'=>'30']]);
        DB::table('works')->insert(['id'=>1,'pickup_submission_key'=>$key,'sheet_row_hash'=>'hash','volume'=>30,'tariff'=>1200,'revenue'=>36000]);
    }

    protected function tearDown(): void
    {
        foreach (['bunker_pickup_volume_corrections','bunker_pickup_items','bunker_pickup_reports','works'] as $table) { Schema::dropIfExists($table); }
        parent::tearDown();
    }

    public function test_bunker_volume_correction_keeps_units_revenue_and_original_estimate(): void
    {
        $row=$this->report->sheet_row;
        unset($row['Единица тарифа'], $row['Объём, м³']);
        $row['Структура']='ЮЛ - Контейнеры';
        $this->report->update(['report_type'=>'bunker','trip_volume_m3'=>0,'sheet_row'=>$row]);
        DB::table('bunker_pickup_items')->insert(['report_id'=>$this->report->id,'estimated_volume_m3'=>8]);
        DB::table('works')->where('id',1)->update(['volume'=>8,'tariff'=>null,'revenue'=>2000,'invoice_id'=>11]);
        $this->service->correct($this->report,$this->actor,'10','Уточнение по фото',0,11);
        $report=$this->report->fresh(); $work=Work::findOrFail(1);
        $this->assertSame('8.00',$report->reportedVolumeM3());
        $this->assertSame('10.00',$report->corrected_volume_m3);
        $this->assertSame('1',$report->sheet_row['Объект']);
        $this->assertArrayNotHasKey('Единица тарифа',$report->sheet_row);
        $this->assertSame('2000.00',$work->revenue);
        $this->assertNull($work->tariff);
        $this->assertTrue($work->invoice_review_required);
        $this->assertSame('2000.00',$work->invoice_review_details['revenue_after']);
        $this->assertEquals(8,$report->volumeCorrections()->first()->from_volume);
    }

    public function test_correction_action_is_hidden_for_readonly_admin(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $page = new \App\Filament\Resources\BunkerPickupReportResource\Pages\ViewBunkerPickupReport;
        $page->record = $this->report;
        $method = new \ReflectionMethod($page, 'getHeaderActions');
        \Illuminate\Support\Facades\Auth::guard('web')->setUser($this->actor);
        $actions = $method->invoke($page);
        $this->assertTrue($actions[0]->isVisible());
        \Illuminate\Support\Facades\Auth::guard('web')->setUser(new User(['role'=>'readonly_admin','is_active'=>true]));
        $this->assertFalse($actions[0]->isVisible());
    }

    public function test_correction_keeps_original_volume_and_queues_audited_delivery(): void
    {
        $this->service->correct($this->report,$this->actor,'36,5','Уточнено по фото',0);
        $report=$this->report->fresh(); $work=Work::findOrFail(1);
        $this->assertSame('30.00',$report->trip_volume_m3);
        $this->assertSame('36.50',$report->corrected_volume_m3);
        $this->assertSame('36.50',$report->sheet_row['Объём, м³']);
        $this->assertSame('pending',$report->sheets_status);
        $this->assertTrue($work->volume_sync_pending);
        $this->assertSame('30.00',$work->volume);
        $this->assertSame('36000.00',$work->revenue);
        $history=$report->volumeCorrections()->firstOrFail();
        $this->assertSame('Уточнено по фото',$history->reason);
        $this->assertEquals(7,$history->user_id);
        $this->assertTrue(Schema::hasIndex('works','uq_works_pickup_submission'));
        $this->assertTrue(Schema::hasIndex('bunker_pickup_volume_corrections','uq_pickup_volume_revision'));
    }

    public function test_issued_work_is_flagged_without_recalculating_the_invoice_snapshot(): void
    {
        DB::table('works')->where('id',1)->update(['invoice_id'=>11]);
        $this->service->correct($this->report,$this->actor,'25','По фото объём меньше',0,11);
        $work=Work::findOrFail(1);
        $this->assertTrue($work->invoice_review_required);
        $this->assertSame('30000.00',$work->invoice_review_details['revenue_after']);
        $this->assertSame('36000.00',$work->revenue);
        $this->assertEquals(11,$work->invoice_id);
    }

    public function test_invoice_created_after_opening_form_requires_new_confirmation(): void
    {
        DB::table('works')->where('id',1)->update(['invoice_id'=>11]);
        try { $this->service->correct($this->report,$this->actor,'36','Причина',0); $this->fail(); }
        catch (ValidationException) {}
        $this->assertSame(0,$this->report->volumeCorrections()->count());
        $this->assertSame('sent',$this->report->fresh()->sheets_status);
    }

    public function test_stale_revision_or_pending_delivery_cannot_overwrite_a_correction(): void
    {
        $this->service->correct($this->report,$this->actor,'36','Первая',0);
        try { $this->service->correct($this->report,$this->actor,'40','Устаревшая форма',0); $this->fail(); }
        catch (ValidationException) {}
        $this->assertSame(1,$this->report->volumeCorrections()->count());
        $this->assertSame('36.00',$this->report->fresh()->corrected_volume_m3);
    }

    public function test_readonly_admin_cannot_correct_or_resolve_even_via_direct_call(): void
    {
        $readonly=new User(['role'=>'readonly_admin','is_active'=>true]);
        foreach (['correct','resolve'] as $method) {
            try {
                if ($method==='correct') { $this->service->correct($this->report,$readonly,'36','Причина',0); }
                else { $this->service->resolve($this->report,$readonly,'Выполнено'); }
                $this->fail();
            } catch (HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        }
        $this->assertSame(0,$this->report->volumeCorrections()->count());
    }

    public function test_invalid_volume_and_empty_reason_do_not_create_history(): void
    {
        foreach (['0','-1','NaN','36.555','100001'] as $volume) {
            try { $this->service->correct($this->report,$this->actor,$volume,'Причина',0); $this->fail(); }
            catch (ValidationException) {}
        }
        try { $this->service->correct($this->report,$this->actor,'36',' ',0); $this->fail(); }
        catch (ValidationException) {}
        $this->assertSame(0,$this->report->volumeCorrections()->count());
    }

    public function test_resolution_requires_delivered_data_and_preserves_audit(): void
    {
        DB::table('works')->where('id',1)->update(['invoice_review_required'=>1,'volume_sync_pending'=>1,'invoice_review_signature'=>'signature']);
        try { $this->service->resolve($this->report,$this->actor,'Сверено','signature'); $this->fail(); }
        catch (ValidationException) {}
        DB::table('works')->where('id',1)->update(['volume_sync_pending'=>0]);
        $this->service->resolve($this->report,$this->actor,'Счёт и акт сверены','signature');
        $work=Work::findOrFail(1);
        $this->assertFalse($work->invoice_review_required);
        $this->assertSame('signature',$work->invoice_review_signature);
        $this->assertSame('Счёт и акт сверены',$work->invoice_review_resolution);
        $this->assertEquals(7,$work->invoice_review_resolved_by);
    }

    public function test_history_template_escapes_reasons_and_shows_invoice_difference(): void
    {
        Schema::create('invoices', function (Blueprint $t): void { $t->id(); $t->string('invoice_number'); });
        try {
            DB::table('invoices')->insert(['id'=>11,'invoice_number'=>'123']);
            DB::table('works')->where('id',1)->update(['invoice_id'=>11]);
            $this->service->correct($this->report,$this->actor,'36','<script>alert(1)</script>',0,11);
            \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
            $html=view('filament.infolists.components.pickup-volume-corrections',['report'=>$this->report->fresh()])->render();
            $this->assertStringContainsString('Требует сверки счёта №123',$html);
            $this->assertStringContainsString('7 200,00',$html);
            $this->assertStringContainsString('&lt;script&gt;',$html);
            $this->assertStringNotContainsString('<script>',$html);
        } finally { Schema::dropIfExists('invoices'); }
    }

    public function test_stale_resolution_cannot_clear_a_new_mismatch(): void
    {
        DB::table('works')->where('id',1)->update(['invoice_review_required'=>1,'invoice_review_signature'=>'new-signature']);
        try { $this->service->resolve($this->report,$this->actor,'Сверено','old-signature'); $this->fail(); }
        catch (ValidationException) {}
        $this->assertTrue(Work::findOrFail(1)->invoice_review_required);
    }

    public function test_existing_work_can_be_linked_by_legacy_hash(): void
    {
        $row=$this->report->sheet_row;
        $hash=hash('sha256',implode('|',[$row['Дата'],$row['Контрагент'],$row['Примечание'].' [ВЫВОЗ:'.$this->report->submission_key.']',
            $row['Структура'],$row['Операция'],$row['Объект']]));
        DB::table('works')->where('id',1)->update(['pickup_submission_key'=>null,'sheet_row_hash'=>$hash]);
        $this->service->correct($this->report,$this->actor,'36','Причина',0);
        $this->assertSame($this->report->submission_key,Work::findOrFail(1)->pickup_submission_key);
    }
}
