{{--
    Screen 03 attachments, shared by Overview (Submitted Creative Files) and Review (Submitted
    Attachments). Original BD References and Designer Creative Files are kept apart. Files open
    through the Operations file routes (vertical-checked); preview only for images and PDF.
--}}
<div class="opsr-files" data-review-safe>
    <div class="opsr-files-group">
        <h3>Original BD References</h3>
        @if($referenceFiles === [])
            <p class="opsr-muted">No reference files were attached by BD.</p>
        @else
            <ul class="opsr-file-list">
                @foreach($referenceFiles as $file)
                    <li class="opsr-file" wire:key="ref-{{ $file['index'] }}">
                        <span class="opsr-ext">{{ $file['format'] }}</span>
                        <span class="opsr-file-main"><strong>{{ $file['name'] }}</strong><small>{{ $file['group'] }}</small></span>
                        <span class="opsr-file-actions">
                            @if($file['previewable'])<a class="opsr-link-btn" href="{{ $file['preview_url'] }}" target="_blank" rel="noopener">Preview</a>@endif
                            <a class="opsr-link-btn" href="{{ $file['download_url'] }}" download>Download</a>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="opsr-files-group">
        <h3>Designer Creative Files</h3>
        @if($creativeFiles === [])
            <p class="opsr-muted">No creative files were uploaded by the Designer.</p>
        @else
            <div class="opsr-table-wrap">
                <table class="opsr-table">
                    <thead><tr><th>File Name</th><th>Format</th><th>File Size</th><th>Version</th><th>Uploaded By</th><th>Uploaded Date</th><th><span class="ops-sr">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach($creativeFiles as $file)
                            <tr wire:key="creative-{{ $file['index'] }}">
                                <td class="opsr-strong">{{ $file['name'] }}</td>
                                <td>{{ $file['format'] }}</td>
                                <td>{{ $file['size'] ?? $dash }}</td>
                                <td><span class="opsr-ver {{ $file['version'] === $latestVersion ? 'is-latest' : '' }}">V{{ $file['version'] }}</span></td>
                                <td>{{ $file['uploaded_by'] ?? $dash }}</td>
                                <td>{{ $file['uploaded_at'] ?? $dash }}</td>
                                <td class="opsr-file-actions">
                                    @if($file['previewable'])<a class="opsr-link-btn" href="{{ $file['preview_url'] }}" target="_blank" rel="noopener">Preview</a>@endif
                                    <a class="opsr-link-btn" href="{{ $file['download_url'] }}" download>Download</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="opsr-files-group">
        <h3>External Links</h3>
        @if($links === [])
            <p class="opsr-muted">No external links were added.</p>
        @else
            <ul class="opsr-file-list">
                @foreach($links as $i => $link)
                    <li class="opsr-file" wire:key="link-{{ $i }}">
                        <span class="opsr-ext">URL</span>
                        <span class="opsr-file-main"><strong class="opsr-break">{{ $link }}</strong><small>External link (not stored in the application)</small></span>
                        <span class="opsr-file-actions"><a class="opsr-link-btn" href="{{ $link }}" target="_blank" rel="noopener noreferrer">Open Link</a></span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
