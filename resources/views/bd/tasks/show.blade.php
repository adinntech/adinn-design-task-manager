@extends('layouts.app')

@section('title',$task->task_id)
@section('workspace-title','BD Task Detail')
@section('workspace-subtitle','Review the complete task, collaboration, audit trail and production progress')

@section('content')
<style>
    [x-cloak]{display:none!important}.bd-detail-tabs{display:flex;gap:5px;padding:5px;background:#f5f6f8;border-radius:11px;width:max-content;max-width:100%;overflow:auto;margin-bottom:14px}
    .bd-detail-tab{border:0;background:transparent;border-radius:8px;padding:8px 12px;font-size:10px;font-weight:850;color:#697386;cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:5px}
    .bd-detail-tab.active{background:#fff;color:#e30613;box-shadow:0 3px 10px rgba(16,24,40,.06)}.bd-tab-count{min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#fff0f1;color:#e30613;font-size:8px;display:grid;place-items:center}
    .bd-tab-panel{margin-top:0}.bd-history-list,.bd-edit-history-list{display:flex;flex-direction:column;gap:10px}.bd-history-item{border:1px solid #e8eaef;border-left:4px solid #98a2b3;border-radius:10px;background:#fff;padding:11px 12px}.bd-history-item.role-bd{border-left-color:#e30613}.bd-history-item.role-designer{border-left-color:#2563eb}.bd-history-item.role-designer_head{border-left-color:#7c3aed}.bd-history-item.role-admin{border-left-color:#111827}.bd-history-title{font-size:11px;font-weight:850;color:#1d2939}.bd-history-meta{font-size:9px;color:#7a8493;margin-top:4px}
    .bd-request-card{border:1px solid #e6e9ef;border-radius:12px;background:#fff;padding:12px;margin-bottom:9px}.bd-request-head{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}.bd-request-title{font-size:11px;font-weight:900}.bd-request-meta{font-size:9px;color:#667085;margin-top:4px}.bd-request-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-top:10px}.bd-request-field{background:#f8f9fb;border-radius:8px;padding:8px;font-size:9px;color:#667085}.bd-request-field strong{display:block;color:#344054;font-size:8px;text-transform:uppercase;margin-bottom:3px}
    .bd-edit-batch{border:1px solid #e7e9ee;border-radius:12px;overflow:hidden}.bd-edit-head{display:flex;justify-content:space-between;gap:10px;padding:10px 12px;background:#f8f9fb;border-bottom:1px solid #eceef2;font-size:9px;color:#667085}.bd-edit-head strong{font-size:10px;color:#344054}.bd-edit-row{padding:11px 12px;border-bottom:1px solid #f0f1f3}.bd-edit-row:last-child{border-bottom:0}.bd-edit-field{font-size:9px;font-weight:900;text-transform:uppercase;color:#667085;margin-bottom:7px}.bd-edit-values{display:grid;grid-template-columns:minmax(0,1fr) 24px minmax(0,1fr);gap:8px;align-items:center}.bd-old,.bd-new{padding:9px;border-radius:9px;font-size:10px;overflow-wrap:anywhere}.bd-old{background:#fff1f1;border:1px solid #fecaca;color:#9b1c1c}.bd-new{background:#ecfdf3;border:1px solid #abefc6;color:#067647;font-weight:750}.bd-arrow{text-align:center;color:#98a2b3;font-weight:900}
    .bd-eod-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:16px}.bd-eod-card{padding:13px;border-radius:12px;background:#fff;border:1px solid #e7e9ef}.bd-eod-card span{display:block;font-size:9px;font-weight:850;text-transform:uppercase;letter-spacing:.05em;color:#7c8492}.bd-eod-card strong{display:block;font-size:18px;margin-top:5px;color:#111827}.bd-eod-card:nth-child(1){background:#f8fafc;border-color:#e2e8f0}.bd-eod-card:nth-child(2){background:#ecfdf3;border-color:#bbf7d0}.bd-eod-card:nth-child(3){background:#fff7ed;border-color:#fed7aa}.bd-eod-card.rework-stat{background:#fff9eb;border-color:#f5d16a}.bd-eod-card.rework-stat span{color:#9a6700}.bd-eod-card.rework-stat strong{color:#7a5200}.bd-eod-overall{margin-bottom:16px;padding:14px;border:1px solid #e7e9ef;border-radius:12px;background:#f9fafb}.bd-eod-overall-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-size:11px;font-weight:850;color:#344054}.bd-eod-overall-head strong{font-size:15px;color:#111827}.bd-eod-row{border:1px solid #e7e9ef;border-radius:12px;padding:13px 14px;background:#fff;margin-bottom:10px;font-size:10px}.bd-eod-row.is-rework{border-color:#f2ce68;background:linear-gradient(180deg,#fffdf7,#fff9e8);box-shadow:inset 4px 0 0 #f5b301}.bd-eod-row.is-progress{border-left:4px solid #d9dee7}.bd-eod-row-head{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;padding-bottom:10px;margin-bottom:10px;border-bottom:1px solid #f2f4f7}.bd-eod-row-meta strong{display:block;font-size:11px;color:#111827;margin-top:2px}.bd-eod-row-meta span{display:block;margin-top:3px;font-size:9px;color:#7c8492}.bd-eod-grid{display:grid;grid-template-columns:repeat(4,minmax(90px,1fr));gap:10px}.bd-eod-grid div span{display:block;font-size:8px;text-transform:uppercase;color:#98a2b3;font-weight:800;letter-spacing:.04em}.bd-eod-grid div strong{display:block;margin-top:3px;font-size:11px;color:#344054}.bd-eod-type-badge{display:inline-flex;align-items:center;min-height:21px;padding:3px 7px;border-radius:999px;font-size:8px;font-weight:900;margin-bottom:5px}.bd-eod-type-badge.rework{background:#fff0c2;color:#7a5200;border:1px solid #f2cf68}.bd-eod-type-badge.progress{background:#f2f4f7;color:#475467;border:1px solid #e4e7ec}@media(max-width:900px){.bd-eod-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.bd-eod-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:560px){.bd-eod-summary{grid-template-columns:1fr}}
    .bd-attachment-group{border:1px solid #e8eaef;border-radius:11px;padding:11px;margin-bottom:9px}.bd-attachment-title{font-size:10px;font-weight:850;margin-bottom:8px}.bd-file{display:flex;align-items:center;justify-content:space-between;gap:9px;padding:8px 9px;background:#f8f9fb;border-radius:8px;margin-top:6px}.bd-file-name{font-size:9px;font-weight:750;overflow-wrap:anywhere}.bd-comment{border:1px solid #e8eaef;border-left:4px solid #98a2b3;border-radius:11px;padding:11px 12px;margin-bottom:9px}.bd-comment.role-bd{border-left-color:#e30613}.bd-comment.role-designer{border-left-color:#2563eb}.bd-comment-head{display:flex;justify-content:space-between;gap:10px;font-size:9px;color:#667085}.bd-comment-head strong{font-size:10px;color:#344054}.bd-comment-message{margin-top:8px;font-size:11px;line-height:1.55;font-weight:450;white-space:pre-wrap;color:#111827}
    .bd-review-box{margin-top:16px;border:1px solid #e4e7ec;border-radius:13px;background:#fcfcfd;padding:14px}.bd-review-box h3{margin:0 0 4px;font-size:11px;font-weight:900;color:#101828}.bd-review-box p{margin:0 0 12px;font-size:9px;color:#667085}.bd-review-grid{display:grid;grid-template-columns:180px minmax(0,1fr);gap:10px}.bd-review-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:10px}.bd-danger-btn{background:#dc2626!important;color:#fff!important;border-color:#dc2626!important}.bd-complete-btn{background:#16a34a!important;color:#fff!important;border-color:#16a34a!important}.bd-rating-panel{margin-top:12px;border-top:1px solid #eaecf0;padding-top:14px}:root{--star-mask:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27%3E%3Cpath d=%27M12 1.8l3.1 6.6 7.2.9-5.3 5 1.4 7.2L12 17.9 5.6 21.5 7 14.3 1.7 9.3l7.2-.9z%27 stroke=%27%23000%27 stroke-width=%271.2%27 stroke-linejoin=%27round%27/%3E%3C/svg%3E")}.rating-row{display:grid;grid-template-columns:180px minmax(220px,1fr) 52px;gap:12px;align-items:center;padding:9px 0;border-bottom:1px solid #f2f4f7}.rating-label{font-size:9px;font-weight:850;color:#344054}.star-picker{display:flex;gap:8px;align-items:center}.star-unit{--star-size:36px;position:relative;width:var(--star-size);height:var(--star-size);display:inline-block;user-select:none;transition:transform .12s ease}.star-unit:hover{transform:scale(1.12)}.star-unit .star-empty,.star-unit .star-fill::before{content:"";position:absolute;top:0;left:0;width:var(--star-size);height:var(--star-size);-webkit-mask:var(--star-mask) center/contain no-repeat;mask:var(--star-mask) center/contain no-repeat}.star-unit .star-empty{background:#d5dae3}.star-unit .star-fill{position:absolute;top:0;left:0;height:100%;overflow:hidden;pointer-events:none;transition:width .12s ease}.star-unit .star-fill::before{background:linear-gradient(180deg,#fbbf24,#f59e0b)}.star-half-hit{position:absolute;top:0;bottom:0;width:50%;border:0;background:transparent;cursor:pointer;padding:0;z-index:2}.star-half-hit.left{left:0}.star-half-hit.right{right:0}.star-half-hit:focus-visible{outline:2px solid #2970ff;outline-offset:1px;border-radius:4px}.rating-value{font-size:9px;font-weight:900;color:#344054}.overall-rating-card{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px;padding:11px 12px;border-radius:10px;background:#f8fafc;border:1px solid #e4e7ec}.overall-rating-card span{font-size:9px;font-weight:850;color:#475467}.overall-rating-card strong{font-size:18px;color:#101828}.rating-static-star{--star-fill:0%;display:inline-block;width:26px;height:26px;flex:0 0 26px;font-size:0;line-height:0;background:linear-gradient(90deg,#f59e0b 0%,#f59e0b var(--star-fill),#d5dae3 var(--star-fill),#d5dae3 100%);-webkit-mask:var(--star-mask) center/contain no-repeat;mask:var(--star-mask) center/contain no-repeat}
    .bdc-card{border:1px solid #e4e7ec;border-radius:14px;background:#fff;overflow:hidden}.bdc-header{display:flex;align-items:flex-start;gap:11px;padding:15px 16px 13px;border-bottom:1px solid #eef0f3}.bdc-header-icon{width:34px;height:34px;border-radius:10px;background:#eff6ff;color:#2563eb;display:flex;align-items:center;justify-content:center;font-size:15px;flex:0 0 34px}.bdc-title{font-size:12px;font-weight:900;color:#101828}.bdc-subtitle{font-size:10px;color:#667085;margin-top:2px}.bdc-close{margin-left:auto;border:0;background:transparent;color:#98a2b3;font-size:16px;cursor:pointer;line-height:1;padding:2px 4px}.bdc-close:hover{color:#667085}.bdc-body{padding:14px 16px 16px}.bdc-row{display:flex;align-items:center;gap:12px;padding:12px 14px;border:1px solid #eef0f3;border-radius:11px;background:#fff;margin-bottom:8px;flex-wrap:wrap}.bdc-row-icon{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:17px;flex:0 0 38px}.bdc-row-text{flex:1 1 140px;min-width:0}.bdc-row-label{font-size:13px;font-weight:850;color:#101828}.bdc-row-sub{font-size:10.5px;color:#8a95a6;margin-top:2px}.bdc-row-stars{display:flex;align-items:center;gap:8px;flex:0 0 auto;margin-left:auto}.bdc-row-value{font-size:14px;font-weight:900;color:#344054;min-width:52px;text-align:right}.bdc-row-overall{background:#f8fafc}.bdc-section{margin-top:14px}.bdc-section-label{font-size:10px;font-weight:900;color:#101828;display:flex;align-items:center;gap:6px}.bdc-section-label .bdc-optional{font-weight:650;color:#98a2b3}.bdc-char-count{text-align:right;font-size:8px;color:#98a2b3;margin-top:4px}.bdc-option{display:flex;align-items:flex-start;gap:10px;padding:12px 13px;border:1.5px solid #e4e7ec;border-radius:11px;background:#fff;cursor:pointer;margin-top:8px}.bdc-option:hover{border-color:#cbd5e1}.bdc-option input{position:absolute;opacity:0;width:1px;height:1px;pointer-events:none}.bdc-option-radio{width:17px;height:17px;border-radius:999px;border:2px solid #cbd5e1;flex:0 0 17px;margin-top:1px;display:flex;align-items:center;justify-content:center}.bdc-option.is-selected{border-color:#16a34a;background:#f0fdf4}.bdc-option.is-selected .bdc-option-radio{border-color:#16a34a}.bdc-option.is-selected .bdc-option-radio::after{content:'';width:9px;height:9px;border-radius:999px;background:#16a34a}.bdc-option strong{display:block;font-size:10px;font-weight:900;color:#101828}.bdc-option span{display:block;margin-top:3px;font-size:9px;color:#667085;line-height:1.5}.bdc-actions{display:flex;gap:9px;align-items:center;margin-top:16px}.bdc-btn-cancel{padding:9px 16px;border-radius:9px;border:1px solid #e4e7ec;background:#fff;color:#344054;font-size:10px;font-weight:850;cursor:pointer}.bdc-btn-confirm{padding:9px 18px;border-radius:9px;border:0;background:#16a34a;color:#fff;font-size:10px;font-weight:850;cursor:pointer;display:inline-flex;align-items:center;gap:6px}.bdc-btn-confirm:disabled,.bdc-btn-cancel:disabled{opacity:.6;cursor:not-allowed}@media(max-width:560px){.bdc-row-stars{width:100%;margin-left:0;justify-content:space-between}}
    .ratings-card{border:1px solid #eef0f3;border-radius:14px;background:#fff;overflow:hidden}
    .ratings-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
    .ratings-grid-item{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:14px 18px;border-bottom:1px solid #eef0f3}
    .ratings-grid-item:nth-child(odd){border-right:1px solid #eef0f3}
    .ratings-grid-item:nth-last-child(-n+2){border-bottom:0}
    .ratings-item-left{display:flex;align-items:center;gap:12px;min-width:0}
    .ratings-item-icon{width:34px;height:34px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:15px;flex:0 0 34px}
    .ratings-item-name{font-size:11px;font-weight:850;color:#1d2939;margin-bottom:5px}
    .ratings-item-stars{display:flex;align-items:center;gap:3px;line-height:1}
    .ratings-item-score{font-size:12px;font-weight:900;color:#101828;white-space:nowrap}
    .ratings-footer{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:16px;padding:16px 18px;border-top:1px solid #eef0f3}
    .ratings-footer-comments,.ratings-footer-submitted{display:flex;gap:10px;align-items:flex-start}
    .ratings-footer-icon{width:26px;height:26px;border-radius:999px;display:flex;align-items:center;justify-content:center;font-size:12px;flex:0 0 26px}
    .ratings-footer-icon.is-comment{background:#eef2ff;color:#2563eb}
    .ratings-footer-icon.is-user{background:#eef1f5;color:#475467}
    .ratings-footer-title,.ratings-footer-label{font-size:10px;font-weight:850;color:#1d2939}
    .ratings-footer-text{margin-top:3px;font-size:10px;color:#667085;line-height:1.5}
    .ratings-footer-name{margin-top:2px;font-size:10px;font-weight:850;color:#1d2939}
    .ratings-footer-date{margin-top:2px;font-size:9px;color:#8a95a6}
    .ratings-footer-submitted{justify-self:end;text-align:left}
    @media(max-width:760px){
        .ratings-grid{grid-template-columns:1fr}
        .ratings-grid-item{border-right:0!important}
        .ratings-grid-item:nth-last-child(-n+2){border-bottom:1px solid #eef0f3}
        .ratings-grid-item:last-child{border-bottom:0}
        .ratings-footer{grid-template-columns:1fr}
        .ratings-footer-submitted{justify-self:start}
    }

    .board-table-shell{width:100%;max-width:100%;overflow-x:auto;border:1px solid #e4e7ec;border-radius:10px;background:#fff}
    .board-details-table{width:100%;min-width:560px;border-collapse:collapse;table-layout:auto}
    .board-details-table th{background:#f8fafc;color:#344054;font-size:9px;font-weight:850;text-align:left;padding:9px 10px;border-bottom:1px solid #e4e7ec;white-space:nowrap}
    .board-details-table td{color:#101828;font-size:9px;font-weight:500;padding:9px 10px;border-bottom:1px solid #eef0f3;white-space:nowrap}
    .board-details-table tbody tr:last-child td{border-bottom:0}
    .board-table-empty{text-align:center;color:#98a2b3!important;padding:18px!important}

    .bd-attachment-group{border:1px solid #e4e7ec;border-radius:12px;background:#fff;overflow:hidden;margin-bottom:10px;padding:0}
    .bd-attachment-title{font-size:9px;font-weight:900;color:#344054;background:#f8fafc;padding:9px 11px;border-bottom:1px solid #eaecf0;margin:0}
    .bd-file{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;align-items:center;padding:9px 11px;background:#fff;border-radius:0;margin:0;border-bottom:1px solid #f2f4f7}
    .bd-file:last-child{border-bottom:0}
    .bd-file-main{min-width:0}
    .bd-file-name{font-size:9px;font-weight:650;color:#101828;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
    .bd-file-actions{display:flex;gap:6px;align-items:center;flex-wrap:nowrap}
    .bd-file-btn{display:inline-flex;align-items:center;justify-content:center;min-height:30px;padding:6px 10px;border-radius:8px;text-decoration:none;font-size:8px;font-weight:850;white-space:nowrap}
    .bd-file-open{background:#e30613;color:#fff;border:1px solid #e30613}
    .bd-file-download{background:#fff;color:#344054;border:1px solid #d0d5dd}
    @media(max-width:700px){
        .bd-file{grid-template-columns:1fr}
        .bd-file-actions{justify-content:flex-start}
        .board-details-table{min-width:520px}
    }

    @media(max-width:750px){.bd-request-grid,.bd-eod-summary{grid-template-columns:1fr}.bd-edit-values,.bd-eod-row{grid-template-columns:1fr}.bd-arrow{transform:rotate(90deg)}}

        .progress-card{padding:13px;border:1px solid #e7e9ef;border-radius:12px;background:#fff;margin-top:12px}.progress-head{display:flex;justify-content:space-between;gap:10px;align-items:center}.progress-title{font-size:10px;font-weight:900;color:#344054}.progress-value{font-size:11px;font-weight:950}.progress-track{height:9px;background:#eef0f3;border-radius:999px;overflow:hidden;margin-top:8px}.progress-fill{height:100%;border-radius:999px;transition:width .25s}.progress-summary{margin-top:8px;font-size:9px;font-weight:750;color:#667085;text-align:left}.collapse-panel{border:1px solid #e7e9ef;border-radius:12px;background:#fff;margin-bottom:14px;overflow:hidden}.collapse-panel summary{list-style:none;cursor:pointer;padding:12px 14px;font-size:11px;font-weight:900;color:#1d2939;display:flex;justify-content:space-between;align-items:center}.collapse-panel summary::-webkit-details-marker{display:none}.collapse-panel summary:after{content:'+';font-size:17px;color:#667085}.collapse-panel[open] summary:after{content:'−'}.collapse-panel .collapse-body{border-top:1px solid #eef0f3;padding:14px}.task-update-note{padding:10px 12px;border-radius:10px;background:#fffaeb;border:1px solid #fedf89;color:#93370d;font-size:10px;margin-bottom:12px}.rework-box{padding:13px;border:1px solid #fecaca;background:#fff7f7;border-radius:12px;margin-bottom:14px}.update-file{margin-top:8px;font-size:9px}.history-section-title{font-size:11px;font-weight:900;margin:18px 0 9px;color:#1d2939}.history-section-title:first-child{margin-top:0}

        .history-switcher{display:flex;gap:6px;padding:6px;background:#f4f5f7;border:1px solid #e4e7ec;border-radius:12px;margin-bottom:14px;width:max-content}
        .history-switch-btn{border:0;background:transparent;color:#667085;border-radius:8px;padding:8px 13px;font-size:10px;font-weight:900;cursor:pointer;transition:.16s ease}
        .history-switch-btn:hover{background:#fff;color:#101828}
        .history-switch-btn.active{background:#101828;color:#fff;box-shadow:0 4px 12px rgba(16,24,40,.14)}
        .history-view-card{border:1px solid #e5e7eb;border-radius:14px;background:#fff;overflow:hidden;box-shadow:0 5px 16px rgba(16,24,40,.04)}
        .history-view-head{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:13px 14px;background:linear-gradient(180deg,#fff,#f9fafb);border-bottom:1px solid #eaecf0}
        .history-view-title{font-size:12px;font-weight:950;color:#101828}
        .history-view-subtitle{font-size:9px;color:#667085;margin-top:3px}
        .history-view-count{display:inline-flex;align-items:center;justify-content:center;min-height:24px;padding:4px 9px;border-radius:999px;background:#f2f4f7;color:#475467;font-size:9px;font-weight:900}
        .history-view-body{padding:12px}
        .history-pipeline-card{border:1px solid #e7e9ee;border-left:4px solid #2563eb;border-radius:11px;background:#fff;padding:11px 12px;margin-bottom:8px}
        .history-pipeline-card:last-child{margin-bottom:0}
        .history-pipeline-top{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}
        .history-pipeline-title{font-size:10px;font-weight:950;color:#101828}
        .history-pipeline-meta{margin-top:4px;font-size:9px;color:#667085;line-height:1.45}
        .history-role-badge{display:inline-flex;align-items:center;min-height:21px;padding:3px 7px;border-radius:999px;background:#f2f4f7;color:#475467;font-size:8px;font-weight:900;white-space:nowrap}
        .history-task-batch{border:1px solid #e7e9ee;border-left:4px solid #7c3aed;border-radius:11px;background:#fff;margin-bottom:9px;overflow:hidden}
        .history-task-batch:last-child{margin-bottom:0}
        .history-task-head{display:flex;justify-content:space-between;gap:10px;padding:10px 12px;background:#faf9ff;border-bottom:1px solid #ede9fe}
        .history-task-editor{font-size:10px;font-weight:900;color:#4c1d95}
        .history-task-time{font-size:9px;color:#7c8492}
        .history-task-row{padding:10px 12px;border-bottom:1px solid #f0f1f3}
        .history-task-row:last-child{border-bottom:0}
        .history-task-field{font-size:8px;font-weight:950;text-transform:uppercase;letter-spacing:.045em;color:#667085;margin-bottom:7px}
        .history-task-values{display:grid;grid-template-columns:minmax(0,1fr) 24px minmax(0,1fr);gap:8px;align-items:center}
        .history-task-old,.history-task-new{padding:8px 9px;border-radius:8px;font-size:9px;line-height:1.45;overflow-wrap:anywhere}
        .history-task-old{background:#fff1f1;color:#b42318;border:1px solid #fecaca}
        .history-task-new{background:#ecfdf3;color:#067647;border:1px solid #abefc6;font-weight:800}
        .history-task-arrow{text-align:center;color:#98a2b3;font-weight:900}
        .history-nothing{text-align:center;padding:34px 14px;color:#98a2b3;font-size:10px}
        @media(max-width:700px){.history-task-values{grid-template-columns:1fr}.history-task-arrow{transform:rotate(90deg)}}


    /* Professional comments */
    .bd-comments-shell{display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:18px;align-items:start}
    .bd-comment-feed{display:flex;flex-direction:column;gap:10px}
    .bd-comment{margin:0;padding:14px;border-radius:13px;background:#fff;box-shadow:0 2px 8px rgba(16,24,40,.025)}
    .bd-comment-head{align-items:center}
    .bd-comment-person{display:flex;align-items:center;gap:9px;min-width:0}
    .bd-comment-avatar{width:30px;height:30px;border-radius:9px;background:#f2f4f7;display:grid;place-items:center;font-size:10px;font-weight:950;color:#344054;flex:0 0 auto}
    .bd-comment-name{font-size:10px;font-weight:900;color:#101828}
    .bd-comment-date{font-size:8px;color:#98a2b3;margin-top:2px}
    .bd-comment-message{font-size:10px;line-height:1.65;color:#344054;font-weight:450}
    .bd-comment-files{margin-top:11px;display:flex;flex-direction:column;gap:6px}
    .bd-comment-file{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 9px;border:1px solid #eaecf0;border-radius:9px;background:#fafbfc}
    .bd-comment-file-primary{min-width:0;display:flex;align-items:center;gap:7px}
    .bd-comment-file-name{font-size:9px;font-weight:750;color:#344054;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:360px}
    .bd-comment-open{font-size:8px;font-weight:900;color:#e30613;text-decoration:none;white-space:nowrap}
    .bd-comment-open:hover{text-decoration:underline}
    .bd-comment-download{font-size:8px;font-weight:800;color:#667085;text-decoration:none;white-space:nowrap}
    .bd-comment-composer{position:sticky;top:18px;border:1px solid #e4e7ec;border-radius:13px;background:#fff;padding:14px}
    .bd-comment-composer-title{font-size:12px;font-weight:900;color:#101828;margin-bottom:3px}
    .bd-comment-composer-subtitle{font-size:9px;color:#667085;margin-bottom:12px}
    @media(max-width:950px){.bd-comments-shell{grid-template-columns:1fr}.bd-comment-composer{position:static}.bd-comment-file-name{max-width:60vw}}


        /* Pipeline History role colors + responsive safety */
        .history-view-card{min-width:0}
        .history-view-body{min-width:0}
        .history-pipeline-card{
            min-width:0;
            overflow:hidden;
            border-left-width:4px!important;
            overflow-wrap:anywhere;
        }
        .history-pipeline-card.role-bd{border-left-color:#e30613!important;background:linear-gradient(90deg,#fff7f7 0,#fff 72px)}
        .history-pipeline-card.role-designer{border-left-color:#2563eb!important;background:linear-gradient(90deg,#f7fbff 0,#fff 72px)}
        .history-pipeline-card.role-designer_head{border-left-color:#7c3aed!important;background:linear-gradient(90deg,#faf8ff 0,#fff 72px)}
        .history-pipeline-card.role-admin{border-left-color:#111827!important;background:linear-gradient(90deg,#f7f8fa 0,#fff 72px)}
        .history-pipeline-card.role-default{border-left-color:#98a2b3!important}
        .history-role-badge.role-bd{background:#fff1f1;color:#b42318;border:1px solid #fecaca}
        .history-role-badge.role-designer{background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe}
        .history-role-badge.role-designer_head{background:#f5f3ff;color:#6d28d9;border:1px solid #ddd6fe}
        .history-role-badge.role-admin{background:#111827;color:#fff;border:1px solid #111827}
        .history-role-badge.role-default{background:#f2f4f7;color:#667085;border:1px solid #e4e7ec}
        .history-pipeline-title,
        .history-pipeline-meta{overflow-wrap:anywhere;word-break:break-word}
        .history-pipeline-top{min-width:0}
        .history-pipeline-title{min-width:0;flex:1}
        .history-role-badge{flex:0 0 auto}
        .history-switcher{max-width:100%;overflow-x:auto}
        @media(max-width:700px){
            .history-view-head{align-items:flex-start;flex-wrap:wrap}
            .history-view-count{flex:0 0 auto}
            .history-pipeline-top{gap:8px}
            .history-pipeline-card{padding:10px}
            .history-pipeline-meta{font-size:8.5px;line-height:1.55}
            .history-role-badge{font-size:7.5px;min-height:20px;padding:3px 6px}
        }
        @media(max-width:460px){
            .history-pipeline-top{flex-direction:column;align-items:flex-start}
            .history-role-badge{align-self:flex-start}
            .history-view-head{display:block}
            .history-view-count{margin-top:7px}
        }

</style>

<script>
    function bdTaskPage() {
        const qTab = new URLSearchParams(window.location.search).get('tab') || @js($task->status === \App\Models\DesignTask::STATUS_OPERATION_REWORK_REVIEW ? 'operation-rework' : null);
        return {
            // Comments now live in the floating chat on Overview; ?tab=comments (notification links, post redirects) opens it.
            tab: (qTab || 'overview') === 'comments' ? 'overview' : (qTab || 'overview'),
            chatOpen: qTab === 'comments',
            commentsSeen: qTab === 'comments',
            sending: false,
            chatError: '',
            chatTab: 'chat',
            uploadBusy: false,
            unreadCount: {{ (int) ($commentUnreadCount ?? 0) }},
            polling: false,
            again: false,
            init() {
                if (this.chatOpen) this.scrollChat();
                this.$watch('chatOpen', open => { if (open) { this.unreadCount = 0; this.scrollChat(); this.pollChat(); } });
                setInterval(() => this.pollChat(), 15000);
            },
            syncFileCount() {
                const badge = document.getElementById('bdchat-filecount');
                if (badge) badge.textContent = document.querySelectorAll('#bdchat-files .cb-filerow').length;
            },
            openChat() { this.tab = 'overview'; this.chatOpen = true; this.commentsSeen = true; this.unreadCount = 0; },
            // Live updates: pull the server-rendered conversation and swap it in only when it changed.
            onIncoming(d) {
                // Realtime (Reverb): a comment notification for THIS task arrived — refresh right away.
                if (d && d.category === 'comment' && String(d.task_id) === '{{ $task->id }}') this.pollChat(true);
            },
            async pollChat(force = false) {
                if (this.polling) { if (force) this.again = true; return; }
                if (this.sending || (document.hidden && !force)) return;
                this.polling = true;
                try {
                    const page = await fetch(window.location.pathname, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                    if (!page.ok) return;
                    const doc = new DOMParser().parseFromString(await page.text(), 'text/html');
                    const fresh = doc.getElementById('bdchat-body');
                    const live = document.getElementById('bdchat-body');
                    if (!fresh || !live || fresh.innerHTML.trim() === live.innerHTML.trim()) return;
                    const before = live.querySelectorAll('.cb-msg').length;
                    live.innerHTML = fresh.innerHTML;
                    ['bdchat-sub', 'bdchat-files'].forEach(id => {
                        const f = doc.getElementById(id);
                        const l = document.getElementById(id);
                        if (f && l) l.innerHTML = f.innerHTML;
                    });
                    this.syncFileCount();
                    const added = live.querySelectorAll('.cb-msg').length - before;
                    if (!this.chatOpen && added > 0) this.unreadCount += added;
                    if (this.chatOpen) this.scrollChat();
                } catch (e) { /* offline / navigating away */ } finally { this.polling = false; if (this.again) { this.again = false; this.pollChat(true); } }
            },
            scrollChat() {
                setTimeout(() => { const el = this.$refs.chatScroll; if (el) el.scrollTop = el.scrollHeight; }, 160);
            },
            async sendChat(event) {
                const form = event.target;
                if (this.sending || this.uploadBusy) return;
                this.chatError = '';
                this.sending = true;
                try {
                    const body = new FormData(form);
                    const box0 = form.querySelector('textarea');
                    ((box0 && box0.__mentions) ? box0.__mentions.tokens() : []).forEach((t) => body.append('mentions[]', t)); // @tags
                    const res = await fetch(form.action, {
                        method: 'POST',
                        body: body,
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                    });
                    if (res.status === 422) {
                        const data = await res.json();
                        this.chatError = Object.values(data.errors || {}).flat()[0] || 'Could not send your message.';
                        return;
                    }
                    if (!res.ok) { this.chatError = 'Could not send your message. Please try again.'; return; }

                    // Refresh the conversation from the server-rendered page.
                    const page = await fetch(window.location.pathname, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                    const doc = new DOMParser().parseFromString(await page.text(), 'text/html');
                    ['bdchat-body', 'bdchat-sub', 'bdchat-files'].forEach(id => {
                        const fresh = doc.getElementById(id);
                        const live = document.getElementById(id);
                        if (fresh && live) live.innerHTML = fresh.innerHTML;
                    });
                    this.syncFileCount();

                    // Reset the composer and the uploader's file list.
                    const box = form.querySelector('textarea');
                    box.value = '';
                    box.style.height = '';
                    if (box.__mentions) box.__mentions.clear();
                    const ids = form.querySelector('[name=upload_ids]');
                    if (ids) ids.value = '';
                    window.dispatchEvent(new Event('bd-chat-sent'));
                    this.scrollChat();
                } catch (e) {
                    this.chatError = 'Network error. Please try again.';
                } finally {
                    this.sending = false;
                }
            },
        };
    }
</script>

<div x-data="bdTaskPage()" x-on:adinn-notification.window="onIncoming($event.detail)" x-on:cb-upload-state.window="uploadBusy = $event.detail.busy">
    <div class="page-head">
        <div>
            <h1>{{ $task->display_task_name ?? $task->task_name }}</h1>
            <p>{{ $task->task_id }} · {{ $statuses[$task->status] ?? ucwords(str_replace('_',' ',$task->status)) }} @include('partials.operation-rework.label')
                @if($task->decline_outcome_label)<span class="badge {{ str_contains($task->decline_outcome_label,'Rejected') ? 'badge-danger' : 'badge-success' }}" style="margin-left:6px">{{ str_contains($task->decline_outcome_label,'Approved') ? 'Task Transferred' : $task->decline_outcome_label }}</span>@endif
            </p>
        </div>
        <div class="page-actions">
            <a href="{{ route('bd.tasks.index') }}" class="btn btn-secondary">Back to My Tasks</a>
            @if(\App\Http\Controllers\Bd\TaskEditController::isEditable($task))
                <a href="{{ route('bd.tasks.edit',$task) }}" class="btn btn-primary">Edit Task</a>
            @endif
        </div>
    </div>

    @if($task->status === 'pending_bd_approval')
        <livewire:bd.task-confirmation-actions :task="$task" />
    @endif

    <div class="bd-detail-tabs">
        <button class="bd-detail-tab" :class="{active:tab==='overview'}" @click="tab='overview'">Overview</button>
        @if($declineRequests->isNotEmpty())<button class="bd-detail-tab" :class="{active:tab==='decline-details'}" @click="tab='decline-details'">Decline Details</button>@endif
        @if($splitRequests->isNotEmpty())<button class="bd-detail-tab" :class="{active:tab==='split-details'}" @click="tab='split-details'">Split Details</button>@endif
        @if($swapRequests->isNotEmpty())<button class="bd-detail-tab" :class="{active:tab==='swap-details'}" @click="tab='swap-details'">Swap Details</button>@endif
        @if($statusChangeRequests->isNotEmpty())<button class="bd-detail-tab" :class="{active:tab==='status-change-request'}" @click="tab='status-change-request'">Status Change Request</button>@endif
        <button class="bd-detail-tab" :class="{active:tab==='history'}" @click="tab='history'">History</button>
        @if($clarificationComments->isNotEmpty())<button class="bd-detail-tab" @click="tab='overview'; $nextTick(() => { $refs.clarificationSection.open = true; $refs.clarificationSection.scrollIntoView({behavior:'smooth'}); })">Clarification</button>@endif
        @if($task->isPastBdReview() || in_array($task->status, ['in_progress','waiting_confirmation','rework','operation_rework_review','completed'], true))
            <button class="bd-detail-tab" :class="{active:tab==='eod'}" @click="tab='eod'">Progress Updates</button>
        @endif
        @if($task->isPastBdReview() || $task->status === 'completed')
            <button class="bd-detail-tab" :class="{active:tab==='ratings'}" @click="tab='ratings'">Ratings</button>
        @endif
        @if($reworkRounds)
            <button class="bd-detail-tab" data-testid="bd-operation-rework-tab" :class="{active:tab==='operation-rework'}" @click="tab='operation-rework'">Operation Rework</button>
        @endif
        @if($task->operations_status || $task->status === \App\Models\DesignTask::STATUS_PREPARE_PRINTING_FILE)
            <button class="bd-detail-tab" :class="{active:tab==='operations'}" @click="tab='operations'">{{ $task->operations_status ? 'Operations' : 'Printing File' }}</button>
        @endif
    </div>

    <section class="bd-tab-panel" x-show="tab==='overview'">
        <div class="detail-grid">
            <div>
                <details class="collapse-panel"><summary>Task Information</summary><div class="collapse-body"><div class="info-grid">
                    @if($task->isOperationRework())<div class="info-item"><span>Workflow Type</span><strong>@include('partials.operation-rework.label')</strong></div>@endif
                    @if($task->zoho_project_number)
                        <div class="info-item"><span>Zoho Project Number</span><strong>{{ $task->zoho_project_number }}</strong></div>
                    @endif
                    @foreach(['Client / Agency'=>ucfirst($task->party_type).' · '.$task->party_name,'Contact Person'=>$task->contact_person,'Mobile Number'=>$task->mobile_number,'Vertical'=>ucwords(str_replace('_',' ',$task->vertical)),'Task Nature'=>ucwords(str_replace('_',' ',$task->task_nature)),'Priority'=>ucfirst($task->priority),'Designer'=>$task->designer?->name ?? '—','Total Creatives'=>$task->total_creatives,'Due Date'=>$task->due_at?->format('d M Y, h:i A'),'Assigned At'=>$task->assigned_at?->format('d M Y')] as $key=>$value)
                        <div class="info-item"><span>{{ $key }}</span><strong>{{ $value }}</strong></div>
                    @endforeach
                </div></div></details>
                @include('partials.designer-profile-panel')
                <details class="collapse-panel"><summary>Task Requirements</summary><div class="collapse-body"><div class="requirement-list">
                    @forelse(($task->requirements ?? []) as $key=>$value)
                        @php
                            $isRequirementFile = (is_string($value) && str_contains($value,'/') && !filter_var($value,FILTER_VALIDATE_URL))
                                || (is_array($value) && collect($value)->contains(fn($item) => is_string($item) && str_contains($item,'/') && !filter_var($item,FILTER_VALIDATE_URL)));
                        @endphp
                        @continue(str_starts_with((string)$key,'_') || $isRequirementFile)
                        <div class="requirement-row"><div class="requirement-key">{{ ucwords(str_replace('_',' ',$key)) }}</div><div>@if($key === 'board_details' && is_array($value)) @include('partials.board-details-table',['rows'=>$value]) @else {{ is_array($value) ? json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) : $value }} @endif</div></div>
                    @empty<div class="empty-state">No requirement data available.</div>@endforelse
                </div></div></details>
                @if(!empty($audioFiles))
                <details class="collapse-panel" open><summary><span class="collapse-summary-title">Client Call Recording <span class="bd-tab-count">{{ count($audioFiles) }}</span></span></summary><div class="collapse-body">
                    @foreach($audioFiles as $file)
                        <div class="bd-attachment-group">
                            <div class="bd-attachment-title">{{ $file['name'] }}</div>
                            <div style="padding:11px">
                                <audio controls preload="none" style="width:100%">
                                    <source src="{{ $file['url'] }}">
                                </audio>
                                <div class="bd-file-actions" style="margin-top:9px">
                                    <a class="bd-file-btn bd-file-download" href="{{ $file['url'] }}" download>Download</a>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div></details>
                @endif
                <details class="collapse-panel"><summary><span class="collapse-summary-title">Attachments <span class="bd-tab-count">{{ $requirementAttachmentCount }}</span></span></summary><div class="collapse-body">
                    @forelse($requirementAttachmentGroups as $group)
                        <div class="bd-attachment-group">
                            <div class="bd-attachment-title">{{ $group['label'] }}</div>
                            @foreach($group['files'] as $file)
                                <div class="bd-file">
                                    <div class="bd-file-main">
                                        <div class="bd-file-name" title="{{ $file['name'] }}">{{ $file['name'] }}</div>
                                    </div>
                                    <div class="bd-file-actions">
                                        <a class="bd-file-btn bd-file-open" target="_blank" href="{{ $file['url'] }}">Open</a>
                                        <a class="bd-file-btn bd-file-download" href="{{ $file['url'] }}" download>Download</a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <div class="empty-state">No task creation/edit attachments.</div>
                    @endforelse
                </div></details>

                @php
                    $showClarification = $task->status === 'need_clarification' || $clarificationComments->isNotEmpty();
                @endphp
                @if($showClarification)
                <details class="collapse-panel" open x-ref="clarificationSection">
                    <summary><span class="collapse-summary-title">Clarification <span class="bd-tab-count">{{ $clarificationComments->count() }}</span></span></summary>
                    <div class="collapse-body">
                        <div class="bd-comment-feed">
                            @forelse($clarificationComments as $comment)
                                @php
                                    $clarificationName = $comment->user?->name ?? 'User';
                                    $clarificationInitial = strtoupper(mb_substr($clarificationName, 0, 1));
                                @endphp
                                <article class="bd-comment role-{{ $comment->user?->role ?? 'default' }}">
                                    <div class="bd-comment-head">
                                        <div class="bd-comment-person">
                                            <div class="bd-comment-avatar">{{ $clarificationInitial }}</div>
                                            <div>
                                                <div class="bd-comment-name">{{ $clarificationName }}</div>
                                                <div class="bd-comment-date">{{ $comment->created_at?->format('d M Y \\• g:i A') }}</div>
                                            </div>
                                        </div>
                                        <span class="badge badge-dark">{{ ucwords(str_replace('_',' ',$comment->user?->role ?? 'user')) }}</span>
                                    </div>

                                    <div class="bd-comment-message">{{ $comment->comment }}</div>

                                    @if($comment->attachments->isNotEmpty())
                                        <div class="bd-comment-files">
                                            @foreach($comment->attachments as $attachment)
                                                <div class="bd-comment-file">
                                                    <div class="bd-comment-file-primary">
                                                        <span class="bd-comment-file-name" title="{{ $attachment->original_name }}">{{ $attachment->original_name }}</span>
                                                        <a target="_blank" class="bd-comment-open" href="{{ $attachment->url }}">Open</a>
                                                    </div>
                                                    <a class="bd-comment-download" href="{{ $attachment->url }}" download>Download</a>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </article>
                            @empty
                                <div class="empty-state">No clarification messages yet.</div>
                            @endforelse
                        </div>

                        @if($task->status !== 'completed')
                            <form
                                method="POST"
                                action="{{ route('bd.tasks.comments.store', $task) }}"
                                enctype="multipart/form-data"
                                style="margin-top:14px;padding-top:14px;border-top:1px solid #eef0f3"
                                onsubmit="const b=this.querySelector('button[type=submit]');b.disabled=true;b.innerHTML='<span class=btn-spinner></span>Sending...';"
                            >
                                @csrf
                                <input type="hidden" name="redirect_tab" value="overview">
                                <label class="label">Reply to Designer</label>
                                <textarea
                                    class="premium-input"
                                    name="comment"
                                    rows="4"
                                    maxlength="10000"
                                    placeholder="Reply to Designer..."
                                    required
                                >{{ old('comment') }}</textarea>

                                @error('comment')
                                    <div style="font-size:9px;color:#b42318;margin-top:5px">{{ $message }}</div>
                                @enderror

                                <div style="margin-top:11px">
                                    <label class="label">Attach File (Optional)</label>
                                    <input class="premium-input" type="file" name="attachments[]" multiple data-accumulate-files>
                                    <div style="font-size:8px;color:#98a2b3;margin-top:5px">Up to 10 files · Maximum 100 MB each</div>
                                    @error('attachments.*')
                                        <div style="font-size:9px;color:#b42318;margin-top:5px">{{ $message }}</div>
                                    @enderror
                                </div>

                                <button type="submit" class="btn btn-primary" style="width:100%;margin-top:12px">Send Reply</button>
                            </form>
                        @endif
                    </div>
                </details>
                @endif
            </div>
            <aside><section class="panel"><div class="panel-header"><div class="panel-title">Current Status</div></div><div class="panel-body"><span class="badge badge-red">{{ $statuses[$task->status] ?? ucwords(str_replace('_',' ',$task->status)) }}</span>@if(in_array($task->status,['in_progress','waiting_confirmation','rework'],true))<div class="progress-card"><div class="progress-head"><span class="progress-title">Creative Progress</span><span class="progress-value">{{ $progressPercentage }}%</span></div><div class="progress-track"><x-progress-fill :percentage="$progressPercentage" /></div><div class="progress-summary">{{ $eodCompletedTotal }} of {{ $task->total_creatives }} creatives completed • {{ $eodRemaining }} remaining</div></div>@endif<div class="activity-item" style="margin-top:12px"><strong>Assigned Designer</strong><p>{{ $task->designer?->name ?? '—' }}</p></div><div class="activity-item" style="margin-top:8px"><strong>Due Date</strong><p>{{ $task->due_at?->format('d M Y, h:i A') }}</p></div>@if(!in_array($task->status, ['waiting_confirmation','rework','completed'], true))<a href="{{ route('bd.tasks.edit',$task) }}" class="btn btn-primary" style="width:100%;margin-top:12px">Edit Task</a>@endif</div></section></aside>
        </div>
    </section>

    {{-- Floating task chat (replaces the old Comments tab). Same bd.tasks.comments.store action, validation and attachment limits. --}}
    <div class="cb-root" x-show="tab === 'overview'" x-cloak>
        @include('partials.task-chat-styles')

        <button type="button" class="cb-launch" x-show="!chatOpen" @click="openChat()" aria-label="Open task chat" title="Task chat">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
            <span class="cb-badge" x-show="unreadCount > 0 && !chatOpen" x-text="unreadCount" x-cloak></span>
        </button>

        <section class="cb-panel" x-show="chatOpen" x-cloak
            x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-3 scale-95" x-transition:enter-end="opacity-100 translate-y-0 scale-100"
            x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100 translate-y-0 scale-100" x-transition:leave-end="opacity-0 translate-y-3 scale-95"
            @keydown.escape.window="chatOpen = false" aria-label="Task chat">
            <header class="cb-head">
                <span class="cb-head-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span>
                <div>
                    <div class="cb-title">Task Chat</div>
                    <div class="cb-sub" id="bdchat-sub">{{ $task->task_id }} · {{ $generalComments->count() }} {{ \Illuminate\Support\Str::plural('message', $generalComments->count()) }}</div>
                </div>
                <button type="button" class="cb-min" @click="chatOpen = false" aria-label="Minimise chat" title="Minimise">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </button>
            </header>

            @php
                $chatFiles = $generalComments->flatMap(fn ($c) => $c->attachments->map(fn ($a) => ['file' => $a, 'by' => (int) $c->user_id === (int) auth()->id() ? 'You' : ($c->user?->name ?? 'User'), 'at' => $c->created_at]));
            @endphp
            <div class="cb-tabs" role="tablist" aria-label="Chat sections">
                <button type="button" role="tab" :class="{ 'is-active': chatTab === 'chat' }" @click="chatTab = 'chat'; scrollChat()">Chat</button>
                <button type="button" role="tab" :class="{ 'is-active': chatTab === 'files' }" @click="chatTab = 'files'">Shared files <span class="cb-tab-count" id="bdchat-filecount">{{ $chatFiles->count() }}</span></button>
            </div>

            <div class="cb-filesbody" id="bdchat-files" x-show="chatTab === 'files'" x-cloak>
                @forelse($chatFiles as $row)
                    <div class="cb-filerow">
                        <span class="cb-filerow-ico">📎</span>
                        <div class="cb-filerow-main">
                            <div class="cb-filerow-name" title="{{ $row['file']->original_name }}">{{ $row['file']->original_name }}</div>
                            <div class="cb-filerow-meta">{{ $row['by'] }} · {{ $row['at']?->format('d M · h:i A') }}</div>
                        </div>
                        <div class="cb-filerow-actions">
                            <a target="_blank" rel="noopener" href="{{ $row['file']->url }}">Open</a>
                            <a href="{{ $row['file']->url }}" download>Download</a>
                        </div>
                    </div>
                @empty
                    <div class="cb-empty"><strong>No shared files yet</strong>Files attached in the chat will be listed here.</div>
                @endforelse
            </div>

            <div class="cb-body" id="bdchat-body" x-ref="chatScroll" x-show="chatTab === 'chat'">
                @forelse($generalComments->reverse() as $comment)
                    @php
                        $isMe = (int) $comment->user_id === (int) auth()->id();
                        $chatRole = $comment->user?->role ?? 'default';
                        $chatName = $isMe ? 'You' : ($comment->user?->name ?? 'User');
                    @endphp
                    <div class="cb-msg {{ $isMe ? 'is-me' : 'is-them' }}">
                        <div class="cb-who">
                            <span>{{ $chatName }}</span>
                            @unless($isMe)<span class="role-pill role-{{ $chatRole }}">{{ in_array($chatRole, \App\Services\Operations\JobGroupChatService::ROLES, true) ? \App\Services\Operations\JobGroupChatService::roleLabel($chatRole) : ucwords(str_replace('_', ' ', $chatRole)) }}</span>@endunless
                        </div>
                        <div class="cb-bubble">{!! \App\Support\Chat\ChatMentions::to($comment) !!}{!! \App\Support\Chat\ChatMentions::html($comment) !!}</div>
                        @if($comment->attachments->isNotEmpty())
                            <div class="cb-files">
                                @foreach($comment->attachments as $attachment)
                                    @if(str_contains((string) $attachment->path, '__rework-voice-') || str_starts_with((string) $attachment->mime_type, 'audio/'))
                                        <audio class="cb-voice" controls preload="metadata" src="{{ $attachment->url }}" data-testid="chat-voice-note"></audio>
                                    @endif
                                    <div class="cb-file">
                                        <span class="cb-file-name" title="{{ $attachment->original_name }}">📎 {{ $attachment->original_name }}</span>
                                        <a target="_blank" rel="noopener" href="{{ $attachment->url }}">Open</a>
                                        <a href="{{ $attachment->url }}" download>Download</a>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        <div class="cb-time">{{ $comment->created_at?->format('d M · h:i A') }}</div>
                    </div>
                @empty
                    <div class="cb-empty"><strong>No messages yet</strong>Start the conversation with the Designer.</div>
                @endforelse
            </div>

            <form class="cb-foot" x-show="chatTab === 'chat'" method="POST" action="{{ route('bd.tasks.comments.store', $task) }}" @submit.prevent="sendChat($event)">
                @csrf
                <input type="hidden" name="upload_ids" value="">
                <div class="cb-pick">
                    <input type="file" id="cbFileInput" class="cb-file-input" multiple>
                    <div id="cbUploadList"></div>
                    <div class="mf-notice" id="cbUploadNotice"></div>
                </div>
                <div class="cb-compose">
                    <label class="cb-attach" for="cbFileInput" title="Attach files (up to 10 · 350 MB in total)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                    </label>
                    <textarea
                        class="cb-input"
                        name="comment"
                        rows="1"
                        maxlength="10000"
                        placeholder="Type a message. Use @ to tag someone"
                        required
                        x-init="window.AdinnChatMentions && AdinnChatMentions.attach($el, @js($chatMentionables ?? []))"
                        data-testid="bd-chat-input"
                        x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 110) + 'px'"
                        x-on:keydown.enter="if (!$event.shiftKey) { $event.preventDefault(); if (!uploadBusy) $el.form.requestSubmit(); }"
                    ></textarea>
                    <button type="submit" class="cb-send" :disabled="sending || uploadBusy" :title="uploadBusy ? 'Wait for the upload to finish' : 'Send'" aria-label="Send">
                        <svg x-show="!sending" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
                        <span x-show="sending" class="btn-spinner"></span>
                    </button>
                </div>
                <div class="cb-err" x-show="chatError" x-text="chatError"></div>
                <div class="cb-note">Multiple files · up to 350 MB in total</div>
            </form>
            <script>
            (function () {
                if (typeof AdinnMultiFileUpload === 'undefined') return;
                var form = document.querySelector('form.cb-foot');
                AdinnMultiFileUpload.init({
                    input: document.getElementById('cbFileInput'),
                    list: document.getElementById('cbUploadList'),
                    notice: document.getElementById('cbUploadNotice'),
                    purpose: 'comment',
                    taskId: {{ (int) $task->id }},
                    hardLimit: true,
                    maxFiles: 10,
                    resetEvent: 'bd-chat-sent',
                    onChange: function (ids, busy) {
                        var field = form && form.querySelector('[name=upload_ids]');
                        if (field) field.value = ids;
                        window.dispatchEvent(new CustomEvent('cb-upload-state', { detail: { busy: busy } }));
                    },
                    urls: {
                        initiate: '{{ route('bd.uploads.initiate') }}',
                        active: '{{ route('bd.uploads.active') }}',
                        partUrl: function (id) { return '{{ url('/bd/uploads') }}/' + id + '/part-url'; },
                        parts: function (id) { return '{{ url('/bd/uploads') }}/' + id + '/parts'; },
                        complete: function (id) { return '{{ url('/bd/uploads') }}/' + id + '/complete'; },
                        abort: function (id) { return '{{ url('/bd/uploads') }}/' + id + '/abort'; },
                    },
                });
            })();
            </script>
        </section>
    </div>

    @if($declineRequests->isNotEmpty())<section class="bd-tab-panel" x-show="tab==='decline-details'" x-cloak><div class="panel"><div class="panel-header"><div class="panel-title">Decline Details</div></div><div class="panel-body">
        @foreach($declineRequests as $request)<div class="bd-request-card"><div class="bd-request-head"><div><div class="bd-request-title">Decline {{ ucwords(str_replace('_',' ',$request->overall_status)) }}</div><div class="bd-request-meta">{{ $request->created_at?->format('d M Y · h:i A') }}</div></div><span class="badge badge-dark">{{ ucwords(str_replace('_',' ',$request->overall_status)) }}</span></div><div class="bd-request-grid"><div class="bd-request-field"><strong>Requested At</strong>{{ $request->created_at?->format('d M Y · h:i A') }}</div><div class="bd-request-field"><strong>Requested By</strong>{{ $request->requester?->name ?? '—' }}</div><div class="bd-request-field"><strong>Responded At</strong>{{ in_array($request->overall_status,['pending_approval','pending_designer_head','pending_admin'],true) ? 'Pending Response' : optional($request->admin_action_at ?: $request->designer_head_action_at)->format('d M Y · h:i A') }}</div><div class="bd-request-field"><strong>Responded By</strong>{{ in_array($request->overall_status,['pending_approval','pending_designer_head','pending_admin'],true) ? '—' : (($request->adminActor ?: $request->designerHeadActor)?->name ?? '—') }}</div><div class="bd-request-field"><strong>Approved Designer</strong>{{ $request->approvedDesigner?->name ?? '—' }}</div><div class="bd-request-field" style="grid-column:1/-1"><strong>Request Reason</strong>{{ $request->reason }}</div>@if($request->decision_reason)<div class="bd-request-field" style="grid-column:1/-1"><strong>{{ $request->overall_status === 'approved' ? 'Approval Reason' : 'Decline Reason' }}</strong>{{ $request->decision_reason }}</div>@endif</div></div>@endforeach
    </div></div></section>@endif

    @if($splitRequests->isNotEmpty())<section class="bd-tab-panel" x-show="tab==='split-details'" x-cloak><div class="panel"><div class="panel-header"><div class="panel-title">Split Details</div></div><div class="panel-body">
        @foreach($splitRequests as $request)
            <div style="margin-bottom:16px">@include('partials.split-details-card', ['request' => $request, 'taskShowRoute' => 'bd.tasks.show'])</div>
        @endforeach
    </div></div></section>@endif

    @if($swapRequests->isNotEmpty())<section class="bd-tab-panel" x-show="tab==='swap-details'" x-cloak><div class="panel"><div class="panel-header"><div class="panel-title">Swap Details</div></div><div class="panel-body">
        @foreach($swapRequests as $request)<div class="bd-request-card"><div class="bd-request-head"><div><div class="bd-request-title">Swap {{ ucwords(str_replace('_',' ',$request->overall_status)) }}</div><div class="bd-request-meta">Requested by {{ $request->requester?->name ?? 'Designer' }} · {{ $request->created_at?->format('d M Y · h:i A') }}</div></div><span class="badge badge-dark">{{ ucwords(str_replace('_',' ',$request->overall_status)) }}</span></div><div class="bd-request-grid"><div class="bd-request-field"><strong>Requested At</strong>{{ $request->created_at?->format('d M Y · h:i A') }}</div><div class="bd-request-field"><strong>Responded At</strong>{{ in_array($request->overall_status,['pending_approval','pending_designer_head','pending_admin'],true) ? 'Pending Response' : optional($request->admin_action_at ?: $request->designer_head_action_at)->format('d M Y · h:i A') }}</div><div class="bd-request-field"><strong>Responded By</strong>{{ in_array($request->overall_status,['pending_approval','pending_designer_head','pending_admin'],true) ? '—' : (($request->adminActor ?: $request->designerHeadActor)?->name ?? '—') }}</div><div class="bd-request-field"><strong>Preferred Designer</strong>{{ $request->targetDesigner?->name ?? '—' }}</div><div class="bd-request-field"><strong>Approved Designer</strong>{{ $request->approvedDesigner?->name ?? '—' }}</div>@if($request->decision_reason)<div class="bd-request-field" style="grid-column:1/-1"><strong>Decision Reason</strong>{{ $request->decision_reason }}</div>@endif</div></div>@endforeach
    </div></div></section>@endif

    @if($statusChangeRequests->isNotEmpty())<section class="bd-tab-panel" x-show="tab==='status-change-request'" x-cloak><div class="panel"><div class="panel-header"><div class="panel-title">Status Change Request</div></div><div class="panel-body">
        @foreach($statusChangeRequests as $request)
            @php
                $isPendingStatusChange = in_array($request->overall_status, ['pending_approval', 'pending_designer_head', 'pending_admin'], true);
                $fromLabel = \App\Services\DesignTaskStatusService::STATUSES[$request->from_status] ?? $request->from_status;
                $toLabel = \App\Services\DesignTaskStatusService::STATUSES[$request->to_status] ?? $request->to_status;
            @endphp
            <div class="bd-request-card"><div class="bd-request-head"><div><div class="bd-request-title">{{ $fromLabel }} → {{ $toLabel }}</div><div class="bd-request-meta">Requested by {{ $request->requester?->name ?? 'Designer' }} · {{ $request->created_at?->format('d M Y · h:i A') }}</div></div><span class="badge badge-dark">{{ ucwords(str_replace('_',' ',$request->overall_status)) }}</span></div><div class="bd-request-grid">
                <div class="bd-request-field"><strong>Current Status</strong>{{ $fromLabel }}</div>
                <div class="bd-request-field"><strong>Requested Status</strong>{{ $toLabel }}</div>
                <div class="bd-request-field"><strong>Requested At</strong>{{ $request->created_at?->format('d M Y · h:i A') }}</div>
                <div class="bd-request-field"><strong>Approval Status</strong>{{ $isPendingStatusChange ? 'Waiting for Designer Head' : ucwords(str_replace('_',' ',$request->overall_status)) }}</div>
                <div class="bd-request-field"><strong>Approved/Rejected By</strong>{{ $isPendingStatusChange ? '—' : (($request->adminActor ?: $request->designerHeadActor)?->name ?? '—') }}</div>
                <div class="bd-request-field"><strong>Approved/Rejected At</strong>{{ $isPendingStatusChange ? '—' : optional($request->admin_action_at ?: $request->designer_head_action_at)->format('d M Y · h:i A') }}</div>
                @if($isPendingStatusChange)<div class="bd-request-field"><strong>Waiting</strong>{{ $request->created_at?->diffForHumans(null, true) }}</div>@endif
                <div class="bd-request-field" style="grid-column:1/-1"><strong>Reason</strong>{{ $request->reason }}</div>
                @if($request->decision_reason)<div class="bd-request-field" style="grid-column:1/-1"><strong>Decision Reason</strong>{{ $request->decision_reason }}</div>@endif
            </div></div>
        @endforeach
    </div></div></section>@endif

    <section class="bd-tab-panel" x-show="tab==='history'" x-cloak x-data="{ historyView: 'pipeline' }">
        <div class="history-switcher">
            <button
                type="button"
                class="history-switch-btn"
                :class="{ 'active': historyView === 'pipeline' }"
                @click="historyView='pipeline'"
            >
                Pipeline History
            </button>

            <button
                type="button"
                class="history-switch-btn"
                :class="{ 'active': historyView === 'task' }"
                @click="historyView='task'"
            >
                Edit History
            </button>
        </div>

        <div x-show="historyView === 'pipeline'">
            <div class="history-view-card">
                <div class="history-view-head">
                    <div>
                        <div class="history-view-title">Pipeline History</div>
                        <div class="history-view-subtitle">Complete workflow, comment and status activity.</div>
                    </div>
                    <span class="history-view-count">{{ $pipelineEvents->count() }} Events</span>
                </div>

                <div class="history-view-body">
                    @forelse($pipelineEvents as $event)
                        @php
                            $historyRole = $event['role'] ?? 'default';
                        @endphp

                        <div class="history-pipeline-card role-{{ $historyRole }}">
                            <div class="history-pipeline-top">
                                <div class="history-pipeline-title">{{ $event['title'] }}</div>
                                <span class="history-role-badge role-{{ $historyRole }}">
                                    {{ $historyRole === 'default' ? 'System' : ucwords(str_replace('_', ' ', $historyRole)) }}
                                </span>
                            </div>

                            <div class="history-pipeline-meta">
                                {{ str_ireplace('reconciled', 'moved to', $event['description']) }}
                                · {{ $event['created_at']?->format('d M Y · h:i A') }}
                            </div>
                        </div>
                    @empty
                        <div class="history-nothing">No pipeline events have been recorded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>

        <div x-show="historyView === 'task'" x-cloak>
            <div class="history-view-card">
                <div class="history-view-head">
                    <div>
                        <div class="history-view-title">Edit History</div>
                        <div class="history-view-subtitle">Every recorded change to task information.</div>
                    </div>
                    <span class="history-view-count">{{ $editHistory->count() }} Updates</span>
                </div>

                <div class="history-view-body">
                    @forelse($editHistory as $changes)
                        @php
                            $firstChange = $changes->first();
                        @endphp

                        <div class="history-task-batch">
                            <div class="history-task-head">
                                <div class="history-task-editor">
                                    {{ $firstChange->editor?->name ?? 'User' }}
                                </div>
                                <div class="history-task-time">
                                    {{ $firstChange->created_at?->format('d M Y · h:i A') }}
                                </div>
                            </div>

                            @foreach($changes as $change)
                                <div class="history-task-row">
                                    <div class="history-task-field">{{ $change->field_name }}</div>

                                    <div class="history-task-values">
                                        <div class="history-task-old">
                                            <del>{{ $change->old_value ?: '—' }}</del>
                                        </div>
                                        <div class="history-task-arrow">→</div>
                                        <div class="history-task-new">
                                            {{ $change->new_value ?: '—' }}
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <div class="history-nothing">No task edits have been recorded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </section>

    @if($task->isPastBdReview() || in_array($task->status, ['in_progress','waiting_confirmation','rework','operation_rework_review','completed'], true))
    <section class="bd-tab-panel" x-show="tab==='eod'" x-cloak>
        <div class="panel">
            <div class="panel-header">
                <div>
                    <div class="panel-title">Progress Updates</div>
                    <div style="font-size:10px;color:#667085;margin-top:3px">Designer Progress Updates records and Rework uploads.</div>
                </div>
            </div>
            <div class="panel-body">

                <div class="bd-eod-overall">
                    <div class="bd-eod-overall-head">
                        <span>Overall Completion</span>
                        <strong>{{ $progressPercentage }}%</strong>
                    </div>
                    <div class="progress-track"><x-progress-fill :percentage="$progressPercentage" /></div>
                </div>

                <div class="bd-eod-summary">
                    <div class="bd-eod-card"><span>Total Creatives</span><strong>{{ $task->total_creatives }}</strong></div>
                    <div class="bd-eod-card"><span>Completed</span><strong>{{ $eodCompletedTotal }}</strong></div>
                    <div class="bd-eod-card"><span>Remaining</span><strong>{{ $eodRemaining }}</strong></div>
                    <div class="bd-eod-card rework-stat"><span>Rework Count</span><strong>{{ $reworkCount }}</strong></div>
                </div>

                @include('partials.progress-timeline', ['timeline' => $progressTimeline, 'task' => $task])

                @if($task->status === 'waiting_confirmation')
                    <div class="bd-review-box" x-data="{
                        panel: {!! ($errors->has('number_of_creatives') || $errors->has('comment') || $errors->has('attachment') || $errors->has('voice_note')) ? "'rework'" : (($errors->has('designer_attitude') || $errors->has('design_satisfaction') || $errors->has('rework_iteration') || $errors->has('meeting_deadline') || $errors->has('client_satisfaction') || $errors->has('rating_comment') || $errors->has('completion_type')) ? "'rating'" : 'null') !!},
                        submitting: false,
                        completionType: '',
                        completionTypeError: {{ $errors->has('completion_type') ? 'true' : 'false' }},
                        designerAttitude: {{ (float) old('designer_attitude', 0) }},
                        designSatisfaction: {{ (float) old('design_satisfaction', 0) }},
                        reworkIteration: {{ (float) old('rework_iteration', 0) }},
                        meetingDeadline: {{ (float) old('meeting_deadline', 0) }},
                        clientSatisfaction: {{ (float) old('client_satisfaction', 0) }},
                        overall(){
                            const values=[this.designerAttitude,this.designSatisfaction,this.reworkIteration,this.meetingDeadline,this.clientSatisfaction].map(Number);
                            if(values.some(v => !v)) return 0;
                            // Snap to the nearest 0.5 star — matches the server-side rounding in
                            // AssignedTaskController::completeWithRating(), so the live preview
                            // never shows a value the backend wouldn't also store (e.g. 4.7).
                            return Math.round((values.reduce((a,b)=>a+b,0)/5)*2)/2;
                        },
                        onReworkSubmit(event){
                            if(this.submitting){ event.preventDefault(); return; }
                            const form = event.target;
                            const countInput = form.querySelector('[name=number_of_creatives]');
                            const countError = countInput.nextElementSibling;
                            const comment = form.querySelector('[name=comment]');
                            const commentError = comment.nextElementSibling;
                            const count = parseInt(countInput.value, 10);
                            let blocked = false;
                            if(!Number.isInteger(count) || count < 1){ countError.style.display='block'; blocked = true; } else { countError.style.display='none'; }
                            const voice = form.querySelector('[name=voice_note]');
                            const hasVoice = !!(voice && voice.files && voice.files.length);
                            if(!comment.value.trim() && !hasVoice){ commentError.style.display='block'; blocked = true; } else { commentError.style.display='none'; }
                            if(blocked){ event.preventDefault(); return; }
                            this.submitting = true;
                        },
                        onCompleteSubmit(event){
                            if(this.submitting){ event.preventDefault(); return; }
                            if(!this.completionType){
                                event.preventDefault();
                                this.completionTypeError = true;
                                return;
                            }
                            this.completionTypeError = false;
                            this.submitting = true;
                        }
                    }">
                        <h3>BD Confirmation</h3>
                        <p>Choose Rework if corrections are required, or complete the task after submitting the Designer rating.</p>

                        <div class="bd-review-actions">
                            <button type="button" class="btn bd-danger-btn" @click="panel = (panel === 'rework' ? null : 'rework')">Move to Rework</button>
                            <button type="button" class="btn bd-complete-btn" @click="panel = (panel === 'rating' ? null : 'rating')">Mark As Completed</button>
                        </div>

                        <form method="POST" action="{{ route('bd.tasks.rework', $task) }}" enctype="multipart/form-data" style="margin-top:12px" x-show="panel === 'rework'" x-cloak @submit="onReworkSubmit($event)">
                            @csrf
                            <div class="bd-review-grid">
                                <div>
                                    <label class="label">Number of Creatives</label>
                                    <input class="premium-input" type="number" name="number_of_creatives" min="1" step="1" max="{{ $task->total_creatives }}" value="{{ old('number_of_creatives') }}" placeholder="e.g. 2" oninput="this.nextElementSibling.style.display='none'">
                                    <div class="error" style="{{ $errors->has('number_of_creatives') ? '' : 'display:none' }}">{{ $errors->first('number_of_creatives') ?: 'Enter a valid number of creatives.' }}</div>
                                </div>
                                <div>
                                    <label class="label">Comments</label>
                                    <textarea class="premium-input" name="comment" rows="3" maxlength="10000" placeholder="Describe the corrections required, or record a voice note below..." oninput="this.nextElementSibling.style.display='none'">{{ old('comment') }}</textarea>
                                    <div class="error" style="{{ $errors->has('comment') ? '' : 'display:none' }}">{{ $errors->first('comment') ?: 'Enter the rework comments or record a voice note.' }}</div>
                                    @include('bd.tasks.partials.rework-voice')
                                </div>
                                <div>
                                    <label class="label">Attachment (optional)</label>
                                    <input class="premium-input" type="file" name="attachment" accept=".zip,application/zip">
                                    <div class="muted" style="margin-top:5px">ZIP only · Maximum 6 GB</div>
                                    <div class="error" style="{{ $errors->has('attachment') ? '' : 'display:none' }}">{{ $errors->first('attachment') ?: 'Only ZIP files are allowed.' }}</div>
                                </div>
                            </div>
                            <div class="bd-review-actions">
                                <button type="submit" class="btn bd-danger-btn" :disabled="submitting">
                                    <span x-show="!submitting">Confirm Rework</span>
                                    <span x-show="submitting" x-cloak><span class="btn-spinner"></span>Submitting...</span>
                                </button>
                                <button type="button" class="btn btn-secondary" @click="panel = null" :disabled="submitting">Cancel</button>
                            </div>
                        </form>

                        <div class="bdc-card" style="margin-top:12px" x-show="panel === 'rating'" x-cloak x-data="{ ratingComment: @js(old('rating_comment', '')) }">
                            <div class="bdc-header">
                                <div class="bdc-header-icon">📋</div>
                                <div>
                                    <div class="bdc-title">BD Confirmation</div>
                                    <div class="bdc-subtitle">Please rate the designer and choose how you want to proceed.</div>
                                </div>
                                <button type="button" class="bdc-close" @click="panel = null" :disabled="submitting" aria-label="Close">×</button>
                            </div>

                            <form method="POST" action="{{ route('bd.tasks.complete-with-rating', $task) }}" @submit="onCompleteSubmit($event)">
                                @csrf
                                <div class="bdc-body">

                                @php
                                    $ratingFields = [
                                        ['key' => 'designer_attitude', 'label' => 'Designer Attitude', 'sub' => 'Professionalism & communication', 'model' => 'designerAttitude', 'icon' => '👤', 'bg' => '#eff6ff', 'fg' => '#2563eb'],
                                        ['key' => 'design_satisfaction', 'label' => 'Design Satisfaction', 'sub' => 'Quality, creativity & alignment', 'model' => 'designSatisfaction', 'icon' => '🎨', 'bg' => '#ecfdf3', 'fg' => '#16a34a'],
                                        ['key' => 'rework_iteration', 'label' => 'Rework Iteration', 'sub' => 'Responsiveness to feedback', 'model' => 'reworkIteration', 'icon' => '↺', 'bg' => '#f5f3ff', 'fg' => '#7c3aed'],
                                        ['key' => 'meeting_deadline', 'label' => 'Meeting Deadline', 'sub' => 'Timely delivery', 'model' => 'meetingDeadline', 'icon' => '📅', 'bg' => '#fff7ed', 'fg' => '#ea580c'],
                                        ['key' => 'client_satisfaction', 'label' => 'Client Satisfaction', 'sub' => 'Client feedback & acceptance', 'model' => 'clientSatisfaction', 'icon' => '♥', 'bg' => '#fdf2f8', 'fg' => '#db2777'],
                                    ];
                                @endphp

                                @foreach($ratingFields as $ratingField)
                                    <div class="bdc-row">
                                        <div class="bdc-row-icon" style="background:{{ $ratingField['bg'] }};color:{{ $ratingField['fg'] }}">{{ $ratingField['icon'] }}</div>
                                        <div class="bdc-row-text">
                                            <div class="bdc-row-label">{{ $ratingField['label'] }}</div>
                                            <div class="bdc-row-sub">{{ $ratingField['sub'] }}</div>
                                        </div>
                                        <div class="bdc-row-stars">
                                            <input type="hidden" name="{{ $ratingField['key'] }}" x-model.number="{{ $ratingField['model'] }}">
                                            <div class="star-picker">
                                                @for($star = 1; $star <= 5; $star++)
                                                    <span class="star-unit">
                                                        <span class="star-empty"></span>
                                                        <span class="star-fill" :style="`width:${Math.max(0, Math.min(1, {{ $ratingField['model'] }} - {{ $star - 1 }})) * 100}%`"></span>
                                                        <button type="button" class="star-half-hit left" aria-label="{{ $star - 0.5 }} stars" title="{{ $star - 0.5 }}" @click="{{ $ratingField['model'] }}={{ $star - 0.5 }}"></button>
                                                        <button type="button" class="star-half-hit right" aria-label="{{ $star }} stars" title="{{ $star }}" @click="{{ $ratingField['model'] }}={{ $star }}"></button>
                                                    </span>
                                                @endfor
                                            </div>
                                            <div class="bdc-row-value" x-text="{{ $ratingField['model'] }} ? Number({{ $ratingField['model'] }}) + ' / 5' : '— / 5'"></div>
                                        </div>
                                    </div>
                                    @error($ratingField['key'])<div class="error">{{ $message }}</div>@enderror
                                @endforeach

                                <div class="bdc-row bdc-row-overall">
                                    <div class="bdc-row-icon" style="background:#eef1f5;color:#475467">📊</div>
                                    <div class="bdc-row-text">
                                        <div class="bdc-row-label">Overall Rating</div>
                                    </div>
                                    <div class="bdc-row-stars">
                                        @for($star = 1; $star <= 5; $star++)
                                            <span class="rating-static-star" :style="`--star-fill:${Math.max(0, Math.min(1, overall() - {{ $star - 1 }})) * 100}%`" aria-hidden="true"></span>
                                        @endfor
                                        <div class="bdc-row-value" x-text="(overall() || 0) + ' / 5'"></div>
                                    </div>
                                </div>

                                <div class="error" x-show="overall() === 0" style="display:none">Please provide a star rating before completing this task.</div>

                                <div class="bdc-section">
                                    <div class="bdc-section-label">💬 Comments <span class="bdc-optional">(Optional)</span></div>
                                    <div style="margin-top:7px">
                                        <textarea class="premium-input" name="rating_comment" rows="3" maxlength="10000" x-model="ratingComment" :required="overall() > 0 && overall() < 3" placeholder="Add your rating comments...">{{ old('rating_comment') }}</textarea>
                                        <div class="bdc-char-count" x-text="ratingComment.length + '/300'"></div>
                                    </div>
                                    <div x-show="overall() > 0 && overall() < 3" style="color:#dc2626;font-size:9px;margin-top:2px">Comments are required below 3 stars.</div>
                                    @error('rating_comment')<div class="error">{{ $message }}</div>@enderror
                                </div>

                                <div class="bdc-section">
                                    <div class="bdc-section-label">↗ Task Completion Type</div>

                                    <label class="bdc-option" :class="{'is-selected': completionType === 'completed'}">
                                        <input type="radio" name="completion_type_choice" value="completed" x-model="completionType" @change="completionTypeError = false">
                                        <span class="bdc-option-radio"></span>
                                        <div>
                                            <strong>Move to Completed</strong>
                                            <span>Mark this task as completed. It will not be sent for printing or to Operations.</span>
                                        </div>
                                    </label>
                                    <label class="bdc-option" :class="{'is-selected': completionType === 'prepare_printing_file'}">
                                        <input type="radio" name="completion_type_choice" value="prepare_printing_file" x-model="completionType" @change="completionTypeError = false">
                                        <span class="bdc-option-radio"></span>
                                        <div>
                                            <strong>Move to Prepare Printing File</strong>
                                            <span>The Designer prepares the printing files and then moves the task to the Operations team.</span>
                                        </div>
                                    </label>

                                    <input type="hidden" name="completion_type" x-model="completionType">
                                    <div class="error" x-show="completionTypeError" x-cloak style="margin-top:8px">Please select a completion type.</div>
                                </div>

                                <div class="bdc-actions">
                                    <button type="button" class="bdc-btn-cancel" @click="panel = null" :disabled="submitting">Cancel</button>
                                    <button type="submit" class="bdc-btn-confirm" :disabled="submitting || overall() === 0">
                                        <span x-show="!submitting">✓ Confirm</span>
                                        <span x-show="submitting" x-cloak><span class="btn-spinner"></span>Processing...</span>
                                    </button>
                                </div>
                                </div>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </section>
    @endif

    @if($reworkRounds)
    <section class="bd-tab-panel" x-show="tab==='operation-rework'" x-cloak data-testid="bd-operation-rework">
        @include('partials.operation-rework.styles')
        @if($task->status === \App\Models\DesignTask::STATUS_OPERATION_REWORK_REVIEW)
            <div class="orw orw-action" x-data="{ busy: false, back: @js($errors->has('return_reason')) }" @submit="if (busy) { $event.preventDefault() } else { busy = true }">
                <div><b>Verify the rework</b><br>Compare what Operations rejected with the Designer's corrections and files. If everything is right, move it to Prepare Printing File. If not, send it back to the Designer.</div>
                <div class="orw-buttons">
                    <button class="btn btn-secondary" type="button" :disabled="busy" :aria-expanded="back" aria-controls="orwReturn" @click="back = !back; if (back) setTimeout(() => $refs.reason.focus(), 50)" data-testid="bd-send-back">Send back to Designer</button>
                    <form method="POST" action="{{ route('bd.tasks.operation-rework.verify', $task) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit" :disabled="busy" data-testid="bd-prepare-printing-file">Prepare Printing File</button>
                    </form>
                </div>
                <form method="POST" action="{{ route('bd.tasks.operation-rework.return', $task) }}" class="orw-return" id="orwReturn" x-show="back" x-cloak data-testid="bd-send-back-form">
                    @csrf
                    <label for="orwReason">What is still wrong?</label>
                    <textarea class="premium-input" id="orwReason" name="return_reason" x-ref="reason" maxlength="1000" required placeholder="The Designer sees this reason.">{{ old('return_reason') }}</textarea>
                    @error('return_reason')<div class="orw-err" role="alert" style="margin:0 0 8px">{{ $message }}</div>@enderror
                    <button class="btn btn-primary" type="submit" :disabled="busy" data-testid="bd-send-back-confirm">Confirm and send back</button>
                </form>
            </div>
            <div class="orw orw-compare">
                @include('partials.operation-rework.operations-checklist', ['round' => $reworkRounds[0], 'answer' => false])
                <div>@include('partials.operation-rework.designer-checklist', ['round' => $reworkRounds[0]])</div>
            </div>
            @include('partials.operation-rework.returned', ['round' => $reworkRounds[0]])
            @include('partials.operation-rework.history', ['rounds' => array_slice($reworkRounds, 1)])
        @else
            @include('partials.operation-rework.history', ['rounds' => $reworkRounds, 'open' => true])
        @endif
        @error('rework_review')<div class="orw-err" role="alert">{{ $message }}</div>@enderror
    </section>
    @endif

    @if($task->operations_status || $task->status === \App\Models\DesignTask::STATUS_PREPARE_PRINTING_FILE)
    <section class="bd-tab-panel" x-show="tab==='operations'" x-cloak>
        @include('partials.operations-panel', ['task' => $task, 'canEditLinks' => $task->operations_status && (int) $task->assigned_by === (int) auth()->id()])
    </section>
    @endif

    @if($task->isPastBdReview() || $task->status === 'completed')
    <section class="bd-tab-panel" x-show="tab==='ratings'" x-cloak>
        <div class="panel">
            <div class="panel-header">
                <div>
                    <div class="panel-title">Ratings</div>
                    <div style="font-size:9px;color:#667085;margin-top:3px">Final BD rating submitted when the task was completed.</div>
                </div>
            </div>

            <div class="panel-body">
                @include('partials.task-ratings', ['taskRating' => $taskRating])
            </div>
        </div>
    </section>
    @endif
</div>
@endsection