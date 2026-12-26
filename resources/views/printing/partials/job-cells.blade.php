{{-- The columns every Printing Team list shares: IDs, project, client / task, media type, Sq. Ft. Expects $row, $dash, $planned. Material and dimensions are on the job page (View), not in the lists. --}}
<td data-label="Print Job ID"><span><b>{{ $row['print_id'] }}</b><small class="rw-time">{{ $row['task_id'] }}</small>@if(($row['head_control'] ?? null) === 'hold')<small class="pt-head-tag" data-testid="pt-head-hold" title="{{ $row['head_reason'] }}">On Hold</small>@endif</span></td>
<td class="sj-mono" data-label="Zoho Project Number">{{ $row['project_number'] ?: $dash }}</td>
<td data-label="Client / Task"><span>{{ $row['client'] ?: $dash }}<small class="rw-time">{{ $row['task_name'] }}</small></span></td>
<td data-label="Media Type">{{ $row['media_type_label'] ?: $dash }}</td>
<td data-label="{{ $planned }}">{{ $row['sq_ft'] ? $row['sq_ft'].' sq. ft.' : $dash }}</td>
