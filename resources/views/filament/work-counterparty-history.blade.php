<div class="space-y-4">
    @forelse ($changes as $change)
        <div>
            <p>{{ $change->from_name }} → {{ $change->to_name }}</p>
            <p>{{ $change->created_at }} · Пользователь #{{ $change->user_id }} · {{ $change->delivered_at ? 'Доставлено' : 'Ожидает доставки' }}</p>
            <p>{{ $change->reason }}</p>
            @if ($change->error)<p>{{ $change->error }}</p>@endif
        </div>
    @empty
        <p>Контрагент не менялся.</p>
    @endforelse
</div>
