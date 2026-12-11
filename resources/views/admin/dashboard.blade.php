@extends('layouts.app')

@section('content')

@php
    $mrr        = $mrr ?? 0;
    $arr        = $arr ?? 0;
@endphp

<div class="dashboard-shell">

    <div class="container-xl">

        {{-- HEADER --}}
        <div class="topbar">

            <div>
                <div class="eyebrow">ARR COMMAND MODE</div>

                <h1 class="page-title">
                    RiskSignal Growth OS
                </h1>

                <p class="subtitle">
                    Revenue visibility. Growth intelligence. Founder control.
                </p>
            </div>

            <div class="actions">

                <a href="{{ route('admin.users.index') }}" class="btn btn-outline">
                    Users
                </a>

                <a href="{{ route('admin.payments.index') }}" class="btn btn-outline">
                    Payments
                </a>

                <a href="/" class="btn btn-outline">
                    View Site
                </a>

                <form method="POST" action="{{ route('admin.logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline">
                        Logout
                    </button>
                </form>

            </div>

        </div>

        {{-- TOP METRICS --}}
        <div class="grid metrics-grid">

            <div class="card metric">
                <small>MRR</small>
                <h2 class="purple">&#8377;{{ number_format($mrr) }}</h2>
                <span>Booked monthly revenue</span>
            </div>

            <div class="card metric">
                <small>ARR</small>
                <h2>&#8377;{{ number_format($arr) }}</h2>
                <span>Annual recurring revenue</span>
            </div>

            <div class="card metric">
                <small>LTV:CAC</small>
                <h2 class="blue">{{ $ltvCac }}x</h2>
                <span>Unit economics</span>
            </div>

            <div class="card metric">
                <small>Runway</small>
                <h2>{{ $runwayMonths }}m</h2>
                <span>Estimated</span>
            </div>

        </div>

        {{-- USER STATUS BAR --}}
        <div class="card mt-18">
            <div class="user-status-bar">

                <div class="status-item">
                    <small>Active Trials</small>
                    <h2 class="yellow">{{ $activeTrials }}</h2>
                    <a href="{{ route('admin.users.index') }}" class="status-link">View all</a>
                </div>

                <div class="status-divider"></div>

                <div class="status-item">
                    <small>Paid Users</small>
                    <h2 class="green">{{ $paidUsers }}</h2>
                    <a href="{{ route('admin.users.index') }}" class="status-link">View all</a>
                </div>

                <div class="status-divider"></div>

                <div class="status-item">
                    <small>Expired</small>
                    <h2 style="color:#ef4444">{{ $expiredUsers }}</h2>
                    <a href="{{ route('admin.users.index') }}" class="status-link">View all</a>
                </div>

            </div>
        </div>

            {{-- MAIN GRID --}}
            <div class="main-grid">

                {{-- LEFT SIDE --}}
                <div class="stack">

                    {{-- WEEKLY FUNNEL --}}
                    <div class="card">

                        <div class="head">
                            <h3>Weekly Funnel</h3>
                            <span>Leak detection</span>
                        </div>

                        <div class="grid funnel-grid center">
                            <div><small>Visitors</small><h2>112</h2></div>
                            <div><small>Trials</small><h2>{{ $activeTrials }}</h2></div>
                            <div><small>Paid</small><h2>{{ $paidUsers }}</h2></div>
                        </div>

                    </div>

                </div>

                {{-- RIGHT SIDE --}}
                <div class="stack">

                    {{-- THREAT RADAR --}}
                    <div class="card">
                        <div class="head">
                            <h3>AI Threat Radar V2</h3>
                            <span>{{ now()->format('h:i A') }}</span>
                        </div>

                        <div class="mini-grid">

                            <div class="mini-box">
                                <small>Threat Score</small>
                                <h2>{{ $threatScore ?? 0 }}</h2>
                            </div>

                            <div class="mini-box">
                                <small>Risk Level</small>
                                <h2 style="color:{{ $riskColor ?? '#22c55e' }}">
                                    {{ $riskLevel ?? 'LOW' }}
                                </h2>
                            </div>

                            <div class="mini-box">
                                <small>Top Attacker IP</small>
                                <h2 class="small-title">
                                    {{ optional($topAttacker)->ip ?? 'None' }}
                                </h2>
                            </div>

                            <div class="mini-box">
                                <small>Attempts</small>
                                <h2>{{ optional($topAttacker)->total ?? 0 }}</h2>
                            </div>

                            <div class="mini-box full">
                                <small>AI Recommendation</small>
                                <div class="mini-copy">
                                    {{ $aiRecommendation ?? 'Normal monitoring only.' }}
                                </div>
                            </div>

                        </div>
                    </div>

                    {{-- SECURITY EVENTS --}}
                    <div class="card">
                        <div class="head">
                            <h3>Recent Security Events</h3>
                            <span>{{ $recentSecurityEvents?->count() ?? 0 }}</span>
                        </div>

                        <div class="stack-sm">

                            @forelse($recentSecurityEvents ?? [] as $event)
                            <div class="event-box">
                                <div class="strong small">
                                    {{ strtoupper($event->type ?? 'UNKNOWN') }}
                                </div>
                                <div class="mini-muted">
                                    {{ $event->ip ?? 'N/A' }} &bull; {{ $event->created_at ?? '' }}
                                </div>
                            </div>
                            @empty
                            <div class="muted">No recent events.</div>
                            @endforelse

                        </div>
                    </div>

                    {{-- QUICK SECURITY STATS --}}
                    <div class="card">
                        <div class="mini-grid">

                            <div class="mini-box">
                                <small>Threat Attempts Today</small>
                                <h2>{{ $threatAttemptsToday ?? 0 }}</h2>
                            </div>

                            <div class="mini-box">
                                <small>Unknown IP Alerts</small>
                                <h2>{{ $unknownIpAlerts ?? 0 }}</h2>
                            </div>

                            <div class="mini-box">
                                <small>Last Login Time</small>
                                <h2 class="small-title">
                                    {{ $lastLogin ? \Illuminate\Support\Carbon::parse($lastLogin)->format('d M h:i A') : 'N/A' }}
                                </h2>
                            </div>

                            <div class="mini-box">
                                <small>Status</small>
                                <h2 class="green">{{ $riskLevel ?? 'LOW' }}</h2>
                            </div>

                        </div>
                    </div>

                    {{-- RENEWALS --}}
                    <div class="card">
                        <div class="head">
                            <h3>Renewals At Risk</h3>
                            <span>7 days</span>
                        </div>

                        <h2 class="orange big-number">
                            &#8377;{{ number_format($renewalValue ?? 0) }}
                        </h2>

                        <p class="subtitle-sm">
                            {{ $expiringSoon ?? 0 }} accounts need conversion push
                        </p>
                    </div>

                    {{-- FOUNDER PRIORITIES --}}
                    <div class="card">
                        <div class="head">
                            <h3>Founder Priorities</h3>
                            <span>Today stack</span>
                        </div>

                        <div class="stack-sm">
                            <label class="task p1"><input type="checkbox"><span><strong>1.</strong> Close first Pro user</span></label>
                            <label class="task p2"><input type="checkbox"><span><strong>2.</strong> Improve landing conversion copy</span></label>
                            <label class="task p2"><input type="checkbox"><span><strong>3.</strong> Enable Razorpay auto capture</span></label>
                            <label class="task p3"><input type="checkbox"><span><strong>4.</strong> Polish dashboard styling</span></label>
                        </div>
                    </div>

                    {{-- NOTES --}}
                    <div class="card">
                        <div class="head">
                            <h3>Strategic Notes</h3>
                            <span>{{ now()->format('h:i A') }}</span>
                        </div>

                        <textarea class="note">- Push yearly plan
