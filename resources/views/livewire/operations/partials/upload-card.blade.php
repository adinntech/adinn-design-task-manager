{{--
    One document upload row of the Outsource Printing Details (final approval).
    $id, $model (Livewire property), $testid, $file (the chosen upload or null), $saved (['name','url'] or null), $error, $accept.
    The file input stays the real control (wire:model upload); Browse / Replace open it, Remove clears the chosen file only.
--}}
@php
    $isUpload = $file instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
    $name = $isUpload ? $file->getClientOriginalName() : null;
    $size = $isUpload ? (function ($bytes) { $u = ['B', 'KB', 'MB', 'GB']; $i = 0; while ($bytes >= 1024 && $i < 3) { $bytes /= 1024; $i++; } return round($bytes, $i ? 1 : 0).' '.$u[$i]; })((int) $file->getSize()) : null;
    $type = $isUpload ? strtoupper(pathinfo((string) $name, PATHINFO_EXTENSION) ?: 'File') : null;
@endphp
<div class="jr-up {{ $isUpload ? 'is-chosen' : ($saved ? 'is-saved' : '') }} {{ $error ? 'is-error' : '' }}" data-testid="{{ $testid }}-card">
    <span class="jr-up-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg></span>
    <div class="jr-up-body">
        <div class="jr-up-state" wire:loading.remove wire:target="{{ $model }}">
            @if($isUpload)
                <b class="jr-up-name" title="{{ $name }}">{{ $name }}</b>
                <small><span class="jr-up-ok">Selected</span> &middot; {{ $type }} &middot; {{ $size }}</small>
            @elseif($saved)
                <b class="jr-up-name" title="{{ $saved['name'] }}"><a href="{{ $saved['url'] }}" data-review-safe>{{ $saved['name'] }}</a></b>
                <small><span class="jr-up-ok">Saved</span> &middot; choose a file only to replace it</small>
            @else
                <b class="jr-up-name jr-up-empty">No file selected</b>
                <small>Up to 50 MB</small>
            @endif
        </div>
        <div class="jr-up-state" wire:loading wire:target="{{ $model }}"><b class="jr-up-name">Uploading&hellip;</b><small>Please wait until the upload finishes.</small></div>
    </div>
    <div class="jr-up-actions">
        <label for="{{ $id }}" class="jr-up-btn">{{ $isUpload || $saved ? 'Replace' : 'Browse' }}</label>
        @if($isUpload)<button type="button" class="jr-up-btn jr-up-remove" wire:click="$set('{{ $model }}', null)" data-testid="{{ $testid }}-remove">Remove</button>@endif
    </div>
    <input id="{{ $id }}" class="jr-up-input" type="file" wire:model="{{ $model }}" onclick="this.value = null" data-testid="{{ $testid }}">
</div>
@if($error)<div class="opsr-error" role="alert">{{ $error }}</div>@endif
