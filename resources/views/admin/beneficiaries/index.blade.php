@extends('layouts.app')

@section('content')
    <div class="container-fluid pt-3">
        <!-- Status Summary Cards -->
        <div class="beneficiary-summary-grid mb-4">
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index') }}" role="link" tabindex="0" aria-label="Show all beneficiaries">
                <div class="card stats-card border-0 shadow-sm">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase"
                                    style="font-size: 11px; letter-spacing: 0.5px; color: #01542B;">
                                    Total</p>
                                <h3 class="mb-0 font-weight-bold" style="color: #01542B;">
                                    {{ number_format($statusCounts['all']) }}</h3>
                                <small style="color: #01542B;">All Members</small>
                            </div>
                            <div class="stats-icon bg-primary-light">
                                <i class="fe fe-users text-primary"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index', ['status' => 'deceased']) }}" role="link" tabindex="0" aria-label="Show deceased beneficiaries">
                <div class="card stats-card border-0 shadow-sm h-100">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; color: #7f1d1d;">Deceased</p>
                                <h3 class="mb-0 font-weight-bold text-danger">{{ number_format($statusCounts['deceased']) }}</h3>
                                <small class="text-muted">Marked deceased</small>
                            </div>
                            <div class="stats-icon bg-danger-light"><i class="fe fe-heart text-danger"></i></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index', ['adult_dependants' => 1]) }}" role="link" tabindex="0" aria-label="Show children aged 18 and older">
                    <div class="card stats-card border-0 shadow-sm h-100 {{ ($adultDependantsView ?? false) ? 'border border-danger' : '' }}">
                        <div class="card-body p-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <p class="mb-1 text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; color: #7f1d1d;">Adult Dependants</p>
                                    <h3 class="mb-0 font-weight-bold text-danger">{{ number_format($adultDependantsCount ?? 0) }}</h3>
                                    <small class="text-muted">Children aged 18+ · click to view</small>
                                </div>
                                <div class="stats-icon bg-danger-light"><i class="fe fe-user-x text-danger"></i></div>
                            </div>
                        </div>
                    </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link {{ ($childNameMismatchView ?? false) ? 'is-selected' : '' }}" data-card-href="{{ route('beneficiaries.index', ['child_name_mismatches' => 1]) }}" role="link" tabindex="0" aria-label="Show families where children have different last names">
                <div class="card stats-card border-0 shadow-sm h-100 {{ ($childNameMismatchView ?? false) ? 'border border-warning' : '' }}">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase" style="font-size: 11px; letter-spacing: 0.5px; color: #856404;">Sibling Surname Mismatches</p>
                                <h3 class="mb-0 font-weight-bold text-warning">{{ number_format($childNameMismatchCount ?? 0) }}</h3>
                                <small class="text-muted">Families with different child surnames. Click to view.</small>
                            </div>
                            <div class="stats-icon bg-warning-light"><i class="fe fe-alert-triangle text-warning"></i></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index', ['status' => 'active']) }}" role="link" tabindex="0" aria-label="Show active beneficiaries">
                <div class="card stats-card border-0 shadow-sm">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase"
                                    style="font-size: 11px; letter-spacing: 0.5px; color: #01542B;">
                                    Active</p>
                                <h3 class="mb-0 font-weight-bold text-success" style="color: #01542B;">
                                    {{ number_format($statusCounts['active']) }}
                                </h3>
                                <small style="color: #01542B;">Currently Active</small>
                            </div>
                            <div class="stats-icon bg-success-light">
                                <i class="fe fe-check-circle text-success"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index', ['status' => 'pending']) }}" role="link" tabindex="0" aria-label="Show pending beneficiaries">
                <div class="card stats-card border-0 shadow-sm">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase"
                                    style="font-size: 11px; letter-spacing: 0.5px; color: #01542B;">
                                    Pending</p>
                                <h3 class="mb-0 font-weight-bold text-warning" style="color: #01542B;">
                                    {{ number_format($statusCounts['pending']) }}
                                </h3>
                                <small style="color: #01542B;">Awaiting Approval</small>
                            </div>
                            <div class="stats-icon bg-warning-light">
                                <i class="fe fe-clock text-warning"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index', ['status' => 'inactive']) }}" role="link" tabindex="0" aria-label="Show inactive beneficiaries">
                <div class="card stats-card border-0 shadow-sm">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase"
                                    style="font-size: 11px; letter-spacing: 0.5px; color: #01542B;">
                                    Inactive</p>
                                <h3 class="mb-0 font-weight-bold text-danger" style="color: #01542B;">
                                    {{ number_format($statusCounts['inactive']) }}
                                </h3>
                                <small style="color: #01542B;">Deactivated</small>
                            </div>
                            <div class="stats-icon bg-danger-light">
                                <i class="fe fe-slash text-danger"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl col-lg-4 col-md-6 col-sm-12 mb-3 summary-card-link" data-card-href="{{ route('beneficiaries.index', ['status' => 'rejected']) }}" role="link" tabindex="0" aria-label="Show rejected beneficiaries">
                <div class="card stats-card border-0 shadow-sm">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <p class="mb-1 text-uppercase"
                                    style="font-size: 11px; letter-spacing: 0.5px; color: #01542B;">
                                    Rejected</p>
                                <h3 class="mb-0 font-weight-bold text-secondary" style="color: #01542B;">
                                    {{ number_format($statusCounts['rejected']) }}</h3>
                                <small style="color: #01542B;">Applications Declined</small>
                            </div>
                            <div class="stats-icon bg-secondary-light">
                                <i class="fe fe-x-circle text-secondary"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-lg-12 col-md-12">
                <div class="card custom-card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between mb-4">
                            <div>
                                <h6 class="main-content-label mb-1" style="color: #01542B;">{{ ($adultDependantsView ?? false) ? 'Adult Dependants (18+)' : (($childNameMismatchView ?? false) ? 'Children Name Mismatches' : 'Beneficiaries Management') }}</h6>
                                <p class="card-sub-title" style="color: #01542B;">{{ ($adultDependantsView ?? false) ? 'Children who have reached 18 are not eligible for dependant services.' : (($childNameMismatchView ?? false) ? 'Families where siblings have different last names. A child’s surname does not need to match the principal beneficiary.' : 'List of all registered beneficiaries in the system') }}</p>
                            </div>
                            <div class="d-flex gap-2">
                                <a href="{{ route('beneficiaries.summary') }}" class="btn btn-outline-success">
                                    <i class="fe fe-pie-chart"></i> Summary
                                </a>
                                @if (!($adultDependantsView ?? false) && !($childNameMismatchView ?? false))
                                <a href="{{ route('beneficiaries.upload.form') }}" class="btn btn-outline-primary"
                                    style="border-color: #01542B; color: #01542B;">
                                    <i class="fe fe-upload"></i> Bulk Upload
                                </a>
                                <a href="{{ route('beneficiaries.verify') }}" class="btn btn-primary"
                                    style="background-color: #01542B; border-color: #01542B;">
                                    <i class="fe fe-plus-circle"></i> New Enrollment
                                </a>
                                @endif
                            </div>
                        </div>

                        @if (session('success'))
                            <div class="alert alert-success alert-dismissible fade show" role="alert">
                                {{ session('success') }}
                                <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                                    <span aria-hidden="true">&times;</span>
                                </button>
                            </div>
                        @endif

                        @if (session('error'))
                            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                {{ session('error') }}
                                <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                                    <span aria-hidden="true">&times;</span>
                                </button>
                            </div>
                        @endif

                        <!-- Filter Form -->
                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-body p-3">
                                <form method="GET" action="{{ route('beneficiaries.index') }}" id="filter-form">
                                    @if ($adultDependantsView ?? false)
                                        <input type="hidden" name="adult_dependants" value="1">
                                    @elseif ($childNameMismatchView ?? false)
                                        <input type="hidden" name="child_name_mismatches" value="1">
                                    @endif
                                    <div class="row align-items-end">
                                        <div class="col-lg-3 col-md-6 mb-2">
                                            <label class="small mb-1" style="color: #01542B;">Search</label>
                                            <input type="text" name="search" id="search"
                                                class="form-control form-control-sm"
                                                placeholder="Search by ID, Name, NIN, Phone..."
                                                value="{{ request('search') }}">
                                        </div>
                                        @if (!($adultDependantsView ?? false) && !($childNameMismatchView ?? false))
                                        <div class="col-lg-2 col-md-6 mb-2">
                                            <label class="small mb-1" style="color: #01542B;">Status</label>
                                            <select name="status" id="status" class="form-control form-control-sm">
                                                <option value="">All</option>
                                                <option value="active"
                                                    {{ request('status') == 'active' ? 'selected' : '' }}>
                                                    Active</option>
                                                <option value="inactive"
                                                    {{ request('status') == 'inactive' ? 'selected' : '' }}>Inactive
                                                </option>
                                                <option value="pending"
                                                    {{ request('status') == 'pending' ? 'selected' : '' }}>Pending</option>
                                                <option value="rejected"
                                                    {{ request('status') == 'rejected' ? 'selected' : '' }}>Rejected
                                                </option>
                                                <option value="deceased"
                                                    {{ request('status') == 'deceased' ? 'selected' : '' }}>Deceased</option>
                                            </select>
                                        </div>
                                        @endif
                                        <div class="col-lg-2 col-md-6 mb-2">
                                            <label class="small mb-1" style="color: #01542B;">Program</label>
                                            <select name="program_id" id="program_id"
                                                class="form-control form-control-sm">
                                                <option value="">All Programs</option>
                                                @foreach ($programs ?? [] as $program)
                                                    <option value="{{ $program->id }}"
                                                        {{ request('program_id') == $program->id ? 'selected' : '' }}>
                                                        {{ $program->name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-lg-2 col-md-6 mb-2">
                                            <label class="small mb-1" style="color: #01542B;">Facility</label>
                                            <select name="facility_id" id="facility_id"
                                                class="form-control form-control-sm">
                                                <option value="">All Facilities</option>
                                                @foreach ($facilities as $facility)
                                                    <option value="{{ $facility->id }}"
                                                        {{ request('facility_id') == $facility->id ? 'selected' : '' }}>
                                                        {{ $facility->display_name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-lg-2 col-md-6 mb-2">
                                            <label class="small mb-1" style="color: #01542B;">Category</label>
                                            <select name="category" id="category" class="form-control form-control-sm">
                                                <option value="">All Categories</option>
                                                @foreach ($categories ?? [] as $cat)
                                                    <option value="{{ $cat->name }}" {{ request('category') == $cat->name ? 'selected' : '' }}>
                                                        {{ $cat->name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-lg-2 col-md-6 mb-2">
                                            <label class="small mb-1" style="color: #01542B;">Gender</label>
                                            <select name="gender" id="gender" class="form-control form-control-sm">
                                                <option value="">All</option>
                                                <option value="Male"
                                                    {{ request('gender') == 'Male' ? 'selected' : '' }}>Male
                                                </option>
                                                <option value="Female"
                                                    {{ request('gender') == 'Female' ? 'selected' : '' }}>
                                                    Female</option>
                                            </select>
                                        </div>
                                        <div class="col-lg-2 col-md-12 mb-2 d-flex gap-2">
                                            <button type="submit" class="btn btn-primary btn-sm flex-fill"
                                                style="background-color: #01542B; border-color: #01542B;">
                                                <i class="fe fe-search"></i> Filter
                                            </button>
                                            @if (!($adultDependantsView ?? false) && !($childNameMismatchView ?? false))
                                            <div class="btn-group flex-fill">
                                                <button type="button" class="btn btn-sm btn-outline-success dropdown-toggle"
                                                    style="border-color: #01542B; color: #01542B;"
                                                    {{ request()->filled('facility_id') ? 'data-bs-toggle=dropdown aria-expanded=false' : 'disabled' }}
                                                    title="{{ request()->filled('facility_id') ? 'Export filtered results' : 'Please filter by a facility first to enable export' }}">
                                                    <i class="fe fe-download"></i> Export
                                                </button>
                                                <div class="dropdown-menu dropdown-menu-right">
                                                    <button type="button" class="dropdown-item"
                                                        onclick="submitExport('excel')">
                                                        <i class="fe fe-file-text mr-1"></i> Export to Excel
                                                    </button>
                                                    <button type="button" class="dropdown-item"
                                                        onclick="submitExport('pdf')">
                                                        <i class="fe fe-file mr-1"></i> Export to PDF
                                                    </button>
                                                </div>
                                            </div>
                                            @endif
                                        </div>
                                    </div>
                                    @if (request()->hasAny(['search', 'status', 'program_id', 'facility_id', 'gender', 'category', 'adult_dependants', 'child_name_mismatches']))
                                        <div class="mt-2">
                                            <a href="{{ route('beneficiaries.index') }}"
                                                class="btn btn-sm btn-outline-secondary">
                                                <i class="fe fe-x"></i> Clear Filters
                                            </a>
                                        </div>
                                    @endif
                                </form>
                            </div>
                        </div>

                        @if ($adultDependantsView ?? false)
                            <div class="alert alert-warning d-flex align-items-start gap-2" role="status">
                                <i class="fe fe-alert-triangle mt-1"></i>
                                <div><strong>Service eligibility:</strong> listed children are at least 18 years old and are blocked from dependant services in EHR. Open the family record to review their enrolment details.</div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered table-hover mg-b-0">
                                    <thead class="thead-light">
                                        <tr>
                                            <th>Child</th>
                                            <th>Child BOSCHMA ID</th>
                                            <th>Date of Birth</th>
                                            <th>Age</th>
                                            <th>Parent / Primary Beneficiary</th>
                                            <th>Facility</th>
                                            <th>Eligibility</th>
                                            <th>Record</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($beneficiaries as $child)
                                            @php
                                                $childAge = \Carbon\Carbon::parse($child->dob)->age;
                                                $parent = $child->beneficiary;
                                                $childFacility = $child->facility ?: $parent?->facility;
                                            @endphp
                                            <tr>
                                                <td><strong>{{ $child->name }}</strong></td>
                                                <td>{{ $child->boschma_no ?: 'N/A' }}</td>
                                                <td>{{ \Carbon\Carbon::parse($child->dob)->format('d M Y') }}</td>
                                                <td><span class="badge bg-danger">{{ $childAge }} years</span></td>
                                                <td>
                                                    {{ $parent?->fullname ?? 'Parent record unavailable' }}
                                                    @if ($parent?->boschma_no)
                                                        <small class="d-block text-muted">{{ $parent->boschma_no }}</small>
                                                    @endif
                                                </td>
                                                <td>{{ $childFacility?->display_name ?? $childFacility?->name ?? 'Not assigned' }}</td>
                                                <td><span class="badge bg-danger">Not eligible for dependant services</span></td>
                                                <td>
                                                    @if ($parent)
                                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('beneficiaries.show', $parent->id) }}">
                                                            <i class="fe fe-external-link"></i> Open family
                                                        </a>
                                                    @else
                                                        <span class="text-muted">N/A</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="8" class="text-center text-muted py-4">No dependants aged 18 or older match these filters.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        @elseif ($childNameMismatchView ?? false)
                            <div class="alert alert-info d-flex align-items-start gap-2" role="status">
                                <i class="fe fe-info mt-1"></i>
                                <div>These families have children with different last names. Children are compared with their siblings only; their last name does not need to match the principal beneficiary.</div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered table-hover mg-b-0">
                                    <thead class="thead-light">
                                        <tr>
                                            <th>Principal Beneficiary</th>
                                            <th>Children</th>
                                            <th>Last names found</th>
                                            <th>Facility</th>
                                            <th>Family record</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($beneficiaries as $family)
                                            @php
                                                $surnameGroups = $family->children
                                                    ->map(function ($child) {
                                                        $parts = preg_split('/\s+/u', trim((string) $child->name), -1, PREG_SPLIT_NO_EMPTY);
                                                        return $parts ? end($parts) : null;
                                                    })
                                                    ->filter()
                                                    ->unique(fn ($surname) => mb_strtolower($surname))
                                                    ->values();
                                            @endphp
                                            <tr>
                                                <td>
                                                    <strong>{{ $family->fullname }}</strong>
                                                    <small class="d-block text-muted">{{ $family->boschma_no }}</small>
                                                </td>
                                                <td>
                                                    @foreach ($family->children as $child)
                                                        <div class="mb-1">{{ $child->name ?: 'Name missing' }}</div>
                                                    @endforeach
                                                </td>
                                                <td>
                                                    @foreach ($surnameGroups as $surname)
                                                        <span class="badge bg-warning text-dark mr-1">{{ $surname }}</span>
                                                    @endforeach
                                                </td>
                                                <td>{{ $family->facility?->display_name ?? $family->facility?->name ?? 'Not assigned' }}</td>
                                                <td>
                                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('beneficiaries.show', $family->id) }}">
                                                        <i class="fe fe-external-link"></i> Open family
                                                    </a>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="5" class="text-center text-muted py-4">No families with sibling last-name differences match these filters.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        @else
                        <!-- Bulk Actions Bar -->
                        <div id="bulk-actions" class="card border-0 shadow-sm mb-3 bg-light" style="display: none;">
                            <div class="card-body p-2">
                                <form id="bulk-action-form" method="POST"
                                    action="{{ route('beneficiaries.bulk-action') }}">
                                    @csrf
                                    <div class="d-flex align-items-center justify-content-between flex-wrap">
                                        <div class="d-flex align-items-center mb-2 mb-md-0">
                                            <span class="badge badge-primary mr-2 px-2 py-1" style="font-size: 0.9rem;">
                                                <span id="selected-count">0</span> Selected
                                            </span>
                                        </div>
                                        <div class="d-flex align-items-center">
                                            <select name="action" id="bulk-action-select"
                                                class="form-control form-control-sm mr-2"
                                                style="width: auto; min-width: 180px;" required>
                                                <option value="">Select Action...</option>
                                                <option value="active">Mark as Active</option>
                                                <option value="inactive">Mark as Inactive</option>
                                                <option value="pending">Mark as Pending</option>
                                                <option value="rejected">Mark as Rejected</option>
                                                <option value="delete" class="text-danger">Delete Selected</option>
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-primary mr-1">
                                                Apply
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                                id="clear-selection">
                                                Clear
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table id="beneficiaries-table"
                                class="table table-bordered table-hover mg-b-0 text-md-nowrap">
                                <thead class="thead-light">
                                    <tr>
                                        <th width="40" class="text-center">
                                            <div class="custom-control custom-checkbox">
                                                <input type="checkbox" class="custom-control-input" id="select-all">
                                                <label class="custom-control-label" for="select-all"></label>
                                            </div>
                                        </th>
                                        <th>BOSCHMA ID</th>
                                        <th>Full Name</th>
                                        <th>Facility</th>
                                        <th>Gender</th>
                                        <th>Category</th>
                                        <th>Phone</th>
                                        <th>Dependents</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($beneficiaries as $beneficiary)
                                        <tr>
                                            <td class="text-center">
                                                <div class="custom-control custom-checkbox">
                                                    <input type="checkbox"
                                                        class="custom-control-input beneficiary-checkbox"
                                                        id="checkbox-{{ $beneficiary->id }}"
                                                        value="{{ $beneficiary->id }}">
                                                    <label class="custom-control-label"
                                                        for="checkbox-{{ $beneficiary->id }}"></label>
                                                </div>
                                            </td>
                                            <td><strong
                                                    class="text-primary">{{ strlen($beneficiary->boschma_no) > 12 ? '...' . substr($beneficiary->boschma_no, -12) : $beneficiary->boschma_no }}</strong>
                                            </td>
                                            <td title="{{ $beneficiary->fullname }}">
                                                {{ strlen($beneficiary->fullname) > 10 ? substr($beneficiary->fullname, 0, 10) . '...' : $beneficiary->fullname }}
                                            </td>
                                            <td>
                                                @if ($beneficiary->facility)
                                                    <span class="badge bg-info"
                                                        title="{{ $beneficiary->facility->display_name }}">{{ strlen($beneficiary->facility->display_name) > 20 ? substr($beneficiary->facility->display_name, 0, 20) . '...' : $beneficiary->facility->display_name }}</span>
                                                    <small
                                                        class="d-block text-muted">{{ $beneficiary->facility->lga }}</small>
                                                @else
                                                    <span class="text-muted">Not assigned</span>
                                                @endif
                                            </td>
                                            <td>{{ $beneficiary->gender }}</td>
                                            <td>
                                                @if ($beneficiary->category)
                                                    <span class="badge bg-light text-dark border">{{ $beneficiary->category }}</span>
                                                @else
                                                    <span class="text-muted small">None</span>
                                                @endif
                                            </td>
                                            <td>{{ $beneficiary->phone_no }}</td>
                                            <td>
                                                @php
                                                    $spouseCount = $beneficiary->spouse ? 1 : 0;
                                                    $childCount = $beneficiary->children->count();
                                                    $totalDependents = $spouseCount + $childCount;
                                                @endphp
                                                {{ $totalDependents }}
                                                @if ($totalDependents > 0)
                                                    <span class="text-muted">
                                                        (@if ($spouseCount)
                                                            (S:1)
                                                        @endif
                                                        @if ($childCount)
                                                            (C:{{ $childCount }})
                                                        @endif)
                                                    </span>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($beneficiary->status == 'active')
                                                    <span class="">
                                                        <i class="fe fe-check-circle"></i> Active
                                                    </span>
                                                @elseif ($beneficiary->status == 'pending')
                                                    <span class="">
                                                        <i class="fe fe-clock"></i> Pending
                                                    </span>
                                                @elseif ($beneficiary->status == 'rejected')
                                                    <span class="">
                                                        <i class="fe fe-x-circle"></i> Rejected
                                                    </span>
                                                @elseif ($beneficiary->status == 'deceased')
                                                    <span class="text-danger fw-bold">
                                                        <i class="fe fe-heart"></i> Deceased
                                                    </span>
                                                @else
                                                    <span class="">
                                                        <i class="fe fe-slash"></i> Inactive
                                                    </span>
                                                @endif
                                            </td>
                                            <td>
                                                <div class="btn-group" role="group">
                                                    <a href="{{ route('beneficiaries.show', $beneficiary->id) }}"
                                                        class="btn btn-sm btn-primary" title="View">
                                                        <i class="fe fe-eye"></i>
                                                    </a>
                                                    <a href="{{ route('beneficiaries.edit', $beneficiary->id) }}"
                                                        class="btn btn-sm btn-info" title="Edit">
                                                        <i class="fe fe-edit"></i>
                                                    </a>
                                                    @if ($beneficiary->isActive())
                                                        <a href="{{ route('beneficiaries.id-card.download', $beneficiary->id) }}"
                                                            class="btn btn-sm btn-primary" title="Download ID Card">
                                                            <i class="fe fe-file"></i>
                                                        </a>
                                                    @else
                                                        <button type="button" class="btn btn-sm btn-secondary" title="ID cards are available for active beneficiaries only" disabled>
                                                            <i class="fe fe-lock"></i>
                                                        </button>
                                                    @endif
                                                    <button type="button" class="btn btn-sm btn-danger btn-delete-beneficiary"
                                                        data-id="{{ $beneficiary->id }}"
                                                        data-boschma="{{ $beneficiary->boschma_no }}"
                                                        data-name="{{ $beneficiary->fullname }}"
                                                        data-url="{{ route('beneficiaries.destroy', $beneficiary->id) }}"
                                                        title="Delete">
                                                        <i class="fe fe-trash"></i>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="10" class="text-center text-muted py-4">
                                                <i class="fe fe-users" style="font-size: 3rem; opacity: 0.3;"></i>
                                                <p class="mb-0">No beneficiaries found. <a
                                                        href="{{ route('beneficiaries.verify') }}">Create one now</a>.</p>
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        @endif

                        <!-- Pagination -->
                        <div
                            class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mt-4 gap-3">
                            <div>
                                <p class="text-muted mb-0">
                                    Showing {{ $beneficiaries->firstItem() ?? 0 }} to
                                    {{ $beneficiaries->lastItem() ?? 0 }}
                                    of {{ $beneficiaries->total() }} results
                                </p>
                            </div>
                            <div class="overflow-auto w-100 w-md-auto">
                                @if ($beneficiaries->hasPages())
                                    <nav aria-label="Beneficiaries pagination">
                                        <ul class="pagination pagination-sm mb-0 flex-nowrap">
                                            {{-- Previous Page Link --}}
                                            @if ($beneficiaries->onFirstPage())
                                                <li class="page-item disabled"><span class="page-link">Prev</span></li>
                                            @else
                                                <li class="page-item"><a class="page-link"
                                                        href="{{ $beneficiaries->previousPageUrl() }}"
                                                        rel="prev">Prev</a></li>
                                            @endif

                                            {{-- Pagination Elements with Smart Window --}}
                                            @php
                                                $currentPage = $beneficiaries->currentPage();
                                                $lastPage = $beneficiaries->lastPage();
                                                $onEachSide = 2; // Show 2 pages on each side of current page

                                                // Calculate start and end of the sliding window
                                                $start = max(1, $currentPage - $onEachSide);
                                                $end = min($lastPage, $currentPage + $onEachSide);

                                                // Adjust if we're near the beginning or end
                                                if ($currentPage <= $onEachSide + 1) {
                                                    $end = min($lastPage, $onEachSide * 2 + 2);
                                                }
                                                if ($currentPage >= $lastPage - $onEachSide) {
                                                    $start = max(1, $lastPage - $onEachSide * 2 - 1);
                                                }
                                            @endphp

                                            {{-- First Page --}}
                                            @if ($start > 1)
                                                <li class="page-item"><a class="page-link"
                                                        href="{{ $beneficiaries->url(1) }}">1</a></li>
                                                @if ($start > 2)
                                                    <li class="page-item disabled"><span class="page-link">...</span></li>
                                                @endif
                                            @endif

                                            {{-- Page Number Links --}}
                                            @for ($page = $start; $page <= $end; $page++)
                                                @if ($page == $currentPage)
                                                    <li class="page-item active"><span
                                                            class="page-link">{{ $page }}</span></li>
                                                @else
                                                    <li class="page-item"><a class="page-link"
                                                            href="{{ $beneficiaries->url($page) }}">{{ $page }}</a>
                                                    </li>
                                                @endif
                                            @endfor

                                            {{-- Last Page --}}
                                            @if ($end < $lastPage)
                                                @if ($end < $lastPage - 1)
                                                    <li class="page-item disabled"><span class="page-link">...</span></li>
                                                @endif
                                                <li class="page-item"><a class="page-link"
                                                        href="{{ $beneficiaries->url($lastPage) }}">{{ $lastPage }}</a>
                                                </li>
                                            @endif

                                            {{-- Next Page Link --}}
                                            @if ($beneficiaries->hasMorePages())
                                                <li class="page-item"><a class="page-link"
                                                        href="{{ $beneficiaries->nextPageUrl() }}"
                                                        rel="next">Next</a></li>
                                            @else
                                                <li class="page-item disabled"><span class="page-link">Next</span></li>
                                            @endif
                                        </ul>
                                    </nav>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Shared Delete Modal (outside DataTable) -->
    <div class="modal fade" id="delete-beneficiary-modal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Delete Confirmation</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <p>Are you sure you want to delete beneficiary
                        <strong id="delete-boschma"></strong>: <span id="delete-name"></span>?
                    </p>
                    <p class="text-danger">This will also delete all associated dependents and cannot be undone.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <form id="delete-beneficiary-form" method="POST">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-danger">Delete</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <style>
        /* Stats Cards */
        .stats-card {
            border-radius: 8px;
            height: 100%;
            min-height: 132px;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .beneficiary-summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
        }

        .beneficiary-summary-grid > * {
            min-width: 0;
            margin: 0 !important;
        }

        .summary-card-link {
            cursor: pointer;
        }

        .summary-card-link:focus-visible {
            outline: 3px solid rgba(1, 102, 52, 0.35);
            outline-offset: 3px;
            border-radius: 10px;
        }

        .beneficiary-summary-grid .stats-card {
            margin-bottom: 0 !important;
        }

        .beneficiary-summary-grid > [class*="col-"] {
            width: auto;
            max-width: none;
            padding: 0;
            flex: none;
        }

        .beneficiary-summary-grid > a {
            height: 100%;
        }

        @media (max-width: 1199.98px) {
            .beneficiary-summary-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 767.98px) {
            .beneficiary-summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 12px;
            }
        }

        @media (max-width: 479.98px) {
            .beneficiary-summary-grid {
                grid-template-columns: minmax(0, 1fr);
                gap: 10px;
            }
        }

        .stats-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1) !important;
        }

        .stats-icon {
            width: 50px;
            height: 50px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .stats-icon i {
            font-size: 24px;
        }

        .bg-primary-light {
            background-color: rgba(79, 132, 171, 0.1);
        }

        .bg-success-light {
            background-color: rgba(40, 167, 69, 0.1);
        }

        .bg-warning-light {
            background-color: rgba(255, 193, 7, 0.1);
        }

        .bg-danger-light {
            background-color: rgba(220, 53, 69, 0.1);
        }

        .bg-secondary-light {
            background-color: rgba(108, 117, 125, 0.1);
        }

        /* Modern Checkboxes */
        .custom-control {
            position: relative;
            display: block;
            min-height: 1.5rem;
            padding-left: 1.5rem;
        }

        .custom-control-label {
            position: relative;
            margin-bottom: 0;
            vertical-align: top;
        }

        .custom-control-label::before {
            position: absolute;
            top: 0.25rem;
            left: -1.5rem;
            display: block;
            width: 1rem;
            height: 1rem;
            pointer-events: none;
            content: "";
            background-color: #fff;
            border: 1px solid #adb5bd;
            border-radius: 4px;
        }

        .custom-control-label::after {
            position: absolute;
            top: 0.25rem;
            left: -1.5rem;
            display: block;
            width: 1rem;
            height: 1rem;
            content: "";
            background: no-repeat 50% / 50% 50%;
        }

        .custom-control-input {
            position: absolute;
            left: 0;
            z-index: -1;
            width: 1rem;
            height: 1.25rem;
            opacity: 0;
        }

        .custom-control-input:checked~.custom-control-label::before {
            color: #fff;
            border-color: #4F84AB;
            background-color: #4F84AB;
        }

        .custom-checkbox .custom-control-input:checked~.custom-control-label::after {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' width='8' height='8' viewBox='0 0 8 8'%3e%3cpath fill='%23fff' d='M6.564.75l-3.59 3.612-1.538-1.55L0 4.26l2.974 2.99L8 2.193z'/%3e%3c/svg%3e");
        }

        .custom-control-input:focus~.custom-control-label::before {
            box-shadow: 0 0 0 0.2rem rgba(79, 132, 171, 0.25);
        }

        .custom-control-input:indeterminate~.custom-control-label::before {
            border-color: #4F84AB;
            background-color: #4F84AB;
        }

        .custom-checkbox .custom-control-input:indeterminate~.custom-control-label::after {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' width='4' height='4' viewBox='0 0 4 4'%3e%3cpath stroke='%23fff' d='M0 2h4'/%3e%3c/svg%3e");
        }

        /* Table Improvements */
        .table {
            font-size: 0.9rem;
        }

        .table thead th {
            background-color: #f8f9fa;
            border-bottom: 2px solid #dee2e6;
            color: #495057;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            padding: 12px 8px;
        }

        .table tbody td {
            padding: 10px 8px;
            vertical-align: middle;
        }

        .table-hover tbody tr {
            transition: background-color 0.15s ease;
        }

        .table-hover tbody tr:hover {
            background-color: rgba(79, 132, 171, 0.03);
        }

        /* Badges */
        .badge {
            font-weight: 500;
            padding: 0.4em 0.7em;
            font-size: 0.8rem;
            border-radius: 4px;
        }

        .badge i {
            font-size: 0.85rem;
            margin-right: 3px;
        }

        .badge.bg-info {
            background-color: #17a2b8 !important;
            color: white;
        }

        /* Buttons */
        .btn {
            border-radius: 4px;
            font-weight: 500;
            transition: all 0.2s ease;
        }

        .btn-primary {
            background-color: #4F84AB;
            border-color: #4F84AB;
        }

        .btn-primary:hover {
            background-color: #3d6a8a;
            border-color: #3d6a8a;
        }

        .btn-sm {
            padding: 0.35rem 0.75rem;
            font-size: 0.85rem;
        }

        /* Card Shadows */
        .shadow-sm {
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.06) !important;
        }

        .card {
            border-radius: 8px;
        }

        /* Responsive adjustments */
        @media (max-width: 768px) {
            .stats-card {
                margin-bottom: 10px;
            }

            .table {
                font-size: 0.85rem;
            }
        }
    </style>

    <script>
        document.addEventListener('click', function(event) {
            const card = event.target.closest('.summary-card-link[data-card-href]');
            if (card) window.location.href = card.dataset.cardHref;
        });

        document.addEventListener('keydown', function(event) {
            const card = event.target.closest('.summary-card-link[data-card-href]');
            if (card && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                window.location.href = card.dataset.cardHref;
            }
        });

        function submitExport(format) {
            var form = document.getElementById('filter-form');
            // Remove any previous hidden export input
            var existing = form.querySelector('input[name="export"]');
            if (existing) existing.remove();
            // Add hidden input with the chosen format
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'export';
            input.value = format;
            form.appendChild(input);
            // For PDF, open in new tab
            if (format === 'pdf') {
                form.target = '_blank';
            } else {
                form.target = '';
            }
            form.submit();
            // Clean up so next Filter click works normally
            setTimeout(function() {
                input.remove();
                form.target = '';
            }, 100);
        }

        $(document).ready(function() {
            // Initialize DataTable
            var table = $('#beneficiaries-table').DataTable({
                "paging": false,
                "lengthChange": false,
                "searching": true,
                "ordering": true,
                "info": false,
                "autoWidth": false,
                "responsive": true,
                "columnDefs": [{
                    "orderable": false,
                    "targets": [0, 8]
                }]
            });

            // Update bulk actions bar visibility and count
            function updateBulkActionsBar() {
                const checkedCount = $('.beneficiary-checkbox:checked').length;
                $('#selected-count').text(checkedCount);

                if (checkedCount > 0) {
                    $('#bulk-actions').slideDown(200);
                } else {
                    $('#bulk-actions').slideUp(200);
                }
            }

            // Select all checkboxes - using event delegation
            $(document).on('change', '#select-all', function() {
                const isChecked = $(this).is(':checked');
                $('.beneficiary-checkbox').each(function() {
                    $(this).prop('checked', isChecked);
                });
                updateBulkActionsBar();
            });

            // Individual checkbox change - using event delegation
            $(document).on('change', '.beneficiary-checkbox', function() {
                updateBulkActionsBar();

                // Update select-all checkbox state
                const totalCheckboxes = $('.beneficiary-checkbox').length;
                const checkedCheckboxes = $('.beneficiary-checkbox:checked').length;

                if (checkedCheckboxes === 0) {
                    $('#select-all').prop('checked', false);
                    $('#select-all').prop('indeterminate', false);
                } else if (checkedCheckboxes === totalCheckboxes) {
                    $('#select-all').prop('checked', true);
                    $('#select-all').prop('indeterminate', false);
                } else {
                    $('#select-all').prop('checked', false);
                    $('#select-all').prop('indeterminate', true);
                }
            });

            // Clear selection button
            $(document).on('click', '#clear-selection', function() {
                $('.beneficiary-checkbox').prop('checked', false);
                $('#select-all').prop('checked', false);
                $('#select-all').prop('indeterminate', false);
                updateBulkActionsBar();
            });

            // Handle delete button click - populate shared modal
            $(document).on('click', '.btn-delete-beneficiary', function() {
                var url = $(this).data('url');
                var boschma = $(this).data('boschma');
                var name = $(this).data('name');
                $('#delete-boschma').text(boschma);
                $('#delete-name').text(name);
                $('#delete-beneficiary-form').attr('action', url);
                $('#delete-beneficiary-modal').modal('show');
            });

            // Handle bulk action form submission
            $('#bulk-action-form').on('submit', function(e) {
                e.preventDefault();

                const selectedIds = [];
                $('.beneficiary-checkbox:checked').each(function() {
                    selectedIds.push($(this).val());
                });

                if (selectedIds.length === 0) {
                    alert('Please select at least one beneficiary');
                    return false;
                }

                const action = $('#bulk-action-select').val();
                if (!action) {
                    alert('Please select an action');
                    return false;
                }

                // Confirm action
                let confirmMessage = '';
                if (action === 'delete') {
                    confirmMessage =
                        `Are you sure you want to delete ${selectedIds.length} beneficiary(ies)? This action cannot be undone.`;
                } else {
                    confirmMessage =
                        `Are you sure you want to mark ${selectedIds.length} beneficiary(ies) as ${action}?`;
                }

                if (!confirm(confirmMessage)) {
                    return false;
                }

                // Remove any existing hidden inputs
                $('#bulk-action-form input[name="beneficiary_ids[]"]').remove();

                // Add selected IDs to form as hidden inputs
                selectedIds.forEach(function(id) {
                    $('<input>').attr({
                        type: 'hidden',
                        name: 'beneficiary_ids[]',
                        value: id
                    }).appendTo('#bulk-action-form');
                });

                // Submit the form
                this.submit();
            });
        });
    </script>
@endsection