- Build referral engine
- Add case studies
- Improve onboarding</textarea>
                    </div>

                </div>

            </div>{{-- end main-grid --}}

    </div>{{-- end container-xl --}}

</div>{{-- end dashboard-shell --}}

<style>
:root{
    --bg:#020817;
    --panel:#081226;
    --panel2:#0f172a;
    --line:rgba(255,255,255,.08);
    --muted:#64748b;
    --soft:#94a3b8;
    --white:#ffffff;
}

*{box-sizing:border-box}

.dashboard-shell{
    min-height:100vh;
    background:var(--bg);
    color:var(--white);
    padding:38px 24px 80px;
}

.container-xl{
    max-width:1500px;
    margin:auto;
}

.topbar{
    display:flex;
    justify-content:space-between;
    gap:20px;
    flex-wrap:wrap;
    margin-bottom:26px;
}

.eyebrow{
    color:#facc15;
    font-size:11px;
    font-weight:800;
    letter-spacing:1.4px;
    margin-bottom:10px;
}

.page-title{
    margin:0;
    font-size:48px;
    line-height:1.05;
    font-weight:900;
}

.subtitle,.subtitle-sm{
    color:var(--soft);
}

.subtitle{margin-top:10px}
.subtitle-sm{margin-top:8px}

.actions{
    display:flex;
    gap:12px;
    align-items:center;
    flex-wrap:wrap;
}

.btn{
    border:none;
    cursor:pointer;
    padding:12px 18px;
    border-radius:12px;
    font-weight:700;
    color:#fff;
    text-decoration:none;
    white-space:nowrap;
}

