@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations.css') }}?v={{ @filemtime(public_path('css/operations.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-review.css') }}?v={{ @filemtime(public_path('css/operations-review.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-job-review.css') }}?v={{ @filemtime(public_path('css/operations-job-review.css')) }}">
@endpush
@section('topbar-center')
    <form class="ops-global-search" role="search" action="{{ route('operations.submissions.index') }}" method="GET">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <input type="search" name="search" placeholder="Search by Task ID, Print ID, Zoho Project Number or Client..." aria-label="Search by Task ID, Print ID, Zoho Project Number or Client" maxlength="100" autocomplete="off">
    </form>
@endsection
