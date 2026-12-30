<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Adinn Design Task Manager')</title>
    @include('partials.favicon')
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/adinn-premium.css') }}">
    <script src="{{ asset('js/large-zip-upload.js') }}?v={{ @filemtime(public_path('js/large-zip-upload.js')) }}"></script>
    <script src="{{ asset('js/multi-file-upload.js') }}?v={{ @filemtime(public_path('js/multi-file-upload.js')) }}"></script>
    @livewireStyles
    @stack('styles')
    @if(in_array(auth()->user()->role ?? null, ['operations', 'operations_head', 'printing_manager', 'printer'], true))
        {{-- Operational Team / Printing Team shell (sidebar + header), loaded after the page styles so it wins. --}}
        <link rel="stylesheet" href="{{ asset('css/operations-shell.css') }}?v={{ @filemtime(public_path('css/operations-shell.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/ops-polish.css') }}?v={{ @filemtime(public_path('css/ops-polish.css')) }}">
        @if((auth()->user()->role ?? null) === 'operations_head' || request()->routeIs('operations.calendar', 'printing.calendar'))<link rel="stylesheet" href="{{ asset('css/ops-head-calendar.css') }}?v={{ @filemtime(public_path('css/ops-head-calendar.css')) }}">@endif
        {{-- Operational Team only: one look for every page of the module (cards, filters, tables, motion). --}}
        @if(in_array(auth()->user()->role ?? null, ['operations', 'printing_manager', 'printer'], true))<link rel="stylesheet" href="{{ asset('css/ops-ui.css') }}?v={{ @filemtime(public_path('css/ops-ui.css')) }}">@endif
        @stack('calendar-look')
    @elseif(request()->routeIs('admin.printing-calendar'))
        {{-- Admin: the same calendar, full screen. --}}
        @foreach(['ops-head-calendar', 'admin-printing-calendar'] as $css)<link rel="stylesheet" href="{{ asset("css/{$css}.css") }}?v={{ @filemtime(public_path("css/{$css}.css")) }}">@endforeach
        @stack('calendar-look')
    @endif

