{{--
    BD Attachments, grouped by the ticket field BD uploaded them to (Creative, Material Specifications, ...),
    as on the BD task page. Used by the Operations review Overview and the Printing job page.
    $groups: label => files [name, format, playable, download_url, preview_url]. Only audio opens in the
    browser (Open); every other file downloads.
--}}
<div class="bda" data-testid="{{ $testid ?? 'bd-attachments' }}">
    @forelse($groups as $label => $groupFiles)
        <div class="bda-group">
            <div class="bda-title">{{ $label }} <span class="bda-count">{{ count($groupFiles) }}</span></div>
            <ul class="bda-list">
                @foreach($groupFiles as $f)
                    <li class="bda-file">
                        <span class="bda-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/></svg></span>
                        <span class="bda-name" title="{{ $f['name'] }}">{{ $f['name'] }}</span>
                        <span class="bda-ext">{{ $f['format'] }}</span>
                        <span class="bda-actions">
                            @if(! empty($f['playable']))<a class="bda-btn is-open" href="{{ $f['preview_url'] }}" target="_blank" rel="noopener">Open</a>@endif
                            <a class="bda-btn" href="{{ $f['download_url'] }}" download aria-label="Download {{ $f['name'] }}">Download</a>
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @empty
        <p class="bda-empty">No attachments were added by BD.</p>
    @endforelse
</div>
