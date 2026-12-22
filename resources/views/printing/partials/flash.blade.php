{{-- Result of the last action, and the messages of a refused one. --}}
@if(session('printing_status'))
    <p class="pt-flash is-ok" role="status" data-testid="pt-ok">{{ session('printing_status') }}</p>
@endif
@if($errors->any())
    <div class="pt-flash is-bad" role="alert" data-testid="pt-errors">
        @foreach(array_unique($errors->all()) as $message)<p>{{ $message }}</p>@endforeach
    </div>
@endif
