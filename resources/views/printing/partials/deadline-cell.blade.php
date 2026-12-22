<td data-label="Flex Ready Deadline"><span>
    @if($row['deadline_date']){{ $row['deadline_date'] }}<small class="rw-time">{{ $row['deadline_time'] }}</small>@if(($row['allocation']->status ?? null) !== 'completed')<span class="cm-due cm-due-{{ $row['deadline_state'] }}">{{ $row['deadline_label'] }}</span>@endif @else{{ $dash }}@endif
</span></td>