.btn-outline{
    background:transparent;
    border:1px solid rgba(255,255,255,.14);
    transition:.2s ease;
}

.btn-outline:hover{
    border-color:rgba(255,255,255,.30);
    background:rgba(255,255,255,.05);
}

.grid{
    display:grid;
    gap:14px;
}

.metrics-grid{
    grid-template-columns:repeat(auto-fit,minmax(210px,1fr));
}

.filters-grid,
.funnel-grid{
    grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
}

.main-grid{
    display:grid;
    grid-template-columns:2fr 1fr;
    gap:18px;
    margin-top:18px;
}

.stack{display:flex;flex-direction:column;gap:18px}
.stack-sm{display:flex;flex-direction:column;gap:10px}

.card{
    background:var(--panel);
    border:1px solid var(--line);
    border-radius:18px;
    padding:22px;
}

.metric small,
.mini-box small{
    color:var(--soft);
    font-size:11px;
    display:block;
    margin-bottom:8px;
}

.metric h2,
.mini-box h2{
    margin:0;
    font-size:32px;
}

.metric span{
    font-size:12px;
    color:var(--muted);
}

.head{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:10px;
    margin-bottom:16px;
}

.head h3{
    margin:0;
    font-size:24px;
    font-weight:900;
}

.head span{
    font-size:12px;
    color:var(--muted);
}

.field,
.note{
    width:100%;
    background:#0b1730;
    border:1px solid var(--line);
    color:#fff;
    border-radius:12px;
    padding:12px 14px;
}

.note{
    min-height:150px;
    resize:vertical;
}

.table{
    width:100%;
    border-collapse:collapse;
}

.table th{
    color:var(--muted);
    font-size:13px;
    text-align:left;
    padding-bottom:12px;
}

.table td{
    padding:14px 0;
    border-top:1px solid rgba(255,255,255,.05);
}

.pill{
    padding:4px 10px;
    border-radius:999px;
    font-size:12px;
    font-weight:700;
}

.green-pill  { background:rgba(34,197,94,.15);  color:#22c55e; }
.blue-pill   { background:rgba(56,189,248,.15);  color:#38bdf8; }
.yellow-pill { background:rgba(250,204,21,.15);  color:#facc15; }

.list-row{
    display:flex;
    justify-content:space-between;
    gap:12px;
    padding:12px 0;
    border-top:1px solid rgba(255,255,255,.04);
}

.mini-grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:12px;
}

.full{grid-column:1/-1}

.mini-box{
    padding:14px;
    background:var(--panel2);
    border:1px solid rgba(255,255,255,.06);
    border-radius:12px;
}

.event-box{
    padding:10px;
    border:1px solid rgba(255,255,255,.06);
    border-radius:10px;
}

.task{
    display:flex;
    gap:12px;
    align-items:center;
    padding:12px;
    border-radius:12px;
    background:#0b1730;
}

.task input{
    width:18px;
    height:18px;
}

.task input:checked + span{
    text-decoration:line-through;
    opacity:.55;
}

.p1{border-left:4px solid #22c55e}
.p2{border-left:4px solid #facc15}
.p3{border-left:4px solid #ef4444}

.purple{color:#a78bfa}
.green{color:#22c55e}
.yellow{color:#facc15}
.blue{color:#38bdf8}
.orange{color:#f97316}

.green-text{color:#22c55e}
.muted{color:var(--soft)}
.mini-muted{color:var(--soft);font-size:12px}
.text-sm{font-size:13px}
.small-title{font-size:14px !important}
.big-number{font-size:40px}
.center{text-align:center}
.text-right{text-align:right}
.font-bold{font-weight:700}
.strong{font-weight:700}
.mt-18{margin-top:18px}
.small{font-size:12px}
.mini-copy{font-size:13px;color:var(--soft);margin-top:6px}

/* USER STATUS BAR */
.user-status-bar{
    display:flex;
    align-items:center;
    gap:0;
    flex-wrap:wrap;
}

.status-item{
    flex:1;
    min-width:120px;
    text-align:center;
    padding:4px 16px;
}

.status-item small{
    color:var(--soft);
    font-size:11px;
    display:block;
    margin-bottom:6px;
}

.status-item h2{
    margin:0 0 6px;
    font-size:28px;
}

.status-link{
    font-size:11px;
    color:#38bdf8;
    text-decoration:none;
}

.status-link:hover{text-decoration:underline}

.status-divider{
    width:1px;
    height:60px;
    background:var(--line);
}

@media(max-width:1150px){
    .main-grid{grid-template-columns:1fr;}
}

@media(max-width:640px){
    .page-title{font-size:34px}
    .mini-grid{grid-template-columns:1fr}
    .status-divider{display:none}
}
</style>

@endsection
