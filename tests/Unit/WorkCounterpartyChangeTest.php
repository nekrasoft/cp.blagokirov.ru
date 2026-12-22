<?php

namespace Tests\Unit;

use App\Models\Counterparty;
use App\Models\User;
use App\Models\Work;
use App\Models\WorkCounterpartyChange;
use App\Services\WorkCounterpartyChangeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkCounterpartyChangeTest extends TestCase
{
    private Work $work;
    private User $actor;
    private WorkCounterpartyChangeService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('works', function (Blueprint $t): void {
            $t->id(); $t->string('counterparty_name'); $t->string('sheet_row_hash')->unique();
            $t->string('pickup_submission_key')->nullable()->unique(); $t->unsignedBigInteger('invoice_id')->nullable();
            $t->decimal('volume', 12, 2)->nullable(); $t->decimal('tariff', 12, 2)->nullable(); $t->decimal('revenue', 14, 2);
            $t->boolean('volume_sync_pending')->default(false); $t->boolean('invoice_review_required')->default(false);
            $t->text('invoice_review_details')->nullable(); $t->string('invoice_review_signature')->nullable();
        });
        Schema::create('counterparties', function (Blueprint $t): void { $t->id(); $t->string('short_name')->unique(); });
        $migration = require database_path('migrations/2026_12_22_000026_add_work_counterparty_changes.php');
        $migration->up(); $migration->up();
        Counterparty::create(['short_name' => 'Новый']);
        $this->work = Work::create(['counterparty_name' => 'Старый', 'sheet_row_hash' => str_repeat('a', 64), 'revenue' => 11000]);
        $this->actor = new User(['role' => 'admin', 'is_active' => true]); $this->actor->id = 7;
        $this->service = new WorkCounterpartyChangeService;
    }

    public function test_change_is_queued_and_work_is_blocked_without_changing_money(): void
    {
        $this->service->change($this->work, $this->actor, 1, 'Ошибка водителя', 'Старый', null);
        $this->assertTrue($this->work->refresh()->volume_sync_pending);
        $this->assertSame('Старый', $this->work->counterparty_name);
        $this->assertSame('11000.00', $this->work->revenue);
        $change = WorkCounterpartyChange::firstOrFail();
        $this->assertSame('Новый', $change->to_name);
        $this->assertEquals(7, $change->user_id);
        $this->expectException(ValidationException::class);
        $this->service->change($this->work, $this->actor, 1, 'Повтор', 'Старый', null);
    }

    public function test_issued_work_keeps_invoice_and_requires_review(): void
    {
        $this->work->invoice_id = 510; $this->work->save();
        $this->service->change($this->work, $this->actor, 1, 'Ошибка', 'Старый', 510);
        $this->work->refresh();
        $this->assertSame(510, $this->work->invoice_id);
        $this->assertTrue($this->work->invoice_review_required);
        $this->assertSame('Новый', $this->work->invoice_review_details['counterparty_after']);
    }

    public function test_changed_invoice_is_rejected_without_audit_or_pending_flag(): void
    {
        $this->work->invoice_id = 510; $this->work->save();
        try { $this->service->change($this->work, $this->actor, 1, 'Ошибка', 'Старый', null); $this->fail(); }
        catch (ValidationException) {}
        $this->assertFalse($this->work->refresh()->volume_sync_pending);
        $this->assertSame(0, WorkCounterpartyChange::count());
    }

    public function test_reason_is_required(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->change($this->work, $this->actor, 1, '', 'Старый', null);
    }

    public function test_readonly_admin_cannot_reassign(): void
    {
        $this->actor->role = 'readonly_admin';
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->service->change($this->work, $this->actor, 1, 'Ошибка', 'Старый', null);
    }

    public function test_direct_counterparty_edit_is_rejected(): void
    {
        $this->work->counterparty_name = 'Новый';
        $this->expectException(ValidationException::class);
        $this->work->save();
    }
}
