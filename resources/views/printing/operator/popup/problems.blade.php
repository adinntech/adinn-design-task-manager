{{-- A refused action: the reasons the service gave; nothing was saved. --}}
@if($problems !== [])
    <div class="pjf-problem" role="alert" data-testid="pjw-problems"><b>Not saved.</b><ul>@foreach($problems as $p)<li>{{ $p }}</li>@endforeach</ul></div>
@endif
