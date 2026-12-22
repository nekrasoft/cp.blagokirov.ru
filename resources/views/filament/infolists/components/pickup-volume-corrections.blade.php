@php($work = $report->work)
<div>
    @if($work?->invoice_review_required)
        @php($details = $work->invoice_review_details ?? [])
        <p><strong>Требует сверки счёта №{{ $work->invoice?->invoice_number ?? $work->invoice_id }}</strong></p>
        @if (isset($details['counterparty_after']))
            <p>Контрагент: {{ $details['counterparty_before'] ?? '—' }} → {{ $details['counterparty_after'] }}. Счёт автоматически не изменён.</p>
        @endif
        <p>Объём: {{ $details['volume_before'] ?? '—' }} → {{ $details['volume_after'] ?? '—' }} м³.</p>
        <p>Сумма: {{ $details['revenue_before'] ?? '—' }} → {{ $details['revenue_after'] ?? '—' }} ₽.
            Разница: {{ number_format((float) ($details['revenue_after'] ?? 0) - (float) ($details['revenue_before'] ?? 0), 2, ',', ' ') }} ₽.</p>
        <p><a href="{{ \App\Filament\Resources\InvoiceResource::getUrl('index', ['tableSearch' => $work->invoice?->invoice_number ?? $work->invoice_id]) }}">Открыть счёт в списке</a></p>
        <p>Проверьте счёт и связанные документы, затем отметьте сверку выполненной.</p>
    @endif
    @if($work?->volume_sync_pending)
        <p><strong>Корректировка ещё не доставлена. Работа исключена из формирования новых счетов.</strong></p>
    @endif
    @foreach($report->volumeCorrections as $correction)
        <p>{{ $correction->created_at->format('d.m.Y H:i') }} · {{ $correction->user_id ? 'Администратор #'.$correction->user_id : 'Google-таблица' }}:
            {{ $correction->from_volume }} → {{ $correction->to_volume }} м³ — {{ $correction->reason }}.
            {{ $correction->delivered_at ? 'Доставлено в таблицу' : 'Ожидает доставки' }}.</p>
    @endforeach
    @if($work?->invoice_review_resolved_at)
        <p>Сверка: {{ $work->invoice_review_resolved_at->format('d.m.Y H:i') }}, администратор #{{ $work->invoice_review_resolved_by }}.
            {{ $work->invoice_review_resolution }}</p>
    @endif
</div>
