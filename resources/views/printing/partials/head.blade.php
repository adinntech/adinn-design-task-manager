{{-- Printing Team pages: the Operational Team page styles, then their own. --}}
@push('styles')
    @foreach(['operations', 'operations-submission-job', 'operations-review-page', 'printing'] as $css)
        <link rel="stylesheet" href="{{ asset("css/{$css}.css") }}?v={{ @filemtime(public_path("css/{$css}.css")) }}">
    @endforeach
@endpush
