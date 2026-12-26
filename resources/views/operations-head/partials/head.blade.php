{{-- Operations Head pages: the shared Operational Team / Printing styles, then their own. --}}
@push('styles')
    @foreach(['operations', 'operations-submission-job', 'operations-review-page', 'printing', 'operations-head'] as $css)
        <link rel="stylesheet" href="{{ asset("css/{$css}.css") }}?v={{ @filemtime(public_path("css/{$css}.css")) }}">
    @endforeach
@endpush
