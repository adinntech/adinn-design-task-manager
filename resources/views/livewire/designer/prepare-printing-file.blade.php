<div class="ppf" x-data="{ uploading: false }" x-on:printing-upload-state.window="uploading = $event.detail.busy">
    <style>
        .ppf{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;width:100%;max-width:1680px}
        .ppf-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;min-width:0}
        .ppf-card{background:#fff;border:1px solid #e7e9ef;border-radius:14px;box-shadow:0 1px 3px rgba(16,24,40,.04)}
        .ppf-head{display:flex;align-items:center;gap:11px;padding:10px 14px;border-bottom:1px solid #f0f1f4}
        .ppf-icon{width:34px;height:34px;flex:0 0 34px;border-radius:10px;background:#fff1f2;color:#e30613;display:flex;align-items:center;justify-content:center}
        .ppf-icon svg{width:17px;height:17px}
        .ppf-head-text{flex:1;min-width:0}
        .ppf-title{margin:0;font-size:12px;font-weight:900;color:#101828;letter-spacing:-.01em}
        .ppf-sub{margin-top:2px;font-size:10px;color:#667085;line-height:1.45}
        .ppf-count{flex:0 0 auto;padding:4px 9px;border-radius:999px;font-size:9px;font-weight:850;background:#f2f4f7;color:#667085}
        .ppf-count.is-ok{background:#ecfdf3;color:#067647}
        .ppf-body{padding:12px 14px}
        .ppf-field{display:flex;gap:8px;align-items:stretch}
        .ppf-field .premium-input{flex:1;min-width:0;min-height:40px}
        .ppf-field .btn{flex:0 0 auto;min-height:40px;white-space:nowrap}
        @media(max-width:1100px){.ppf-print-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:560px){.ppf-print-grid{grid-template-columns:1fr}}
        .ppf-ocr{margin:0}
        .ppf-printcard .ppf-head .ppf-btn{flex:0 0 auto;white-space:nowrap}
        .ppf-ocr-empty{display:flex;flex-direction:column;align-items:center;gap:4px;padding:26px 12px;border:1.5px dashed #d0d5dd;border-radius:12px;background:#fcfcfd;text-align:center;color:#667085;font-size:11px}
        .ppf-ocr-empty svg{width:28px;height:28px;color:#e30613;opacity:.85}
        .ppf-ocr-empty b{font-size:12px;color:#101828}
        .ppf-ocr-table thead th{position:sticky;top:0;z-index:1;text-transform:uppercase;letter-spacing:.04em;font-size:9px}
        .ppf-ocr-table tbody tr:nth-child(even) td{background:#fcfcfd}
        .ppf-ocr-table tbody tr:hover td{background:#fff8f8}
        .ppf-ocr-table td .premium-input{border-radius:8px;border-color:#e4e7ec;background:#fff;transition:border-color .15s,box-shadow .15s}
        .ppf-ocr-table td .premium-input:focus{border-color:#e30613;box-shadow:0 0 0 3px rgba(227,6,19,.08);outline:0}
        .ppf-ocr-sq{font-variant-numeric:tabular-nums}
        .ppf-ocr-sq::after{content:' sq.ft';font-size:9px;font-weight:700;color:#667085}
        .ppf-ocr-table tfoot tr.ppf-ocr-total td{background:#fff1f2;color:#b42318;font-size:13px;border-top:2px solid #fecdca}
        .ppf-ocr-table tfoot tr.ppf-ocr-total td:nth-child(2){font-variant-numeric:tabular-nums}
        .ppf-ocr-table .btn-danger{min-width:30px;padding:0!important;line-height:1}
        .ppf{padding-bottom:78px}
        .ppf-card:focus-within{border-color:#d9dde5;box-shadow:0 4px 14px rgba(16,24,40,.06)}
        .ppf-ocr-head{display:flex;align-items:flex-start;justify-content:space-between;gap:10px}
        .ppf-ocr-head strong{display:block;font-size:12px;color:#101828}
        .ppf-ocr-head span{display:block;margin-top:2px;font-size:10px;color:#667085;line-height:1.45}
        .ppf-ocr-status:not(:empty){margin-top:8px;padding:8px 10px;border-radius:9px;background:#eff6ff;color:#1d4ed8;font-size:11px;font-weight:700}
        .ppf-ocr-ok{margin-top:8px;padding:8px 10px;border-radius:9px;background:#ecfdf3;color:#067647;font-size:11px;font-weight:700}
        .ppf-ocr-scroll{margin-top:10px;overflow-x:auto;border:1px solid #e7e9ef;border-radius:10px}
        .ppf-ocr-table{width:100%;min-width:760px;border-collapse:collapse;font-size:11px}
        .ppf-ocr-table th{padding:7px 8px;text-align:left;font-size:10px;font-weight:850;color:#475467;background:#f9fafb;border-bottom:1px solid #e7e9ef;white-space:nowrap}
        .ppf-ocr-table td{padding:5px 6px;border-bottom:1px solid #f0f1f4;vertical-align:top}
        .ppf-ocr-table td .premium-input{height:34px;min-height:34px;font-size:11px;padding:0 8px;width:100%}
        .ppf-ocr-table td:nth-child(1){width:64px}.ppf-ocr-table td:nth-child(4),.ppf-ocr-table td:nth-child(5){width:96px}
        .ppf-ocr-table small{display:block;margin-top:3px;font-size:9px;font-weight:700;color:#b45309}
        .ppf-ocr-table tr.is-low td{background:#fffbeb}
        .ppf-ocr-table tr.is-bad td{background:#fef2f2}
        .ppf-ocr-table tr.is-bad small{color:#b4232f}
        .ppf-ocr-sq{white-space:nowrap;font-weight:850;color:#101828;text-align:right;padding-top:11px!important}
        .ppf-ocr-table tfoot td{padding:7px 8px;font-weight:800;color:#344054;background:#f9fafb}
        .ppf-ocr-table tfoot td:nth-child(2){text-align:right}
        .ppf-ocr-table tfoot tr.ppf-ocr-total td{color:#101828;font-size:12px}
        .ppf-error{display:flex;gap:6px;align-items:flex-start;color:#b4232f;font-size:11px;font-weight:600;margin-top:8px;line-height:1.45}
        .ppf-error::before{content:'!';flex:0 0 15px;height:15px;border-radius:999px;background:#b4232f;color:#fff;font-size:10px;font-weight:900;display:flex;align-items:center;justify-content:center}
        .ppf-empty{margin-top:10px;padding:11px;border:1px dashed #e4e7ec;border-radius:10px;text-align:center;font-size:10px;color:#667085;background:#fcfcfd}
        .ppf-row{display:flex;align-items:center;gap:10px;border:1px solid #e7e9ef;border-radius:10px;padding:9px 10px;margin-top:8px;font-size:11px;background:#fff}
        .ppf-row:hover{border-color:#d9dde5}
        .ppf-row .ppf-main{flex:1;min-width:0;word-break:break-all}
        .ppf-row a.ppf-main{color:#101828;font-weight:650;text-decoration:none}
        .ppf-row a.ppf-main:hover{color:#e30613;text-decoration:underline}
        .ppf-file-meta{display:block;margin-top:2px;font-size:9px;font-weight:600;color:#667085}
        .ppf-file-meta b{color:#067647;font-weight:800}
        .ppf-badge{width:34px;height:34px;flex:0 0 34px;border-radius:9px;background:#f5f6f8;color:#475467;display:flex;align-items:center;justify-content:center;font-size:8px;font-weight:900;letter-spacing:.02em;overflow:hidden}
        .ppf-badge svg{width:16px;height:16px}
        .ppf-btn{padding:6px 10px!important;font-size:10px!important;min-height:32px!important}
        .ppf-drop{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;padding:16px 12px;border:1.5px dashed #d0d5dd;border-radius:12px;background:#fcfcfd;text-align:center;cursor:pointer;transition:border-color .15s,background-color .15s}
        .ppf-drop:hover,.ppf-drop.is-over,.ppf-drop:focus-within{border-color:#e30613;background:#fff8f8}
        .ppf-drop:focus-within{box-shadow:0 0 0 3px rgba(227,6,19,.09)}
        .ppf-drop svg{width:24px;height:24px;color:#e30613}
        .ppf-drop strong{font-size:12px;color:#101828}
        .ppf-drop strong em{font-style:normal;color:#e30613}
        .ppf-drop span{font-size:10px;color:#667085}
        .ppf-file-input{position:absolute;width:1px;height:1px;opacity:0;overflow:hidden;clip:rect(0 0 0 0)}
        .ppf-help{font-size:10px;color:#667085;margin-top:6px;line-height:1.55}
        .ppf-help summary{cursor:pointer;font-weight:750;color:#475467;width:max-content;max-width:100%}
        .ppf-help summary+div{margin-top:4px}
        .ppf #ppfUploadList .mf-row{border-radius:10px;padding:10px 40px 10px 54px;min-height:54px}
        .ppf #ppfUploadList .mf-row::before{content:attr(data-ext);position:absolute;left:10px;top:10px;width:34px;height:34px;border-radius:9px;background:#f5f6f8;color:#475467;display:flex;align-items:center;justify-content:center;font-size:8px;font-weight:900;overflow:hidden}
        .ppf #ppfUploadList .mf-fill{background:#e30613}
        .ppf #ppfUploadList .mf-done .mf-fill{background:#12b76a}
        .ppf #ppfUploadList .mf-done{border-color:#abefc6}
        .ppf #ppfUploadList .mf-remove{top:8px;right:8px;width:28px;height:28px;border-radius:8px;font-size:19px}
        .ppf #ppfUploadList .mf-remove:hover{background:#fff1f2}
        .ppf-team{position:relative}
        .ppf-team .premium-input{display:block;box-sizing:border-box;width:100%;height:40px;min-height:40px;margin:0;padding-right:36px;border-radius:10px}
        .ppf-team.is-open .premium-input{border-color:#e30613;box-shadow:0 0 0 3px rgba(227,6,19,.08)}
        .ppf-team-wrap.has-error .premium-input{border-color:#f04438;box-shadow:0 0 0 3px rgba(240,68,56,.09)}
        .ppf-team-caret{position:absolute;right:12px;top:12px;width:16px;height:16px;color:#667085;pointer-events:none}
        .ppf-options{position:absolute;box-sizing:border-box;z-index:60;left:0;right:0;top:calc(100% + 5px);margin:0;padding:5px;list-style:none;background:#fff;border:1px solid #e4e7ec;border-radius:10px;box-shadow:0 10px 28px rgba(16,24,40,.12);overflow-y:auto;overscroll-behavior:contain}
        .ppf-team.is-up .ppf-options{top:auto;bottom:calc(100% + 5px)}
        .ppf-option{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:9px 10px;border-radius:8px;font-size:11px;font-weight:650;color:#344054;cursor:pointer}
        .ppf-option.is-active{background:#f5f6f8;color:#101828}
        .ppf-option[aria-selected=true]{background:#fff1f2;color:#b42318;font-weight:850}
        .ppf-option[aria-selected=true]::after{content:'✓'}
        .ppf-nomatch{padding:10px;font-size:10px;color:#667085;text-align:center}
        .ppf-footer{display:flex;align-items:center;justify-content:flex-end;gap:9px;flex-wrap:wrap;padding:11px 14px;background:#fff;border:1px solid #e7e9ef;border-radius:13px;box-shadow:0 6px 20px rgba(16,24,40,.08)}
        .ppf-footer .btn{min-height:40px;display:inline-flex;align-items:center;justify-content:center}
        .ppf-footer .btn-primary{min-width:180px}
        .ppf-footer-note{flex:1 1 220px;min-width:0;font-size:10px;color:#667085}
        .ppf-footer-note .ppf-error{margin-top:0}
        .ppf-newfile-hint{font-size:12px;font-weight:600;color:#B42318}
        @media(min-width:1200px){
            .ppf-grid{grid-template-columns:minmax(0,1fr) minmax(0,1fr);grid-template-rows:auto auto auto;grid-template-areas:'links files' 'team files' 'print print';align-items:start}
            .ppf-printcard{grid-area:print}
            .ppf-links{grid-area:links}
            .ppf-files{grid-area:files}
            .ppf-teamcard{grid-area:team}
            .ppf-footer{position:sticky;bottom:8px;z-index:30}
        }
        @media(max-width:640px){
            .ppf-field{flex-direction:column}
            .ppf-row{flex-wrap:wrap}
            .ppf-row .ppf-main{flex-basis:calc(100% - 46px)}
            .ppf-row .ppf-btn{flex:1;text-align:center;justify-content:center}
            .ppf-footer{padding:9px}
            .ppf-footer-note{flex-basis:100%}
            .ppf-footer-note:empty{display:none}
            .ppf-footer .btn-primary{min-width:0;flex:2}
            .ppf-footer .btn-secondary{flex:1}
        }
        .ppf-corr{background:#fff;border:1px solid #fecdca;border-radius:14px;box-shadow:0 1px 3px rgba(16,24,40,.04)}
        .ppf-corr .ppf-head{background:#fff6f5;border-radius:14px 14px 0 0;border-bottom-color:#fee4e2}
        .ppf-corr-stage{margin-top:10px}
        .ppf-corr-stage:first-child{margin-top:0}
        .ppf-corr-stage h4{margin:0 0 6px;font-size:11px;font-weight:900;color:#344054}
        .ppf-corr-item{border:1px solid #f2f4f7;border-left:3px solid #e30613;border-radius:9px;padding:9px 11px;margin-top:6px;font-size:11px;color:#344054;line-height:1.5}
        .ppf-corr-item b{color:#101828}
        .ppf-flex{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 12px;padding:12px 14px;border:1.5px solid #f59e0b;border-radius:12px;background:#fffbeb;color:#78350f}
        .ppf-flex span{font-size:10px;font-weight:900;letter-spacing:.04em;text-transform:uppercase;color:#b45309}
        .ppf-flex b{font-size:15px;font-weight:900;color:#78350f}
        .ppf-flex small{flex-basis:100%;font-size:11px;color:#92400e}
        .ppf-flex.is-late{border-color:#dc2626;background:#fef2f2}.ppf-flex.is-late span,.ppf-flex.is-late b,.ppf-flex.is-late small{color:#b91c1c}
        .ppf-corr-code{display:inline-block;margin-right:6px;padding:2px 7px;border-radius:999px;background:#fff1f2;color:#b42318;font-size:9px;font-weight:900}
        .ppf-ver{flex:0 0 auto;padding:3px 8px;border-radius:999px;background:#f2f4f7;color:#475467;font-size:9px;font-weight:900}
        .ppf-group{margin:16px 0 0;font-size:12px;font-weight:800;color:#101828}
        .ppf-group-sub{margin:2px 0 8px;font-size:11px;color:#667085}
        .ppf-row.is-removed .ppf-main{color:#98a2b3}
        .ppf-row.is-removed .ppf-file-meta b,.ppf-row[data-ppf-group=previous] .ppf-file-meta b{color:#667085}
        .ppf-ver.is-new{background:#ecfdf3;color:#067647}
        @media(min-width:1200px){.ppf-grid.is-correction{grid-template-areas:'links files' 'note files'}.ppf-notecard{grid-area:note}}
        @media(prefers-reduced-motion:reduce){.ppf *{transition:none!important}}
        /* Six-stage Designer verification (stepper dialog) */
        .ppf-vback{position:fixed;inset:0;z-index:300;background:rgba(23,23,23,.5);display:flex;align-items:center;justify-content:center;padding:16px}
        .ppf-vback-inner{z-index:310}
        .ppf-vdialog{width:100%;max-width:1040px;max-height:calc(100vh - 32px);overflow-y:auto;background:#fff;border-radius:16px;padding:20px 22px;box-shadow:0 24px 60px rgba(0,0,0,.25);color:#333}
        .ppf-vconfirm{max-width:520px}
        .ppf-vhead{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:14px}
        .ppf-vhead h3{margin:0 0 3px;font-size:17px;font-weight:800;color:#171717}
        .ppf-vhead p{margin:0;font-size:12px;color:#667085}
        .ppf-vclose{border:0;background:#f5f5f5;width:32px;height:32px;border-radius:50%;font-size:20px;line-height:1;cursor:pointer;color:#333}
        .ppf-stepper{display:grid;grid-template-columns:repeat(6,minmax(96px,1fr));list-style:none;margin:0 0 16px;padding:0 0 4px;overflow-x:auto}
        .ppf-vstep{position:relative}
        .ppf-vstep::before{content:'';position:absolute;top:16px;left:calc(-50% + 25px);width:calc(100% - 50px);height:2px;border-radius:2px;background:#e5e5e5}
        .ppf-vstep:first-child::before{display:none}
        .ppf-vstep.is-green::before{background:#2e7d32}
        .ppf-vstep button{position:relative;width:100%;display:flex;flex-direction:column;align-items:center;gap:6px;border:0;background:transparent;padding:0 4px;font:inherit;cursor:pointer}
        .ppf-vdot{width:34px;height:34px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:800;background:#fff;border:2px solid #d4d4d4;color:#737373;transition:background-color .2s,border-color .2s,box-shadow .2s}
        .ppf-vlabel{font-size:11px;font-weight:700;color:#525252;text-align:center;line-height:1.3}
        .ppf-vstep.is-green .ppf-vdot{background:#2e7d32;border-color:#2e7d32;color:#fff}
        .ppf-vstep.is-red .ppf-vdot{background:#e53935;border-color:#e53935;color:#fff}
        .ppf-vstep.is-blue .ppf-vdot{background:#2563eb;border-color:#2563eb;color:#fff}
        .ppf-vstep.is-grey .ppf-vdot{background:#f5f5f5;border-color:#d4d4d4;color:#737373}
        .ppf-vstep.is-current .ppf-vdot{box-shadow:0 0 0 4px rgba(37,99,235,.18)}
        .ppf-vdot svg{width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:3;stroke-linecap:round;stroke-linejoin:round}
        .ppf-vstep.is-current.is-green .ppf-vdot{box-shadow:0 0 0 4px rgba(46,125,50,.18)}
        .ppf-vstep.is-current.is-red .ppf-vdot{box-shadow:0 0 0 4px rgba(229,57,53,.18)}
        .ppf-vstep.is-current .ppf-vlabel{color:#171717}
        .ppf-vstage h4{margin:0 0 10px;font-size:14px;font-weight:800;color:#171717}
        .ppf-vitems{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:8px}
        .ppf-vitems li{border:1px solid #e5e5e5;border-radius:10px;transition:border-color .15s,background-color .15s}
        .ppf-vitems li:has(input:checked){border-color:#bbf7d0;background:#f0fdf4}
        .ppf-vitems li.is-bad:not(:has(input:checked)){border-color:#fecaca;background:#fef2f2}
        .ppf-vitems label{display:flex;align-items:center;gap:12px;padding:12px 14px;cursor:pointer}
        .ppf-vitems input[type=checkbox]{width:20px;height:20px;flex:0 0 20px;accent-color:#2e7d32;cursor:pointer}
        .ppf-vtext{font-size:13px;color:#171717}
        .ppf-vitems input:focus-visible{outline:2px solid #171717;outline-offset:2px}
        .ppf-vactions{display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin-top:14px}
        .ppf-vspacer{flex:1}
        .ppf-vactions .btn{min-height:40px}
        .ppf-vfinal{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:14px;padding:12px 14px;border:1px solid #bbf7d0;background:#f0fdf4;border-radius:12px;font-size:13px;color:#14532d}
        .ppf-vsum{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 16px;margin:14px 0 0}
        .ppf-vsum dt{font-size:10px;font-weight:700;color:#667085}
        .ppf-vsum dd{margin:2px 0 0;font-size:13px;font-weight:700;color:#171717;word-break:break-word}
        .ppf-vgood{color:#2e7d32!important}
        .ppf-vconfirm h3{margin:0 0 8px;font-size:17px;font-weight:800}
        .ppf-vconfirm p{margin:0;font-size:13px;line-height:1.5}
        @media (max-width:640px){
            .ppf-vback{padding:0;align-items:stretch}
            .ppf-vdialog{max-width:none;max-height:none;height:100%;border-radius:0;padding:16px}
            .ppf-stepper{grid-template-columns:repeat(6,100px)}
            .ppf-vsum{grid-template-columns:1fr}
            .ppf-vactions .btn{flex:1 1 40%}
        }
    </style>

    @if($correctionMode)
        <section class="ppf-corr" aria-labelledby="ppfCorrTitle" data-testid="ppf-corrections">
            <div class="ppf-head">
                <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg></span>
                <div class="ppf-head-text">
                    <h3 class="ppf-title" id="ppfCorrTitle">Operations Correction Request</h3>
                    <div class="ppf-sub">Fix every remark below, upload the revised creative as Version {{ $uploadVersion }} and resubmit. The Print Job ID {{ $task->task_id }} stays the same.</div>
                </div>
            </div>
            <div class="ppf-body">
                {{-- Set by the Operational Team when it returned the job for correction. --}}
                @if($reworkDeadline)
                    <div class="ppf-flex {{ $reworkDeadline->isPast() ? 'is-late' : '' }}" role="note" data-testid="ppf-rework-deadline">
                        <span>Rework Deadline &middot; set by Operations</span>
                        <b>{{ $reworkDeadline->format('d M Y, g:i A') }}</b>
                        <small>{{ $reworkDeadline->isPast() ? 'This deadline has passed. Resubmit the corrected files as soon as possible.' : 'Resubmit the corrected files before this time.' }}</small>
                    </div>
                @endif
                @if($task->printing_method === 'in_house' && $task->flex_ready_deadline_at)
                    <div class="ppf-flex" role="note" data-testid="ppf-flex-deadline">
                        <span>Flex Ready Deadline &middot; set by Operations</span>
                        <b>{{ $task->flex_ready_deadline_at->format('d M Y, g:i A') }}</b>
                        <small>In-house printing. The corrected file must be resubmitted in time for the print to be ready by then.</small>
                    </div>
                @elseif($task->printing_method === 'outsource')
                    <div class="ppf-flex" role="note" data-testid="ppf-flex-deadline"><span>Production Method &middot; set by Operations</span><b>Outsource</b></div>
                @endif
                @forelse($openRemarks->groupBy('stage_key') as $stageKey => $stageRemarks)
                    <div class="ppf-corr-stage">
                        <h4>{{ \App\Support\Operations\ReviewChecklist::stageLabel($stageKey) }}</h4>
                        @foreach($stageRemarks as $remark)
                            <div class="ppf-corr-item">
                                <span class="ppf-corr-code">{{ $remark->remark_code }}</span><b>{{ $remark->item_label }}</b><br>
                                <b>Issue:</b> {{ $remark->issue }}<br>
                                <b>Correction:</b> {{ $remark->instruction }}
                            </div>
                        @endforeach
                    </div>
                @empty
                    <div class="ppf-empty">No open remarks.</div>
                @endforelse
            </div>
        </section>
    @endif

    {{-- In-house: BD returned the printing files. The remarks to fix, as in an Operations correction. --}}
    @if($inhouseRemarks->isNotEmpty())
        <section class="ppf-card ppf-corr" aria-labelledby="ppfBdRemarksTitle" data-testid="ppf-bd-remarks">
            <div class="ppf-head"><div class="ppf-head-text"><h3 class="ppf-title" id="ppfBdRemarksTitle">BD Rework &middot; {{ $inhouseRemarks->count() }} {{ $inhouseRemarks->count() === 1 ? 'item' : 'items' }} to fix</h3><div class="ppf-sub">Returned by {{ $inhouseRemarks->first()->creator?->name ?? 'BD' }} on {{ $inhouseRemarks->first()->created_at?->format('d M Y, g:i A') }}. Fix the printing files, then click Move to BD.</div></div></div>
            <div class="ppf-body">
                @foreach($inhouseRemarks->groupBy('stage_key') as $stageKey => $stageRemarks)
                    <div class="ppf-corr-stage">
                        <h4>{{ \App\Support\Operations\ReviewChecklist::stageLabel($stageKey) }}</h4>
                        @foreach($stageRemarks as $remark)
                            <div class="ppf-corr-item"><b>{{ $remark->item_label }}</b><br><b>Reason:</b> {{ $remark->issue }}<br><b>Remarks:</b> {{ $remark->instruction }}</div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <div class="ppf-grid {{ $correctionMode ? 'is-correction' : '' }}">
    <section class="ppf-card ppf-links" aria-labelledby="ppfLinksTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfLinksTitle">WeTransfer Link(s) @unless($correctionMode) <span style="color:#b4232f" aria-hidden="true">*</span>@endunless</h3>
                <div class="ppf-sub">{{ $correctionMode ? 'Earlier links are kept. Add a revised link if the corrected files are on WeTransfer.' : ($inhouseJob ? 'Add the download links BD will check.' : 'Add the download links Operations will need.').' At least one link is required. Links are saved as you add them.' }}</div>
            </div>
            <span class="ppf-count {{ $links !== [] ? 'is-ok' : '' }}" role="status">{{ count($links) }} saved</span>
        </div>
        <div class="ppf-body">
            <div class="ppf-field">
                <input class="premium-input" type="text" placeholder="https://we.tl/…" aria-label="WeTransfer link" wire:model="linkInput" wire:keydown.enter.prevent="addLink" @error('linkInput') aria-invalid="true" @enderror>
                <button type="button" class="btn btn-secondary" wire:click="addLink" wire:loading.attr="disabled">Add Link</button>
            </div>
            @error('linkInput')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror

            @foreach($links as $i => $url)
                <div class="ppf-row" wire:key="ppf-link-{{ $i }}-{{ md5($url) }}">
                    <span class="ppf-badge" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                    @if($editingIndex === $i)
                        <input class="premium-input ppf-main" type="text" aria-label="Edit WeTransfer link" wire:model="editingValue" wire:keydown.enter.prevent="updateLink">
                        <button type="button" class="btn btn-primary ppf-btn" wire:click="updateLink" wire:loading.attr="disabled">Save</button>
                        <button type="button" class="btn btn-secondary ppf-btn" wire:click="cancelEdit">Cancel</button>
                    @else
                        <a class="ppf-main" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $url }}</a>
                        @unless($correctionMode)
                        <button type="button" class="btn btn-secondary ppf-btn" wire:click="editLink({{ $i }})">Edit</button>
                        <button type="button" class="btn btn-danger ppf-btn" wire:click="removeLink({{ $i }})" wire:confirm="Remove this link?" wire:loading.attr="disabled">Remove</button>
                        @endunless
                    @endif
                </div>
            @endforeach
            @error('editingValue')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
            @if($links === [])<div class="ppf-empty">No WeTransfer link added yet.</div>@endif
        </div>
    </section>

    <section class="ppf-card ppf-files" aria-labelledby="ppfFilesTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.4 11-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8L15 6.1"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfFilesTitle">Attachments @unless($correctionMode) <span style="color:#b4232f" aria-hidden="true">*</span>@endunless</h3>
                <div class="ppf-sub">{{ $correctionMode ? 'Remove the wrong files and upload the corrected ones (Version '.$uploadVersion.'). Earlier files are kept as history.' : 'Printing files for '.($inhouseJob ? 'BD' : 'Operations').' (PNG / JPG / JPEG). At least one file is required.' }}</div>
            </div>
            <span class="ppf-count {{ $files !== [] ? 'is-ok' : '' }}" role="status">{{ count($files) }} saved</span>
        </div>
        <div class="ppf-body">
            {{-- Outside wire:ignore, so the picker always validates against the current saved files. --}}
            <span id="ppfSavedFiles" hidden data-files="{{ json_encode(array_values(array_map(fn ($f) => ['name' => $f['name'], 'size' => (int) ($f['size'] ?? 0)], array_filter($files, fn ($f) => \App\Services\Operations\OperationsReworkService::fileVersion($f) === $uploadVersion)))) }}"></span>
            <div wire:ignore>
                <label class="ppf-drop" id="ppfDrop" for="ppfUploadInput">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/></svg>
                    <strong>Drag and drop files here, or <em>browse</em></strong>
                    <span>PNG, JPG or JPEG only. Up to {{ \App\Services\PrintingFileUploadPolicy::MAX_FILES }} files, 350 MB in total. A Print Details image is read automatically.</span>
                    <input type="file" id="ppfUploadInput" class="ppf-file-input" accept=".png,.jpg,.jpeg,image/png,image/jpeg" multiple>
                </label>
                <details class="ppf-help">
                    <summary>Supported formats and limits</summary>
                    <div>The 350 MB total includes files already saved. PDF, ZIP, CDR, PSD and other formats are not accepted.<br>
                    {{ strtoupper(implode(', ', \App\Services\PrintingFileUploadPolicy::EXTENSIONS)) }}</div>
                </details>
                <div id="ppfUploadNotice" class="mf-notice" role="alert"></div>
                <div id="ppfUploadList"></div>
            </div>
            @if(trim((string) $uploadIds) !== '')
                <div style="margin-top:12px">
                    <button type="button" class="btn btn-secondary" wire:click="saveAttachments" wire:loading.attr="disabled" wire:target="saveAttachments">Save uploaded files</button>
                </div>
            @endif
            @error('uploadIds')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror

            @php
                // Correction: the new files first, then everything Operations already received (history).
                $versionOf = fn ($f) => \App\Services\Operations\OperationsReworkService::fileVersion($f);
                $fileGroups = $correctionMode
                    ? ['new' => array_filter($files, fn ($f) => $versionOf($f) === $uploadVersion), 'previous' => array_filter($files, fn ($f) => $versionOf($f) !== $uploadVersion)]
                    : ['all' => $inhouseJob ? array_filter($files, fn ($f) => empty($f['removed_at'])) : $files];
            @endphp
            @foreach($fileGroups as $groupKey => $groupFiles)
                @if($groupKey !== 'all' && ($groupFiles !== [] || $groupKey === 'new'))
                    <h4 class="ppf-group">{{ $groupKey === 'new' ? 'Corrected files for this resubmission' : 'Previous submission files' }}</h4>
                    <p class="ppf-group-sub">{{ $groupKey === 'new' ? 'Only these files become the active files when you resubmit.' : 'Kept as history. They are replaced by your corrected files when you resubmit.' }}</p>
                @endif
                @if($groupKey === 'new' && $groupFiles === [])<div class="ppf-empty">No corrected file saved yet.</div>@endif
            @foreach($groupFiles as $i => $file)
                @php $fileVersion = $versionOf($file); $isRemoved = $groupKey === 'previous' && ! empty($file['removed_at']); @endphp
                <div class="ppf-row {{ $isRemoved ? 'is-removed' : '' }}" wire:key="ppf-file-{{ $i }}-{{ md5($file['path']) }}" data-ppf-group="{{ $groupKey }}">
                    <span class="ppf-badge">{{ strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                    <span class="ppf-main">
                        {{ $file['name'] }}
                        <span class="ppf-file-meta">@if(! empty($file['size'])){{ \App\Services\Operations\SubmissionOverview::size((int) $file['size']) }} · @endif<b>{{ $isRemoved ? 'Removed from active submission' : ($groupKey === 'previous' ? 'Submitted earlier' : '✓ Saved') }}</b></span>
                    </span>
                    @if($correctionMode || $fileVersion > 1)<span class="ppf-ver {{ $fileVersion === $uploadVersion ? 'is-new' : '' }}">V{{ $fileVersion }}</span>@endif
                    <a class="btn btn-secondary ppf-btn" href="{{ route('tasks.printing-attachments.download', [$task, $i]) }}">Download</a>
                    @if($groupKey !== 'previous')
                    <button type="button" class="btn btn-danger ppf-btn" wire:click="removeAttachment({{ $i }})" wire:confirm="Remove this file?" wire:loading.attr="disabled">Remove</button>
                    @elseif($fileVersion === $submittedVersion && ! $isRemoved)
                    <button type="button" class="btn btn-danger ppf-btn" wire:click="removeAttachment({{ $i }})" wire:confirm="Remove this file from the active submission? It stays in the history." wire:loading.attr="disabled">Remove</button>
                    @endif
                </div>
            @endforeach
            @endforeach
            @if($files === [])<div class="ppf-empty">No printing files saved yet. The original task attachments stay on the task.</div>@endif
        </div>
    </section>

    @if($correctionMode)
    <section class="ppf-card ppf-notecard" aria-labelledby="ppfNoteTitle">
        <div class="ppf-head">
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfNoteTitle">Note to Operations <span style="font-weight:600;color:#667085">(optional)</span></h3>
                <div class="ppf-sub">What you changed. Printing Details and the Operations Team stay as submitted.</div>
            </div>
        </div>
        <div class="ppf-body">
            <textarea class="premium-input" rows="3" maxlength="1000" wire:model="resubmitNote" placeholder="e.g. Corrected the event name and phone number." style="width:100%;min-height:80px"></textarea>
            @error('resubmitNote')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
        </div>
    </section>
    @else
    {{-- In-house project: no Operations Team; the files go to BD (Send to BD). --}}
    @if(! $inhouseJob)
    <section class="ppf-card ppf-teamcard" aria-labelledby="ppfTeamTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfTeamTitle">Select Operations Team <span style="color:#b4232f" aria-hidden="true">*</span></h3>
                <div class="ppf-sub">This ticket will be handed over to the team you choose.</div>
            </div>
        </div>
        <div class="ppf-body">
            @error('vertical')<div class="ppf-error" role="alert" data-testid="ppf-vertical-error">{{ $message }}</div>@enderror
            <div class="ppf-team-wrap @error('operationsTeam') has-error @enderror">
                <div class="ppf-team" wire:ignore
                    x-data="{
                        teams: @js($teams),
                        value: @js($operationsTeam),
                        query: '',
                        open: false,
                        active: 0,
                        up: false,
                        maxH: 230,
                        init() { this.query = this.teams[this.value] || ''; },
                        get matches() {
                            const q = this.query.trim().toLowerCase();
                            const all = Object.entries(this.teams);
                            return (!q || this.query === this.teams[this.value]) ? all : all.filter(([, label]) => label.toLowerCase().includes(q));
                        },
                        // Opens towards whichever side has room, between the viewport edge and the action footer.
                        place() {
                            if (!this.open) return;
                            const input = this.$refs.input.getBoundingClientRect();
                            const footer = this.$root.closest('.ppf').querySelector('.ppf-footer').getBoundingClientRect();
                            const bottom = footer.top >= input.bottom ? Math.min(footer.top, innerHeight) : innerHeight;
                            const below = bottom - input.bottom - 11, above = input.top - 11;
                            const want = Math.min(Math.max(this.matches.length, 1) * 40 + 12, 230);
                            this.up = below < want && above > below;
                            this.maxH = Math.max(48, Math.min(230, this.up ? above : below));
                        },
                        reveal() {
                            this.place();
                            requestAnimationFrame(() => requestAnimationFrame(() => {
                                const list = this.$refs.list, el = list.querySelectorAll('.ppf-option')[this.active];
                                if (!el) return;
                                if (el.offsetTop < list.scrollTop) list.scrollTop = el.offsetTop;
                                else if (el.offsetTop + el.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = el.offsetTop + el.offsetHeight - list.clientHeight;
                            }));
                        },
                        show() {
                            if (!this.open) this.active = Math.max(0, this.matches.findIndex(([k]) => k === this.value));
                            this.open = true;
                            this.reveal();
                        },
                        choose(key) {
                            this.value = key; this.query = this.teams[key]; this.open = false;
                            $wire.operationsTeam = key;
                            const wrap = this.$root.closest('.ppf-team-wrap');
                            wrap.classList.remove('has-error');
                            wrap.querySelectorAll('.ppf-error').forEach(e => e.style.display = 'none');
                        },
                        typed() { this.open = true; this.active = 0; if (this.value) { this.value = ''; $wire.operationsTeam = ''; } this.reveal(); },
                        move(step) {
                            if (!this.open) return this.show();
                            const n = this.matches.length;
                            if (n) this.active = (this.active + step + n) % n;
                            this.reveal();
                        },
                        close() { this.open = false; this.query = this.teams[this.value] || ''; },
                    }"
                    :class="{ 'is-open': open, 'is-up': open && up }"
                    @click.outside="if (open) close()"
                    @scroll.window.capture="place()" @resize.window="place()">
                    <input class="premium-input" id="ppfTeamInput" x-ref="input" @disabled($teamLocked) type="text" role="combobox" autocomplete="off"
                        aria-labelledby="ppfTeamTitle" aria-autocomplete="list" aria-controls="ppfTeamList" aria-required="true"
                        :aria-expanded="open" :aria-activedescendant="open && matches.length ? 'ppfTeam-' + matches[active]?.[0] : null"
                        placeholder="Search or select a team…"
                        x-model="query" @input="typed()" @focus="show(); $el.select()" @click="show()"
                        @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
                        @keydown.enter.prevent="if (open && matches[active]) choose(matches[active][0])"
                        @keydown.escape="close()" @keydown.tab="close()">
                    <svg class="ppf-team-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    <ul class="ppf-options" id="ppfTeamList" x-ref="list" :style="{ maxHeight: maxH + 'px' }" role="listbox" aria-labelledby="ppfTeamTitle" x-show="open" x-cloak style="display:none">
                        <template x-for="([key, label], i) in matches" :key="key">
                            <li class="ppf-option" role="option" :id="'ppfTeam-' + key" :data-team="key" :aria-selected="key === value" :class="{ 'is-active': i === active }" @mousemove="active = i" @click="choose(key)" x-text="label"></li>
                        </template>
                        <li class="ppf-nomatch" x-show="!matches.length">No team matches your search.</li>
                    </ul>
                </div>
                @error('operationsTeam')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <noscript>{{ implode(', ', $teams) }}</noscript>
        </div>
    </section>
    @endif

    <section class="ppf-card ppf-printcard" aria-labelledby="ppfPrintTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfPrintTitle">Print Details <span style="color:#b4232f" aria-hidden="true">*</span></h3>
                <div class="ppf-sub">Upload the Print Details image under Attachments. Print types and square feet are read from it and shown to {{ $inhouseJob ? 'BD' : 'Operations' }}. At least one row is required to move the ticket to {{ $inhouseJob ? 'BD' : 'Operations' }}.</div>
            </div>
            <span class="ppf-count {{ $detailRows !== [] ? 'is-ok' : '' }}" role="status">{{ count($detailRows) }} artwork(s)@if($detailRows !== []) · {{ number_format($grandTotal, 2) }} sq.ft @endif</span>
            <button type="button" class="btn btn-secondary ppf-btn" wire:click="addDetailRow">+ Add row</button>
        </div>
        <div class="ppf-body">
            {{-- OCR extraction of the uploaded Print Details image: reviewed and corrected here before submission. --}}
            <div class="ppf-ocr" data-testid="ppf-ocr">
                <div id="ppfOcrStatus" class="ppf-ocr-status" role="status" aria-live="polite" wire:ignore></div>
                @if($ocrMessage !== '')<div class="{{ $ocrFailed ? 'ppf-error' : 'ppf-ocr-ok' }}" role="status" data-testid="ppf-ocr-message">{{ $ocrMessage }}</div>@endif
                @error('detailRows')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
                @if($detailRows === [])
                    <div class="ppf-ocr-empty"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9h18M3 15h18M9 3v18"/><rect x="3" y="3" width="18" height="18" rx="3"/></svg><b>No artwork rows yet</b><span>Upload the Print Details image under Attachments and the rows appear here.</span></div>
                @endif
                @if($detailRows !== [])
                <div class="ppf-ocr-scroll">
                    <table class="ppf-ocr-table">
                        <thead><tr><th>S.No</th><th>File Name</th><th>Print Type</th><th>Width (in)</th><th>Height (in)</th><th>Sq.ft</th><th></th></tr></thead>
                        <tbody>
                        @foreach($detailRows as $i => $row)
                            @php $bad = in_array($i, $badRows, true); @endphp
                            <tr wire:key="ppf-row-{{ $i }}" class="{{ $bad ? 'is-bad' : ($row['low_confidence'] ? 'is-low' : '') }}" data-testid="ppf-ocr-row">
                                <td><input class="premium-input" type="text" maxlength="10" aria-label="S.No" wire:model.blur="detailRows.{{ $i }}.sno"></td>
                                <td><input class="premium-input" type="text" maxlength="250" aria-label="File Name" wire:model.blur="detailRows.{{ $i }}.file_name">@if($row['note'])<small>{{ $row['note'] }}</small>@endif</td>
                                <td><input class="premium-input" type="text" maxlength="150" aria-label="Print Type" wire:model.blur="detailRows.{{ $i }}.print_type"></td>
                                <td><input class="premium-input" type="number" min="0.01" step="0.01" inputmode="decimal" aria-label="Width in inches" wire:model.blur="detailRows.{{ $i }}.width"></td>
                                <td><input class="premium-input" type="number" min="0.01" step="0.01" inputmode="decimal" aria-label="Height in inches" wire:model.blur="detailRows.{{ $i }}.height"></td>
                                <td class="ppf-ocr-sq" data-testid="ppf-ocr-sqft">{{ $row['sq_ft'] !== null ? number_format($row['sq_ft'], 2) : '—' }}</td>
                                <td><button type="button" class="btn btn-danger ppf-btn" wire:click="removeDetailRow({{ $i }})" wire:confirm="Remove this row?">×</button></td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                            @if($sectionTotals->count() > 1)
                                @foreach($sectionTotals as $name => $t)
                                    <tr class="ppf-ocr-sec"><td colspan="5">{{ $name }} · {{ $t['count'] }} artwork(s)</td><td>{{ number_format($t['sq_ft'], 2) }}</td><td></td></tr>
                                @endforeach
                            @endif
                            <tr class="ppf-ocr-total"><td colspan="5">Grand total ({{ count($detailRows) }} artwork(s))</td><td data-testid="ppf-ocr-total">{{ number_format($grandTotal, 2) }}</td><td></td></tr>
                        </tfoot>
                    </table>
                </div>
                <div style="margin-top:8px"><button type="button" class="btn btn-secondary ppf-btn" wire:click="clearDetailRows" wire:confirm="Clear the whole table?">Clear table</button></div>
                @endif
            </div>
        </div>
    </section>

    @endif
    </div>

    <div class="ppf-footer">
        <div class="ppf-footer-note">@error('handover')<div class="ppf-error" role="alert">{{ $message }}</div>@else @error('resubmit')<div class="ppf-error" role="alert">{{ $message }}</div>@else<span x-show="uploading" x-cloak style="display:none">Files are still uploading…</span>@enderror @enderror</div>
        <a class="btn btn-secondary" href="{{ $cancelUrl }}">Cancel</a>
        @if($correctionMode)
        <button type="button" class="btn btn-primary" wire:click="resubmitToOperations" wire:loading.attr="disabled" wire:target="resubmitToOperations" :disabled="uploading" data-testid="ppf-resubmit">
            <span wire:loading.remove wire:target="resubmitToOperations">Resubmit to Operations</span>
            <span wire:loading wire:target="resubmitToOperations">Resubmitting…</span>
        </button>
        @else
        @if($needsNewFile)<span class="ppf-newfile-hint" data-testid="ppf-newfile-hint">Upload the corrected printing file to enable Move to BD.</span>@endif
        <button type="button" class="btn btn-primary" wire:click="startVerification" wire:loading.attr="disabled" wire:target="startVerification" :disabled="uploading || @js($needsNewFile)" @disabled($needsNewFile) data-testid="ppf-move">
            <span wire:loading.remove wire:target="startVerification">{{ $inhouseJob ? 'Move to BD' : 'Move to Operations' }}</span>
            <span wire:loading wire:target="startVerification">Checking…</span>
        </button>
        @endif
    </div>

    @if($verifying)
    @php
        $stageKeys = array_keys($stageDefs);
        $stageIndex = array_search($stage, $stageKeys, true);
        $prevStage = $stageKeys[$stageIndex - 1] ?? null;
        $nextStage = $stageKeys[$stageIndex + 1] ?? null;
        $allVerified = $verifiedCount === count($stageKeys);
        $def = $stageDefs[$stage];
    @endphp
    <div class="ppf-vback" x-data="{ confirm: false }" @keydown.escape.window="confirm ? confirm = false : $wire.closeVerification()" data-testid="ppf-verify">
        <div class="ppf-vdialog" role="dialog" aria-modal="true" aria-labelledby="ppfVTitle">
            <div class="ppf-vhead">
                <div>
                    <h3 id="ppfVTitle">Verify before handover</h3>
                    <p>Complete all six stages. <b data-testid="ppf-vcount">{{ $verifiedCount }} of 6 stages verified</b></p>
                </div>
                <button type="button" class="ppf-vclose" wire:click="closeVerification" aria-label="Close verification">&times;</button>
            </div>

            <ol class="ppf-stepper" data-testid="ppf-stepper">
                @foreach($stageDefs as $key => $d)
                    @php($c = $checkStates[$key]['colour'])
                    <li class="ppf-vstep is-{{ $c }} {{ $key === $stage ? 'is-current' : '' }}" data-stage="{{ $key }}" data-colour="{{ $c }}">
                        <button type="button" wire:click="openVerificationStage('{{ $key }}')" wire:loading.attr="disabled" aria-current="{{ $key === $stage ? 'step' : 'false' }}" title="{{ $d['label'] }}">
                            <span class="ppf-vdot">@if($c === 'green')<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg><span class="sr-only">Verified</span>@elseif($c === 'red')<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17"/></svg><span class="sr-only">Not verified</span>@else{{ $loop->iteration }}@endif</span>
                            <span class="ppf-vlabel">{{ $d['short'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ol>

            <div class="ppf-vstage" wire:key="vstage-{{ $stage }}" data-testid="ppf-vstage" data-stage-key="{{ $stage }}">
                <h4>Stage {{ $stageIndex + 1 }} of 6 &middot; {{ $def['label'] }}</h4>
                <ul class="ppf-vitems">
                    @foreach($def['items'] as $itemKey => $label)
                        <li data-item="{{ $itemKey }}" class="{{ ($checkStates[$stage]['results'][$itemKey] ?? '') === 'not_verified' ? 'is-bad' : '' }}">
                            <label>
                                <input type="checkbox" wire:model="checked.{{ $itemKey }}">
                                <span class="ppf-vtext">{{ $label }}</span>
                            </label>
                        </li>
                    @endforeach
                </ul>
                @error('results')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
                @error('handover')<div class="ppf-error" role="alert" data-testid="ppf-verr">{{ $message }}</div>@enderror
                @error('vertical')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
                @error('operationsTeam')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
            </div>

            <div class="ppf-vactions">
                <button type="button" class="btn btn-secondary" @disabled(! $prevStage) @if($prevStage) wire:click="openVerificationStage('{{ $prevStage }}')" @endif data-testid="ppf-vprev">&larr; Previous Stage</button>
                <span class="ppf-vspacer"></span>
                @if($nextStage)
                    <button type="button" class="btn btn-primary" wire:click="openVerificationStage('{{ $nextStage }}')" wire:loading.attr="disabled" data-testid="ppf-vnext">Next Stage &rarr;</button>
                @else
                    {{-- Last stage: Save Verification; once all six are verified, Confirm & Move to Operations appears. --}}
                    <button type="button" class="btn btn-primary" wire:click="saveVerification" wire:loading.attr="disabled" wire:target="saveVerification" data-testid="ppf-vsave">Save Verification</button>
                @endif
            </div>

            @if($allVerified && ! $nextStage)
                <div class="ppf-vfinal" data-testid="ppf-vfinal">
                    <span><b>All six stages are verified.</b> The project is ready to hand over.</span>
                    <button type="button" class="btn btn-primary" @click="confirm = true" data-testid="ppf-vconfirm">{{ $inhouseJob ? 'Confirm & Move to BD' : 'Confirm & Move to Operations' }}</button>
                </div>
            @endif
        </div>

        @if($allVerified)
        <div class="ppf-vback ppf-vback-inner" x-show="confirm" x-cloak style="display:none" @click.self="confirm = false">
            <div class="ppf-vdialog ppf-vconfirm" role="alertdialog" aria-modal="true" aria-labelledby="ppfCTitle" data-testid="ppf-confirm-dialog">
                @if($inhouseJob)
                <h3 id="ppfCTitle">Move to BD?</h3>
                <p>All six verification stages have been completed successfully. This In-house project goes to {{ $task->assigner?->name ?? 'the BD' }} to check and move to Print File.</p>
                @else
                <h3 id="ppfCTitle">Hand over to Operations?</h3>
                <p>All six verification stages have been completed successfully. Are you sure you want to hand over this project to the Operational Team?</p>
                @endif
                <dl class="ppf-vsum">
                    <div><dt>Task / Project</dt><dd>{{ $task->task_id }}</dd></div>
                    <div><dt>Project Number</dt><dd>{{ $task->zoho_project_number ?: '—' }}</dd></div>
                    <div><dt>Client Name</dt><dd>{{ $task->party_name ?: '—' }}</dd></div>
                    <div><dt>Vertical</dt><dd>{{ $verticalLabel }}</dd></div>
                    @if($inhouseJob)<div><dt>Goes to</dt><dd>{{ $task->assigner?->name ?? 'BD' }} (BD)</dd></div>@else<div><dt>Operations Team</dt><dd>{{ $teams[$operationsTeam] ?? '—' }}</dd></div>@endif
                    <div><dt>Verification Status</dt><dd class="ppf-vgood">6 of 6 Completed</dd></div>
                </dl>
                <div class="ppf-vactions">
                    <span class="ppf-vspacer"></span>
                    <button type="button" class="btn btn-secondary" @click="confirm = false">Cancel</button>
                    @if($inhouseJob)
                    <button type="button" class="btn btn-primary" wire:click="sendToBd" wire:loading.attr="disabled" wire:target="sendToBd" :disabled="uploading" data-testid="ppf-send-to-bd">
                        <span wire:loading.remove wire:target="sendToBd">Move to BD</span>
                        <span wire:loading wire:target="sendToBd">Moving…</span>
                    </button>
                    @else
                    <button type="button" class="btn btn-primary" wire:click="moveToOperations" wire:loading.attr="disabled" wire:target="moveToOperations" :disabled="uploading" data-testid="ppf-confirm-handover">
                        <span wire:loading.remove wire:target="moveToOperations">Confirm Handover</span>
                        <span wire:loading wire:target="moveToOperations">Moving…</span>
                    </button>
                    @endif
                </div>
            </div>
        </div>
        @endif
    </div>
    @endif

    <script>
        (function () {
            if (typeof AdinnMultiFileUpload === 'undefined') return;
            var input = document.getElementById('ppfUploadInput');
            if (!input || input.dataset.ready) return;
            input.dataset.ready = '1';
            var rules = @js([
                'maxFiles' => \App\Services\PrintingFileUploadPolicy::MAX_FILES,
                'maxCombined' => \App\Services\PrintingFileUploadPolicy::MAX_COMBINED_BYTES,
                'extensions' => \App\Services\PrintingFileUploadPolicy::EXTENSIONS,
                'blockedMimes' => \App\Services\PrintingFileUploadPolicy::BLOCKED_MIME_TYPES,
            ]);
            function validate(picked) {
                var ext = function (f) { return (f.name.indexOf('.') < 0 ? '' : f.name.split('.').pop()).toLowerCase(); };
                for (var i = 0; i < picked.length; i++) {
                    var f = picked[i], e = ext(f);
                    if (rules.extensions.indexOf(e) < 0) return '"' + f.name + '" is not allowed. Only PNG, JPG and JPEG images can be uploaded.';
                    if (!f.type || ['image/png', 'image/jpeg'].indexOf(f.type.toLowerCase()) < 0) return '"' + f.name + '" is not a PNG or JPEG image (detected ' + (f.type || 'unknown') + ').';
                    if (f.type && rules.blockedMimes.indexOf(f.type.toLowerCase()) >= 0) return '"' + f.name + '" is not a valid file of its type (detected ' + f.type + ').';
                    if (f.size < 1) return '"' + f.name + '" is empty.';
                    if (f.size > rules.maxCombined) return '"' + f.name + '" is larger than 350 MB.';
                }
                var all = JSON.parse(document.getElementById('ppfSavedFiles').dataset.files).concat(picked);
                if (all.length > rules.maxFiles) return 'You can attach up to ' + rules.maxFiles + ' files to a handover.';
                var total = all.reduce(function (sum, x) { return sum + x.size; }, 0);
                if (total > rules.maxCombined) return 'Attachments can total up to 350 MB, including files already saved.';
                return null;
            }
            // Presentation only: dropped files go through the same input and change handler as browsed ones.
            var drop = document.getElementById('ppfDrop');
            ['dragenter', 'dragover'].forEach(function (name) {
                drop.addEventListener(name, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
            });
            drop.addEventListener('dragleave', function (e) { if (!drop.contains(e.relatedTarget)) drop.classList.remove('is-over'); });
            drop.addEventListener('drop', function (e) {
                e.preventDefault();
                drop.classList.remove('is-over');
                if (!e.dataTransfer || !e.dataTransfer.files.length) return;
                input.files = e.dataTransfer.files;
                input.dispatchEvent(new Event('change'));
            });
            var list = document.getElementById('ppfUploadList');
            new MutationObserver(function () {
                list.querySelectorAll('.mf-row:not([data-ext])').forEach(function (row) {
                    var name = row.querySelector('.mf-name').textContent;
                    row.dataset.ext = name.indexOf('.') < 0 ? 'FILE' : name.split('.').pop().toUpperCase();
                });
            }).observe(list, { childList: true });
            // Print Details OCR: runs in the browser (tesseract.js, vendored under /vendor/tesseract), so nothing leaves
            // the server and no paid API is used. The recognised lines go to Livewire, which parses them and
            // computes every Sq. Ft. figure itself.
            (function () {
                var status = document.getElementById('ppfOcrStatus');
                if (!status) return; // correction mode has no Print Details table
                var base = '{{ asset('vendor/tesseract') }}', worker = null, loading = null;
                function say(t) { status.textContent = t || ''; }
                function component() {
                    var root = input.closest('[wire\\:id]');
                    return root && window.Livewire ? window.Livewire.find(root.getAttribute('wire:id')) : null;
                }
                function loadScript() {
                    if (window.Tesseract) return Promise.resolve();
                    return new Promise(function (ok, no) {
                        var s = document.createElement('script');
                        s.src = base + '/tesseract.min.js'; s.onload = ok; s.onerror = function () { no(new Error('The OCR engine could not be loaded.')); };
                        document.head.appendChild(s);
                    });
                }
                function getWorker() {
                    if (!loading) loading = loadScript().then(function () {
                        return window.Tesseract.createWorker('eng', 1, {
                            workerPath: base + '/worker.min.js', corePath: base, langPath: base, gzip: true, workerBlobURL: false,
                            logger: function (m) { if (m.status === 'recognizing text') say('Reading image… ' + Math.round(m.progress * 100) + '%'); },
                        });
                    }).then(function (w) { worker = w; return w; });
                    return loading;
                }
                // Very large artwork is scaled down (speed); tiny captions are scaled up (accuracy).
                function prepare(file) {
                    return createImageBitmap(file).then(function (bmp) {
                        var long = Math.max(bmp.width, bmp.height), scale = long > 4200 ? 4200 / long : (long < 1800 ? Math.min(2, 1800 / long) : 1);
                        var c = document.createElement('canvas'); c.width = Math.round(bmp.width * scale); c.height = Math.round(bmp.height * scale);
                        var g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height);
                        return c;
                    });
                }
                // Words are grouped into segments: a gap wider than 3x the text height, or a new "NN - " caption
                // number, starts a new segment, so side-by-side captions stay separate. Boxes are in scaled pixels.
                function linesOf(data) {
                    var out = [];
                    (data.blocks || []).forEach(function (b) { (b.paragraphs || []).forEach(function (p) { (p.lines || []).forEach(function (l) {
                        var words = (l.words || []).filter(function (w) { return w.text && w.text.trim() && w.bbox; });
                        if (!words.length) { if (l.text && l.text.trim()) out.push({ text: l.text, conf: l.confidence }); return; }
                        var seg = null;
                        function flush() { if (seg) out.push({ text: seg.t.join(' '), conf: seg.c / seg.t.length, x0: seg.x0, x1: seg.x1, y0: seg.y0, y1: seg.y1 }); seg = null; }
                        words.forEach(function (w, k) {
                            var bb = w.bbox, h = Math.max(1, bb.y1 - bb.y0), next = words[k + 1];
                            var starts = k > 0 && /^\d{1,3}$/.test(w.text) && next && /^[-–—]$/.test(next.text);
                            if (seg && (bb.x0 - seg.x1 > 3 * h || starts)) flush();
                            if (!seg) seg = { t: [], c: 0, x0: bb.x0, x1: bb.x1, y0: bb.y0, y1: bb.y1 };
                            seg.t.push(w.text); seg.c += w.confidence; seg.x1 = Math.max(seg.x1, bb.x1); seg.y0 = Math.min(seg.y0, bb.y0); seg.y1 = Math.max(seg.y1, bb.y1);
                        });
                        flush();
                    }); }); });
                    if (!out.length && data.text) data.text.split(/\n/).forEach(function (t) { out.push({ text: t, conf: data.confidence }); });
                    return out;
                }
                var queue = Promise.resolve();
                input.addEventListener('change', function () {
                    var picked = Array.prototype.slice.call(input.files || []).filter(function (f) { return ['image/png', 'image/jpeg'].indexOf((f.type || '').toLowerCase()) >= 0; });
                    picked.forEach(function (file) {
                        queue = queue.then(function () {
                            say('Preparing "' + file.name + '" for reading…');
                            return getWorker().then(function (w) { return prepare(file).then(function (c) { return w.recognize(c, {}, { blocks: true, text: true }); }); })
                                .then(function (res) { say(''); var c = component(); if (c) return c.call('ingestOcr', file.name, linesOf(res.data)); })
                                .catch(function (err) { say(''); var c = component(); if (c) c.call('reportOcrFailure', file.name, (err && err.message) || 'The image could not be processed.'); });
                        });
                    });
                });
            })();
            AdinnMultiFileUpload.init({
                input: input,
                list: document.getElementById('ppfUploadList'),
                notice: document.getElementById('ppfUploadNotice'),
                purpose: 'printing_file',
                validate: validate,
                taskId: {{ (int) $task->id }},
                resetEvent: 'printing-files-saved',
                onChange: function (ids, busy) {
                    window.dispatchEvent(new CustomEvent('printing-upload-state', { detail: { busy: busy } }));
                    var root = input.closest('[wire\\:id]');
                    var component = root && window.Livewire ? window.Livewire.find(root.getAttribute('wire:id')) : null;
                    if (component) component.set('uploadIds', ids);
                },
                urls: {
                    initiate: '{{ route('designer.uploads.initiate') }}',
                    active: '{{ route('designer.uploads.active') }}',
                    partUrl: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/part-url'; },
                    parts: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/parts'; },
                    complete: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/complete'; },
                },
            });
        })();
    </script>
</div>
