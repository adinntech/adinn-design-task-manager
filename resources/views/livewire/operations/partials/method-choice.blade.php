{{-- In-house or Outsource (approval and Return to Correction popups). $tid: data-testid prefix. Needs an Alpine "m" entangled with printingMethod. --}}
<p class="rv-field-title">Production Method <span class="opsr-req-mark">*</span></p>
<div class="rv-methods" role="radiogroup" aria-label="Production method">
    @foreach($printingMethods as $key => $label)
        <label class="rv-method" :class="m === '{{ $key }}' && 'is-on'">
            <input type="radio" value="{{ $key }}" x-model="m" name="{{ $tid }}" data-testid="{{ $tid }}-{{ $key }}">
            <span class="rv-method-top">
                <span class="rv-method-ico" aria-hidden="true">
                    @if($key === 'in_house')
                        <svg viewBox="0 0 24 24"><path d="M3 21V10l5 3V10l5 3V10l5 3V5h3v16H3z"/><path d="M7 17h2M12 17h2M17 17h1"/></svg>
                    @else
                        <svg viewBox="0 0 24 24"><path d="M2 6h12v10H2zM14 9h4l4 4v3h-8z"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/></svg>
                    @endif
                </span>
                <span class="rv-radio" aria-hidden="true"></span>
            </span>
            <b>{{ $label }}</b>
            <small>{{ $key === 'in_house' ? 'Printing will be handled by the ADINN Printing Team.' : 'Printing will be handled by an external printing vendor.' }}</small>
        </label>
    @endforeach
</div>
@error('printingMethod')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
