@once
<style>
    .orw{font-size:13px;color:#344054;line-height:1.5;min-width:0}
    .orw-card{border:1px solid #e4e7ec;border-radius:12px;background:#fff;min-width:0;margin-bottom:14px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
    .orw-head{display:flex;align-items:center;justify-content:space-between;gap:6px 12px;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid #eef0f3}
    .orw-head h3{margin:0;font-size:14px;font-weight:850;color:#101828}.orw-head small{display:block;font-size:11px;font-weight:500;color:#667085}
    .orw-body{padding:14px 16px}
    .orw-tag{display:inline-block;padding:3px 10px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap;background:#f2f4f7;color:#475467}
    .orw-tag.is-bad{background:#fee4e2;color:#912018}.orw-tag.is-ok{background:#d1fadf;color:#05603a}
    .orw-compare{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;align-items:start}
    .orw-stage+.orw-stage{margin-top:14px}.orw-stage h4{margin:0 0 5px;font-size:13px;font-weight:850;color:#101828}
    .orw ul{list-style:none;margin:0;padding:0}
    .orw-item{display:flex;gap:9px;align-items:flex-start;padding:5px 0;overflow-wrap:anywhere}
    .orw-item>div{flex:1;min-width:0}
    .orw-mark{flex:0 0 18px;width:18px;height:18px;margin-top:0;border-radius:50%;background:#d0d5dd;color:#fff}
    .orw-mark svg{display:block;width:100%;height:100%;fill:none;stroke:currentColor;stroke-width:3;stroke-linecap:round;stroke-linejoin:round}
    .orw-item.is-passed .orw-mark,.orw-item.is-corrected .orw-mark{background:#067647}
    .orw-item.is-failed .orw-mark{background:#d92d20}
    .orw-item.is-failed,.orw-item.is-corrected{margin:6px 0;padding:12px 14px;border-radius:10px;border:1px solid #fecdca;background:#fffbfa}
    .orw-item.is-corrected{border-color:#a6f4c5;background:#f6fef9}
    .orw-item.is-failed .orw-name{font-weight:800;color:#912018}.orw-item.is-corrected .orw-name{font-weight:800;color:#05603a}
    .orw-item.is-muted{color:#667085}
    .orw-note{margin:3px 0 0;white-space:pre-line;color:#344054}.orw-note b{color:#101828}
    .orw-check-name{margin:1px 0 0;color:#667085}
    .orw-say{margin-top:9px;padding:8px 12px;border-radius:8px;background:#fff;border:1px solid #eaecf0}.orw-say b{display:block;font-size:12px;font-weight:700;color:#667085}.orw-say p{margin:1px 0 0;white-space:pre-line;color:#101828}
    .orw-now{border:1px solid #e4e7ec;border-radius:12px;background:#fff;padding:18px;margin-bottom:14px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
    .orw-now-top{display:flex;align-items:flex-start;justify-content:space-between;gap:12px 20px;flex-wrap:wrap}.orw-now-top>div{flex:1 1 320px;min-width:0}
    .orw-now h3,.orw-sec{margin:0;font-size:16px;font-weight:800;color:#101828}.orw-now p{margin:4px 0 0;max-width:72ch;color:#475467}
    .orw-facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px 18px;margin:16px 0 0;padding-top:14px;border-top:1px solid #eef0f3}
    .orw-facts dt{font-size:12px;color:#667085}.orw-facts dd{margin:1px 0 0;font-weight:700;color:#101828;overflow-wrap:anywhere}.orw-facts small{display:block;font-size:12px;font-weight:500;color:#667085}
    .orw-facts .is-late dd{color:#b42318}
    .orw-sec{margin:22px 0 10px;font-size:14px}
    .orw-list{border-top:1px solid #eef0f3}.orw-list>li{display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid #eef0f3;overflow-wrap:anywhere}.orw-list>li:last-child{border-bottom:0;padding-bottom:0}
    .orw-list>li>span:first-child{flex:1;min-width:0;color:#101828}.orw-list a{flex:none;font-weight:700;color:#c9000b;text-decoration:none}.orw-list a:hover{text-decoration:underline}
    .orw-list a.is-link{flex:1;min-width:0}
    .orw-body>div>.orw-label:first-child{margin-top:0}.orw-body>.orw-old,.orw-body>div+.orw-label{margin-top:22px}
    .orw-old{color:#667085}.orw-old li>span:first-child{color:#667085}
    .orw audio{display:block;width:100%;max-width:340px;height:36px;margin-top:6px}
    .orw-answer{display:flex;gap:10px;align-items:flex-start;margin-top:12px}
    .orw-check{flex:0 0 auto;display:flex;gap:8px;align-items:center;min-height:42px;padding:0 14px;border:1px solid #d0d5dd;border-radius:10px;background:#fff;font-weight:700;color:#101828;cursor:pointer;transition:background-color .15s,border-color .15s}.orw-check input{width:18px;height:18px;margin:0;accent-color:#067647}
    .orw-check:hover{border-color:#98a2b3}.orw-check:focus-within{outline:2px solid #067647;outline-offset:2px}
    .orw-check:has(input:checked){background:#ecfdf3;border-color:#6ce9a6;color:#05603a}
    .orw-item.is-failed:has(.orw-check input:checked){border-color:#a6f4c5;background:#f6fef9}
    .orw-v,.orw-item.is-failed:has(.orw-check input:checked) .orw-x{display:none}.orw-item.is-failed:has(.orw-check input:checked) .orw-v{display:inline}
    .orw-item.is-failed:has(.orw-check input:checked) .orw-mark{background:#067647}.orw-item.is-failed:has(.orw-check input:checked) .orw-name{color:#05603a}
    .orw-answer textarea{flex:1;min-width:0;min-height:42px;field-sizing:content;max-height:180px}
    .orw-err{margin-top:5px;font-size:12px;font-weight:700;color:#b42318}
    .orw-label{margin:12px 0 5px;font-size:12px;font-weight:850;color:#101828}.orw-body>.orw-label:first-child{margin-top:0}
    .orw-files{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,230px),1fr));gap:12px}
    .orw-file{border:1px solid #e4e7ec;border-radius:10px;overflow:hidden;min-width:0;background:#fff}
    .orw-thumb{position:relative;height:150px;background:#f5f6f8;display:grid;place-items:center;font-weight:700;color:#667085}
    .orw-thumb a{position:absolute;inset:0;background:#f5f6f8}.orw-thumb img{width:100%;height:100%;object-fit:contain;display:block}
    .orw-file-foot{display:flex;align-items:center;gap:10px;padding:10px 12px;border-top:1px solid #eef0f3}.orw-file-foot>div{flex:1;min-width:0}
    .orw-file b{display:block;color:#101828;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.orw-file small{color:#667085}
    .orw-verified{margin:14px 0 0;font-weight:700;color:#05603a}
    .orw-title{display:flex;align-items:center;gap:4px 10px;flex-wrap:wrap}.orw-code{font-size:11px;color:#667085}
    .orw-quiet{margin-top:10px;color:#667085}
    .orw-progress{display:flex;align-items:center;gap:14px;margin-bottom:14px;color:#475467}.orw-progress b{color:#101828}
    .orw-progress>i{flex:1;height:6px;border-radius:999px;background:#eef0f3;overflow:hidden}.orw-progress>i>i{display:block;width:0;height:100%;border-radius:999px;background:#067647;transition:width .2s}
    .orw-rest{margin-top:12px;border-top:1px solid #eef0f3;padding-top:6px}
    .orw-rest>summary,.orw-round>summary{list-style:none;display:flex;align-items:center;gap:8px;flex-wrap:wrap;cursor:pointer}
    .orw-rest>summary{min-height:36px;font-weight:700;color:#475467}.orw-rest>summary:hover{color:#101828}
    .orw summary::-webkit-details-marker{display:none}.orw summary:focus-visible{outline:2px solid #e30613;outline-offset:2px;border-radius:8px}
    .orw-chev{flex:0 0 16px;width:16px;height:16px;fill:none;stroke:#667085;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;transition:transform .15s}details[open]>summary>.orw-chev{transform:rotate(90deg)}
    .orw-rest-grid{columns:2 300px;column-gap:24px;padding-top:6px}.orw-rest-grid>div{break-inside:avoid;margin-bottom:12px}.orw-rest-grid h4{margin:0 0 4px;font-size:12px;font-weight:700;color:#101828}
    .orw-action{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;border:1px solid #fedf89;background:#fffaeb;border-radius:12px;padding:14px 16px;margin-bottom:14px}.orw-action>div:first-child{flex:1 1 380px;max-width:75ch}.orw-action>div>b{font-size:14px;color:#101828}
    .orw-returned{border:1px solid #fda29b;background:#fef3f2;border-radius:12px;padding:12px 14px;margin-bottom:14px;overflow-wrap:anywhere}.orw-returned>b{color:#912018}.orw-returned small{display:block;margin-top:6px;color:#667085}
    .orw-buttons{display:flex;gap:8px;flex-wrap:wrap}.orw-return{flex:1 0 100%;border-top:1px solid #fedf89;padding-top:12px}.orw-return label{display:block;font-weight:850;color:#101828;margin-bottom:5px}.orw-return textarea{width:100%;min-height:76px;margin-bottom:8px}
    .orw-round>summary{padding:12px 16px;font-size:13px;font-weight:850;color:#101828}.orw-round[open]>summary{border-bottom:1px solid #eef0f3}
    @media(max-width:1000px){.orw-compare{grid-template-columns:minmax(0,1fr)}}
    @media(max-width:600px){.orw-answer{flex-direction:column;align-items:stretch}.orw-answer textarea{flex:none;width:100%}.orw-buttons,.orw-buttons form,.orw-buttons .btn{width:100%}}
    @media(prefers-reduced-motion:reduce){.orw *{transition:none!important}}
</style>
@endonce
