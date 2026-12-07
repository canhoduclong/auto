<div class="task-heading-recipients">
    <span>Người nhận việc</span>
    <ul class="task-recipient-list" aria-label="Người nhận việc">
        @if($task->awaitsPublication())
            @forelse($publicationRecipients as $recipient)
                <li>
                    <strong>{{ $recipient->name }}</strong>
                    <span class="task-receipt-badge">Chờ công bố</span>
                </li>
            @empty
                <li>Chưa phân công</li>
            @endforelse
        @else
            @forelse($task->assignees->where('status', '!=', 'cancelled') as $assignment)
                <li>
                    <strong>{{ $assignment->user?->name ?? 'Người dùng đã xóa' }}</strong>
                    <span class="task-receipt-badge {{ $assignment->first_viewed_at ? 'is-confirmed' : '' }}"
                        @if($assignment->first_viewed_at) title="{{ $assignment->first_viewed_at->format('d/m/Y H:i') }}" @endif>
                        {{ $assignment->first_viewed_at ? 'Đã xem' : 'Chưa ghi nhận lượt xem' }}
                    </span>
                    <span class="task-receipt-badge {{ $assignment->accepted_at ? 'is-confirmed' : '' }}"
                        @if($assignment->accepted_at) title="{{ $assignment->accepted_at->format('d/m/Y H:i') }}" @endif>
                        {{ $assignment->accepted_at ? 'Đã tiếp nhận' : 'Chưa tiếp nhận' }}
                    </span>
                </li>
            @empty
                <li>Chưa phân công</li>
            @endforelse
        @endif
    </ul>
</div>