<style>
    .multi-file-list{
        display:flex;
        flex-direction:column;
        gap:6px;
        margin-top:8px;
    }
    .multi-file-list:empty{display:none}
    .multi-file-item{
        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:10px;
        min-height:36px;
        padding:7px 9px;
        border:1px solid #e4e7ec;
        border-radius:9px;
        background:#f8fafc;
    }
    .multi-file-info{
        min-width:0;
        display:flex;
        align-items:center;
        gap:7px;
    }
    .multi-file-icon{
        width:22px;
        height:22px;
        border-radius:6px;
        display:grid;
        place-items:center;
        background:#fff0f1;
        color:#e30613;
        font-size:11px;
        font-weight:900;
        flex:0 0 auto;
    }
    .multi-file-copy{min-width:0}
    .multi-file-name{
        display:block;
        max-width:460px;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap;
        font-size:12px;
        font-weight:800;
        color:#344054;
    }
    .multi-file-size{
        display:block;
        margin-top:2px;
        font-size:10px;
        color:#98a2b3;
    }
    .multi-file-remove{
        width:25px;
        height:25px;
        border:1px solid #fecaca;
        border-radius:7px;
        background:#fff1f2;
        color:#b42318;
        font-size:16px;
        line-height:1;
        font-weight:700;
        cursor:pointer;
        flex:0 0 auto;
    }
    .multi-file-remove:hover{background:#ffe4e6}
    .multi-file-help{
        margin-top:5px;
        font-size:11px;
        color:#667085;
        line-height:1.5;
    }
    @media(max-width:700px){
        .multi-file-name{max-width:62vw}
    }
</style>

    {{-- Sidebar collapse (all roles): applied before the page is painted, so it never flickers. --}}
    <link rel="stylesheet" href="{{ asset('css/sidebar-collapse.css') }}?v={{ @filemtime(public_path('css/sidebar-collapse.css')) }}">
    <script>
        try { if (localStorage.getItem('adinn.sidebar') === 'collapsed') document.documentElement.classList.add('sb-collapsed'); } catch (e) {}
        @if(in_array(auth()->user()->role ?? null, ['operations', 'printing_manager', 'printer'], true)){{-- Operational and Printing modules: no animation on page load / refresh --}}document.documentElement.classList.add('ou-first'); setTimeout(function () { document.documentElement.classList.remove('ou-first'); }, 2600);@endif
        @if((auth()->user()->role ?? null) === 'operations'){{-- Operational module only: the bell rings when a new notification arrives --}}
        window.addEventListener('notification-toast', function () { var b = document.querySelector('.ops-team .notif-bell-btn'); if (!b) return; b.classList.remove('is-ringing'); void b.offsetWidth; b.classList.add('is-ringing'); setTimeout(function () { b.classList.remove('is-ringing'); }, 1700); });
        @endif
    </script>
</head>
<body>
@php
    $role = auth()->user()->role ?? null;
    $workspace = match($role) {
        'admin' => 'Administration',
        'bd' => 'Business Development',
        'designer' => 'Designer Workspace',
        'designer_head' => 'Designer Head',
        'operations' => 'Operational Team',
        'operations_head' => 'Operations Head',
        'printing_manager', 'printer' => 'Printing Team',
        default => 'Design Operations',
    };
    // Operational Team module: pending "New" submissions in the user's own verticals (sidebar badge).
    $opsModule = in_array($role, ['operations', 'operations_head'], true);
    $opsNewCount = $opsModule ? app(\App\Services\Operations\IncomingSubmissionService::class)->newCount(auth()->user()) : 0;
    // Printing Team (Printing Manager, Printing Operator) uses the same shell as the Operational Team.
    $printModule = in_array($role, ['printing_manager', 'printer'], true);
    $opsShell = $opsModule || $printModule;
    // Operations Head: Calendar only, full screen, no sidebar (profile and Logout are in the header menu).
    $calPage = $opsShell && request()->routeIs('operations.calendar', 'printing.calendar');
    $adminCal = request()->routeIs('admin.printing-calendar'); // opened from Printing Module: full screen, closed with X
    $headOnly = $role === 'operations_head' || $calPage || $adminCal; // calendar page: no sidebar, like the Operations Head's
    $calFab = $opsShell && $role !== 'operations' && ! /* Operations open it from the final approval only */ request()->routeIs('operations.calendar', 'printing.calendar', 'ops-head.calendar');
    $opsInitials = $opsShell ? collect(preg_split('/\s+/', trim((string) auth()->user()->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->join('') : '';
@endphp

<div class="workspace-shell {{ $opsShell ? 'ops-shell' : '' }} {{ $headOnly ? 'ops-head-shell' : '' }} {{ $adminCal ? 'admin-cal' : '' }} {{ $calFab ? 'has-cal-fab' : '' }} {{ $role === 'operations' ? 'ops-team' : '' }} {{ $printModule ? 'print-team' : '' }}" x-data="{ mobileNav: false }">
    @unless($headOnly)
    <aside class="workspace-sidebar" id="workspaceSidebar" :class="{ 'is-open': mobileNav }">
        <div class="sidebar-brand">
            <div class="sidebar-logo-card">
                <img src="{{ asset('images/adinn-logo.png') }}" alt="Adinn Advertising Services Ltd." class="sidebar-logo">
            </div>
            <div class="brand-system">{{ $opsShell ? 'Printing ERP' : 'Design Task Manager' }}</div>
        </div>

        @unless($opsShell)
        <div class="sidebar-workspace">
            <span class="sidebar-eyebrow">Workspace</span>
            <strong>{{ $workspace }}</strong>
        </div>
        @endunless

        <nav class="sidebar-nav">
            @if($role === 'admin')
                <a href="{{ route('admin.dashboard') }}" class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}"><span>▦</span>Dashboard</a>
                <a href="{{ route('admin.users.index') }}" class="{{ request()->routeIs('admin.users.*') ? 'active' : '' }}"><span>◉</span>User Management</a>
                <a href="{{ route('admin.tasks.index') }}" class="{{ request()->routeIs('admin.tasks.*') ? 'active' : '' }}"><span>▤</span>Task Monitoring</a>
                <a href="{{ route('admin.manage-email.index') }}" class="{{ request()->routeIs('admin.manage-email.*') ? 'active' : '' }}"><span>✉</span>Manage Email</a>
                <a href="{{ route('admin.printing-module') }}" class="{{ request()->routeIs('admin.printing-module') ? 'active' : '' }}" data-testid="admin-nav-printing-module"><span>▣</span>Printing Module</a>
                <a href="{{ route('admin.daily-reporting.index') }}" class="{{ request()->routeIs('admin.daily-reporting.*') ? 'active' : '' }}"><span>✎</span>Daily Reporting</a>
                <a href="{{ route('admin.master.index') }}" class="{{ request()->routeIs('admin.master.*') ? 'active' : '' }}"><span>⌘</span>Master Controls</a>
                <a href="{{ route('admin.activity.index') }}" class="{{ request()->routeIs('admin.activity.*') ? 'active' : '' }}"><span>↻</span>System Activity</a>
                <a href="{{ route('admin.reports.index') }}" class="{{ request()->routeIs('admin.reports.*') ? 'active' : '' }}"><span>▥</span>Overall Reports</a>
                <a href="{{ route('profile.show') }}" class="{{ request()->routeIs('profile.show') ? 'active' : '' }}"><span>◉</span>My Profile</a>
            @elseif($role === 'bd')
                <a href="{{ route('bd.dashboard') }}" class="{{ request()->routeIs('bd.dashboard') ? 'active' : '' }}"><span>▦</span>Dashboard</a>
                <a href="{{ route('bd.tasks.index') }}" class="{{ request()->routeIs('bd.tasks.index','bd.tasks.show','bd.tasks.edit') ? 'active' : '' }}"><span>▤</span>Assigned Tasks</a>
                <a href="{{ route('profile.show') }}" class="{{ request()->routeIs('profile.show') ? 'active' : '' }}"><span>◉</span>My Profile</a>
                <a href="{{ route('bd.tasks.create') }}" class="{{ request()->routeIs('bd.tasks.create') ? 'active' : '' }}"><span>＋</span>Create Task</a>
                <a href="{{ route('bd.how-to') }}" class="{{ request()->routeIs('bd.how-to') ? 'active' : '' }}"><span>▶</span>How To Do ?</a>
            @elseif($role === 'designer')
                <a href="{{ route('designer.dashboard') }}" class="{{ request()->routeIs('designer.dashboard') ? 'active' : '' }}"><span>▦</span>Dashboard</a>
                <a href="{{ route('designer.tasks.index') }}" class="{{ request()->routeIs('designer.tasks.index','designer.tasks.show') ? 'active' : '' }}"><span>▤</span>My Tasks</a>
                @if(auth()->user()->isRequestApprover())
                    <a href="{{ route('designer.approvals.index') }}" class="{{ request()->routeIs('designer.approvals.*') ? 'active' : '' }}"><span>✔</span>Approvals</a>
                @endif
                <a href="{{ route('profile.show') }}" class="{{ request()->routeIs('profile.show') ? 'active' : '' }}"><span>◉</span>My Profile</a>
                <a href="{{ route('designer.tasks.create') }}" class="{{ request()->routeIs('designer.tasks.create') ? 'active' : '' }}"><span>＋</span>Create Task</a>
            @elseif($role === 'operations_head')
                {{-- Operations Head: Calendar only. Profile and Logout are in the header user menu. --}}
                <div class="ops-nav-label">Operations Head</div>
                <a href="{{ route('ops-head.calendar') }}" class="{{ request()->routeIs('ops-head.calendar') ? 'active' : '' }}" data-testid="oh-nav-calendar"><span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg></span>Calendar</a>
            @elseif($opsModule)
                {{-- Operational Team module navigation (Outsource Tasks is reached from Approved Job > Outsource). --}}
                <div class="ops-nav-label">Operations</div>
                <a href="{{ route('operations.dashboard') }}" class="{{ request()->routeIs('operations.dashboard') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg></span>Dashboard</a>
                <a href="{{ route('operations.submissions.index') }}" class="{{ request()->routeIs('operations.submissions.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg></span>Submission Job @if($opsNewCount > 0)<b class="sidebar-count" title="{{ $opsNewCount }} new">{{ $opsNewCount }}</b>@endif</a>
                <a href="{{ route('operations.rework.index') }}" class="{{ request()->routeIs('operations.rework.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/></svg></span>Rework</a>
                <a href="{{ route('operations.queue') }}" class="{{ request()->routeIs('operations.queue', 'operations.outsource.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="m8 12 3 3 5-6"/></svg></span>Approved Jobs</a>
                <a href="{{ route('operations.collection.index') }}" class="{{ request()->routeIs('operations.collection.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/></svg></span>Collection Monitoring</a>
                <a href="{{ route('profile.show') }}" class="{{ request()->routeIs('profile.show') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span>Profile</a>
            @elseif($printModule)
                {{-- Printing Team navigation: Printing Manager (six pages), Printing Operator (three). Profile is in the user menu. --}}
                <div class="ops-nav-label">Printing</div>
                @if($role === 'printing_manager')
                    <a href="{{ route('printing.incoming.index') }}" class="{{ request()->routeIs('printing.incoming.*', 'printing.job.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 13h5l2 3h4l2-3h5"/><path d="M5 5h14l2 8v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-5z"/></svg></span>Incoming Jobs</a>
                    <a href="{{ route('printing.jobs.index') }}" class="{{ request()->routeIs('printing.jobs.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 8V4h10v4M7 17H4v-6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v6h-3"/><path d="M7 14h10v6H7z"/></svg></span>Printing Jobs</a>
                    <a href="{{ route('printing.outsource.index') }}" class="{{ request()->routeIs('printing.outsource.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h11v10H3zM14 10h4l3 3v3h-7z"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/></svg></span>Outsource Jobs</a>
                    <a href="{{ route('printing.shifts.index') }}" class="{{ request()->routeIs('printing.shifts.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>Shift Timings</a>
                    <a href="{{ route('printing.collection.monitoring') }}" class="{{ request()->routeIs('printing.collection.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8l8-4 8 4v8l-8 4-8-4z"/><path d="m9 12 2 2 4-4"/></svg></span>Collection Monitoring</a>
                    <a href="{{ route('printing.performance') }}" class="{{ request()->routeIs('printing.performance') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/></svg></span>Printing Performance</a>
                @else
                    <a href="{{ route('printing.jobs.index') }}" class="{{ request()->routeIs('printing.jobs.*', 'printing.job.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 8V4h10v4M7 17H4v-6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v6h-3"/><path d="M7 14h10v6H7z"/></svg></span>Printing Jobs</a>
                    <a href="{{ route('printing.history') }}" class="{{ request()->routeIs('printing.history') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 1 0 2.5-5.8L4 8.5"/><path d="M4 4v4.5h4.5M12 8v4l3 2"/></svg></span>Printing History</a>
                    <a href="{{ route('printing.collection.index') }}" class="{{ request()->routeIs('printing.collection.*') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8l8-4 8 4v8l-8 4-8-4z"/><path d="m9 12 2 2 4-4"/></svg></span>Collection</a>
                    <a href="{{ route('printing.performance') }}" class="{{ request()->routeIs('printing.performance') ? 'active' : '' }}"><span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/></svg></span>Performance</a>
                @endif
            @elseif($role === 'store_manager')
                <a href="{{ route('profile.show') }}" class="{{ request()->routeIs('profile.show') ? 'active' : '' }}"><span>◉</span>My Profile</a>
            @elseif($role === 'designer_head')
                <a href="{{ route('designer-head.dashboard') }}" class="{{ request()->routeIs('designer-head.dashboard') ? 'active' : '' }}"><span>▦</span>Dashboard</a>
                <a href="{{ route('designer-head.assigned-tasks') }}" class="{{ request()->routeIs('designer-head.assigned-tasks','designer-head.tasks.*') ? 'active' : '' }}"><span>▤</span>Assigned Tasks</a>
                <a href="{{ route('designer-head.inhouse.index') }}" class="{{ request()->routeIs('designer-head.inhouse.*') ? 'active' : '' }}" data-testid="nav-inhouse-projects"><span>⌂</span>In-house Projects</a>
                <a href="{{ route('profile.show') }}" class="{{ request()->routeIs('profile.show') ? 'active' : '' }}"><span>◉</span>My Profile</a>
            @endif
        </nav>

        @if($role === 'operations' || $printModule)
        {{-- Operational Team: the clicked menu link shows a glass "opening" state until the next page loads. --}}
        <script>
            document.addEventListener('click', function (e) {
                var a = e.target.closest && e.target.closest(':is(.ops-team,.print-team) .sidebar-nav a[href]');
                if (!a || a.classList.contains('active') || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
                document.querySelectorAll(':is(.ops-team,.print-team) .sidebar-nav a.is-going').forEach(function (x) { x.classList.remove('is-going'); });
                a.classList.add('is-going');
            });
            window.addEventListener('pageshow', function () { document.querySelectorAll('.sidebar-nav a.is-going').forEach(function (x) { x.classList.remove('is-going'); }); });
        </script>
        @endif
        @if($opsShell)
        <div class="sidebar-footer ops-sidebar-footer">
            <div class="ops-workspace-card">
                <span class="ops-workspace-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m12 2 10 5-10 5L2 7l10-5z"/><path d="m2 17 10 5 10-5"/><path d="m2 12 10 5 10-5"/></svg></span>
                <span><strong>{{ $printModule ? 'Printing Team' : ($role === 'operations_head' ? 'Operations Head' : 'Operational Team') }}</strong><small>ADINN workspace</small></span>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="ops-sidebar-logout" data-testid="ops-sidebar-logout"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>Logout</button>
            </form>
        </div>
        @else
        <div class="sidebar-footer">
            <div class="sidebar-user">
                <div class="user-avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</div>
                <div class="sidebar-user-copy">
                    <strong>{{ auth()->user()->name }}</strong>
                    <span>{{ \App\Models\User::ROLE_LABELS[$role] ?? ucwords(str_replace('_', ' ', $role)) }}</span>
                </div>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="sidebar-logout">Logout</button>
            </form>
        </div>
        @endif
    </aside>
    @endunless

    <div class="workspace-main">
        <header class="workspace-topbar">
            <div class="topbar-left">
                @unless($headOnly)
                <button class="mobile-menu-btn" type="button" @click="mobileNav = !mobileNav">☰</button>
                <button class="sb-toggle" type="button" data-testid="sidebar-toggle" aria-controls="workspaceSidebar"
                        x-data="{ collapsed: document.documentElement.classList.contains('sb-collapsed'),
                            apply() {
                                document.documentElement.classList.toggle('sb-collapsed', this.collapsed);
                                document.querySelectorAll('#workspaceSidebar .sidebar-nav a, #workspaceSidebar form button').forEach(el => this.collapsed ? el.title = el.textContent.replace(el.querySelector('span')?.textContent || '', '').replace(/\s+/g, ' ').trim() : el.removeAttribute('title'));
                            } }"
                        x-init="apply()"
                        @click="collapsed = !collapsed; apply(); document.documentElement.classList.add('sb-anim'); clearTimeout(window.__sbAnimT); window.__sbAnimT = setTimeout(() => document.documentElement.classList.remove('sb-anim'), 1100); try { localStorage.setItem('adinn.sidebar', collapsed ? 'collapsed' : 'open') } catch (e) {} setTimeout(() => window.dispatchEvent(new Event('resize')), 0)"
                        aria-expanded="true" :aria-expanded="(!collapsed).toString()" aria-label="Collapse sidebar" :aria-label="collapsed ? 'Expand sidebar' : 'Collapse sidebar'" :title="collapsed ? 'Expand sidebar' : 'Collapse sidebar'">
                    {{-- Every role: a large three-bar (menu) button attached to the sidebar edge --}}
                    <svg class="sb-ico-bars" viewBox="0 0 24 24" aria-hidden="true"><path class="sb-bar sb-bar-1" d="M4 6h16"/><path class="sb-bar sb-bar-2" d="M4 12h16"/><path class="sb-bar sb-bar-3" d="M4 18h16"/></svg>
                </button>
                @endunless
                @if($opsShell)
                    {{-- Operational Team / Printing Team header: breadcrumb (Operations or Printing > page). --}}
                    <nav class="ops-crumbs" aria-label="Breadcrumb">
                        @if($printModule)<a href="{{ route('printing.dashboard') }}">Printing</a>@elseif($role === 'operations_head')<a href="{{ route('ops-head.calendar') }}">Operations</a>@else<a href="{{ route('operations.dashboard') }}">Operations</a>@endif
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                        @hasSection('ops-crumbs')
                            @yield('ops-crumbs')
                        @elseif(request()->routeIs('profile.show'))
                            <span aria-current="page">Profile</span>
                        @else
                            <span aria-current="page">@yield('workspace-title', $workspace)</span>
                        @endif
                    </nav>
                @else
                <div>
                    <div class="topbar-title">@yield('workspace-title', $workspace)</div>
                    <div class="topbar-subtitle">@yield('workspace-subtitle', 'Adinn Design Task Manager')</div>
                </div>
                @endif
            </div>

            @if(! $opsShell)
                @hasSection('topbar-center')<div class="topbar-center">@yield('topbar-center')</div>@endif
            @endif

            <div class="topbar-right">
                @hasSection('topbar-actions')<div class="topbar-actions" style="display:flex;align-items:center;gap:8px">@yield('topbar-actions')</div>@endif
                {{-- BD and Designers download the Android app here (see AppDownloadController: the published APK, or APP_APK_URL). --}}
                @if(in_array($role, ['bd', 'designer'], true) && \App\Http\Controllers\AppDownloadController::available())
                    <a class="topbar-app-link" href="{{ route('app.download') }}" title="Download the Adinn Design Tasks Android app" data-app-download>
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M17.6 9.48l1.84-3.18c.16-.31.04-.69-.26-.85a.637.637 0 00-.83.22l-1.88 3.24a11.463 11.463 0 00-8.94 0L5.65 5.67a.643.643 0 00-.87-.2c-.28.18-.37.54-.22.83L6.4 9.48A10.78 10.78 0 001 18h22a10.78 10.78 0 00-5.4-8.52zM7 15.25a1.25 1.25 0 110-2.5 1.25 1.25 0 010 2.5zm10 0a1.25 1.25 0 110-2.5 1.25 1.25 0 010 2.5z"/></svg>
                        <span>Get the app</span>
                    </a>
                @endif
                @unless($opsShell)<div class="topbar-role-pill">{{ ucwords(str_replace('_', ' ', $role)) }}</div>@endunless
                @livewire('notification-bell')
                @if($opsShell)
                    {{-- Operational Team / Printing Team: avatar opens a small profile menu (the signed-in user's own details). --}}
                    <div class="ops-profile" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
                        <button type="button" class="ops-user-chip" @click="open = !open" :aria-expanded="open" aria-haspopup="true" title="{{ auth()->user()->name }}">
                            <span class="ops-user-avatar">{{ $opsInitials }}</span>
                            <span class="ops-user-copy"><strong>{{ auth()->user()->name }}</strong><small>{{ \App\Models\User::ROLE_LABELS[$role] ?? 'Operations' }}</small></span>
                            @if($role === 'operations')<svg class="ops-user-caret" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>@endif
                        </button>
                        @if($role === 'operations')
                        {{-- Operational Team: profile card menu (avatar, name, email, verticals, Profile / Logout). --}}
                        <div class="ops-profile-menu is-card" x-show="open" x-cloak role="menu" data-testid="ops-profile-menu">
                            <div class="opm-head">
                                <span class="opm-avatar">{{ $opsInitials }}</span>
                                <span class="opm-id"><strong>{{ auth()->user()->name }}</strong><span>{{ auth()->user()->email }}</span></span>
                            </div>
                            <div class="opm-rows">
                                <div class="opm-row"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg><span><small>Role</small>{{ \App\Models\User::ROLE_LABELS[$role] ?? 'Operations' }}</span></div>
                                <div class="opm-row"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 10 5-10 5L2 7l10-5z"/><path d="m2 17 10 5 10-5"/><path d="m2 12 10 5 10-5"/></svg><span><small>Verticals</small>{{ auth()->user()->operationVerticalLabels() ?? 'No verticals assigned' }}</span></div>
                            </div>
                            <a href="{{ route('profile.show') }}" class="opm-item is-profile" role="menuitem">Profile</a>
                            <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" role="menuitem" class="opm-item is-logout"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>Logout</button></form>
                        </div>
                        @else
                        <div class="ops-profile-menu" x-show="open" x-transition.origin.top.right x-cloak role="menu">
                            <strong>{{ auth()->user()->name }}</strong>
                            <span>{{ auth()->user()->email }}</span>
                            <span>{{ $printModule ? (\App\Models\User::ROLE_LABELS[$role] ?? 'Printing Team') : ($role === 'operations_head' ? 'All verticals' : (auth()->user()->operationVerticalLabels() ?? 'No verticals assigned')) }}</span>
                            <a href="{{ route('profile.show') }}" role="menuitem">Profile</a>
                            <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" role="menuitem">Logout</button></form>
                        </div>
                        @endif
                    </div>
                    @if($calPage)
                        <a class="ops-cal-close" data-cal-go href="{{ route($printModule ? 'printing.dashboard' : 'operations.dashboard') }}" aria-label="Close calendar" title="Close calendar" data-testid="cal-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></a>
                    @endif
                @else
                    <div class="topbar-avatar" title="{{ auth()->user()->name }}">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</div>
                    @if($adminCal)
                        <a class="ops-cal-close" data-cal-go href="{{ route('admin.printing-module') }}" aria-label="Close calendar" title="Close calendar" data-testid="cal-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></a>
                    @endif
                @endif
            </div>
        </header>

        <main class="workspace-content">
            @if(session('success'))
                <div class="flash flash-success">{{ session('success') }}</div>
            @endif
            @if(session('error'))
                <div class="flash flash-error">{{ session('error') }}</div>
            @endif
            @if(is_array(session('popup')))
                {{-- One-time confirmation popup (e.g. Designer -> Move to Operations). --}}
                @php $popup = session('popup'); @endphp
                <div class="app-popup-backdrop" x-data="{ open: true }" x-show="open" x-transition.opacity @keydown.escape.window="open = false" @click.self="open = false" role="dialog" aria-modal="true" aria-labelledby="appPopupTitle" data-testid="app-popup">
                    <div class="app-popup app-popup-{{ ($popup['tone'] ?? 'success') === 'warning' ? 'warning' : 'success' }}">
                        <div class="app-popup-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                        </div>
                        <h2 id="appPopupTitle">{{ $popup['title'] ?? 'Done' }}</h2>
                        <p>{{ $popup['message'] ?? '' }}</p>
                        @if(! empty($popup['detail']))<p class="app-popup-detail">{{ $popup['detail'] }}</p>@endif
                        <button type="button" class="btn btn-primary" @click="open = false" x-init="$nextTick(() => $el.focus())">OK</button>
                    </div>
                </div>
            @endif
            @if($role === 'operations' || $printModule)
                {{-- New alerts pop up here (raised by the notification bell when something new arrives). --}}
                <div class="app-toasts" aria-live="polite" x-data="{
                        toasts: [], next: 1,
                        add(items) {
                            const list = items.slice(0, 3).map(n => ({ ...n, key: this.next++ }));
                            if (items.length > 3) list.push({ key: this.next++, title: (items.length - 3) + ' more new alerts', message: 'Open the bell to see them all.', url: null });
                            list.forEach(t => { this.toasts.push(t); setTimeout(() => this.remove(t.key), 9000); });
                        },
                        remove(key) { this.toasts = this.toasts.filter(t => t.key !== key); },
                    }" @notification-toast.window="add($event.detail.items || [])">
                    <template x-for="t in toasts" :key="t.key">
                        <div class="app-toast" role="status" x-transition.opacity data-testid="app-toast">
                            <div class="app-toast-body">
                                <strong x-text="t.title"></strong>
                                <span x-text="t.message"></span>
                                <a x-show="t.url" :href="t.url">{{ $printModule ? 'Open job' : 'View submission' }}</a>
                            </div>
                            <button type="button" class="app-toast-close" @click="remove(t.key)" aria-label="Dismiss">&times;</button>
                        </div>
                    </template>
                </div>
            @endif
            @if(in_array($role, ['designer', 'designer_head'], true)){{-- Designer Availability meter (split/swap pickers) --}}@include('partials.designer-availability')@endif
@yield('content')
        </main>
        @if($calFab)
            <a class="ops-cal-fab" data-cal-go href="{{ route($printModule ? 'printing.calendar' : ($role === 'operations_head' ? 'ops-head.calendar' : 'operations.calendar')) }}" aria-label="Open Calendar" title="Calendar" data-testid="cal-fab"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 17.5h.01M12 17.5h.01"/></svg></a>
        @endif
    </div>
</div>


<script>
(function () {
    const selectedFiles = new WeakMap();

    function fileKey(file) {
        return [file.name, file.size, file.lastModified, file.type].join('::');
    }

    function formatSize(bytes) {
        const value = Number(bytes || 0);
        if (value < 1024) return value + ' B';
        if (value < 1024 * 1024) return (value / 1024).toFixed(1) + ' KB';
        return (value / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function dedupe(files) {
        const seen = new Set();
        return files.filter(file => {
            const key = fileKey(file);
            if (seen.has(key)) return false;
            seen.add(key);
            return true;
        });
    }

    function assignFiles(input, files) {
        const transfer = new DataTransfer();
        files.forEach(file => transfer.items.add(file));
        input.files = transfer.files;
        selectedFiles.set(input, files);
    }

    function listContainer(input) {
        let list = input.parentElement?.querySelector(':scope > .multi-file-list');
        if (!list) {
            list = document.createElement('div');
            list.className = 'multi-file-list';
            input.insertAdjacentElement('afterend', list);
        }
        return list;
    }

    function render(input) {
        const list = listContainer(input);
        const files = selectedFiles.get(input) || Array.from(input.files || []);
        list.innerHTML = '';

        files.forEach((file, index) => {
            const row = document.createElement('div');
            row.className = 'multi-file-item';

            const info = document.createElement('div');
            info.className = 'multi-file-info';

            const icon = document.createElement('span');
            icon.className = 'multi-file-icon';
            icon.textContent = 'F';

            const copy = document.createElement('div');
            copy.className = 'multi-file-copy';

            const name = document.createElement('span');
            name.className = 'multi-file-name';
            name.title = file.name;
            name.textContent = file.name;

            const size = document.createElement('span');
            size.className = 'multi-file-size';
            size.textContent = formatSize(file.size);

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'multi-file-remove';
            remove.setAttribute('aria-label', 'Remove ' + file.name);
            remove.title = 'Remove file';
            remove.innerHTML = '&times;';
            remove.addEventListener('click', function () {
                const current = selectedFiles.get(input) || [];
                const updated = current.filter((_, fileIndex) => fileIndex !== index);

                input.dataset.fileAccumulatorInternal = '1';
                assignFiles(input, updated);
                render(input);

                // Inform normal forms / Livewire that the selected FileList changed.
                input.dispatchEvent(new Event('change', { bubbles: true }));
                queueMicrotask(() => delete input.dataset.fileAccumulatorInternal);
            });

            copy.append(name, size);
            info.append(icon, copy);
            row.append(info, remove);
            list.append(row);
        });
    }

    // Capture phase is intentional: the merged FileList must be ready before
    // Livewire or form-specific change listeners read input.files.
    document.addEventListener('change', function (event) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement)) return;
        if (input.type !== 'file' || !input.matches('[data-accumulate-files]')) return;

        if (input.dataset.fileAccumulatorInternal === '1') {
            render(input);
            return;
        }

        const previous = selectedFiles.get(input) || [];
        const newlyChosen = Array.from(input.files || []);
        const merged = dedupe([...previous, ...newlyChosen]);

        assignFiles(input, merged);
        render(input);
    }, true);

    // If a form reset happens, clear accumulated lists as well.
    document.addEventListener('reset', function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        setTimeout(() => {
            form.querySelectorAll('input[type="file"][data-accumulate-files]').forEach(input => {
                selectedFiles.delete(input);
                const list = input.parentElement?.querySelector(':scope > .multi-file-list');
                if (list) list.innerHTML = '';
            });
        }, 0);
    });
})();
</script>


@auth
<script>
    window.AdinnRealtime = {
        userId: {{ auth()->id() }},
        reverb: {
            key: @json(config('broadcasting.connections.reverb.key')),
            host: @json(config('broadcasting.connections.reverb.options.host')),
            port: {{ (int) config('broadcasting.connections.reverb.options.port', 8080) }},
            scheme: @json(config('broadcasting.connections.reverb.options.scheme', 'http')),
        },
    };
</script>
<script src="https://cdn.jsdelivr.net/npm/pusher-js@8.6.0/dist/web/pusher.min.js"></script>
<script>
(function () {
    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
    }

    // Shared Refresh-button click handler (BD/Designer/Head Kanban + Admin
    // task list): clear this user's server-side "needs refresh" flag for the
    // non-comment categories only (the backend maps scope "tasks" to every
    // list-relevant category — see ActivityFlagController), which also marks
    // those categories' notifications read — comments are never touched by
    // this. Then either let a Livewire board re-render itself or reload a
    // plain page. Never triggered automatically — only by an explicit click.
    window.adinnAckRefresh = function (btn, scope, isLivewireBoard) {
        // Shake stays on until the ack actually succeeds — a failed request
        // must leave the pending/shake state in place so the user can retry.
        // url() carries the /design-workflow base path the app is served under
        // behind the proxy; a bare '/activity/...' hits the proxy root (404).
        fetch(@json(url('/activity')) + '/' + scope + '/ack', {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
        }).then(function (response) {
            if (!response.ok) throw new Error('ack failed');

            btn.classList.remove('is-shaking');

            // Re-render the bell so its unread count reflects the categories
            // just marked read, without a page reload.
            window.Livewire && window.Livewire.dispatch('notification-received');

            if (isLivewireBoard && window.Livewire) {
                window.Livewire.dispatch('refresh-tasks');
            } else {
                window.location.reload();
            }
        }).catch(function () {
            // Leave is-shaking in place; the existing flash/error UI (if any)
            // surfaces the failure, and the button remains clickable to retry.
        });
    };

    document.addEventListener('livewire:init', function () {
        var cfg = window.AdinnRealtime;
        if (!cfg || !cfg.reverb.key || typeof Pusher === 'undefined') return;

        var useTLS = cfg.reverb.scheme === 'https';

        var pusher = new Pusher(cfg.reverb.key, {
            wsHost: cfg.reverb.host,
            wsPort: cfg.reverb.port,
            wssPort: cfg.reverb.port,
            forceTLS: useTLS,
            enabledTransports: useTLS ? ['ws', 'wss'] : ['ws'],
            disableStats: true,
            cluster: '',
            authEndpoint: @json(url('/broadcasting/auth')),
            auth: { headers: { 'X-CSRF-TOKEN': csrfToken() } },
        });

        window.AdinnPusher = pusher; // pages may subscribe to their own channels (e.g. the live calendar)
        window.dispatchEvent(new CustomEvent('adinn-pusher-ready'));
        var channel = pusher.subscribe('private-App.Models.User.' + cfg.userId);

        // Every App\Notifications\* class broadcasts under this one fixed
        // Laravel-internal event name (none of them override broadcastAs());
        // payload.category (set by each Notification::toArray()) is what
        // distinguishes "comment" (bell only, never shakes the task-list
        // refresh button) from every list-relevant category (bell + shake) —
        // see TaskNotificationService::LIST_CATEGORIES for the same taxonomy
        // used server-side.
        channel.bind('Illuminate\\Notifications\\Events\\BroadcastNotificationCreated', function (data) {
            window.Livewire && window.Livewire.dispatch('notification-received');

            // Lets any open page react instantly (e.g. the task chat pulls in a just-sent message).
            window.dispatchEvent(new CustomEvent('adinn-notification', { detail: data || {} }));

            if (data && data.category && data.category !== 'comment') {
                document.querySelectorAll('.refresh-btn[data-scope="tasks"]').forEach(function (btn) {
                    btn.classList.add('is-shaking');
                });
            }
        });
    });
})();
</script>
@include('partials.push-notifications')
@endauth

@livewireScripts
@stack('scripts')
<script>
    // Calendar icon / close button: the page fades out smoothly, then the next page fades in.
    document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('[data-cal-go]');
        if (!a || e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault();
        document.body.classList.add('cal-leaving');
        var go = a.href;
        setTimeout(function () { window.location.href = go; }, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 260);
    });
    window.addEventListener('pageshow', function () { document.body.classList.remove('cal-leaving'); });
</script>
@if($role === 'operations')<script src="{{ asset('js/ops-ui.js') }}?v={{ @filemtime(public_path('js/ops-ui.js')) }}" defer></script>@endif
</body>
</html>
