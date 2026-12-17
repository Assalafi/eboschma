@extends('layouts.app')

@section('content')
<div class="container-fluid beneficiary-summary-page py-3">
    <section class="summary-hero mb-4">
        <div class="summary-hero-copy">
            <span class="summary-eyebrow"><i class="fe fe-bar-chart-2 mr-1"></i> BENEFICIARY INSIGHTS</span>
            <h1>Program &amp; category summary</h1>
            <p>Review how beneficiaries are distributed across programs and categories, with status counts for each group.</p>
        </div>
        <div class="summary-hero-actions">
            <a href="{{ route('beneficiaries.index') }}" class="btn btn-light"><i class="fe fe-arrow-left mr-1"></i> Beneficiaries</a>
            <a href="{{ route('beneficiaries.summary', ['export' => 'csv']) }}" class="btn btn-summary-export"><i class="fe fe-download mr-1"></i> Export CSV</a>
        </div>
        <div class="summary-hero-mark" aria-hidden="true"><i class="fe fe-pie-chart"></i></div>
    </section>

    <div class="row summary-kpis mb-4">
        <div class="col-xl-3 col-sm-6 mb-3">
            <article class="summary-kpi">
                <div class="summary-kpi-icon kpi-green"><i class="fe fe-users"></i></div>
                <div><span>Total beneficiaries</span><strong>{{ number_format($overall['total']) }}</strong><small>Across every program</small></div>
            </article>
        </div>
        <div class="col-xl-3 col-sm-6 mb-3">
            <article class="summary-kpi">
                <div class="summary-kpi-icon kpi-blue"><i class="fe fe-layers"></i></div>
                <div><span>Programs</span><strong>{{ number_format($programCount) }}</strong><small>Including unassigned records</small></div>
            </article>
        </div>
        <div class="col-xl-3 col-sm-6 mb-3">
            <article class="summary-kpi">
                <div class="summary-kpi-icon kpi-violet"><i class="fe fe-tag"></i></div>
                <div><span>Categories</span><strong>{{ number_format($categoryCount) }}</strong><small>Distinct category labels</small></div>
            </article>
        </div>
        <div class="col-xl-3 col-sm-6 mb-3">
            <article class="summary-kpi">
                <div class="summary-kpi-icon kpi-teal"><i class="fe fe-check-circle"></i></div>
                <div><span>Active</span><strong>{{ number_format($overall['active']) }}</strong><small>{{ $overall['total'] ? number_format(($overall['active'] / $overall['total']) * 100, 1) : '0.0' }}% of all records</small></div>
            </article>
        </div>
    </div>

    <section class="summary-panel">
        <header class="summary-panel-header">
            <div>
                <h2>Beneficiaries by program and category</h2>
                <p>Counts include all statuses. Category labels are shown as recorded.</p>
            </div>
            <span class="summary-live-badge"><i></i> Live database summary</span>
        </header>

        <div class="summary-toolbar">
            <label class="summary-search" for="summary-search">
                <i class="fe fe-search"></i>
                <input id="summary-search" type="search" placeholder="Search program or category" autocomplete="off">
            </label>
            <label class="summary-program-filter" for="summary-program">
                <span>Program</span>
                <select id="summary-program">
                    <option value="">All programs</option>
                    @foreach ($programTotals as $programId => $program)
                        <option value="{{ $programId }}">{{ $program['name'] }}</option>
                    @endforeach
                </select>
            </label>
            <span class="summary-row-count" id="summary-row-count">{{ count($rows) }} categories</span>
        </div>

        <div class="table-responsive summary-table-wrap">
            <table class="table summary-table mb-0" id="beneficiary-summary-table">
                <thead>
                    <tr>
                        <th scope="col">Program</th>
                        <th scope="col">Category</th>
                        <th scope="col" class="text-right">Total</th>
                        <th scope="col" class="text-right">Active</th>
                        <th scope="col" class="text-right">Pending</th>
                        <th scope="col" class="text-right">Inactive</th>
                        <th scope="col" class="text-right">Deceased</th>
                        <th scope="col" class="text-right">Rejected</th>
                        <th scope="col" class="text-right">Other</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr data-program-id="{{ $row['program_id'] }}" data-search="{{ strtolower($row['program_name'] . ' ' . $row['category']) }}">
                            <td><span class="program-name">{{ $row['program_name'] }}</span></td>
                            <td><span class="category-label">{{ $row['category'] }}</span></td>
                            <td class="text-right total-cell">{{ number_format($row['total']) }}</td>
                            <td class="text-right"><span class="count-pill pill-active">{{ number_format($row['active']) }}</span></td>
                            <td class="text-right"><span class="count-pill pill-pending">{{ number_format($row['pending']) }}</span></td>
                            <td class="text-right"><span class="count-pill pill-inactive">{{ number_format($row['inactive']) }}</span></td>
                            <td class="text-right"><span class="count-pill pill-deceased">{{ number_format($row['deceased']) }}</span></td>
                            <td class="text-right"><span class="count-pill pill-rejected">{{ number_format($row['rejected']) }}</span></td>
                            <td class="text-right"><span class="count-pill pill-other">{{ number_format($row['other']) }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="summary-empty">No beneficiary records were found.</td></tr>
                    @endforelse
                    <tr id="summary-no-results" class="d-none"><td colspan="9" class="summary-empty"><i class="fe fe-search mr-1"></i> No rows match your filters.</td></tr>
                </tbody>
            </table>
        </div>
        <footer class="summary-panel-footer">
            <span><i class="fe fe-info mr-1"></i> “Other” combines statuses outside Active, Pending, Inactive, Deceased, and Rejected.</span>
            <span>Generated {{ now()->format('d M Y, H:i') }}</span>
        </footer>
    </section>
</div>

<style>
    .beneficiary-summary-page { --boschma-green:#075b35; --boschma-deep:#06442b; --summary-ink:#182b22; --summary-muted:#718078; color:var(--summary-ink); }
    .summary-hero { position:relative; overflow:hidden; display:flex; align-items:center; justify-content:space-between; gap:24px; min-height:190px; padding:30px 34px; border-radius:18px; color:#fff; background:linear-gradient(115deg,#06442b 0%,#087243 58%,#15945c 100%); box-shadow:0 12px 30px rgba(6,68,43,.16); }
    .summary-hero-copy,.summary-hero-actions { position:relative; z-index:1; }
    .summary-eyebrow { display:inline-flex; align-items:center; color:#c8f5dc; font-size:11px; font-weight:800; letter-spacing:1.35px; }
    .summary-hero h1 { margin:10px 0 7px; color:#fff; font-size:clamp(24px,3vw,34px); font-weight:750; letter-spacing:-.7px; }
    .summary-hero p { max-width:650px; margin:0; color:rgba(255,255,255,.78); font-size:14px; }
    .summary-hero-actions { display:flex; flex-shrink:0; gap:10px; }
    .summary-hero-actions .btn { padding:10px 15px; border-radius:9px; font-weight:650; }
    .summary-hero-actions .btn-light { color:var(--boschma-deep); }
    .btn-summary-export { color:#fff; border:1px solid rgba(255,255,255,.42); background:rgba(255,255,255,.12); }
    .btn-summary-export:hover { color:#fff; background:rgba(255,255,255,.2); }
    .summary-hero-mark { position:absolute; right:25%; top:-85px; color:rgba(255,255,255,.07); font-size:300px; line-height:1; transform:rotate(-14deg); }
    .summary-kpi { display:flex; align-items:center; gap:15px; height:100%; min-height:116px; padding:18px; border:1px solid #e8eee9; border-radius:14px; background:#fff; box-shadow:0 4px 14px rgba(23,45,32,.045); }
    .summary-kpi-icon { display:grid; place-items:center; flex:0 0 48px; width:48px; height:48px; border-radius:13px; font-size:20px; }
    .kpi-green { color:#087243; background:#e8f6ee; } .kpi-blue { color:#2874c7; background:#eaf3ff; } .kpi-violet { color:#7056c9; background:#f0edff; } .kpi-teal { color:#07827c; background:#e6f7f5; }
    .summary-kpi span,.summary-kpi small { display:block; color:var(--summary-muted); font-size:12px; }
    .summary-kpi strong { display:block; margin:2px 0 1px; color:#173a29; font-size:25px; line-height:1.2; font-weight:750; }
    .summary-panel { overflow:hidden; border:1px solid #e7ede9; border-radius:16px; background:#fff; box-shadow:0 5px 18px rgba(23,45,32,.045); }
    .summary-panel-header { display:flex; align-items:center; justify-content:space-between; gap:18px; padding:23px 25px 18px; }
    .summary-panel-header h2 { margin:0 0 4px; color:#183829; font-size:18px; font-weight:750; }
    .summary-panel-header p { margin:0; color:var(--summary-muted); font-size:13px; }
    .summary-live-badge { display:inline-flex; align-items:center; gap:7px; padding:7px 10px; color:#2d7050; border-radius:20px; background:#eff8f2; font-size:11px; font-weight:700; white-space:nowrap; }
    .summary-live-badge i { width:7px; height:7px; border-radius:50%; background:#19a460; box-shadow:0 0 0 3px rgba(25,164,96,.12); }
    .summary-toolbar { display:flex; align-items:center; gap:12px; padding:14px 25px; border-top:1px solid #f0f3f1; border-bottom:1px solid #e9efeb; background:#fbfcfb; }
    .summary-search { display:flex; align-items:center; gap:9px; flex:1; min-width:210px; max-width:430px; height:40px; padding:0 12px; border:1px solid #dfe7e2; border-radius:8px; background:#fff; color:#819087; }
    .summary-search input { width:100%; border:0; outline:0; color:#263b30; font-size:13px; background:transparent; }
    .summary-program-filter { display:flex; align-items:center; gap:9px; color:#65756b; font-size:12px; font-weight:650; }
    .summary-program-filter select { min-width:180px; height:40px; padding:0 30px 0 11px; border:1px solid #dfe7e2; border-radius:8px; color:#263b30; background:#fff; }
    .summary-row-count { margin-left:auto; color:#748178; font-size:12px; white-space:nowrap; }
    .summary-table-wrap { max-height:calc(100vh - 470px); min-height:260px; }
    .summary-table { min-width:960px; font-size:13px; }
    .summary-table thead th { position:sticky; top:0; z-index:1; padding:13px 15px; border-top:0; border-bottom:1px solid #e7eee9; color:#68786e; background:#f7faf8; font-size:10px; font-weight:800; letter-spacing:.6px; text-transform:uppercase; white-space:nowrap; }
    .summary-table tbody td { padding:13px 15px; border-color:#f0f3f1; vertical-align:middle; }
    .summary-table tbody tr:hover { background:#fbfdfb; }
    .program-name { color:#315542; font-weight:650; }
    .category-label { display:inline-block; padding:5px 9px; border:1px solid #e5ede7; border-radius:7px; color:#344d3e; background:#f7faf8; font-weight:600; }
    .total-cell { color:#173a29; font-weight:750; }
    .count-pill { display:inline-block; min-width:32px; padding:4px 7px; border-radius:6px; text-align:center; font-size:11px; font-weight:700; }
    .pill-active { color:#147744; background:#eaf7ef; } .pill-pending { color:#a86a08; background:#fff5df; } .pill-inactive { color:#65727a; background:#eef1f3; } .pill-deceased { color:#b43f4b; background:#fff0f1; } .pill-rejected { color:#8050a7; background:#f5effa; } .pill-other { color:#596b8a; background:#eff3fa; }
    .summary-empty { padding:46px 18px!important; color:#75847a; text-align:center; }
    .summary-panel-footer { display:flex; justify-content:space-between; gap:12px; padding:13px 25px; border-top:1px solid #edf1ee; color:#78857d; background:#fcfdfc; font-size:11px; }
    @media (max-width:767.98px) { .summary-hero { align-items:flex-start; flex-direction:column; padding:24px 20px; } .summary-hero-actions { flex-wrap:wrap; } .summary-hero-mark { right:-30px; top:15px; font-size:190px; } .summary-panel-header { align-items:flex-start; flex-direction:column; padding:19px; } .summary-toolbar { align-items:stretch; flex-direction:column; padding:13px 16px; } .summary-search { max-width:none; } .summary-program-filter { justify-content:space-between; } .summary-program-filter select { flex:1; } .summary-row-count { margin-left:0; } .summary-table-wrap { max-height:65vh; } .summary-panel-footer { flex-direction:column; padding:12px 16px; } }
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const search = document.getElementById('summary-search');
    const program = document.getElementById('summary-program');
    const table = document.getElementById('beneficiary-summary-table');
    if (!search || !program || !table) return;

    const rows = Array.from(table.querySelectorAll('tbody tr[data-program-id]'));
    const count = document.getElementById('summary-row-count');
    const empty = document.getElementById('summary-no-results');
    const applyFilters = function () {
        const term = search.value.trim().toLowerCase();
        const selectedProgram = program.value;
        let visible = 0;
        rows.forEach(function (row) {
            const matches = (!selectedProgram || row.dataset.programId === selectedProgram)
                && (!term || row.dataset.search.includes(term));
            row.classList.toggle('d-none', !matches);
            if (matches) visible++;
        });
        count.textContent = visible + (visible === 1 ? ' category' : ' categories');
        if (empty) empty.classList.toggle('d-none', visible !== 0);
    };
    search.addEventListener('input', applyFilters);
    program.addEventListener('change', applyFilters);
});
</script>
@endsection
