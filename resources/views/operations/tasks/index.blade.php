@extends('layouts.app')
@section('title', 'Operations')
@section('workspace-title', 'Operations')
@section('workspace-subtitle', 'Tickets handed over by BD')
@section('content')
<style>
    .ops-board{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(290px,340px);gap:14px;overflow-x:auto;padding-bottom:10px}
    .ops-col{background:#f7f8fa;border:1px solid #e6e9ef;border-top:3px solid #9333ea;border-radius:14px;padding:10px;min-height:240px}
    .ops-col-head{display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:900;padding:4px 4px 10px}
    .ops-count{background:#f3e8ff;color:#7e22ce;border-radius:999px;padding:2px 9px;font-size:10px}
    .ops-card{display:block;background:#fff;border:1px solid #e6e9ef;border-radius:11px;padding:11px;margin-bottom:9px;text-decoration:none;color:inherit}
    .ops-card:hover{border-color:#9333ea}.ops-card small{display:block;color:#667085;font-size:10px;margin-top:3px}
</style>
<form method="GET" class="filter-bar compact" style="margin-bottom:14px">
    <input class="premium-input" name="q" value="{{ $search }}" placeholder="Search task ID, name or client">
    <select class="premium-select" name="vertical">
        <option value="">All Verticals</option>
        @foreach($verticals as $v)<option value="{{ $v }}" @selected($vertical === $v)>{{ ucwords(str_replace('_',' ',$v)) }}</option>@endforeach
    </select>
    <button class="btn btn-dark" type="submit">Filter</button>
    <button class="btn btn-secondary" type="button" id="ops-refresh" title="Reload the board now">↻ Refresh</button>
</form>
<div id="ops-board-wrap">
    @include('operations.tasks._board')
</div>
<script>
(function () {
    var wrap = document.getElementById('ops-board-wrap');
    function refresh(force) {
        if (document.hidden && force !== true) return;
        var params = new URLSearchParams(window.location.search);
        params.set('fragment', '1');
        fetch(window.location.pathname + '?' + params.toString(), {headers: {'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
            .then(function (r) { return r.ok ? r.text() : null; })
            .then(function (html) { if (html !== null && html.indexOf('ops-board') !== -1) { wrap.innerHTML = html; } })
            .catch(function () {});
    }
    setInterval(refresh, 10000);
    document.addEventListener('visibilitychange', function () { refresh(); });
    document.getElementById('ops-refresh').addEventListener('click', function () { refresh(true); });
})();
</script>
@endsection
