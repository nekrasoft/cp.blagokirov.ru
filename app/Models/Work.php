<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Work extends Model
{
    protected $table = 'works';

    public $timestamps = false;

    protected $fillable = [
        'date',
        'counterparty_name',
        'note',
        'structure',
        'operation',
        'object_count',
        'volume',
        'revenue',
        'billing_unit',
        'tariff',
        'pickup_submission_key',
        'sheet_row_hash',
        'invoice_id',
        'created_at',
    ];

    protected $casts = [
        'date' => 'date',
        'volume_sync_pending' => 'boolean',
        'invoice_review_required' => 'boolean',
        'invoice_review_details' => 'array',
        'invoice_review_resolved_at' => 'datetime',
        'volume' => 'decimal:2',
        'revenue' => 'decimal:2',
        'tariff' => 'decimal:2',
        'invoice_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    protected static function booted(): void
    {
        static::updating(function (Work $work): void {
            if ($work->getRawOriginal('volume_sync_pending') && $work->isDirty([
                'date', 'note', 'structure', 'operation', 'object_count', 'volume', 'tariff', 'revenue', 'invoice_id', 'sheet_row_hash',
            ])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['work' => 'Дождитесь доставки корректировки работы.']);
            }
            if ($work->isDirty('counterparty_name')) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'counterparty_name' => 'Используйте действие «Сменить контрагента».',
                ]);
            }
        });
        static::deleting(function (Work $work): void {
            if ($work->volume_sync_pending) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'work' => 'Дождитесь доставки корректировки перед удалением работы.',
                ]);
            }
        });
    }
}
