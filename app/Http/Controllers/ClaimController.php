<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\ClaimHistory;
use App\Models\ClaimNote;
use App\Models\ClaimMedication;
use App\Models\ClaimLaboratoryTest;
use App\Models\ClaimRenderedService;
use App\Models\ClaimDocument;
use App\Models\Staff;
use App\Models\Drug;
use App\Models\LaboratoryTest;
use App\Models\Service;
use App\Models\Beneficiary;
use App\Models\Spouse;
use App\Models\Child;
use App\Models\Patient;
use App\Models\Facility;
use App\Models\Program;
use App\Imports\ClaimsImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use App\Exports\ClaimsExport;

class ClaimController extends Controller
{
    /**
     * Display a listing of facilities with claims.
     */
    public function index(Request $request)
    {
        $this->syncFacilityClaimTotalsColumn();

        $user = auth('staff')->user() ?: auth()->user();
        $userStage = $this->getUserClaimStage($user);

        $programs = DB::table('programs')->where('status', 1)->get();
        $selectedProgram = null;
        if ($request->filled('program_id')) {
            $selectedProgram = DB::table('programs')->where('id', $request->get('program_id'))->first();
        }

        // Helper filter function for base facility_claims queries
        $applyFilters = function ($query, $tablePrefix = 'fc.') use ($request, $selectedProgram, $userStage) {
            $this->applyStageVisibilityFilter($query, $userStage, $tablePrefix);

            if ($selectedProgram) {
                $this->applyFacilityClaimProgramFilter($query, $selectedProgram->id, $tablePrefix);
            }

            if ($request->filled('facility_id')) {
                $query->where($tablePrefix . 'facility_id', $request->get('facility_id'));
            }

            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function($q) use ($search, $tablePrefix) {
                    $q->where($tablePrefix . 'claim_number', 'like', "%{$search}%")
                      ->orWhere($tablePrefix . 'patient_name', 'like', "%{$search}%")
                      ->orWhere($tablePrefix . 'boschma_no', 'like', "%{$search}%")
                      ->orWhere($tablePrefix . 'enrollee_number', 'like', "%{$search}%");
                });
            }

            if ($request->filled('status')) {
                $this->applyFacilityClaimStatusFilter($query, $request->get('status'), $tablePrefix, $userStage);
            }

            if ($userStage === 'finance') {
                if ($request->filled('date_from')) {
                    if ($request->get('status') === 'finance_pending') {
                        $query->whereDate($tablePrefix . 'created_at', '>=', $request->get('date_from'));
                    } else {
                        $query->where(function($q) use ($tablePrefix, $request) {
                            $q->whereDate($tablePrefix . 'payment_date', '>=', $request->get('date_from'))
                              ->orWhere(function($sub) use ($tablePrefix, $request) {
                                  $sub->whereNull($tablePrefix . 'payment_date')
                                      ->whereDate($tablePrefix . 'finance_updated_at', '>=', $request->get('date_from'));
                              });
                        });
                    }
                }
                if ($request->filled('date_to')) {
                    if ($request->get('status') === 'finance_pending') {
                        $query->whereDate($tablePrefix . 'created_at', '<=', $request->get('date_to'));
                    } else {
                        $query->where(function($q) use ($tablePrefix, $request) {
                            $q->whereDate($tablePrefix . 'payment_date', '<=', $request->get('date_to'))
                              ->orWhere(function($sub) use ($tablePrefix, $request) {
                                  $sub->whereNull($tablePrefix . 'payment_date')
                                      ->whereDate($tablePrefix . 'finance_updated_at', '<=', $request->get('date_to'));
                              });
                        });
                    }
                }
            } else {
                if ($request->filled('date_from')) {
                    $query->whereDate($tablePrefix . 'service_date', '>=', $request->get('date_from'));
                }
                if ($request->filled('date_to')) {
                    $query->whereDate($tablePrefix . 'service_date', '<=', $request->get('date_to'));
                }
            }
        };

        // Get facilities with claims statistics - applying active filters
        $facilitiesQuery = DB::table('facility_claims as fc')
            ->join('facilities as f', 'fc.facility_id', '=', 'f.id')
            ->whereNull('fc.deleted_at');

        $applyFilters($facilitiesQuery, 'fc.');

        $rejectedSql = '(fc.status = "rejected" OR fc.verifier_status = "rejected" OR fc.approver_status = "rejected" OR fc.es_status = "rejected" OR fc.finance_status = "rejected")';
        $verifierPendingSql = "(fc.status = 'submitted' AND COALESCE(fc.verifier_status, 'pending') = 'pending' AND COALESCE(fc.approver_status, 'pending') != 'rejected' AND COALESCE(fc.verifier_status, 'pending') != 'rejected')";
        $verifierApprovedSql = "(fc.verifier_status = 'approved' AND COALESCE(fc.approver_status, 'pending') != 'rejected')";
        $approverPendingSql = "(fc.verifier_status = 'approved' AND COALESCE(fc.approver_status, 'pending') = 'pending' AND COALESCE(fc.es_status, 'pending') != 'rejected')";
        $approverApprovedSql = "(fc.approver_status = 'approved' AND COALESCE(fc.es_status, 'pending') != 'rejected')";
        $esPendingSql = "(fc.approver_status = 'approved' AND COALESCE(fc.es_status, 'pending') = 'pending' AND COALESCE(fc.finance_status, 'pending') != 'rejected')";
        $esApprovedSql = "(fc.es_status = 'approved' AND COALESCE(fc.finance_status, 'pending') != 'rejected')";
        $financePendingSql = "(fc.es_status = 'approved' AND COALESCE(fc.finance_status, 'pending') = 'pending')";
        $financePaidSql = "(fc.finance_status = 'paid' OR fc.status = 'paid')";

        $facilities = $facilitiesQuery
            ->select([
                DB::raw("CONCAT(f.name, ' - ', COALESCE(f.type, 'Type not set')) as facility_name"),
                'f.id as facility_id',
                DB::raw('COUNT(DISTINCT fc.id) as total_claims'),
                DB::raw("SUM(CASE WHEN fc.status IN ('draft', 'submitted') AND NOT {$rejectedSql} THEN 1 ELSE 0 END) as pending_claims"),
                DB::raw("SUM(CASE WHEN fc.status IN ('approved', 'es_approved') AND NOT {$rejectedSql} THEN 1 ELSE 0 END) as approved_claims"),
                DB::raw("SUM(CASE WHEN {$rejectedSql} THEN 1 ELSE 0 END) as rejected_claims"),
                DB::raw('SUM(CASE WHEN fc.status = "paid" THEN 1 ELSE 0 END) as paid_claims'),
                DB::raw('COALESCE(SUM(fc.total_amount), 0) as total_value'),
                DB::raw('COALESCE(SUM(CASE WHEN fc.status = "approved" OR fc.status = "es_approved" OR fc.status = "paid" THEN fc.total_amount ELSE 0 END), 0) as approved_value'),
                DB::raw('MAX(fc.service_date) as latest_service_date'),
                DB::raw('MAX(fc.created_at) as latest_claim_date'),
                DB::raw("SUM(CASE WHEN {$verifierPendingSql} THEN 1 ELSE 0 END) as ro_pending"),
                DB::raw("SUM(CASE WHEN {$verifierApprovedSql} THEN 1 ELSE 0 END) as ro_approved"),
                DB::raw("SUM(CASE WHEN {$approverPendingSql} THEN 1 ELSE 0 END) as e5_pending"),
                DB::raw("SUM(CASE WHEN {$approverApprovedSql} THEN 1 ELSE 0 END) as e5_approved"),
                // Stage-specific counts and values
                DB::raw("SUM(CASE WHEN {$verifierPendingSql} THEN 1 ELSE 0 END) as verifier_pending"),
                DB::raw("COALESCE(SUM(CASE WHEN {$verifierPendingSql} THEN fc.total_amount ELSE 0 END), 0) as verifier_pending_value"),
                DB::raw("SUM(CASE WHEN {$verifierApprovedSql} THEN 1 ELSE 0 END) as verifier_approved"),
                DB::raw("COALESCE(SUM(CASE WHEN {$verifierApprovedSql} THEN fc.total_amount ELSE 0 END), 0) as verifier_approved_value"),
                DB::raw("SUM(CASE WHEN fc.approver_status = 'rejected' THEN 1 ELSE 0 END) as rejected_by_approver"),
                DB::raw("SUM(CASE WHEN fc.verifier_status = 'rejected' THEN 1 ELSE 0 END) as rejected_by_verifier"),
                DB::raw("SUM(CASE WHEN {$approverPendingSql} THEN 1 ELSE 0 END) as approver_pending"),
                DB::raw("COALESCE(SUM(CASE WHEN {$approverPendingSql} THEN fc.total_amount ELSE 0 END), 0) as approver_pending_value"),
                DB::raw("SUM(CASE WHEN {$approverApprovedSql} THEN 1 ELSE 0 END) as approver_approved"),
                DB::raw("COALESCE(SUM(CASE WHEN {$approverApprovedSql} THEN fc.total_amount ELSE 0 END), 0) as approver_approved_value"),
                DB::raw("SUM(CASE WHEN fc.es_status = 'rejected' THEN 1 ELSE 0 END) as rejected_by_es"),
                DB::raw("SUM(CASE WHEN {$esPendingSql} THEN 1 ELSE 0 END) as es_pending"),
                DB::raw("COALESCE(SUM(CASE WHEN {$esPendingSql} THEN fc.total_amount ELSE 0 END), 0) as es_pending_value"),
                DB::raw("SUM(CASE WHEN {$esApprovedSql} THEN 1 ELSE 0 END) as es_approved_count"),
                DB::raw("COALESCE(SUM(CASE WHEN {$esApprovedSql} THEN fc.total_amount ELSE 0 END), 0) as es_approved_value"),
                DB::raw("SUM(CASE WHEN fc.finance_status = 'rejected' THEN 1 ELSE 0 END) as rejected_by_finance"),
                DB::raw("SUM(CASE WHEN {$financePendingSql} THEN 1 ELSE 0 END) as finance_pending"),
                DB::raw("COALESCE(SUM(CASE WHEN {$financePendingSql} THEN fc.total_amount ELSE 0 END), 0) as finance_pending_value"),
                DB::raw("SUM(CASE WHEN {$financePaidSql} THEN 1 ELSE 0 END) as finance_paid"),
                DB::raw("COALESCE(SUM(CASE WHEN {$financePaidSql} THEN fc.total_amount ELSE 0 END), 0) as finance_paid_value"),
            ])
            ->groupBy('f.id', 'f.name', 'f.type')
            ->orderByDesc(match ($userStage) {
                'verifier' => 'verifier_pending',
                'approver' => 'approver_pending',
                'es' => 'es_pending',
                'finance' => 'finance_pending',
                default => 'pending_claims',
            })
            ->orderBy('latest_claim_date', 'desc')
            ->get()
            ->map(function ($facility) {
                $facility->latest_claim_date = $facility->latest_claim_date ? Carbon::parse($facility->latest_claim_date) : now()->subMonths(6);
                $facility->latest_service_date = $facility->latest_service_date ? Carbon::parse($facility->latest_service_date) : null;
                $facility->number_of_patients = DB::table('facility_claims')
                    ->whereNull('deleted_at')
                    ->where('facility_id', $facility->facility_id)
                    ->distinct('patient_id')
                    ->count('patient_id');
                return $facility;
            });

        // Get overall statistics dynamically computed for filtered set
        $statsBaseQuery = function() use ($applyFilters) {
            $q = DB::table('facility_claims as fc')
                ->join('facilities as f', 'fc.facility_id', '=', 'f.id')
                ->whereNull('fc.deleted_at');
            $applyFilters($q, 'fc.');
            return $q;
        };

        $stageMeta = $this->computeStageStats($statsBaseQuery, $userStage);

        $stats = array_merge([
            'total_claims' => $statsBaseQuery()->count(),
            'ro_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'verifier_pending', 'fc.', $userStage)->count(),
            'e5_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'approver_pending', 'fc.', $userStage)->count(),
            'es_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'es_pending', 'fc.', $userStage)->count(),
            'finance_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'finance_pending', 'fc.', $userStage)->count(),
            'approved' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'approved_all', 'fc.', $userStage)->count(),
            'paid' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'paid', 'fc.', $userStage)->count(),
            'rejected' => $this->applyFacilityClaimStatusFilter($statsBaseQuery(), 'rejected', 'fc.', $userStage)->count(),
            'total_value' => $statsBaseQuery()->sum('fc.total_amount') ?: 0,
            'approved_value' => $statsBaseQuery()->whereIn('fc.status', ['approved', 'es_approved', 'paid'])->sum('fc.total_amount') ?: 0,
            'this_month_claims' => $statsBaseQuery()->whereMonth('fc.created_at', now()->month)
                                                    ->whereYear('fc.created_at', now()->year)
                                                    ->count(),
            'this_month_value' => $statsBaseQuery()->whereMonth('fc.created_at', now()->month)
                                                   ->whereYear('fc.created_at', now()->year)
                                                   ->sum('fc.total_amount') ?: 0,
        ], $stageMeta);

        // Get recent activity from facility_claims
        $recentActivityQuery = DB::table('facility_claims as fc')
            ->join('facilities as f', 'fc.facility_id', '=', 'f.id')
            ->whereNull('fc.deleted_at');
        $this->applyStageVisibilityFilter($recentActivityQuery, $userStage, 'fc.');

        $recentActivity = $recentActivityQuery
            ->select('fc.*', DB::raw("CONCAT(f.name, ' - ', COALESCE(f.type, 'Type not set')) as facility_name"))
            ->orderBy('fc.updated_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($claim) {
                $action = 'Updated';
                if ($claim->status === 'pending' || $claim->status === 'submitted') {
                    $action = 'Submitted';
                } elseif ($claim->status === 'verified') {
                    $action = 'Verified';
                } elseif ($claim->status === 'approved') {
                    $action = 'Approved';
                } elseif ($claim->status === 'es_approved') {
                    $action = 'ES Approved';
                } elseif ($claim->status === 'rejected') {
                    $action = 'Rejected';
                } elseif ($claim->status === 'paid') {
                    $action = 'Paid';
                }
                
                return [
                    'time' => \Carbon\Carbon::parse($claim->updated_at)->diffForHumans(),
                    'title' => $action . ' - ' . ($claim->claim_number ?? 'CLM-'.$claim->id),
                    'description' => ($claim->patient_name ?? 'Patient') . ' - ₦' . number_format($claim->total_amount ?? 0, 2) . ' (' . $claim->facility_name . ')',
                    'type' => in_array($claim->status, ['approved', 'es_approved', 'paid']) ? 'success' : ($claim->status === 'rejected' ? 'danger' : ($claim->status === 'verified' ? 'info' : 'warning')),
                ];
            });

        // Get recent claims for display from facility_claims with filters
        $query = DB::table('facility_claims as fc')
            ->join('facilities as f', 'fc.facility_id', '=', 'f.id')
            ->whereNull('fc.deleted_at')
            ->select(
                'fc.*', 
                'f.name as healthcare_provider',
                'fc.patient_name as beneficiary_name',
                'fc.boschma_no as boschma_id',
                'fc.claim_number as authorization_code',
                'fc.total_amount as claim_amount'
            );

        $applyFilters($query, 'fc.');

        $recentClaims = $query->orderByRaw($this->getStagePendingOrderByRaw($userStage, 'fc.'))->paginate(20)->appends($request->query());

        return view('claims.index', compact('facilities', 'stats', 'recentActivity', 'recentClaims', 'programs', 'selectedProgram', 'userStage'));
    }

    /**
     * Show the form for creating a new claim.
     */
    public function create()
    {
        $facilities = Facility::select('id', 'name', 'type', 'lga', 'ward')
                              ->orderBy('name')
                              ->get();
        
        return view('claims.create', compact('facilities'));
    }

    /**
     * Store a newly created claim in storage.
     */
    public function store(Request $request)
    {
        // Debug logging
        \Log::info('🚀 Claim store method started');
        \Log::info('📋 Request data:', $request->all());
        \Log::info('📋 Request files:', $request->allFiles());
        
        try {
            $validated = $request->validate([
                'patient_id' => 'required|string|max:255',
                'facility_id' => 'required|integer|exists:facilities,id',
                'authorization_code' => 'required|string|max:100',
                'service_date' => 'required|date|before_or_equal:today',
                'diagnosis' => 'required|string|max:1000',
                'claim_amount' => 'required|numeric|min:0|max:1000000',
                'operation_sheets.*' => 'nullable|file|mimes:jpg,jpeg,png,gif|max:5120',
                'prescription_sheets.*' => 'nullable|file|mimes:jpg,jpeg,png,gif|max:5120',
                'other_documents.*' => 'nullable|file|mimes:jpg,jpeg,png,gif,pdf|max:5120',
            ]);
            
            \Log::info('✅ Validation passed');
            \Log::info('📦 Validated data:', $validated);
            
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('❌ Validation failed:');
            \Log::error('  - Errors:', $e->errors());
            \Log::error('  - Request data:', $request->all());
            throw $e;
        }

        // Get patient information
        \Log::info('🔍 Looking up patient with ID: ' . $validated['patient_id']);
        $patient = Patient::find($validated['patient_id']);
        if (!$patient) {
            \Log::error('❌ Patient not found with ID: ' . $validated['patient_id']);
            return back()->withErrors(['patient_id' => 'Selected patient not found']);
        }
        
        \Log::info('✅ Patient found: ' . $patient->enrollee_number . ' (' . $patient->enrollee_type . ')');

        // Get patient details based on enrollee type
        \Log::info('🔍 Getting patient details for enrollee type: ' . $patient->enrollee_type);
        $patientDetails = null;
        switch ($patient->enrollee_type) {
            case 'beneficiary':
                $patientDetails = Beneficiary::where('boschma_no', $patient->enrollee_number)->first();
                break;
            case 'spouse':
                $patientDetails = Spouse::where('boschma_no', $patient->enrollee_number)->first();
                break;
            case 'child':
                $patientDetails = Child::where('boschma_no', $patient->enrollee_number)->first();
                break;
        }

        if (!$patientDetails) {
            \Log::error('❌ Patient details not found for enrollee: ' . $patient->enrollee_number);
            return back()->withErrors(['patient_id' => 'Patient details not found']);
        }
        
        \Log::info('✅ Patient details found: ' . ($patientDetails->fullname ?? $patientDetails->name));

        $principalBeneficiary = $patientDetails instanceof Beneficiary
            ? $patientDetails
            : $patientDetails->beneficiary;
        if (!$principalBeneficiary || !$principalBeneficiary->isActive()) {
            return back()->withErrors(['patient_id' => 'Claims can only be created for active beneficiaries and their dependants.']);
        }
        if ($patientDetails instanceof Child && $patientDetails->dob && Carbon::parse($patientDetails->dob)->age >= 18) {
            return back()->withErrors(['patient_id' => 'Adult child dependants are not eligible for covered services.']);
        }

        // Get facility information
        \Log::info('🔍 Looking up facility with ID: ' . $validated['facility_id']);
        $facility = Facility::find($validated['facility_id']);
        if (!$facility) {
            \Log::error('❌ Facility not found with ID: ' . $validated['facility_id']);
            return back()->withErrors(['facility_id' => 'Selected facility not found']);
        }
        
        \Log::info('✅ Facility found: ' . $facility->name . ' (' . $facility->type . ')');

        // Map facility type to accepted ENUM values
        $providerTypeMap = [
            'Primary Care' => 'clinic',
            'Secondary' => 'hospital',
            'Tertiary' => 'hospital',
            'hospital' => 'hospital',
            'clinic' => 'clinic',
            'pharmacy' => 'pharmacy',
            'laboratory' => 'laboratory',
            'diagnostic_center' => 'diagnostic_center',
        ];
        
        $mappedProviderType = $providerTypeMap[$facility->type] ?? 'clinic';

        // Prepare claim data using facility_id reference
        $claimData = [
            'authorization_code' => $validated['authorization_code'],
            'service_date' => $validated['service_date'],
            'diagnosis' => $validated['diagnosis'],
            'claim_amount' => $validated['claim_amount'],
            'status' => 'pending', // Use string instead of constant
            'created_by' => auth()->id(),
            // Add patient info for reference (existing fields)
            'beneficiary_name' => $patientDetails->fullname ?? $patientDetails->name,
            'boschma_id' => $patient->enrollee_number,
            'nin' => $patientDetails->nin ?? '',
            'phone_number' => $patientDetails->phone_no ?? $patientDetails->phone ?? '',
            // Add facility info using proper facility_id reference
            'facility_id' => $facility->id,
            'healthcare_provider' => $facility->name,
            'provider_type' => $mappedProviderType,
        ];

        \Log::info('🔄 Starting database transaction');
        DB::beginTransaction();
        try {
            \Log::info('📝 Creating claim with data:', $claimData);
            $claim = Claim::create($claimData);
            \Log::info('✅ Claim created with ID: ' . $claim->id);

            // Handle medications
            if ($request->has('medications')) {
                $medications = json_decode($request->input('medications'), true);
                \Log::info('💊 Processing ' . count($medications) . ' medications');
                foreach ($medications as $med) {
                    ClaimMedication::create([
                        'claim_id' => $claim->id,
                        'medication_name' => $med['name'],
                        'cost' => $med['cost'],
                        'frequency' => $med['quantity'],
                        'days' => $med['days'],
                        'claimed_amount' => $med['total'],
                    ]);
                }
            }

            // Handle laboratory tests
            if ($request->has('laboratories')) {
                $laboratories = json_decode($request->input('laboratories'), true);
                \Log::info('🔬 Processing ' . count($laboratories) . ' laboratory tests');
                foreach ($laboratories as $lab) {
                    ClaimLaboratoryTest::create([
                        'claim_id' => $claim->id,
                        'test_name' => $lab['name'],
                        'cost' => $lab['price'],
                        'frequency' => $lab['frequency'],
                        'claimed_amount' => $lab['total'],
                    ]);
                }
            }

            // Handle services
            if ($request->has('services')) {
                $services = json_decode($request->input('services'), true);
                \Log::info('🏥 Processing ' . count($services) . ' services');
                foreach ($services as $service) {
                    ClaimRenderedService::create([
                        'claim_id' => $claim->id,
                        'service_name' => $service['name'],
                        'cost' => $service['price'],
                        'frequency' => $service['frequency'],
                        'claimed_amount' => $service['total'],
                    ]);
                }
            }

            // Handle document uploads
            if ($request->hasFile('operation_sheets')) {
                $operationSheets = $request->file('operation_sheets');
                \Log::info('📄 Processing ' . count($operationSheets) . ' operation sheets');
                foreach ($operationSheets as $file) {
                    $path = $file->store('claims/operation_sheets', 'public');
                    ClaimDocument::create([
                        'claim_id' => $claim->id,
                        'document_type' => 'operation_sheet',
                        'document_name' => $file->getClientOriginalName(),
                        'file_path' => $path,
                        'file_type' => $file->getClientMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            if ($request->hasFile('prescription_sheets')) {
                $prescriptionSheets = $request->file('prescription_sheets');
                \Log::info('📄 Processing ' . count($prescriptionSheets) . ' prescription sheets');
                foreach ($prescriptionSheets as $file) {
                    $path = $file->store('claims/prescription_sheets', 'public');
                    ClaimDocument::create([
                        'claim_id' => $claim->id,
                        'document_type' => 'prescription_sheet',
                        'document_name' => $file->getClientOriginalName(),
                        'file_path' => $path,
                        'file_type' => $file->getClientMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            if ($request->hasFile('other_documents')) {
                $otherDocuments = $request->file('other_documents');
                \Log::info('📄 Processing ' . count($otherDocuments) . ' other documents');
                foreach ($otherDocuments as $file) {
                    $path = $file->store('claims/other_documents', 'public');
                    ClaimDocument::create([
                        'claim_id' => $claim->id,
                        'document_type' => 'other',
                        'document_name' => $file->getClientOriginalName(),
                        'file_path' => $path,
                        'file_type' => $file->getClientMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            // Add history record
            $claim->addHistory('created', 'Claim created successfully', auth()->id());
            \Log::info('📝 History record added');

            DB::commit();
            \Log::info('✅ Database transaction committed successfully');

            \Log::info('🎉 Claim creation completed successfully! Redirecting to claim show page.');
            return redirect()->route('claims.show', $claim->id)
                           ->with('success', 'Claim created successfully with authorization code: ' . $claim->authorization_code);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('❌ Exception occurred during claim creation:');
            \Log::error('  - Error message: ' . $e->getMessage());
            \Log::error('  - File: ' . $e->getFile());
            \Log::error('  - Line: ' . $e->getLine());
            \Log::error('  - Trace: ' . $e->getTraceAsString());
            
            return redirect()->back()
                           ->withInput()
                           ->with('error', 'Error creating claim: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified claim.
     */
    public function show($id)
    {
        $claim = Claim::with(['creator', 'updater', 'approver', 'rejecter', 'payer', 
                             'roReviewer', 'e5Reviewer', 'history.user', 'notes.user',
                             'medications', 'laboratoryTests', 'renderedServices', 'documents'])
                     ->findOrFail($id);
        
        return view('claims.show', compact('claim'));
    }

    /**
     * Show the form for editing the specified claim.
     */
    public function edit($id)
    {
        $claim = Claim::findOrFail($id);
        
        if (!$claim->canBeEdited() && !auth()->user()->hasRole(['admin', 'claims_manager'])) {
            return redirect()->route('claims.show', $claim->id)
                           ->with('error', 'This claim cannot be edited as it has already been processed.');
        }

        $claimTypes = Claim::getClaimTypes();
        $providerTypes = Claim::getProviderTypes();

        return view('claims.edit', compact('claim', 'claimTypes', 'providerTypes'));
    }

    /**
     * Update the specified claim in storage.
     */
    public function update(Request $request, $id)
    {
        $claim = Claim::findOrFail($id);
        
        if (!$claim->canBeEdited() && !auth()->user()->hasRole(['admin', 'claims_manager'])) {
            return redirect()->route('claims.show', $claim->id)
                           ->with('error', 'This claim cannot be edited as it has already been processed.');
        }

        $validated = $request->validate([
            'beneficiary_name' => 'required|string|max:255',
            'boschma_id' => 'required|string|max:50',
            'nin' => 'nullable|string|size:11',
            'phone_number' => 'nullable|string|max:20',
            'claim_type' => ['required', Rule::in(array_keys(Claim::getClaimTypes()))],
            'healthcare_provider' => 'required|string|max:255',
            'provider_type' => ['required', Rule::in(array_keys(Claim::getProviderTypes()))],
            'service_date' => 'required|date|before_or_equal:today',
            'claim_amount' => 'required|numeric|min:0|max:1000000',
            'diagnosis' => 'nullable|string|max:1000',
            'treatment_description' => 'nullable|string|max:1000',
            'additional_notes' => 'nullable|string|max:1000',
            'medical_report' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'prescription' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'change_reason' => 'required|string|max:500',
        ]);

        // Admin/manager can change status
        if (auth()->user()->hasRole(['admin', 'claims_manager'])) {
            $validated['status'] = $request->input('status', $claim->status);
            $validated['ro_status'] = $request->input('ro_status', $claim->ro_status);
            $validated['e5_status'] = $request->input('e5_status', $claim->e5_status);
            $validated['rejection_reason'] = $request->input('rejection_reason');
            $validated['payment_reference'] = $request->input('payment_reference');
            $validated['payment_date'] = $request->input('payment_date') ? Carbon::parse($request->input('payment_date')) : null;
        }

        $validated['updated_by'] = auth()->id();

        DB::beginTransaction();
        try {
            $oldStatus = $claim->status;
            $claim->update($validated);

            // Handle file uploads
            if ($request->hasFile('medical_report')) {
                if ($claim->medical_report) {
                    Storage::disk('public')->delete($claim->medical_report);
                }
                $claim->medical_report = $request->file('medical_report')->store('claims/medical_reports', 'public');
                $claim->save();
            }
            
            if ($request->hasFile('prescription')) {
                if ($claim->prescription) {
                    Storage::disk('public')->delete($claim->prescription);
                }
                $claim->prescription = $request->file('prescription')->store('claims/prescriptions', 'public');
                $claim->save();
            }
            
            if ($request->hasFile('receipt')) {
                if ($claim->receipt) {
                    Storage::disk('public')->delete($claim->receipt);
                }
                $claim->receipt = $request->file('receipt')->store('claims/receipts', 'public');
                $claim->save();
            }

            // Add history record
            $claim->addHistory('updated', 'Claim updated: ' . $validated['change_reason'], auth()->id());

            // Handle status changes
            if ($oldStatus !== $claim->status) {
                switch ($claim->status) {
                    case Claim::STATUS_APPROVED:
                        $claim->approve(auth()->id());
                        break;
                    case Claim::STATUS_REJECTED:
                        $claim->reject($validated['rejection_reason'], auth()->id());
                        break;
                    case Claim::STATUS_PAID:
                        $claim->markAsPaid($validated['payment_reference'], $validated['payment_date'], auth()->id());
                        break;
                }
            }

            DB::commit();

            return redirect()->route('claims.show', $claim->id)
                           ->with('success', 'Claim updated successfully.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                           ->withInput()
                           ->with('error', 'Error updating claim: ' . $e->getMessage());
        }
    }

    /**
     * Display claims for a specific facility.
     */
    public function facilityList(Request $request, $facility)
    {
        // Get facility by ID or name (for backward compatibility)
        $facilityModel = null;
        if (is_numeric($facility)) {
            $facilityModel = Facility::find($facility);
        } else {
            $facilityModel = Facility::where('name', $facility)->first();
        }
        
        if (!$facilityModel) {
            return redirect()->route('claims.index')->with('error', 'Facility not found');
        }

        $claims = Claim::where('facility_id', $facilityModel->id)
                       ->with(['creator', 'updater', 'facility'])
                       ->orderBy('created_at', 'desc');

        // Apply filters
        if ($request->filled('status')) {
            $claims->where('status', $request->status);
        }
        
        if ($request->filled('claim_type')) {
            $claims->where('claim_type', $request->claim_type);
        }
        
        if ($request->filled('date_from')) {
            $claims->whereDate('service_date', '>=', $request->date_from);
        }
        
        if ($request->filled('date_to')) {
            $claims->whereDate('service_date', '<=', $request->date_to);
        }
        
        if ($request->filled('search')) {
            $claims->search($request->search);
        }

        $claims = $claims->paginate(15);

        // Get facility statistics using facility_id
        $statistics = [
            'total_claims' => Claim::where('facility_id', $facilityModel->id)->count(),
            'pending_claims' => Claim::where('facility_id', $facilityModel->id)->pending()->count(),
            'approved_claims' => Claim::where('facility_id', $facilityModel->id)->approved()->count(),
            'rejected_claims' => Claim::where('facility_id', $facilityModel->id)->rejected()->count(),
            'paid_claims' => Claim::where('facility_id', $facilityModel->id)->paid()->count(),
            'total_value' => Claim::where('facility_id', $facilityModel->id)->sum('claim_amount'),
        ];

        return view('claims.facility-list', compact('claims', 'facility', 'statistics', 'facilityModel'));
    }

    /**
     * Approve the specified claim.
     * Super-admin and admin can perform ALL workflow actions.
     */
    public function approve(Request $request, $id)
    {
        // First try to find facility claim
        $claim = DB::table('facility_claims')->where('id', $id)->first();
        
        if ($claim) {
            $approvalType = $request->input('approval_type'); // 'verifier', 'approver', 'es', 'finance'
            $notes = $request->input('notes');
            // Try staff guard first, then fall back to default guard
            $user = auth('staff')->user() ?: auth()->user();
            $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));

            try {
                $updateData = [];
                $staffId = $user->id ?? null;
                
                switch ($approvalType) {
                    case 'verifier':
                        if (!$isSuperAdmin && !$user->can('claim.verify')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        $updateData = [
                            'verifier_status' => 'approved',
                            'verifier_notes' => $notes,
                            'verifier_updated_at' => now(),
                            'verifier_id' => $staffId,
                            'status' => 'verified',
                        ];
                        if (($claim->approver_status ?? '') === 'rejected') {
                            $updateData['approver_status'] = 'pending';
                            $updateData['approver_notes'] = null;
                            $updateData['approver_updated_at'] = null;
                            $updateData['approver_id'] = null;
                        }
                        break;
                        
                    case 'approver':
                        if (!$isSuperAdmin && !$user->can('claim.approve')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        $updateData = [
                            'approver_status' => 'approved',
                            'approver_notes' => $notes,
                            'approver_updated_at' => now(),
                            'approver_id' => $staffId,
                            'status' => 'approved',
                        ];
                        if (($claim->es_status ?? '') === 'rejected') {
                            $updateData['es_status'] = 'pending';
                            $updateData['es_notes'] = null;
                            $updateData['es_updated_at'] = null;
                            $updateData['es_id'] = null;
                        }
                        break;
                        
                    case 'es':
                        if (!$isSuperAdmin && !$user->can('claim.es-approve')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        $updateData = [
                            'es_status' => 'approved',
                            'es_notes' => $notes,
                            'es_updated_at' => now(),
                            'es_id' => $staffId,
                            'status' => 'es_approved',
                        ];
                        if (($claim->finance_status ?? '') === 'rejected') {
                            $updateData['finance_status'] = 'pending';
                            $updateData['finance_notes'] = null;
                            $updateData['finance_updated_at'] = null;
                            $updateData['finance_id'] = null;
                        }
                        break;
                        
                    case 'finance':
                        if (!$isSuperAdmin && !$user->can('claim.finance-approve')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        $updateData = [
                            'finance_status' => 'paid',
                            'finance_notes' => $notes,
                            'finance_updated_at' => now(),
                            'finance_id' => $staffId,
                            'payment_date' => now(),
                            'paid_by' => $staffId,
                            'status' => 'paid'
                        ];
                        break;
                        
                    default:
                        return response()->json(['success' => false, 'message' => 'Invalid approval type']);
                }
                
                DB::table('facility_claims')->where('id', $id)->update($updateData);

                if ($request->expectsJson()) {
                    return response()->json(['success' => true, 'message' => 'Claim approved successfully']);
                }
                
                $returnUrl = $request->input('return_url') ?: session('claims_return_url') ?: (isset($claim->facility_id) ? route('claims.facility.show', $claim->facility_id) : route('claims.index'));
                session()->forget('claims_return_url');
                return redirect($returnUrl)->with('success', 'Claim verified and approved successfully.');
            } catch (\Exception $e) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
                }
                return back()->with('error', 'Error: ' . $e->getMessage());
            }
        }
        
        // Fallback to old claims system
        $claim = Claim::findOrFail($id);
        
        if (!$claim->canBeApproved()) {
            return response()->json(['success' => false, 'message' => 'This claim cannot be approved.']);
        }

        try {
            $claim->approve(auth()->id());
            $returnUrl = $request->input('return_url') ?: session('claims_return_url') ?: route('claims.index');
            session()->forget('claims_return_url');
            return redirect($returnUrl)->with('success', 'Claim approved successfully.');
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error approving claim: ' . $e->getMessage()]);
        }
    }

    /**
     * Reject the specified claim.
     * Rejection goes back to the PREVIOUS level only (not reject everything).
     * Comments are required. The previous level can then re-approve forward.
     */
    public function reject(Request $request, $id)
    {
        // First try to find facility claim
        $claim = DB::table('facility_claims')->where('id', $id)->first();
        
        if ($claim) {
            $rejectionReason = $request->input('rejection_reason');
            $rejectStage = $request->input('reject_stage'); // which stage is rejecting

            if (empty($rejectionReason)) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Rejection comments are required'], 400);
                }
                return back()->with('error', 'Rejection comments are required');
            }

            // Permission check
            // Try staff guard first, then fall back to default guard
            $user = auth('staff')->user() ?: auth()->user();
            $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));

            try {
                $updateData = [];
                $staffId = $user->id ?? null;

                // Determine which stage is rejecting and send back to previous level
                switch ($rejectStage) {
                    case 'verifier':
                        if (!$isSuperAdmin && !$user->can('claim.verify')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        // Verifier rejects → goes back to submitted (facility must resubmit)
                        $updateData = [
                            'verifier_status' => 'rejected',
                            'verifier_notes' => $rejectionReason,
                            'verifier_updated_at' => now(),
                            'verifier_id' => $staffId,
                            'approver_status' => 'pending',
                            'approver_notes' => null,
                            'approver_updated_at' => null,
                            'approver_id' => null,
                            'status' => 'rejected', // status updated to rejected
                        ];
                        break;

                    case 'approver':
                        if (!$isSuperAdmin && !$user->can('claim.approve')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        // Approver rejects → goes back to verifier
                        $updateData = [
                            'approver_status' => 'rejected',
                            'approver_notes' => $rejectionReason,
                            'approver_updated_at' => now(),
                            'approver_id' => $staffId,
                            'verifier_status' => 'pending',
                            'verifier_notes' => null,
                            'verifier_updated_at' => null,
                            'verifier_id' => null,
                            'es_status' => 'pending',
                            'es_notes' => null,
                            'es_updated_at' => null,
                            'es_id' => null,
                            'status' => 'submitted',
                        ];
                        break;

                    case 'es':
                        if (!$isSuperAdmin && !$user->can('claim.es-approve')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        // ES rejects → goes back to approver
                        $updateData = [
                            'es_status' => 'rejected',
                            'es_notes' => $rejectionReason,
                            'es_updated_at' => now(),
                            'es_id' => $staffId,
                            'approver_status' => 'pending',
                            'approver_notes' => null,
                            'approver_updated_at' => null,
                            'approver_id' => null,
                            'finance_status' => 'pending',
                            'finance_notes' => null,
                            'finance_updated_at' => null,
                            'finance_id' => null,
                            'status' => 'verified',
                        ];
                        break;

                    case 'finance':
                        if (!$isSuperAdmin && !$user->can('claim.finance-approve')) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
                        }
                        // Finance rejects → goes back to ES
                        $updateData = [
                            'finance_status' => 'rejected',
                            'finance_notes' => $rejectionReason,
                            'finance_updated_at' => now(),
                            'finance_id' => $staffId,
                            'es_status' => 'pending',
                            'es_notes' => null,
                            'es_updated_at' => null,
                            'es_id' => null,
                            'status' => 'approved',
                        ];
                        break;

                    default:
                        return response()->json(['success' => false, 'message' => 'Invalid rejection stage']);
                }

                DB::table('facility_claims')->where('id', $id)->update($updateData);

                if ($request->expectsJson()) {
                    return response()->json(['success' => true, 'message' => 'Claim rejected and sent back to previous level']);
                }
                
                $returnUrl = $request->input('return_url') ?: session('claims_return_url') ?: (isset($claim->facility_id) ? route('claims.facility.show', $claim->facility_id) : route('claims.index'));
                session()->forget('claims_return_url');
                return redirect($returnUrl)->with('success', 'Claim rejected and sent back to previous level.');
            } catch (\Exception $e) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
                }
                return back()->with('error', 'Error: ' . $e->getMessage());
            }
        }
        
        // Fallback to old claims system
        $claim = Claim::findOrFail($id);
        
        if (!$claim->canBeRejected()) {
            return response()->json(['success' => false, 'message' => 'This claim cannot be rejected.']);
        }

        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:500'
        ]);

        try {
            $claim->reject($validated['rejection_reason'], auth()->id());
            return response()->json(['success' => true, 'message' => 'Claim rejected successfully.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error rejecting claim: ' . $e->getMessage()]);
        }
    }

    /**
     * Mark the specified claim as paid.
     */
    public function markAsPaid(Request $request, $id)
    {
        $claim = Claim::findOrFail($id);
        
        if (!$claim->canBePaid()) {
            return response()->json(['success' => false, 'message' => 'This claim cannot be marked as paid.']);
        }

        $validated = $request->validate([
            'payment_reference' => 'required|string|max:100',
            'payment_date' => 'required|date'
        ]);

        try {
            $claim->markAsPaid($validated['payment_reference'], $validated['payment_date'], auth()->id());
            return response()->json(['success' => true, 'message' => 'Claim marked as paid successfully.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error marking claim as paid: ' . $e->getMessage()]);
        }
    }

    /**
     * Add a note to the claim.
     */
    public function addNote(Request $request, $id)
    {
        $claim = Claim::findOrFail($id);
        
        $validated = $request->validate([
            'content' => 'required|string|max:1000',
            'is_internal' => 'boolean'
        ]);

        try {
            $note = $claim->addNote($validated['content'], auth()->id());
            $note->is_internal = $validated['is_internal'] ?? false;
            $note->save();
            
            return response()->json(['success' => true, 'message' => 'Note added successfully.', 'note' => $note]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error adding note: ' . $e->getMessage()]);
        }
    }

    /**
     * Remove the specified claim from storage.
     */
    public function destroy($id)
    {
        $claim = Claim::findOrFail($id);
        
        if (!$claim->canBeEdited() && !auth()->user()->hasRole(['admin', 'claims_manager'])) {
            return response()->json(['success' => false, 'message' => 'This claim cannot be deleted as it has already been processed.']);
        }

        try {
            // Delete associated files
            if ($claim->medical_report) {
                Storage::disk('public')->delete($claim->medical_report);
            }
            if ($claim->prescription) {
                Storage::disk('public')->delete($claim->prescription);
            }
            if ($claim->receipt) {
                Storage::disk('public')->delete($claim->receipt);
            }

            $claim->delete();
            
            return response()->json(['success' => true, 'message' => 'Claim deleted successfully.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error deleting claim: ' . $e->getMessage()]);
        }
    }

    /**
     * Remove the specified facility claim from storage.
     */
    public function destroyFacilityClaim($claimId)
    {
        try {
            $claim = \App\Models\FacilityClaim::findOrFail($claimId);
            
            // Delete associated items if needed, or rely on cascading deletes
            $claim->medications()->delete();
            $claim->services()->delete();
            $claim->diagnoses()->delete();
            $claim->consultations()->delete();
            $claim->activities()->delete();
            
            $facilityId = $claim->facility_id;
            $claim->delete();
            
            $returnUrl = request('return_url') ?: session('claims_return_url') ?: route('claims.facility.show', $facilityId);
            session()->forget('claims_return_url');
            return redirect($returnUrl)->with('success', 'Claim deleted successfully.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Error deleting claim: ' . $e->getMessage());
        }
    }

    /**
     * Print the specified claim.
     */
    public function print($id)
    {
        $claim = Claim::with(['creator', 'updater', 'approver', 'rejecter', 'payer', 
                             'roReviewer', 'e5Reviewer'])
                    ->findOrFail($id);

        return view('claims.print', compact('claim'));
    }

    /**
     * Export claims to Excel.
     */
    public function export(Request $request)
    {
        $claims = \App\Models\FacilityClaim::with(['facility', 'diagnoses', 'submittedBy']);

        // Filter by facility
        if ($request->filled('facility_id')) {
            $claims->where('facility_id', $request->facility_id);
        }

        // Search by patient name, claim number, or boschma_no
        if ($request->filled('search')) {
            $search = $request->search;
            $claims->where(function($q) use ($search) {
                $q->where('patient_name', 'LIKE', "%{$search}%")
                  ->orWhere('claim_number', 'LIKE', "%{$search}%")
                  ->orWhere('boschma_no', 'LIKE', "%{$search}%")
                  ->orWhere('enrollee_number', 'LIKE', "%{$search}%");
            });
        }

        // Filter by program
        if ($request->filled('program_id')) {
            $programId = $request->program_id;
            $claims->where(function($q) use ($programId) {
                $q->where(function($q1) use ($programId) {
                    $q1->where('enrollee_type', 'beneficiary')
                       ->whereExists(function($sub) use ($programId) {
                           $sub->select(\DB::raw(1))
                               ->from('beneficiaries')
                               ->whereColumn('beneficiaries.boschma_no', 'facility_claims.enrollee_number')
                               ->where('beneficiaries.program_id', $programId);
                       });
                })
                ->orWhere(function($q2) use ($programId) {
                    $q2->where('enrollee_type', 'spouse')
                       ->whereExists(function($sub) use ($programId) {
                           $sub->select(\DB::raw(1))
                               ->from('spouses')
                               ->join('beneficiaries', 'spouses.beneficiary_id', '=', 'beneficiaries.id')
                               ->whereColumn('spouses.boschma_no', 'facility_claims.enrollee_number')
                               ->where('beneficiaries.program_id', $programId);
                       });
                })
                ->orWhere(function($q3) use ($programId) {
                    $q3->where('enrollee_type', 'child')
                       ->whereExists(function($sub) use ($programId) {
                           $sub->select(\DB::raw(1))
                               ->from('children')
                               ->join('beneficiaries', 'children.beneficiary_id', '=', 'beneficiaries.id')
                               ->whereColumn('children.boschma_no', 'facility_claims.enrollee_number')
                               ->where('beneficiaries.program_id', $programId);
                       });
                });
            });
        }

        $user = auth('staff')->user() ?: auth()->user();
        $userStage = $this->getUserClaimStage($user);

        // Restrict visibility based on user workflow stage
        $this->applyStageVisibilityFilter($claims, $userStage, 'facility_claims.');

        // Filter by status
        if ($request->filled('status')) {
            $this->applyFacilityClaimStatusFilter($claims, $request->status, 'facility_claims.', $userStage);
        }
        
        if ($request->filled('claim_type')) {
            $claims->where('claim_type', $request->claim_type);
        }
        
        if ($userStage === 'finance') {
            if ($request->filled('date_from')) {
                if ($request->get('status') === 'finance_pending') {
                    $claims->whereDate('created_at', '>=', $request->date_from);
                } else {
                    $claims->where(function($q) use ($request) {
                        $q->whereDate('payment_date', '>=', $request->date_from)
                          ->orWhere(function($sub) use ($request) {
                              $sub->whereNull('payment_date')
                                  ->whereDate('finance_updated_at', '>=', $request->date_from);
                          });
                    });
                }
            }
            if ($request->filled('date_to')) {
                if ($request->get('status') === 'finance_pending') {
                    $claims->whereDate('created_at', '<=', $request->date_to);
                } else {
                    $claims->where(function($q) use ($request) {
                        $q->whereDate('payment_date', '<=', $request->date_to)
                          ->orWhere(function($sub) use ($request) {
                              $sub->whereNull('payment_date')
                                  ->whereDate('finance_updated_at', '<=', $request->date_to);
                          });
                    });
                }
            }
        } else {
            if ($request->filled('date_from')) {
                $claims->whereDate('service_date', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $claims->whereDate('service_date', '<=', $request->date_to);
            }
        }

        $filteredClaims = $claims->orderByRaw($this->getStagePendingOrderByRaw($userStage, ''))->get();

        $approvedPdfStatuses = ['approved', 'paid', 'es_approved', 'verifier_approved', 'approver_approved', 'es_stage_approved', 'finance_paid'];
        if (in_array($request->status, $approvedPdfStatuses, true) && $request->get('format') !== 'excel') {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('claims.approved-pdf', ['claims' => $filteredClaims]);
            $pdf->setPaper('A4', 'portrait');
            return $pdf->stream('approved-claims-slips.pdf');
        }

        return Excel::download(new ClaimsExport($filteredClaims, $userStage), 'claims-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * RO Approval of the specified claim.
     */
    public function roApprove(Request $request, $id)
    {
        $claim = Claim::findOrFail($id);
        
        if (!auth()->user()->hasRole(['admin', 'claims_manager', 'regional_officer'])) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to perform RO approval.']);
        }
        
        if ($claim->ro_review_date) {
            return response()->json(['success' => false, 'message' => 'This claim has already been reviewed by RO.']);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000'
        ]);

        DB::beginTransaction();
        try {
            $claim->ro_review_date = now();
            $claim->ro_status = 'approved';
            $claim->ro_reviewer_id = auth()->id();
            $claim->ro_notes = $validated['notes'] ?? null;
            $claim->updated_by = auth()->id();
            $claim->save();

            // Add history record
            $claim->addHistory('ro_approved', 'Claim approved by Regional Officer: ' . ($validated['notes'] ?? 'No notes'), auth()->id());

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Claim approved by Regional Officer successfully.']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Error approving claim: ' . $e->getMessage()]);
        }
    }

    /**
     * RO Rejection of the specified claim.
     */
    public function roReject(Request $request, $id)
    {
        $claim = Claim::findOrFail($id);
        
        if (!auth()->user()->hasRole(['admin', 'claims_manager', 'regional_officer'])) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to perform RO rejection.']);
        }
        
        if ($claim->ro_review_date) {
            return response()->json(['success' => false, 'message' => 'This claim has already been reviewed by RO.']);
        }

        $validated = $request->validate([
            'notes' => 'required|string|max:1000'
        ]);

        DB::beginTransaction();
        try {
            $claim->ro_review_date = now();
            $claim->ro_status = 'rejected';
            $claim->ro_reviewer_id = auth()->id();
            $claim->ro_notes = $validated['notes'];
            $claim->status = 'rejected';
            $claim->rejection_reason = 'Rejected by Regional Officer: ' . $validated['notes'];
            $claim->updated_by = auth()->id();
            $claim->save();

            // Add history record
            $claim->addHistory('ro_rejected', 'Claim rejected by Regional Officer: ' . $validated['notes'], auth()->id());

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Claim rejected by Regional Officer successfully.']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Error rejecting claim: ' . $e->getMessage()]);
        }
    }


    /**
     * Show bulk upload form.
     */
    public function bulkUpload()
    {
        return view('claims.bulk-upload');
    }

    /**
     * Process bulk upload of claims.
     */
    public function processBulkUpload(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv|max:10240', // Max 10MB
        ]);

        try {
            $import = new ClaimsImport();
            Excel::import($import, $request->file('file'));
            
            $results = $import->getResults();
            
            return response()->json([
                'success' => true,
                'message' => "Bulk upload completed. {$results['success']} claims imported successfully, {$results['failed']} failed.",
                'results' => $results
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error processing file: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Download claims template.
     */
    public function downloadTemplate()
    {
        $templatePath = storage_path('app/templates/claims_template.xlsx');
        
        if (!file_exists($templatePath)) {
            // Create template if it doesn't exist
            $this->createClaimsTemplate();
        }
        
        return response()->download($templatePath, 'claims_upload_template.xlsx');
    }

    /**
     * Download a specific claim as PDF.
     */
    public function download($id)
    {
        $claim = Claim::findOrFail($id);
        
        // For now, redirect to print view which can be saved as PDF
        // In a real implementation, you would generate a PDF using DomPDF or similar
        return redirect()->route('claims.print', $id);
    }

    /**
     * Create claims Excel template.
     */
    private function createClaimsTemplate()
    {
        $templatePath = storage_path('app/templates');
        if (!is_dir($templatePath)) {
            mkdir($templatePath, 0755, true);
        }

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        
        // Set headers
        $headers = [
            'A1' => 'beneficiary_name',
            'B1' => 'boschma_id', 
            'C1' => 'nin',
            'D1' => 'phone_number',
            'E1' => 'claim_type',
            'F1' => 'healthcare_provider',
            'G1' => 'provider_type',
            'H1' => 'service_date',
            'I1' => 'claim_amount',
            'J1' => 'diagnosis',
            'K1' => 'treatment_description',
            'L1' => 'additional_notes'
        ];

        foreach ($headers as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }

        // Add sample data
        $sampleData = [
            'A2' => 'John Doe',
            'B2' => 'BOS001234',
            'C2' => '12345678901',
            'D2' => '08012345678',
            'E2' => 'medical',
            'F2' => 'General Hospital',
            'G2' => 'hospital',
            'H2' => '2024-12-15',
            'I2' => '15000.00',
            'J2' => 'Malaria',
            'K2' => 'Treatment and medication',
            'L2' => 'Patient admitted for 3 days'
        ];

        foreach ($sampleData as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }

        // Add validation notes
        $sheet->setCellValue('A14', 'IMPORTANT NOTES:');
        $sheet->setCellValue('A15', '- claim_type: medical, pharmacy, hospitalization, diagnostic, emergency');
        $sheet->setCellValue('A16', '- provider_type: hospital, clinic, pharmacy, laboratory, diagnostic_center');
        $sheet->setCellValue('A17', '- service_date: YYYY-MM-DD format');
        $sheet->setCellValue('A18', '- claim_amount: numeric value (e.g., 15000.00)');
        $sheet->setCellValue('A19', '- nin: 11 digits if provided');
        $sheet->setCellValue('A20', '- beneficiary_name, boschma_id, claim_type, healthcare_provider, provider_type, service_date, claim_amount are REQUIRED');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($templatePath . '/claims_template.xlsx');
    }

    /**
     * Apply program filter consistently to a facility_claims query.
     */
    private function applyFacilityClaimProgramFilter($query, $programId, $tablePrefix = 'facility_claims.')
    {
        if (!$programId) {
            return $query;
        }

        $program = DB::table('programs')->where('id', $programId)->first();
        $pId = $program ? $program->id : $programId;
        $format = $program->format ?? '';

        $query->where(function ($subQ) use ($pId, $format, $tablePrefix) {
            $subQ->whereExists(function ($encSub) use ($pId, $tablePrefix) {
                $encSub->select(DB::raw(1))
                    ->from('encounters')
                    ->whereColumn('encounters.id', $tablePrefix . 'encounter_id')
                    ->where('encounters.program_id', $pId);
            })
            ->orWhereIn($tablePrefix . 'boschma_no', function ($sub) use ($pId) {
                $sub->select('boschma_no')->from('beneficiaries')->where('program_id', $pId);
            });

            if (!empty($format)) {
                $subQ->orWhere($tablePrefix . 'boschma_no', 'like', $format . '%');
            }
            if ($pId == 1) { // Formal Program
                $subQ->orWhere($tablePrefix . 'boschma_no', 'like', 'BFS/%')
                     ->orWhere($tablePrefix . 'boschma_no', 'like', 'FS/%');
            }

            $subQ->orWhere(function ($subEnrollee) use ($pId, $tablePrefix) {
                $subEnrollee->where($tablePrefix . 'enrollee_type', 'beneficiary')
                    ->whereExists(function ($sub) use ($pId, $tablePrefix) {
                        $sub->select(DB::raw(1))
                            ->from('beneficiaries')
                            ->whereColumn('beneficiaries.boschma_no', $tablePrefix . 'enrollee_number')
                            ->where('beneficiaries.program_id', $pId);
                    });
            })
            ->orWhere(function ($subEnrollee) use ($pId, $tablePrefix) {
                $subEnrollee->where($tablePrefix . 'enrollee_type', 'spouse')
                    ->whereExists(function ($sub) use ($pId, $tablePrefix) {
                        $sub->select(DB::raw(1))
                            ->from('spouses')
                            ->join('beneficiaries', 'spouses.beneficiary_id', '=', 'beneficiaries.id')
                            ->whereColumn('spouses.boschma_no', $tablePrefix . 'enrollee_number')
                            ->where('beneficiaries.program_id', $pId);
                    });
            })
            ->orWhere(function ($subEnrollee) use ($pId, $tablePrefix) {
                $subEnrollee->where($tablePrefix . 'enrollee_type', 'child')
                    ->whereExists(function ($sub) use ($pId, $tablePrefix) {
                        $sub->select(DB::raw(1))
                            ->from('children')
                            ->join('beneficiaries', 'children.beneficiary_id', '=', 'beneficiaries.id')
                            ->whereColumn('children.boschma_no', $tablePrefix . 'enrollee_number')
                            ->where('beneficiaries.program_id', $pId);
                    });
            });
        });

        return $query;
    }

    /**
     * Resolve the current user's claim workflow stage ('verifier', 'approver', 'es', 'finance', or 'admin').
     */
    protected function getUserClaimStage($user = null): string
    {
        $user = $user ?: (auth('staff')->user() ?: auth()->user());
        if (!$user) {
            return 'admin';
        }

        if ($user->hasRole('Super Admin') || $user->hasRole('admin')) {
            return 'admin';
        }

        if ($user->hasRole('claim-verifier')) {
            return 'verifier';
        }
        if ($user->hasRole('claim-approver')) {
            return 'approver';
        }
        if ($user->hasRole('claim-es')) {
            return 'es';
        }
        if ($user->hasRole('claim-finance')) {
            return 'finance';
        }

        if ($user->can('claim.verify') && !$user->can('claim.approve') && !$user->can('claim.es-approve') && !$user->can('claim.finance-approve')) {
            return 'verifier';
        }
        if ($user->can('claim.approve') && !$user->can('claim.es-approve') && !$user->can('claim.finance-approve')) {
            return 'approver';
        }
        if ($user->can('claim.es-approve') && !$user->can('claim.finance-approve')) {
            return 'es';
        }
        if ($user->can('claim.finance-approve')) {
            return 'finance';
        }

        return 'admin';
    }

    /**
     * Restrict query to claims visible at the user's stage.
     */
    protected function applyStageVisibilityFilter($query, string $userStage, string $tablePrefix = 'fc.')
    {
        if ($userStage === 'verifier') {
            $query->where($tablePrefix . 'status', '!=', 'draft');
        } elseif ($userStage === 'approver') {
            $query->where(function ($q) use ($tablePrefix) {
                $q->where($tablePrefix . 'verifier_status', 'approved')
                  ->orWhereIn($tablePrefix . 'approver_status', ['approved', 'rejected'])
                  ->orWhereIn($tablePrefix . 'status', ['verified', 'approved', 'es_approved', 'paid']);
            });
        } elseif ($userStage === 'es') {
            $query->where(function ($q) use ($tablePrefix) {
                $q->where($tablePrefix . 'approver_status', 'approved')
                  ->orWhereIn($tablePrefix . 'es_status', ['approved', 'rejected'])
                  ->orWhereIn($tablePrefix . 'status', ['approved', 'es_approved', 'paid']);
            });
        } elseif ($userStage === 'finance') {
            $query->where(function ($q) use ($tablePrefix) {
                $q->where($tablePrefix . 'es_status', 'approved')
                  ->orWhereIn($tablePrefix . 'finance_status', ['paid', 'rejected'])
                  ->orWhereIn($tablePrefix . 'status', ['es_approved', 'paid']);
            });
        }

        return $query;
    }

    /**
     * Build an ORDER BY SQL expression that places claims requiring action at the user's current stage first.
     */
    protected function getStagePendingOrderByRaw(string $userStage, string $tablePrefix = 'fc.'): string
    {
        $tp = $tablePrefix;

        if ($userStage === 'verifier') {
            // Priority 1: Waiting for verifier review (submitted & pending verifier review, not rejected)
            // Priority 2: Rejected by approver (returned back to verifier)
            // Priority 3: Verified claims (already approved at verifier stage)
            // Priority 4: All other claims
            return "CASE 
                WHEN ({$tp}status = 'submitted' AND COALESCE({$tp}verifier_status, 'pending') = 'pending' AND COALESCE({$tp}approver_status, 'pending') != 'rejected' AND COALESCE({$tp}verifier_status, 'pending') != 'rejected') THEN 1
                WHEN ({$tp}approver_status = 'rejected') THEN 2
                WHEN ({$tp}verifier_status = 'approved') THEN 3
                ELSE 4
            END ASC, {$tp}created_at DESC";
        }

        if ($userStage === 'approver') {
            // Priority 1: Waiting for approver review (verified & pending approver review, not rejected)
            // Priority 2: Rejected by ES (returned back to approver)
            // Priority 3: Approved claims (already approved at approver stage)
            // Priority 4: All other claims
            return "CASE 
                WHEN ({$tp}verifier_status = 'approved' AND COALESCE({$tp}approver_status, 'pending') = 'pending' AND COALESCE({$tp}es_status, 'pending') != 'rejected') THEN 1
                WHEN ({$tp}es_status = 'rejected') THEN 2
                WHEN ({$tp}approver_status = 'approved') THEN 3
                ELSE 4
            END ASC, {$tp}created_at DESC";
        }

        if ($userStage === 'es') {
            // Priority 1: Waiting for ES action (approved & pending ES review, not rejected)
            // Priority 2: Rejected by Finance (returned back to ES)
            // Priority 3: ES Approved claims
            // Priority 4: All other claims
            return "CASE 
                WHEN ({$tp}approver_status = 'approved' AND COALESCE({$tp}es_status, 'pending') = 'pending' AND COALESCE({$tp}finance_status, 'pending') != 'rejected') THEN 1
                WHEN ({$tp}finance_status = 'rejected') THEN 2
                WHEN ({$tp}es_status = 'approved') THEN 3
                ELSE 4
            END ASC, {$tp}created_at DESC";
        }

        if ($userStage === 'finance') {
            // Priority 1: Waiting for Finance payment (es_approved & pending finance payment)
            // Priority 2: Rejected by Finance
            // Priority 3: Paid claims
            // Priority 4: All other claims
            return "CASE 
                WHEN ({$tp}es_status = 'approved' AND COALESCE({$tp}finance_status, 'pending') = 'pending') THEN 1
                WHEN ({$tp}finance_status = 'rejected') THEN 2
                WHEN ({$tp}finance_status = 'paid' OR {$tp}status = 'paid') THEN 3
                ELSE 4
            END ASC, COALESCE({$tp}payment_date, {$tp}created_at) DESC";
        }

        // Admin overview:
        // Priority 1: Actionable in pipeline (submitted, verified, approved, es_approved)
        // Priority 2: Paid
        // Priority 3: Rejected / Draft
        return "CASE 
            WHEN ({$tp}status IN ('submitted', 'verified', 'approved', 'es_approved') AND COALESCE({$tp}verifier_status, 'pending') != 'rejected' AND COALESCE({$tp}approver_status, 'pending') != 'rejected' AND COALESCE({$tp}es_status, 'pending') != 'rejected' AND COALESCE({$tp}finance_status, 'pending') != 'rejected') THEN 1
            WHEN ({$tp}status = 'paid' OR {$tp}finance_status = 'paid') THEN 2
            WHEN ({$tp}status = 'rejected' OR {$tp}verifier_status = 'rejected' OR {$tp}approver_status = 'rejected' OR {$tp}es_status = 'rejected' OR {$tp}finance_status = 'rejected') THEN 3
            ELSE 4
        END ASC, {$tp}created_at DESC";
    }

    /**
     * Compute stage-specific statistics for cards on /claims and /claims/facility/{id}.
     */
    protected function computeStageStats(callable $baseQueryFactory, string $userStage, string $tablePrefix = 'fc.'): array
    {
        if ($userStage === 'verifier') {
            $pendingQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'verifier_pending', $tablePrefix, $userStage);
            $approvedQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'verifier_approved', $tablePrefix, $userStage);
            $rejectedByNextQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_approver', $tablePrefix, $userStage);
            $rejectedBySelfQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_verifier', $tablePrefix, $userStage);
        } elseif ($userStage === 'approver') {
            $pendingQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'approver_pending', $tablePrefix, $userStage);
            $approvedQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'approver_approved', $tablePrefix, $userStage);
            $rejectedByNextQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_es', $tablePrefix, $userStage);
            $rejectedBySelfQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_approver', $tablePrefix, $userStage);
        } elseif ($userStage === 'es') {
            $pendingQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'es_pending', $tablePrefix, $userStage);
            $approvedQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'es_stage_approved', $tablePrefix, $userStage);
            $rejectedByNextQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_finance', $tablePrefix, $userStage);
            $rejectedBySelfQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_es', $tablePrefix, $userStage);
        } elseif ($userStage === 'finance') {
            $pendingQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'finance_pending', $tablePrefix, $userStage);
            $approvedQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'finance_paid', $tablePrefix, $userStage);
            $rejectedByNextQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_finance', $tablePrefix, $userStage);
            $rejectedBySelfQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_finance', $tablePrefix, $userStage);
        } else {
            // Admin overview
            $pendingQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'verifier_pending', $tablePrefix, $userStage);
            $approvedQ = fn() => $baseQueryFactory()->whereIn($tablePrefix . 'status', ['approved', 'es_approved', 'paid']);
            $rejectedByNextQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected', $tablePrefix, $userStage);
            $rejectedBySelfQ = fn() => $this->applyFacilityClaimStatusFilter($baseQueryFactory(), 'rejected_by_verifier', $tablePrefix, $userStage);
        }

        return [
            'stage_pending' => $pendingQ()->count(),
            'stage_pending_value' => $pendingQ()->sum($tablePrefix . 'total_amount') ?: 0,
            'stage_approved' => $approvedQ()->count(),
            'stage_approved_value' => $approvedQ()->sum($tablePrefix . 'total_amount') ?: 0,
            'stage_rejected' => $rejectedByNextQ()->count(),
            'stage_rejected_value' => $rejectedByNextQ()->sum($tablePrefix . 'total_amount') ?: 0,
            'stage_rejected_self' => $rejectedBySelfQ()->count(),
            'stage_rejected_self_value' => $rejectedBySelfQ()->sum($tablePrefix . 'total_amount') ?: 0,
        ];
    }

    /**
     * Apply status filter consistently to a facility_claims query, accounting for stage rejections and stage-sticky approvals.
     */
    private function applyFacilityClaimStatusFilter($query, $status, $tablePrefix = 'facility_claims.', $userStage = 'admin')
    {
        if (!$status) {
            return $query;
        }

        $notRejected = function ($q) use ($tablePrefix) {
            $q->where($tablePrefix . 'status', '!=', 'rejected')
              ->where(function ($sub) use ($tablePrefix) {
                  $sub->whereNull($tablePrefix . 'verifier_status')->orWhere($tablePrefix . 'verifier_status', '!=', 'rejected');
              })
              ->where(function ($sub) use ($tablePrefix) {
                  $sub->whereNull($tablePrefix . 'approver_status')->orWhere($tablePrefix . 'approver_status', '!=', 'rejected');
              })
              ->where(function ($sub) use ($tablePrefix) {
                  $sub->whereNull($tablePrefix . 'es_status')->orWhere($tablePrefix . 'es_status', '!=', 'rejected');
              })
              ->where(function ($sub) use ($tablePrefix) {
                  $sub->whereNull($tablePrefix . 'finance_status')->orWhere($tablePrefix . 'finance_status', '!=', 'rejected');
              });
        };

        // Stage-specific status filters
        if (in_array($status, ['verifier_pending', 'ro_pending'], true) || ($status === 'submitted' && $userStage === 'verifier')) {
            $query->where($tablePrefix . 'status', 'submitted')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'verifier_status')
                        ->orWhere($tablePrefix . 'verifier_status', 'pending');
                  })
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'approver_status')
                        ->orWhere($tablePrefix . 'approver_status', '!=', 'rejected');
                  });
        } elseif ($status === 'verifier_approved' || ($status === 'verified' && $userStage === 'verifier')) {
            // Remains verified for claim-verifier even when subsequent stages advance status
            $query->where($tablePrefix . 'verifier_status', 'approved')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'approver_status')
                        ->orWhere($tablePrefix . 'approver_status', '!=', 'rejected');
                  });
        } elseif (in_array($status, ['verifier_rejected', 'rejected_by_approver'], true)) {
            $query->where($tablePrefix . 'approver_status', 'rejected');
        } elseif ($status === 'rejected_by_verifier') {
            $query->where($tablePrefix . 'verifier_status', 'rejected');
        } elseif (in_array($status, ['approver_pending', 'e5_pending'], true) || ($status === 'verified' && $userStage === 'approver')) {
            $query->where($tablePrefix . 'verifier_status', 'approved')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'approver_status')
                        ->orWhere($tablePrefix . 'approver_status', 'pending');
                  })
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'es_status')
                        ->orWhere($tablePrefix . 'es_status', '!=', 'rejected');
                  });
        } elseif ($status === 'approver_approved' || ($status === 'approved' && $userStage === 'approver')) {
            // Remains approved for claim-approver even when subsequent stages advance status
            $query->where($tablePrefix . 'approver_status', 'approved')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'es_status')
                        ->orWhere($tablePrefix . 'es_status', '!=', 'rejected');
                  });
        } elseif (in_array($status, ['approver_rejected', 'rejected_by_es'], true)) {
            $query->where($tablePrefix . 'es_status', 'rejected');
        } elseif ($status === 'es_pending' || ($status === 'approved' && $userStage === 'es')) {
            $query->where($tablePrefix . 'approver_status', 'approved')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'es_status')
                        ->orWhere($tablePrefix . 'es_status', 'pending');
                  })
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'finance_status')
                        ->orWhere($tablePrefix . 'finance_status', '!=', 'rejected');
                  });
        } elseif ($status === 'es_stage_approved' || ($status === 'es_approved' && $userStage === 'es')) {
            // Remains ES approved for claim-es even when finance pays it
            $query->where($tablePrefix . 'es_status', 'approved')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'finance_status')
                        ->orWhere($tablePrefix . 'finance_status', '!=', 'rejected');
                  });
        } elseif (in_array($status, ['es_rejected', 'rejected_by_finance', 'finance_rejected'], true)) {
            $query->where($tablePrefix . 'finance_status', 'rejected');
        } elseif ($status === 'finance_pending' || ($status === 'es_approved' && $userStage === 'finance')) {
            $query->where($tablePrefix . 'es_status', 'approved')
                  ->where(function ($q) use ($tablePrefix) {
                      $q->whereNull($tablePrefix . 'finance_status')
                        ->orWhere($tablePrefix . 'finance_status', 'pending');
                  });
        } elseif (in_array($status, ['finance_paid', 'paid'], true)) {
            $query->where(function ($q) use ($tablePrefix) {
                $q->where($tablePrefix . 'finance_status', 'paid')
                  ->orWhere($tablePrefix . 'status', 'paid');
            });
        } elseif ($status === 'rejected') {
            if ($userStage === 'verifier') {
                $query->where(function ($q) use ($tablePrefix) {
                    $q->where($tablePrefix . 'approver_status', 'rejected')
                      ->orWhere($tablePrefix . 'verifier_status', 'rejected');
                });
            } elseif ($userStage === 'approver') {
                $query->where(function ($q) use ($tablePrefix) {
                    $q->where($tablePrefix . 'es_status', 'rejected')
                      ->orWhere($tablePrefix . 'approver_status', 'rejected');
                });
            } elseif ($userStage === 'es') {
                $query->where(function ($q) use ($tablePrefix) {
                    $q->where($tablePrefix . 'finance_status', 'rejected')
                      ->orWhere($tablePrefix . 'es_status', 'rejected');
                });
            } elseif ($userStage === 'finance') {
                $query->where($tablePrefix . 'finance_status', 'rejected');
            } else {
                $query->where(function ($q) use ($tablePrefix) {
                    $q->where($tablePrefix . 'status', 'rejected')
                      ->orWhere($tablePrefix . 'verifier_status', 'rejected')
                      ->orWhere($tablePrefix . 'approver_status', 'rejected')
                      ->orWhere($tablePrefix . 'es_status', 'rejected')
                      ->orWhere($tablePrefix . 'finance_status', 'rejected');
                });
            }
        } elseif ($status === 'pending') {
            $query->whereIn($tablePrefix . 'status', ['draft', 'submitted']);
            $notRejected($query);
        } elseif ($status === 'approved_all') {
            $query->whereIn($tablePrefix . 'status', ['approved', 'es_approved']);
            $notRejected($query);
        } else {
            $query->where($tablePrefix . 'status', $status);
            $notRejected($query);
        }

        return $query;
    }

    /**
     * Ensure facility_claims.total_amount always equals consultation_amount + pharmacy_amount + laboratory_amount + services_amount.
     */
    protected function syncFacilityClaimTotalsColumn(): void
    {
        DB::table('facility_claims')
            ->whereNull('deleted_at')
            ->whereRaw('ABS((COALESCE(consultation_amount, 0) + COALESCE(pharmacy_amount, 0) + COALESCE(laboratory_amount, 0) + COALESCE(services_amount, 0)) - COALESCE(total_amount, 0)) > 0.005')
            ->update([
                'total_amount' => DB::raw('ROUND(COALESCE(consultation_amount, 0) + COALESCE(pharmacy_amount, 0) + COALESCE(laboratory_amount, 0) + COALESCE(services_amount, 0), 2)'),
            ]);
    }

    /**
     * Display claims analytics dashboard.
     */
    public function analytics(Request $request)
    {
        $this->syncFacilityClaimTotalsColumn();

        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $statusFilter = $request->input('status', null);
        $programId = $request->input('program_id');

        // programs list for filter
        $programs = \App\Models\Program::orderBy('name')->get();

        // Base query for facility_claims (joined with facilities for consistent counts across cards, tables, and charts)
        $baseQuery = DB::table('facility_claims')
            ->join('facilities as f', 'facility_claims.facility_id', '=', 'f.id')
            ->whereNull('facility_claims.deleted_at');
        
        if ($dateFrom) {
            $baseQuery->whereDate('facility_claims.service_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $baseQuery->whereDate('facility_claims.service_date', '<=', $dateTo);
        }
        if ($statusFilter) {
            $this->applyFacilityClaimStatusFilter($baseQuery, $statusFilter, 'facility_claims.');
        }
        if ($programId) {
            $this->applyFacilityClaimProgramFilter($baseQuery, $programId, 'facility_claims.');
        }

        // Overall statistics (respecting date and program filters)
        $allClaimsQuery = DB::table('facility_claims')
            ->join('facilities as f', 'facility_claims.facility_id', '=', 'f.id')
            ->whereNull('facility_claims.deleted_at');
        if ($dateFrom) $allClaimsQuery->whereDate('facility_claims.service_date', '>=', $dateFrom);
        if ($dateTo) $allClaimsQuery->whereDate('facility_claims.service_date', '<=', $dateTo);
        if ($programId) $this->applyFacilityClaimProgramFilter($allClaimsQuery, $programId, 'facility_claims.');

        $componentSumExpr = 'COALESCE(facility_claims.consultation_amount, 0) + COALESCE(facility_claims.pharmacy_amount, 0) + COALESCE(facility_claims.laboratory_amount, 0) + COALESCE(facility_claims.services_amount, 0)';

        $overallStats = [
            'total_claims' => (clone $allClaimsQuery)->count(),
            'pending' => $this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'pending', 'facility_claims.')->count(),
            'verified' => $this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'verified', 'facility_claims.')->count(),
            'approved' => $this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'approved_all', 'facility_claims.')->count(),
            'paid' => $this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'paid', 'facility_claims.')->count(),
            'rejected' => $this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'rejected', 'facility_claims.')->count(),
            'total_amount' => (float)((clone $allClaimsQuery)->selectRaw("COALESCE(SUM({$componentSumExpr}), 0) as agg_total")->value('agg_total') ?? 0),
            'paid_amount' => (float)($this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'paid', 'facility_claims.')->selectRaw("COALESCE(SUM({$componentSumExpr}), 0) as agg_total")->value('agg_total') ?? 0),
            'rejected_amount' => (float)($this->applyFacilityClaimStatusFilter(clone $allClaimsQuery, 'rejected', 'facility_claims.')->selectRaw("COALESCE(SUM({$componentSumExpr}), 0) as agg_total")->value('agg_total') ?? 0),
        ];

        // Claims per facility with amount breakdown
        $facilityBreakdown = (clone $baseQuery)
            ->select(
                'f.id as facility_id',
                DB::raw("CONCAT(f.name, ' - ', COALESCE(f.type, 'Type not set')) as facility_name"),
                DB::raw('COUNT(*) as claim_count'),
                DB::raw('SUM(COALESCE(facility_claims.consultation_amount, 0)) as admin_charges'),
                DB::raw('SUM(COALESCE(facility_claims.pharmacy_amount, 0)) as pharmacy'),
                DB::raw('SUM(COALESCE(facility_claims.laboratory_amount, 0)) as laboratory'),
                DB::raw('SUM(COALESCE(facility_claims.services_amount, 0)) as services'),
                DB::raw("SUM({$componentSumExpr}) as total_amount")
            )
            ->groupBy('f.id', 'f.name', 'f.type')
            ->orderBy('total_amount', 'desc')
            ->get();

        // Grand totals for the breakdown
        $grandTotals = [
            'claim_count' => $facilityBreakdown->sum('claim_count'),
            'admin_charges' => $facilityBreakdown->sum('admin_charges'),
            'pharmacy' => $facilityBreakdown->sum('pharmacy'),
            'laboratory' => $facilityBreakdown->sum('laboratory'),
            'services' => $facilityBreakdown->sum('services'),
            'total_amount' => $facilityBreakdown->sum('total_amount'),
        ];

        // Monthly trends from facility_claims
        $monthlyTrends = (clone $baseQuery)
            ->select(
                DB::raw('DATE_FORMAT(facility_claims.service_date, "%Y-%m") as month'),
                DB::raw('COUNT(*) as claim_count'),
                DB::raw('SUM(COALESCE(facility_claims.consultation_amount, 0)) as admin_charges'),
                DB::raw('SUM(COALESCE(facility_claims.pharmacy_amount, 0)) as pharmacy'),
                DB::raw('SUM(COALESCE(facility_claims.laboratory_amount, 0)) as laboratory'),
                DB::raw('SUM(COALESCE(facility_claims.services_amount, 0)) as services'),
                DB::raw("SUM({$componentSumExpr}) as total_amount")
            )
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        // Claims by type
        $claimsByType = (clone $baseQuery)
            ->select(
                'facility_claims.claim_type',
                DB::raw('COUNT(*) as claim_count'),
                DB::raw("SUM({$componentSumExpr}) as total_amount")
            )
            ->groupBy('facility_claims.claim_type')
            ->orderBy('claim_count', 'desc')
            ->get();

        // include programs and selected program
        return view('claims.analytics', compact(
            'overallStats', 'facilityBreakdown', 'grandTotals',
            'monthlyTrends', 'claimsByType',
            'dateFrom', 'dateTo', 'statusFilter', 'programs', 'programId'
        ));
    }

    /**
     * Printable facility report — monthly cumulative
     */
    public function facilityReport(Request $request)
    {
        $this->syncFacilityClaimTotalsColumn();

        $facilityId = $request->input('facility_id');
        $programId = $request->input('program_id');
        $statusFilter = $request->input('status');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $format = $request->input('format', 'html'); // html, pdf

        $query = DB::table('facility_claims')
            ->join('facilities as f', 'facility_claims.facility_id', '=', 'f.id')
            ->whereNull('facility_claims.deleted_at');

        if ($facilityId) {
            $query->where('facility_claims.facility_id', $facilityId);
        }
        if ($programId) {
            $this->applyFacilityClaimProgramFilter($query, $programId, 'facility_claims.');
        }
        if ($statusFilter) {
            $this->applyFacilityClaimStatusFilter($query, $statusFilter, 'facility_claims.');
        }
        if ($dateFrom) {
            $query->whereDate('facility_claims.service_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('facility_claims.service_date', '<=', $dateTo);
        }

        // If no date bounds were passed, derive actual period bounds from matching claims for the report header
        if (!$dateFrom || !$dateTo) {
            $dateBounds = (clone $query)->selectRaw('MIN(facility_claims.service_date) as min_date, MAX(facility_claims.service_date) as max_date')->first();
            if (!$dateFrom) {
                $dateFrom = $dateBounds->min_date ?? now()->subMonths(3)->format('Y-m-d');
            }
            if (!$dateTo) {
                $dateTo = $dateBounds->max_date ?? now()->format('Y-m-d');
            }
        }

        $componentSumExpr = 'COALESCE(facility_claims.consultation_amount, 0) + COALESCE(facility_claims.pharmacy_amount, 0) + COALESCE(facility_claims.laboratory_amount, 0) + COALESCE(facility_claims.services_amount, 0)';

        $monthly = (clone $query)
            ->select(
                DB::raw('DATE_FORMAT(facility_claims.service_date, "%Y-%m") as month'),
                DB::raw('COUNT(*) as claim_count'),
                DB::raw('SUM(COALESCE(facility_claims.consultation_amount, 0)) as admin_charges'),
                DB::raw('SUM(COALESCE(facility_claims.pharmacy_amount, 0)) as pharmacy'),
                DB::raw('SUM(COALESCE(facility_claims.laboratory_amount, 0)) as laboratory'),
                DB::raw('SUM(COALESCE(facility_claims.services_amount, 0)) as services'),
                DB::raw("SUM({$componentSumExpr}) as total_amount")
            )
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $facility = null;
        if ($facilityId) {
            $facility = Facility::find($facilityId);
        }

        if ($format === 'pdf') {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('claims.facility-report-pdf', compact('monthly', 'facility', 'dateFrom', 'dateTo'));
            $filename = ($facility ? \Illuminate\Support\Str::slug($facility->name) : 'report') . '_' . now()->format('Y-m-d_His') . '.pdf';
            return $pdf->download($filename);
        }

        return view('claims.facility-report', compact('monthly', 'facility', 'dateFrom', 'dateTo'));
    }

    /**
     * Generate claims report.
     */
    public function generateReport(Request $request)
    {
        $reportType = $request->input('report_type', 'summary');
        $dateRange = $request->input('date_range', '30');
        $format = $request->input('format', 'excel');

        $startDate = now()->subDays($dateRange)->startOfDay();
        $endDate = now()->endOfDay();

        if ($reportType === 'detailed') {
            $claims = Claim::with(['creator', 'roReviewer', 'e5Reviewer'])
                           ->whereBetween('created_at', [$startDate, $endDate])
                           ->orderBy('created_at', 'desc')
                           ->get();
        } else {
            $claims = Claim::whereBetween('created_at', [$startDate, $endDate])
                           ->orderBy('created_at', 'desc')
                           ->get();
        }

        if ($format === 'excel') {
            return $this->exportReportToExcel($claims, $reportType, $startDate, $endDate);
        } elseif ($format === 'pdf') {
            return $this->exportReportToPDF($claims, $reportType, $startDate, $endDate);
        } else {
            return $this->exportReportToCSV($claims, $reportType, $startDate, $endDate);
        }
    }

    /**
     * Export report to Excel.
     */
    private function exportReportToExcel($claims, $reportType, $startDate, $endDate)
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set headers
        if ($reportType === 'detailed') {
            $headers = [
                'A1' => 'Authorization Code',
                'B1' => 'Beneficiary Name',
                'C1' => 'BOSCHMA ID',
                'D1' => 'NIN',
                'E1' => 'Phone Number',
                'F1' => 'Claim Type',
                'G1' => 'Healthcare Provider',
                'H1' => 'Provider Type',
                'I1' => 'Service Date',
                'J1' => 'Claim Amount',
                'K1' => 'Status',
                'L1' => 'RO Status',
                'M1' => 'E5 Status',
                'N1' => 'Created By',
                'O1' => 'Created At'
            ];
        } else {
            $headers = [
                'A1' => 'Authorization Code',
                'B1' => 'Beneficiary Name',
                'C1' => 'BOSCHMA ID',
                'D1' => 'Claim Type',
                'E1' => 'Healthcare Provider',
                'F1' => 'Service Date',
                'G1' => 'Claim Amount',
                'H1' => 'Status'
            ];
        }

        foreach ($headers as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }

        // Add data
        $row = 2;
        foreach ($claims as $claim) {
            if ($reportType === 'detailed') {
                $sheet->setCellValue('A' . $row, $claim->authorization_code);
                $sheet->setCellValue('B' . $row, $claim->beneficiary_name);
                $sheet->setCellValue('C' . $row, $claim->boschma_id);
                $sheet->setCellValue('D' . $row, $claim->nin);
                $sheet->setCellValue('E' . $row, $claim->phone_number);
                $sheet->setCellValue('F' . $row, $claim->claim_type);
                $sheet->setCellValue('G' . $row, $claim->healthcare_provider);
                $sheet->setCellValue('H' . $row, $claim->provider_type);
                $sheet->setCellValue('I' . $row, $claim->service_date->format('Y-m-d'));
                $sheet->setCellValue('J' . $row, $claim->claim_amount);
                $sheet->setCellValue('K' . $row, $claim->status);
                $sheet->setCellValue('L' . $row, $claim->ro_status ?: 'Pending');
                $sheet->setCellValue('M' . $row, $claim->e5_status ?: 'Pending');
                $sheet->setCellValue('N' . $row, $claim->creator ? $claim->creator->fullname : 'N/A');
                $sheet->setCellValue('O' . $row, $claim->created_at->format('Y-m-d H:i:s'));
            } else {
                $sheet->setCellValue('A' . $row, $claim->authorization_code);
                $sheet->setCellValue('B' . $row, $claim->beneficiary_name);
                $sheet->setCellValue('C' . $row, $claim->boschma_id);
                $sheet->setCellValue('D' . $row, $claim->claim_type);
                $sheet->setCellValue('E' . $row, $claim->healthcare_provider);
                $sheet->setCellValue('F' . $row, $claim->service_date->format('Y-m-d'));
                $sheet->setCellValue('G' . $row, $claim->claim_amount);
                $sheet->setCellValue('H' . $row, $claim->status);
            }
            $row++;
        }

        // Auto-size columns
        foreach (range('A', $reportType === 'detailed' ? 'O' : 'H') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $filename = 'claims_report_' . $startDate->format('Y-m-d') . '_to_' . $endDate->format('Y-m-d') . '.xlsx';
        
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        
        return response()->streamDownload(function() use ($writer) {
            $writer->save('php://output');
        }, $filename);
    }

    /**
     * Export report to CSV.
     */
    private function exportReportToCSV($claims, $reportType, $startDate, $endDate)
    {
        $filename = 'claims_report_' . $startDate->format('Y-m-d') . '_to_' . $endDate->format('Y-m-d') . '.csv';
        
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function() use ($claims, $reportType) {
            $file = fopen('php://output', 'w');
            
            // Add BOM for UTF-8
            fwrite($file, "\xEF\xBB\xBF");
            
            // Add headers
            if ($reportType === 'detailed') {
                fputcsv($file, [
                    'Authorization Code', 'Beneficiary Name', 'BOSCHMA ID', 'NIN',
                    'Phone Number', 'Claim Type', 'Healthcare Provider', 'Provider Type',
                    'Service Date', 'Claim Amount', 'Status', 'RO Status', 'E5 Status',
                    'Created By', 'Created At'
                ]);
            } else {
                fputcsv($file, [
                    'Authorization Code', 'Beneficiary Name', 'BOSCHMA ID',
                    'Claim Type', 'Healthcare Provider', 'Service Date', 'Claim Amount', 'Status'
                ]);
            }
            
            // Add data
            foreach ($claims as $claim) {
                if ($reportType === 'detailed') {
                    fputcsv($file, [
                        $claim->authorization_code,
                        $claim->beneficiary_name,
                        $claim->boschma_id,
                        $claim->nin,
                        $claim->phone_number,
                        $claim->claim_type,
                        $claim->healthcare_provider,
                        $claim->provider_type,
                        $claim->service_date->format('Y-m-d'),
                        $claim->claim_amount,
                        $claim->status,
                        $claim->ro_status ?: 'Pending',
                        $claim->e5_status ?: 'Pending',
                        $claim->creator ? $claim->creator->fullname : 'N/A',
                        $claim->created_at->format('Y-m-d H:i:s')
                    ]);
                } else {
                    fputcsv($file, [
                        $claim->authorization_code,
                        $claim->beneficiary_name,
                        $claim->boschma_id,
                        $claim->claim_type,
                        $claim->healthcare_provider,
                        $claim->service_date->format('Y-m-d'),
                        $claim->claim_amount,
                        $claim->status
                    ]);
                }
            }
            
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export report to PDF.
     */
    private function exportReportToPDF($claims, $reportType, $startDate, $endDate)
    {
        // For now, redirect to Excel export as PDF would require additional dependencies
        // In a real implementation, you would use a PDF library like DomPDF or TCPDF
        return $this->exportReportToExcel($claims, $reportType, $startDate, $endDate);
    }

    /**
     * Display claim audit trail.
     */
    public function auditTrail($id)
    {
        $claim = Claim::with(['creator', 'updater', 'roReviewer', 'e5Reviewer', 'approver', 'rejecter', 'paidBy'])
                     ->findOrFail($id);

        $histories = ClaimHistory::with('user')
                                 ->where('claim_id', $id)
                                 ->orderBy('created_at', 'desc')
                                 ->get();

        $notes = ClaimNote::with('user')
                          ->where('claim_id', $id)
                          ->orderBy('created_at', 'desc')
                          ->get();

        return view('claims.audit-trail', compact('claim', 'histories', 'notes'));
    }

    /**
     * Add audit note to claim.
     */
    public function addAuditNote(Request $request, $id)
    {
        $request->validate([
            'note' => 'required|string|max:1000'
        ]);

        $claim = Claim::findOrFail($id);

        $note = ClaimNote::create([
            'claim_id' => $claim->id,
            'user_id' => auth()->id(),
            'note' => $request->note,
            'type' => 'audit'
        ]);

        // Add history record
        $claim->addHistory('audit_note_added', 'Audit note added: ' . $request->note, auth()->id());

        return response()->json([
            'success' => true,
            'message' => 'Audit note added successfully',
            'note' => [
                'id' => $note->id,
                'note' => $note->note,
                'created_at' => $note->created_at->format('M d, Y H:i'),
                'user' => auth()->user()->fullname
            ]
        ]);
    }

    /**
     * Get comprehensive audit report.
     */
    /**
     * Helper to retrieve aggregated audit report metrics, reviewer performance stats, and logs.
     */
    private function getAuditReportData(Request $request)
    {
        $dateRange = $request->input('date_range', '365');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $reviewerId = $request->input('reviewer_id');
        $programId = $request->input('program_id');

        if ($dateFrom && $dateTo) {
            $startDate = \Carbon\Carbon::parse($dateFrom)->startOfDay();
            $endDate = \Carbon\Carbon::parse($dateTo)->endOfDay();
        } else {
            if ($dateRange === 'all') {
                $startDate = \Carbon\Carbon::create(2020, 1, 1)->startOfDay();
                $endDate = now()->endOfDay();
            } else {
                $days = is_numeric($dateRange) ? (int)$dateRange : 365;
                $startDate = now()->subDays($days)->startOfDay();
                $endDate = now()->endOfDay();
            }
        }

        // Program Filter Setup
        $programs = \DB::table('programs')->where('status', 1)->get();
        if ($programs->isEmpty()) {
            $programs = \App\Models\Program::orderBy('name')->get();
        }

        $selectedProgram = null;
        if ($programId) {
            $selectedProgram = \DB::table('programs')->where('id', $programId)->first();
        }

        $applyProgramFilter = function ($q) use ($selectedProgram) {
            if (!$selectedProgram) {
                return;
            }
            $pId = $selectedProgram->id;
            $format = $selectedProgram->format;

            $q->where(function($subQ) use ($pId, $format) {
                $subQ->whereIn('facility_claims.boschma_no', function($sub) use ($pId) {
                    $sub->select('boschma_no')->from('beneficiaries')->where('program_id', $pId);
                });
                if (!empty($format)) {
                    $subQ->orWhere('facility_claims.boschma_no', 'like', $format . '%');
                }
                if ($pId == 1) { // Formal Program
                    $subQ->orWhere('facility_claims.boschma_no', 'like', 'BFS/%')
                         ->orWhere('facility_claims.boschma_no', 'like', 'FS/%');
                }
                $subQ->orWhere(function($subEnrollee) use ($pId) {
                    $subEnrollee->where('facility_claims.enrollee_type', 'beneficiary')
                        ->whereExists(function($sub) use ($pId) {
                            $sub->select(\DB::raw(1))
                                ->from('beneficiaries')
                                ->whereColumn('beneficiaries.boschma_no', 'facility_claims.enrollee_number')
                                ->where('beneficiaries.program_id', $pId);
                        });
                })
                ->orWhere(function($subEnrollee) use ($pId) {
                    $subEnrollee->where('facility_claims.enrollee_type', 'spouse')
                        ->whereExists(function($sub) use ($pId) {
                            $sub->select(\DB::raw(1))
                                ->from('spouses')
                                ->join('beneficiaries', 'spouses.beneficiary_id', '=', 'beneficiaries.id')
                                ->whereColumn('spouses.boschma_no', 'facility_claims.enrollee_number')
                                ->where('beneficiaries.program_id', $pId);
                        });
                })
                ->orWhere(function($subEnrollee) use ($pId) {
                    $subEnrollee->where('facility_claims.enrollee_type', 'child')
                        ->whereExists(function($sub) use ($pId) {
                            $sub->select(\DB::raw(1))
                                ->from('children')
                                ->join('beneficiaries', 'children.beneficiary_id', '=', 'beneficiaries.id')
                                ->whereColumn('children.boschma_no', 'facility_claims.enrollee_number')
                                ->where('beneficiaries.program_id', $pId);
                        });
                });
            });
        };

        // Pre-load staff and users for fast name resolution
        $allStaff = \App\Models\Staff::orderBy('fullname', 'asc')->get();
        $allUsers = \App\Models\User::orderBy('name', 'asc')->get();

        $nameMap = [];
        $emailMap = [];

        foreach ($allStaff as $st) {
            $nameMap[(string)$st->id] = $st->fullname;
            $emailMap[(string)$st->id] = $st->email;
        }
        foreach ($allUsers as $u) {
            if (!isset($nameMap[(string)$u->id])) {
                $nameMap[(string)$u->id] = $u->name;
                $emailMap[(string)$u->id] = $u->email;
            }
        }

        // Retrieve active reviewer IDs from facility_claims
        $baseClaimsQuery = function() use ($startDate, $endDate, $applyProgramFilter) {
            $q = \DB::table('facility_claims')->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($q);
            return $q;
        };

        $verifierIds = $baseClaimsQuery()->whereNotNull('verifier_id')->pluck('verifier_id')->toArray();
        $approverIds = $baseClaimsQuery()->whereNotNull('approver_id')->pluck('approver_id')->toArray();
        $esIds = $baseClaimsQuery()->whereNotNull('es_id')->pluck('es_id')->toArray();
        $financeIds = $baseClaimsQuery()->whereNotNull('finance_id')->pluck('finance_id')->toArray();
        $roUpdatedBy = $baseClaimsQuery()->whereNotNull('ro_updated_by')->pluck('ro_updated_by')->toArray();
        $e5UpdatedBy = $baseClaimsQuery()->whereNotNull('e5_updated_by')->pluck('e5_updated_by')->toArray();
        $paidBy = $baseClaimsQuery()->whereNotNull('paid_by')->pluck('paid_by')->toArray();

        $allActiveUserIds = array_unique(array_filter(array_merge(
            $verifierIds, $approverIds, $esIds, $financeIds, $roUpdatedBy, $e5UpdatedBy, $paidBy
        )));

        $reviewerStats = [];

        foreach ($allActiveUserIds as $uId) {
            $uIdStr = (string)$uId;
            if ($reviewerId && (string)$reviewerId !== $uIdStr) {
                continue;
            }

            $name = $nameMap[$uIdStr] ?? "Reviewer ({$uIdStr})";
            $email = $emailMap[$uIdStr] ?? 'N/A';

            // Counts for each workflow step
            $verifiedQuery = \DB::table('facility_claims')
                ->where('verifier_id', $uIdStr)
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($verifiedQuery);
            $verifiedCount = $verifiedQuery->count();

            $approvedQuery = \DB::table('facility_claims')
                ->where(function($q) use ($uIdStr) {
                    $q->where('approver_id', $uIdStr)->orWhere('ro_updated_by', $uIdStr);
                })
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($approvedQuery);
            $approvedCount = $approvedQuery->count();

            $esApprovedQuery = \DB::table('facility_claims')
                ->where(function($q) use ($uIdStr) {
                    $q->where('es_id', $uIdStr)->orWhere('e5_updated_by', $uIdStr);
                })
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($esApprovedQuery);
            $esApprovedCount = $esApprovedQuery->count();

            $paidQuery = \DB::table('facility_claims')
                ->where(function($q) use ($uIdStr) {
                    $q->where('finance_id', $uIdStr)->orWhere('paid_by', $uIdStr);
                })
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($paidQuery);
            $paidCount = $paidQuery->count();

            $rejectedQuery = \DB::table('facility_claims')
                ->where('status', 'rejected')
                ->where(function($q) use ($uIdStr) {
                    $q->where('verifier_id', $uIdStr)
                      ->orWhere('approver_id', $uIdStr)
                      ->orWhere('es_id', $uIdStr)
                      ->orWhere('finance_id', $uIdStr);
                })
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($rejectedQuery);
            $rejectedCount = $rejectedQuery->count();

            $totalValueQuery = \DB::table('facility_claims')
                ->where(function($q) use ($uIdStr) {
                    $q->where('verifier_id', $uIdStr)
                      ->orWhere('approver_id', $uIdStr)
                      ->orWhere('es_id', $uIdStr)
                      ->orWhere('finance_id', $uIdStr);
                })
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($totalValueQuery);
            $totalValue = $totalValueQuery->sum('total_amount');

            $lastActivityQuery = \DB::table('facility_claims')
                ->where(function($q) use ($uIdStr) {
                    $q->where('verifier_id', $uIdStr)
                      ->orWhere('approver_id', $uIdStr)
                      ->orWhere('es_id', $uIdStr)
                      ->orWhere('finance_id', $uIdStr);
                })
                ->whereBetween('updated_at', [$startDate, $endDate]);
            $applyProgramFilter($lastActivityQuery);
            $lastActivity = $lastActivityQuery->max('updated_at');

            $totalActions = $verifiedCount + $approvedCount + $esApprovedCount + $paidCount + $rejectedCount;

            if ($totalActions > 0 || $totalValue > 0) {
                $reviewerStats[] = [
                    'user_id' => $uIdStr,
                    'name' => $name,
                    'email' => $email,
                    'verified_count' => $verifiedCount,
                    'approved_count' => $approvedCount,
                    'es_approved_count' => $esApprovedCount,
                    'paid_count' => $paidCount,
                    'rejected_count' => $rejectedCount,
                    'total_actions' => $totalActions,
                    'total_value' => (float)$totalValue,
                    'last_activity' => $lastActivity,
                ];
            }
        }

        // Sort descending by total actions
        usort($reviewerStats, function($a, $b) {
            return $b['total_actions'] <=> $a['total_actions'];
        });

        // Itemized Audit Log Query
        $logsQuery = \DB::table('facility_claims')
            ->whereBetween('updated_at', [$startDate, $endDate]);

        if ($reviewerId) {
            $logsQuery->where(function($q) use ($reviewerId) {
                $q->where('verifier_id', $reviewerId)
                  ->orWhere('approver_id', $reviewerId)
                  ->orWhere('es_id', $reviewerId)
                  ->orWhere('finance_id', $reviewerId);
            });
        }

        $applyProgramFilter($logsQuery);

        $totalClaimsProcessed = (clone $logsQuery)->count();
        $totalValueProcessed = (clone $logsQuery)->sum('total_amount');

        return [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'dateRange' => $dateRange,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'reviewerId' => $reviewerId,
            'programId' => $programId,
            'programs' => $programs,
            'reviewerStats' => $reviewerStats,
            'logsQuery' => $logsQuery,
            'nameMap' => $nameMap,
            'allStaff' => $allStaff,
            'totalClaimsProcessed' => $totalClaimsProcessed,
            'totalValueProcessed' => $totalValueProcessed,
            'activeReviewersCount' => count($reviewerStats),
        ];
    }

    public function auditReport(Request $request)
    {
        $data = $this->getAuditReportData($request);
        
        $auditClaims = $data['logsQuery']->orderBy('updated_at', 'desc')->paginate(25)->withQueryString();
        
        return view('claims.audit-report', array_merge($data, [
            'auditClaims' => $auditClaims,
        ]));
    }

    /**
     * Export audit report to Excel (.xlsx) with Reviewer Summary & Detailed Itemized Logs.
     */
    public function exportAuditTrail(Request $request)
    {
        $data = $this->getAuditReportData($request);
        $startDate = $data['startDate'];
        $endDate = $data['endDate'];
        $nameMap = $data['nameMap'];

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();

        // Sheet 1: Reviewer Performance Summary ("Who Did What")
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Reviewer Performance Summary');

        $headers1 = [
            'A1' => 'Reviewer Name',
            'B1' => 'Email Address',
            'C1' => 'Claims Verified',
            'D1' => 'RO Approved',
            'E1' => 'ES Approved',
            'F1' => 'Paid Claims',
            'G1' => 'Rejected Claims',
            'H1' => 'Total Processed Actions',
            'I1' => 'Total Value Processed (NGN)',
            'J1' => 'Last Activity Date'
        ];

        foreach ($headers1 as $cell => $value) {
            $sheet1->setCellValue($cell, $value);
            $sheet1->getStyle($cell)->getFont()->setBold(true);
        }

        $row1 = 2;
        foreach ($data['reviewerStats'] as $stat) {
            $sheet1->setCellValue('A' . $row1, $stat['name']);
            $sheet1->setCellValue('B' . $row1, $stat['email']);
            $sheet1->setCellValue('C' . $row1, $stat['verified_count']);
            $sheet1->setCellValue('D' . $row1, $stat['approved_count']);
            $sheet1->setCellValue('E' . $row1, $stat['es_approved_count']);
            $sheet1->setCellValue('F' . $row1, $stat['paid_count']);
            $sheet1->setCellValue('G' . $row1, $stat['rejected_count']);
            $sheet1->setCellValue('H' . $row1, $stat['total_actions']);
            $sheet1->setCellValue('I' . $row1, number_format($stat['total_value'], 2));
            $sheet1->setCellValue('J' . $row1, $stat['last_activity'] ? \Carbon\Carbon::parse($stat['last_activity'])->format('Y-m-d H:i:s') : 'N/A');
            $row1++;
        }

        foreach (range('A', 'J') as $col) {
            $sheet1->getColumnDimension($col)->setAutoSize(true);
        }

        // Sheet 2: Detailed Itemized Log
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Itemized Audit Log');

        $headers2 = [
            'A1' => 'Date & Time',
            'B1' => 'Claim Number',
            'C1' => 'Enrollee / Patient Name',
            'D1' => 'Healthcare Facility',
            'E1' => 'Claim Status / Action',
            'F1' => 'Reviewer / Action By',
            'G1' => 'Amount (NGN)',
            'H1' => 'Notes / Rejection Comment'
        ];

        foreach ($headers2 as $cell => $value) {
            $sheet2->setCellValue($cell, $value);
            $sheet2->getStyle($cell)->getFont()->setBold(true);
        }

        $claims = $data['logsQuery']->orderBy('updated_at', 'desc')->get();
        $row2 = 2;

        foreach ($claims as $claim) {
            $reviewerName = 'N/A';
            if ($claim->verifier_id && isset($nameMap[$claim->verifier_id])) {
                $reviewerName = $nameMap[$claim->verifier_id];
            } elseif ($claim->approver_id && isset($nameMap[$claim->approver_id])) {
                $reviewerName = $nameMap[$claim->approver_id];
            } elseif ($claim->es_id && isset($nameMap[$claim->es_id])) {
                $reviewerName = $nameMap[$claim->es_id];
            } elseif ($claim->finance_id && isset($nameMap[$claim->finance_id])) {
                $reviewerName = $nameMap[$claim->finance_id];
            }

            $notes = $claim->rejection_reason ?: ($claim->verifier_notes ?: ($claim->approver_notes ?: ($claim->es_notes ?: $claim->finance_notes)));

            $sheet2->setCellValue('A' . $row2, \Carbon\Carbon::parse($claim->updated_at)->format('Y-m-d H:i:s'));
            $sheet2->setCellValue('B' . $row2, $claim->claim_number ?: 'CLM-' . $claim->id);
            $sheet2->setCellValue('C' . $row2, $claim->patient_name ?: 'N/A');
            $sheet2->setCellValue('D' . $row2, $claim->facility_name ?? 'N/A');
            $sheet2->setCellValue('E' . $row2, strtoupper($claim->status));
            $sheet2->setCellValue('F' . $row2, $reviewerName);
            $sheet2->setCellValue('G' . $row2, number_format($claim->total_amount ?? 0, 2));
            $sheet2->setCellValue('H' . $row2, $notes ?: 'N/A');
            $row2++;
        }

        foreach (range('A', 'H') as $col) {
            $sheet2->getColumnDimension($col)->setAutoSize(true);
        }

        $filename = 'claims_audit_report_' . $startDate->format('Y-m-d') . '_to_' . $endDate->format('Y-m-d') . '.xlsx';
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

        return response()->streamDownload(function() use ($writer) {
            $writer->save('php://output');
        }, $filename);
    }

    /**
     * Export audit report to PDF (.pdf) format.
     */
    public function exportAuditPdf(Request $request)
    {
        $data = $this->getAuditReportData($request);
        $claims = $data['logsQuery']->orderBy('updated_at', 'desc')->limit(200)->get();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('claims.audit-report-pdf', array_merge($data, [
            'claims' => $claims,
        ]))->setPaper('a4', 'landscape');

        $filename = 'claims_audit_report_' . $data['startDate']->format('Y-m-d') . '_to_' . $data['endDate']->format('Y-m-d') . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Display notifications center.
     */
    public function notifications()
    {
        $user = auth()->user();
        
        // Get user notifications
        $notifications = $user->notifications()
                              ->orderBy('created_at', 'desc')
                              ->paginate(20);

        // Get unread count
        $unreadCount = $user->unreadNotifications()->count();

        return view('claims.notifications', compact('notifications', 'unreadCount'));
    }

    /**
     * Mark notification as read.
     */
    public function markNotificationRead($id)
    {
        $notification = auth()->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read'
        ]);
    }

    /**
     * Mark all notifications as read.
     */
    public function markAllNotificationsRead()
    {
        auth()->user()->unreadNotifications->markAsRead();

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read'
        ]);
    }

    /**
     * Delete notification.
     */
    public function deleteNotification($id)
    {
        $notification = auth()->user()->notifications()->findOrFail($id);
        $notification->delete();

        return response()->json([
            'success' => true,
            'message' => 'Notification deleted'
        ]);
    }

    /**
     * Get notification count for header.
     */
    public function getNotificationCount()
    {
        $count = auth()->user()->unreadNotifications()->count();
        
        return response()->json([
            'count' => $count
        ]);
    }

    /**
     * Send claim notification to users.
     */
    private function sendClaimNotification($claim, $action, $message, $users = null)
    {
        if ($users === null) {
            // Send to all users with claim.edit permission
            $users = \App\Models\Staff::whereHas('permissions', function($query) {
                $query->where('name', 'claim.edit');
            })->get();
        }

        foreach ($users as $user) {
            $user->notify(new \App\Notifications\ClaimNotification($claim, $action, $message));
        }
    }

    /**
     * Send approval notifications.
     */
    private function sendApprovalNotification($claim, $stage, $status)
    {
        $message = '';
        $action = '';
        
        if ($stage === 'ro') {
            if ($status === 'approved') {
                $action = 'ro_approved';
                $message = "Claim {$claim->authorization_code} has been approved by Regional Officer and is now pending E5 review";
            } else {
                $action = 'ro_rejected';
                $message = "Claim {$claim->authorization_code} has been rejected by Regional Officer";
            }
        } elseif ($stage === 'e5') {
            if ($status === 'approved') {
                $action = 'e5_approved';
                $message = "Claim {$claim->authorization_code} has been approved by E5 Authority";
            } else {
                $action = 'e5_rejected';
                $message = "Claim {$claim->authorization_code} has been rejected by E5 Authority";
            }
        }

        $this->sendClaimNotification($claim, $action, $message);
    }

    /**
     * Send bulk upload notification.
     */
    private function sendBulkUploadNotification($successCount, $failureCount)
    {
        $authUser = auth()->user();
        $message = "Bulk claim upload completed: {$successCount} successful, {$failureCount} failed";
        
        // Send to the user who uploaded
        $authUser->notify(new \App\Notifications\BulkUploadNotification($successCount, $failureCount));
        
        // Send to admin users
        $adminUsers = \App\Models\Staff::whereHas('permissions', function($query) {
            $query->where('name', 'claim.edit');
        })->where('id', '!=', $authUser->id)->get();

        foreach ($adminUsers as $admin) {
            $admin->notify(new \App\Notifications\BulkUploadNotification($successCount, $failureCount));
        }
    }

    /**
     * Display alerts dashboard.
     */
    public function alerts()
    {
        // Get claims that need attention
        $pendingClaims = Claim::where('status', 'pending')->count();
        $roPending = Claim::where('ro_status', '')->where('status', '!=', 'rejected')->count();
        $e5Pending = Claim::where('e5_status', '')->where('ro_status', 'approved')->count();
        
        // Get recent claims needing review
        $recentPending = Claim::where('status', 'pending')
                             ->orderBy('created_at', 'desc')
                             ->limit(10)
                             ->get();

        // Get overdue claims (older than 7 days and still pending)
        $overdueClaims = Claim::where('status', 'pending')
                             ->where('created_at', '<', now()->subDays(7))
                             ->orderBy('created_at', 'asc')
                             ->limit(10)
                             ->get();

        // Get high value claims (over 100,000)
        $highValueClaims = Claim::where('claim_amount', '>', 100000)
                               ->where('status', 'pending')
                               ->orderBy('claim_amount', 'desc')
                               ->limit(10)
                               ->get();

        return view('claims.alerts', compact(
            'pendingClaims', 'roPending', 'e5Pending',
            'recentPending', 'overdueClaims', 'highValueClaims'
        ));
    }

    // Medication Management Methods
    
    public function storeMedication(Request $request, $claimId)
    {
        $request->validate([
            'medication_name' => 'required|string',
            'cost' => 'required|numeric|min:0',
            'frequency' => 'required|integer|min:1',
            'days' => 'required|integer|min:1',
        ]);

        $claim = Claim::findOrFail($claimId);
        
        $medication = $claim->medications()->create([
            'medication_name' => $request->medication_name,
            'cost' => $request->cost,
            'frequency' => $request->frequency,
            'days' => $request->days,
            'claimed_amount' => $request->cost * $request->frequency * $request->days,
        ]);

        // Recalculate claim total
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true, 'medication' => $medication]);
    }

    public function getMedication($claimId, $medicationId)
    {
        $medication = ClaimMedication::where('claim_id', $claimId)
                                    ->where('id', $medicationId)
                                    ->firstOrFail();
        
        return response()->json($medication);
    }

    public function updateMedication(Request $request, $claimId, $medicationId)
    {
        $request->validate([
            'medication_name' => 'required|string',
            'cost' => 'required|numeric|min:0',
            'frequency' => 'required|integer|min:1',
            'days' => 'required|integer|min:1',
        ]);

        $medication = ClaimMedication::where('claim_id', $claimId)
                                     ->where('id', $medicationId)
                                     ->firstOrFail();

        $medication->update([
            'medication_name' => $request->medication_name,
            'cost' => $request->cost,
            'frequency' => $request->frequency,
            'days' => $request->days,
            'claimed_amount' => $request->cost * $request->frequency * $request->days,
        ]);

        // Recalculate claim total
        $claim = Claim::findOrFail($claimId);
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true, 'medication' => $medication]);
    }

    public function deleteMedication($claimId, $medicationId)
    {
        $medication = ClaimMedication::where('claim_id', $claimId)
                                     ->where('id', $medicationId)
                                     ->firstOrFail();
        
        $medication->delete();

        // Recalculate claim total
        $claim = Claim::findOrFail($claimId);
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true]);
    }

    // Laboratory Test Management Methods
    
    public function storeLaboratory(Request $request, $claimId)
    {
        $request->validate([
            'test_name' => 'required|string',
            'cost' => 'required|numeric|min:0',
            'frequency' => 'required|integer|min:1',
        ]);

        $claim = Claim::findOrFail($claimId);
        
        $test = $claim->laboratoryTests()->create([
            'test_name' => $request->test_name,
            'cost' => $request->cost,
            'frequency' => $request->frequency,
            'claimed_amount' => $request->cost * $request->frequency,
        ]);

        // Recalculate claim total
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true, 'test' => $test]);
    }

    public function getLaboratory($claimId, $testId)
    {
        $test = ClaimLaboratoryTest::where('claim_id', $claimId)
                                   ->where('id', $testId)
                                   ->firstOrFail();
        
        return response()->json($test);
    }

    public function updateLaboratory(Request $request, $claimId, $testId)
    {
        $request->validate([
            'test_name' => 'required|string',
            'cost' => 'required|numeric|min:0',
            'frequency' => 'required|integer|min:1',
        ]);

        $test = ClaimLaboratoryTest::where('claim_id', $claimId)
                                   ->where('id', $testId)
                                   ->firstOrFail();

        $test->update([
            'test_name' => $request->test_name,
            'cost' => $request->cost,
            'frequency' => $request->frequency,
            'claimed_amount' => $request->cost * $request->frequency,
        ]);

        // Recalculate claim total
        $claim = Claim::findOrFail($claimId);
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true, 'test' => $test]);
    }

    public function deleteLaboratory($claimId, $testId)
    {
        $test = ClaimLaboratoryTest::where('claim_id', $claimId)
                                   ->where('id', $testId)
                                   ->firstOrFail();
        
        $test->delete();

        // Recalculate claim total
        $claim = Claim::findOrFail($claimId);
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true]);
    }

    // Rendered Service Management Methods
    
    public function storeService(Request $request, $claimId)
    {
        $request->validate([
            'service_name' => 'required|string',
            'cost' => 'required|numeric|min:0',
            'frequency' => 'required|integer|min:1',
        ]);

        $claim = Claim::findOrFail($claimId);
        
        $service = $claim->renderedServices()->create([
            'service_name' => $request->service_name,
            'cost' => $request->cost,
            'frequency' => $request->frequency,
            'claimed_amount' => $request->cost * $request->frequency,
        ]);

        // Recalculate claim total
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true, 'service' => $service]);
    }

    public function getService($claimId, $serviceId)
    {
        $service = ClaimRenderedService::where('claim_id', $claimId)
                                       ->where('id', $serviceId)
                                       ->firstOrFail();
        
        return response()->json($service);
    }

    public function updateService(Request $request, $claimId, $serviceId)
    {
        $request->validate([
            'service_name' => 'required|string',
            'cost' => 'required|numeric|min:0',
            'frequency' => 'required|integer|min:1',
        ]);

        $service = ClaimRenderedService::where('claim_id', $claimId)
                                       ->where('id', $serviceId)
                                       ->firstOrFail();

        $service->update([
            'service_name' => $request->service_name,
            'cost' => $request->cost,
            'frequency' => $request->frequency,
            'claimed_amount' => $request->cost * $request->frequency,
        ]);

        // Recalculate claim total
        $claim = Claim::findOrFail($claimId);
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true, 'service' => $service]);
    }

    public function deleteService($claimId, $serviceId)
    {
        $service = ClaimRenderedService::where('claim_id', $claimId)
                                       ->where('id', $serviceId)
                                       ->firstOrFail();
        
        $service->delete();

        // Recalculate claim total
        $claim = Claim::findOrFail($claimId);
        $claim->recalculateClaimAmount();

        return response()->json(['success' => true]);
    }

    // Document Management Methods
    
    public function uploadDocuments(Request $request, $claimId)
    {
        $request->validate([
            'operation_sheets.*' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:5120',
            'prescription_sheets.*' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:5120',
        ]);

        $claim = Claim::findOrFail($claimId);
        $uploadedDocuments = [];

        // Handle operation sheets
        if ($request->hasFile('operation_sheets')) {
            foreach ($request->file('operation_sheets') as $file) {
                $filename = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $path = $file->storeAs('claim_documents/operation_sheets', $filename, 'public');
                
                $document = $claim->documents()->create([
                    'document_type' => 'operation_sheet',
                    'document_name' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'file_size' => $file->getSize(),
                    'mime_type' => $file->getMimeType(),
                ]);
                
                $uploadedDocuments[] = $document;
            }
        }

        // Handle prescription sheets
        if ($request->hasFile('prescription_sheets')) {
            foreach ($request->file('prescription_sheets') as $file) {
                $filename = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $path = $file->storeAs('claim_documents/prescription_sheets', $filename, 'public');
                
                $document = $claim->documents()->create([
                    'document_type' => 'prescription_sheet',
                    'document_name' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'file_size' => $file->getSize(),
                    'mime_type' => $file->getMimeType(),
                ]);
                
                $uploadedDocuments[] = $document;
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Documents uploaded successfully',
            'documents' => $uploadedDocuments
        ]);
    }

    public function deleteDocument($claimId, $documentId)
    {
        $document = ClaimDocument::where('claim_id', $claimId)
                                 ->where('id', $documentId)
                                 ->firstOrFail();
        
        $document->delete();

        return response()->json(['success' => true]);
    }

    // Master Data Fetching Methods
    
    public function getDrugs(Request $request)
    {
        $search = $request->get('q', '');
        $facilityId = $request->get('facility_id');
        
        $drugs = Drug::when($search, function($query, $search) {
            return $query->where(function($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  ->orWhere('description', 'LIKE', "%{$search}%")
                  ->orWhere('dosage_form', 'LIKE', "%{$search}%");
            });
        })
        ->when($facilityId, function($query, $facilityId) {
            return $query->where(function($q) use ($facilityId) {
                $q->where('facility_id', $facilityId)->orWhere('facility_id', 0)->orWhereNull('facility_id');
            });
        })
        ->select('id', 'name', 'dosage_form', 'strength', 'unit', 'unit_price', 'description')
        ->limit(50)
        ->get()
        ->map(function($drug) {
            return [
                'id' => $drug->id,
                'text' => $drug->name . ' (' . $drug->dosage_form . ' ' . $drug->strength . ')',
                'name' => $drug->name,
                'dosage_form' => $drug->dosage_form,
                'strength' => $drug->strength,
                'unit' => $drug->unit,
                'unit_price' => $drug->unit_price,
                'description' => $drug->description
            ];
        });

        return response()->json(['results' => $drugs]);
    }

    public function getLaboratoryTests(Request $request)
    {
        $search = $request->get('q', '');
        
        $tests = LaboratoryTest::when($search, function($query, $search) {
            return $query->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('description', 'LIKE', "%{$search}%")
                        ->orWhere('sample_type', 'LIKE', "%{$search}%");
        })
        ->select('id', 'name', 'sample_type', 'price', 'description')
        ->limit(50)
        ->get()
        ->map(function($test) {
            return [
                'id' => $test->id,
                'text' => $test->name . ' (' . $test->sample_type . ')',
                'name' => $test->name,
                'sample_type' => $test->sample_type,
                'price' => $test->price,
                'description' => $test->description
            ];
        });

        return response()->json(['results' => $tests]);
    }

    public function getServices(Request $request)
    {
        $search = $request->get('q', '');
        $facilityId = $request->get('facility_id');
        
        $services = \App\Models\ServiceItem::when($search, function($query, $search) {
            return $query->where(function($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  ->orWhere('description', 'LIKE', "%{$search}%")
                  ->orWhere('type', 'LIKE', "%{$search}%");
            });
        })
        ->when($facilityId, function($query, $facilityId) {
            return $query->whereIn('id', function($q) use ($facilityId) {
                $q->select('service_item_id')
                  ->from('facility_services')
                  ->where('facility_id', $facilityId)
                  ->where('is_available', true);
            });
        })
        ->select('id', 'name', 'type', 'price', 'description')
        ->limit(50)
        ->get()
        ->map(function($service) {
            return [
                'id' => $service->id,
                'text' => $service->name . ' (' . $service->type . ')',
                'name' => $service->name,
                'type' => $service->type,
                'price' => $service->price,
                'description' => $service->description
            ];
        });

        return response()->json(['results' => $services]);
    }

    public function searchBeneficiaries(Request $request)
    {
        $search = $request->get('q', '');
        
        // Get all patients and search through their details
        $patients = Patient::when($search, function($query, $search) {
            return $query->search($search);
        })
        ->limit(100)
        ->get();

        $results = [];
        
        foreach ($patients as $patient) {
            $details = null;
            
            // Get details based on enrollee type
            switch ($patient->enrollee_type) {
                case 'beneficiary':
                    $details = Beneficiary::where('boschma_no', $patient->enrollee_number)->first();
                    break;
                case 'spouse':
                    $details = Spouse::where('boschma_no', $patient->enrollee_number)->first();
                    break;
                case 'child':
                    $details = Child::where('boschma_no', $patient->enrollee_number)->first();
                    break;
            }
            
            if ($details) {
                $principalBeneficiary = $details instanceof Beneficiary ? $details : $details->beneficiary;
                if (!$principalBeneficiary || !$principalBeneficiary->isActive()) {
                    continue;
                }
                if ($details instanceof Child && $details->dob && Carbon::parse($details->dob)->age >= 18) {
                    continue;
                }

                // Check if search matches name or NIN
                $fullname = $details->fullname ?? $details->name ?? '';
                $nin = $details->nin ?? '';
                
                if (empty($search) || 
                    stripos($fullname, $search) !== false || 
                    stripos($patient->enrollee_number, $search) !== false || 
                    stripos($nin, $search) !== false) {
                    
                    $results[] = [
                        'id' => $patient->id,
                        'file_number' => $patient->file_number,
                        'enrollee_number' => $patient->enrollee_number,
                        'enrollee_type' => ucfirst($patient->enrollee_type),
                        'fullname' => $fullname,
                        'boschma_no' => $patient->enrollee_number,
                        'nin' => $nin,
                        'gender' => $details->gender ?? '',
                        'date_of_birth' => $details->date_of_birth ?? $details->dob ?? '',
                        'phone_no' => $details->phone_no ?? $details->phone ?? '',
                        'email' => $details->email ?? '',
                    ];
                }
            }
        }

        return response()->json($results);
    }

    /**
     * Show RO review queue
     */
    public function roReview(Request $request)
    {
        // Check permission
        if (!auth()->user()->can('review-claims')) {
            abort(403, 'Unauthorized action.');
        }

        $query = Claim::with(['medications', 'laboratoryTests', 'renderedServices', 'documents'])
            ->where('status', 'submitted')
            ->where(function($q) {
                $q->whereNull('ro_status')
                  ->orWhere('ro_status', '');
            });

        // Filter by facility if provided
        if ($request->has('facility')) {
            $query->where('healthcare_provider', $request->facility);
        }

        // Filter by date range
        if ($request->has('date_from')) {
            $query->whereDate('service_date', '>=', $request->date_from);
        }
        if ($request->has('date_to')) {
            $query->whereDate('service_date', '<=', $request->date_to);
        }

        $claims = $query->orderBy('created_at', 'desc')->paginate(20);

        $stats = [
            'total_pending' => Claim::where('status', 'submitted')->whereNull('ro_status')->count(),
            'total_amount' => Claim::where('status', 'submitted')->whereNull('ro_status')->sum('claim_amount'),
        ];

        return view('claims.ro-review', compact('claims', 'stats'));
    }

    /**
     * Show E5 approval queue
     */
    public function e5Review(Request $request)
    {
        // Check permission
        if (!auth()->user()->can('approve-claims')) {
            abort(403, 'Unauthorized action.');
        }

        $query = Claim::with(['medications', 'laboratoryTests', 'renderedServices', 'documents'])
            ->where('status', 'submitted')
            ->where('ro_status', 'approved')
            ->where(function($q) {
                $q->whereNull('e5_status')
                  ->orWhere('e5_status', '');
            });

        // Filter by facility if provided
        if ($request->has('facility')) {
            $query->where('healthcare_provider', $request->facility);
        }

        // Filter by date range
        if ($request->has('date_from')) {
            $query->whereDate('service_date', '>=', $request->date_from);
        }
        if ($request->has('date_to')) {
            $query->whereDate('service_date', '<=', $request->date_to);
        }

        $claims = $query->orderBy('ro_updated_at', 'desc')->paginate(20);

        $stats = [
            'total_pending' => Claim::where('ro_status', 'approved')->whereNull('e5_status')->count(),
            'total_amount' => Claim::where('ro_status', 'approved')->whereNull('e5_status')->sum('claim_amount'),
        ];

        return view('claims.e5-review', compact('claims', 'stats'));
    }

    /**
     * Process RO review
     */
    public function review(Request $request, $id)
    {
        // Check permission
        if (!auth()->user()->can('review-claims')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        $validated = $request->validate([
            'action' => 'required|in:approve,reject,request_info',
            'notes' => 'nullable|string|max:1000',
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        $claim = Claim::findOrFail($id);

        DB::beginTransaction();
        try {
            if ($validated['action'] === 'approve') {
                $claim->ro_status = 'approved';
                $claim->ro_updated_at = now();
                $claim->ro_updated_by = auth()->id();
                $historyAction = 'RO Approved';
            } elseif ($validated['action'] === 'reject') {
                $claim->ro_status = 'rejected';
                $claim->status = 'rejected';
                $claim->ro_updated_at = now();
                $claim->ro_updated_by = auth()->id();
                $claim->rejection_reason = $validated['rejection_reason'] ?? 'Rejected by Regional Office';
                $historyAction = 'RO Rejected';
            } else {
                $claim->ro_status = 'info_requested';
                $claim->ro_updated_at = now();
                $claim->ro_updated_by = auth()->id();
                $historyAction = 'Additional Information Requested';
            }

            $claim->save();

            // Create history record
            ClaimHistory::create([
                'claim_id' => $claim->id,
                'user_id' => auth()->id(),
                'action' => $historyAction,
                'notes' => $validated['notes'],
                'status_before' => $claim->status,
                'status_after' => $claim->status,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Claim review submitted successfully.',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('RO Review Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while processing the review.',
            ], 500);
        }
    }

    /**
     * Process E5 approval
     */
    public function e5Approve(Request $request, $id)
    {
        // Check permission
        if (!auth()->user()->can('approve-claims')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        $validated = $request->validate([
            'action' => 'required|in:approve,reject,return_to_ro',
            'notes' => 'nullable|string|max:1000',
        ]);

        $claim = Claim::findOrFail($id);

        DB::beginTransaction();
        try {
            if ($validated['action'] === 'approve') {
                $claim->e5_status = 'approved';
                $claim->status = 'approved';
                $claim->e5_updated_at = now();
                $claim->e5_updated_by = auth()->id();
                $claim->approved_by = auth()->id();
                $historyAction = 'E5 Approved';
            } elseif ($validated['action'] === 'reject') {
                $claim->e5_status = 'rejected';
                $claim->status = 'rejected';
                $claim->e5_updated_at = now();
                $claim->e5_updated_by = auth()->id();
                $claim->rejected_by = auth()->id();
                $historyAction = 'E5 Rejected';
            } else {
                $claim->e5_status = 'returned_to_ro';
                $claim->ro_status = '';
                $claim->e5_updated_at = now();
                $claim->e5_updated_by = auth()->id();
                $historyAction = 'Returned to Regional Office';
            }

            $claim->save();

            // Create history record
            ClaimHistory::create([
                'claim_id' => $claim->id,
                'user_id' => auth()->id(),
                'action' => $historyAction,
                'notes' => $validated['notes'],
                'status_before' => 'ro_approved',
                'status_after' => $claim->status,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Claim approval processed successfully.',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('E5 Approval Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while processing the approval.',
            ], 500);
        }
    }

    /**
     * Bulk approve claims
     */
    public function bulkApprove(Request $request)
    {
        // Check permission
        if (!auth()->user()->can('claim.verify') && !auth()->user()->can('claim.approve')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        $validated = $request->validate([
            'claim_ids' => 'required|array',
            'claim_ids.*' => 'exists:claims,id',
        ]);

        DB::beginTransaction();
        try {
            $approvedCount = 0;
            foreach ($validated['claim_ids'] as $claimId) {
                $claim = Claim::find($claimId);
                
                if ($claim && $claim->status === 'submitted' && empty($claim->ro_status)) {
                    $claim->ro_status = 'approved';
                    $claim->ro_updated_at = now();
                    $claim->ro_updated_by = auth()->id();
                    $claim->save();

                    ClaimHistory::create([
                        'claim_id' => $claim->id,
                        'user_id' => auth()->id(),
                        'action' => 'RO Bulk Approved',
                        'status_before' => $claim->status,
                        'status_after' => $claim->status,
                    ]);

                    $approvedCount++;
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'approved_count' => $approvedCount,
                'message' => "$approvedCount claim(s) approved successfully.",
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Bulk Approve Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while processing bulk approval.',
            ], 500);
        }
    }

    /**
     * Show facility claims
     */
    public function facilityShow(Request $request, $facilityId)
    {
        $this->syncFacilityClaimTotalsColumn();

        $facility = Facility::find($facilityId);
        if (!$facility) {
            abort(404, 'Facility not found');
        }

        $user = auth('staff')->user() ?: auth()->user();
        $userStage = $this->getUserClaimStage($user);

        $query = DB::table('facility_claims as fc')
            ->join('facilities as f', 'fc.facility_id', '=', 'f.id')
            ->where('fc.facility_id', $facility->id)
            ->whereNull('fc.deleted_at')
            ->select('fc.*', 'f.name as healthcare_provider');

        // Restrict visibility based on user workflow stage
        $this->applyStageVisibilityFilter($query, $userStage, 'fc.');

        // Search by patient name, claim number, or boschma_no
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('fc.patient_name', 'LIKE', "%{$search}%")
                  ->orWhere('fc.claim_number', 'LIKE', "%{$search}%")
                  ->orWhere('fc.boschma_no', 'LIKE', "%{$search}%")
                  ->orWhere('fc.enrollee_number', 'LIKE', "%{$search}%");
            });
        }

        // Filter by program
        if ($request->filled('program_id')) {
            $this->applyFacilityClaimProgramFilter($query, $request->program_id, 'fc.');
        }

        // Filter by date range
        if ($userStage === 'finance') {
            if ($request->filled('date_from')) {
                if ($request->get('status') === 'finance_pending') {
                    $query->whereDate('fc.created_at', '>=', $request->date_from);
                } else {
                    $query->where(function($q) use ($request) {
                        $q->whereDate('fc.payment_date', '>=', $request->date_from)
                          ->orWhere(function($sub) use ($request) {
                              $sub->whereNull('fc.payment_date')
                                  ->whereDate('fc.finance_updated_at', '>=', $request->date_from);
                          });
                    });
                }
            }
            if ($request->filled('date_to')) {
                if ($request->get('status') === 'finance_pending') {
                    $query->whereDate('fc.created_at', '<=', $request->date_to);
                } else {
                    $query->where(function($q) use ($request) {
                        $q->whereDate('fc.payment_date', '<=', $request->date_to)
                          ->orWhere(function($sub) use ($request) {
                              $sub->whereNull('fc.payment_date')
                                  ->whereDate('fc.finance_updated_at', '<=', $request->date_to);
                          });
                    });
                }
            }
        } else {
            if ($request->filled('date_from')) {
                $query->whereDate('fc.service_date', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $query->whereDate('fc.service_date', '<=', $request->date_to);
            }
        }

        // Base query for stats (respects search, program, date filters & stage visibility)
        $statsBaseQueryFactory = function () use ($query, $request, $userStage) {
            $q = clone $query;
            if ($request->filled('status')) {
                $this->applyFacilityClaimStatusFilter($q, $request->status, 'fc.', $userStage);
            }
            return $q;
        };

        // Filter main listing query by status if requested
        if ($request->filled('status')) {
            $this->applyFacilityClaimStatusFilter($query, $request->status, 'fc.', $userStage);
        }

        $stageMeta = $this->computeStageStats($statsBaseQueryFactory, $userStage, 'fc.');

        $stats = array_merge([
            'total_claims' => $statsBaseQueryFactory()->count(),
            'verifier_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQueryFactory(), 'verifier_pending', 'fc.', $userStage)->count(),
            'approver_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQueryFactory(), 'approver_pending', 'fc.', $userStage)->count(),
            'es_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQueryFactory(), 'es_pending', 'fc.', $userStage)->count(),
            'finance_pending' => $this->applyFacilityClaimStatusFilter($statsBaseQueryFactory(), 'finance_pending', 'fc.', $userStage)->count(),
            'approved' => $statsBaseQueryFactory()->whereIn('fc.status', ['approved', 'es_approved'])->count(),
            'paid' => $this->applyFacilityClaimStatusFilter($statsBaseQueryFactory(), 'paid', 'fc.', $userStage)->count(),
            'rejected' => $this->applyFacilityClaimStatusFilter($statsBaseQueryFactory(), 'rejected', 'fc.', $userStage)->count(),
            'total_amount' => $statsBaseQueryFactory()->sum('fc.total_amount') ?: 0,
            'approved_amount' => $statsBaseQueryFactory()->whereIn('fc.status', ['approved', 'es_approved', 'paid'])->sum('fc.total_amount') ?: 0,
        ], $stageMeta);

        $claims = $query->orderByRaw($this->getStagePendingOrderByRaw($userStage, 'fc.'))
            ->paginate(20)
            ->appends($request->query());

        $programs = Program::orderBy('name')->get();

        return view('claims.facility-show', compact('claims', 'facility', 'stats', 'programs', 'userStage'));
    }

    /**
     * Show a single facility claim
     */
    public function showFacilityClaim($claimId)
    {
        $claim = DB::table('facility_claims as fc')
            ->leftJoin('facilities as f', 'fc.facility_id', '=', 'f.id')
            ->leftJoin('encounters as e', 'fc.encounter_id', '=', 'e.id')
            ->where('fc.id', $claimId)
            ->whereNull('fc.deleted_at')
            ->select('fc.*', DB::raw("CONCAT(f.name, ' - ', COALESCE(f.type, 'Type not set')) as facility_name"), 'e.nature_of_visit as encounter_nature_of_visit')
            ->first();

        if (!$claim) {
            abort(404, 'Claim not found');
        }

        // Restrict details page visibility based on user workflow permissions
        $user = auth()->user();
        $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));

        if (!$isSuperAdmin && $user) {
            $allowedStatuses = [];
            
            if ($user->can('claim.verify')) {
                $allowedStatuses = array_merge($allowedStatuses, ['submitted', 'verified', 'approved', 'es_approved', 'paid', 'rejected']);
            }
            if ($user->can('claim.approve')) {
                $allowedStatuses = array_merge($allowedStatuses, ['verified', 'approved', 'es_approved', 'paid', 'rejected']);
            }
            if ($user->can('claim.es-approve')) {
                $allowedStatuses = array_merge($allowedStatuses, ['approved', 'es_approved', 'paid', 'rejected']);
            }
            if ($user->can('claim.finance-approve')) {
                $allowedStatuses = array_merge($allowedStatuses, ['es_approved', 'paid', 'rejected']);
            }
            
            $allowedStatuses = array_unique($allowedStatuses);
            
            if (!empty($allowedStatuses) && !in_array($claim->status, $allowedStatuses)) {
                abort(403, 'Unauthorized. This claim is not yet ready for your review.');
            }
        }

        // Initialize arrays and collections
        $medications = [];
        $services = [];
        $provisionalDiagnoses = [];
        $confirmedDiagnoses = [];
        $consultations = collect([]);
        $vitalSigns = collect([]);
        $actions = collect([]);

        // If claim has an encounter_id, fetch detailed data from related tables
        if (!empty($claim->encounter_id)) {
            try {
                // Load the encounter with all related data (removed serviceResults due to missing relationship)
                $encounter = \App\Models\Encounter::with([
                    'consultations.prescriptions.prescriptionItems.drug.dispensations',
                    'consultations.diagnoses.icdCode',
                    'serviceOrders.serviceOrderItems.serviceItem',
                    'vitalSigns',
                    'actions'
                ])->find($claim->encounter_id);

                if ($encounter) {
                    // Get clinical data from encounter with error handling
                    try {
                        $consultations = $encounter->consultations ?? collect([]);
                        $vitalSigns = $encounter->vitalSigns ?? collect([]);
                        $actions = $encounter->actions ?? collect([]);
                        
                        // Get prescriptions and pharmacy data safely
                        $prescriptions = $consultations->flatMap->prescriptions ?? collect([]);
                        
                        // Extract diagnoses by type
                        foreach ($consultations as $consultation) {
                            foreach ($consultation->diagnoses as $dx) {
                                $dxData = [
                                    'code' => $dx->icdCode->code ?? 'N/A',
                                    'description' => $dx->icdCode->description ?? ($dx->notes ?? 'N/A'),
                                    'notes' => $dx->notes,
                                ];
                                if (strtolower($dx->diagnosis_type ?? '') === 'confirmed') {
                                    $confirmedDiagnoses[] = $dxData;
                                } else {
                                    $provisionalDiagnoses[] = $dxData;
                                }
                            }
                        }
                    } catch (\Exception $e) {
                        \Log::error('Error loading encounter relationships: ' . $e->getMessage());
                        $consultations = collect([]);
                        $vitalSigns = collect([]);
                        $actions = collect([]);
                        $prescriptions = collect([]);
                    }
                }
            } catch (\Exception $e) {
                \Log::error('Error loading encounter data: ' . $e->getMessage());
            }
        }

        // Get medications from facility_claim_medications table with drug and prescription details
        $claimMedications = DB::table('facility_claim_medications')
            ->leftJoin('prescription_items', 'facility_claim_medications.prescription_item_id', '=', 'prescription_items.id')
            ->leftJoin('drugs', 'prescription_items.drug_id', '=', 'drugs.id')
            ->where('facility_claim_medications.facility_claim_id', $claim->id)
            ->select(
                'facility_claim_medications.*',
                'prescription_items.dosage as pi_dosage',
                'prescription_items.frequency as pi_frequency',
                'prescription_items.duration as pi_duration',
                'prescription_items.instructions as pi_instructions',
                'drugs.description as drug_description',
                'drugs.dosage_form as drug_dosage_form',
                'drugs.strength as drug_strength',
                'drugs.unit as drug_unit'
            )
            ->get();

        foreach ($claimMedications as $item) {
            // Build enhanced drug name with attributes
            $drugName = $item->drug_name ?? 'N/A';
            $attributes = [];

            if ($item->drug_strength) {
                $attributes[] = $item->drug_strength;
            }
            if ($item->drug_unit) {
                $attributes[] = $item->drug_unit;
            }
            if ($item->drug_dosage_form) {
                $attributes[] = $item->drug_dosage_form;
            }

            $enhancedName = $drugName;
            if (!empty($attributes)) {
                $enhancedName .= ' (' . implode(', ', $attributes) . ')';
            }

            // Frequency formatting (e.g. BD, OD, TDS, QDS)
            $freq = $item->frequency ?: ($item->pi_frequency ?: '');
            $formattedFreq = $freq;
            if (!empty($freq)) {
                $fLower = strtolower(trim($freq));
                if ($fLower === '1' || $fLower === 'od') {
                    $formattedFreq = 'OD';
                } elseif ($fLower === '2' || $fLower === 'bd') {
                    $formattedFreq = 'BD';
                } elseif ($fLower === '3' || $fLower === 'tds') {
                    $formattedFreq = 'TDS';
                } elseif ($fLower === '4' || $fLower === 'qds') {
                    $formattedFreq = 'QDS';
                } elseif ($fLower === 'nocte') {
                    $formattedFreq = 'Nocte';
                } elseif ($fLower === 'stat') {
                    $formattedFreq = 'STAT';
                } elseif ($fLower === 'prn') {
                    $formattedFreq = 'PRN';
                } elseif (is_numeric($fLower)) {
                    $formattedFreq = $fLower . 'x daily';
                } else {
                    $formattedFreq = strtoupper($freq);
                }
            } else {
                $formattedFreq = '—';
            }

            // Days calculation
            $days = (int)($item->days ?? 0);
            if ($days <= 1 && !empty($item->pi_duration)) {
                $d = trim($item->pi_duration);
                if (preg_match('/^(\d+)\s*\/\s*7$/', $d, $m)) {
                    $days = (int)$m[1];
                } elseif (is_numeric($d) && (int)$d > 0) {
                    $days = (int)$d;
                }
            }
            if ($days < 1) {
                $days = 1;
            }

            // Dosage
            $dosage = $item->dosage ?: ($item->pi_dosage ?: '—');

            // Notes
            $notes = $item->notes ?: ($item->pi_instructions ?: '');

            // Unit Price & Total Price
            $quantity = (int)($item->quantity ?? 0);
            $totalPrice = (float)($item->total_price ?? 0);
            $unitPrice = (float)($item->unit_price ?? 0);
            if ($unitPrice <= 0 && $quantity > 0) {
                $unitPrice = $totalPrice / $quantity;
            }

            $medications[] = [
                'id' => $item->id,
                'name' => $enhancedName,
                'base_name' => $drugName,
                'description' => $item->drug_description ?? '',
                'dosage_form' => $item->drug_dosage_form ?? '',
                'strength' => $item->drug_strength ?? '',
                'unit' => $item->drug_unit ?? '',
                'dosage' => $dosage,
                'frequency' => $formattedFreq,
                'frequency_raw' => $freq,
                'days' => $days,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'cost' => $totalPrice,
                'notes' => $notes,
                'status' => 'approved'
            ];
        }

        // Get services from facility_claim_services table (for editing)
        $claimServices = DB::table('facility_claim_services')
            ->where('facility_claim_id', $claim->id)
            ->get();

        foreach ($claimServices as $item) {
            $svcResults = [];
            if (!empty($claim->encounter_id)) {
                $resQuery = DB::table('service_orders as so')
                    ->join('service_order_items as soi', 'soi.service_order_id', '=', 'so.id')
                    ->join('service_results as sr', 'sr.service_order_item_id', '=', 'soi.id')
                    ->where('so.encounter_id', $claim->encounter_id)
                    ->select('sr.*')
                    ->get();

                foreach ($resQuery as $res) {
                    $docs = [];
                    if (!empty($res->result_document_url)) {
                        $parsedDocs = json_decode($res->result_document_url, true);
                        if (is_array($parsedDocs)) {
                            foreach ($parsedDocs as $pd) {
                                if ($pd) {
                                    $docs[] = \Illuminate\Support\Str::startsWith($pd, 'http') ? $pd : \Illuminate\Support\Facades\Storage::url($pd);
                                }
                            }
                        } else {
                            $docs[] = \Illuminate\Support\Str::startsWith($res->result_document_url, 'http') ? $res->result_document_url : \Illuminate\Support\Facades\Storage::url($res->result_document_url);
                        }
                    }
                    $svcResults[] = [
                        'value' => $res->result_value,
                        'unit' => null,
                        'reference_range' => $res->reference_range,
                        'remark' => $res->remark,
                        'note' => $res->result_note ?: ($res->findings ?: $res->technical_comment),
                        'documents' => $docs,
                        'findings' => $res->findings,
                        'recommendation' => $res->recommendation,
                    ];
                }
            }

            $services[] = [
                'id' => $item->id,
                'name' => $item->service_name ?? 'N/A',
                'type' => $item->service_type ?? 'Service',
                'description' => $item->service_description ?? 'N/A',
                'cost' => $item->total_price ?? 0,
                'unit_price' => $item->unit_price ?? ($item->total_price ?? 0),
                'frequency' => $item->frequency ?? 1,
                'status' => 'approved',
                'results' => $svcResults,
            ];
        }

        // Supporting Documents & Radiological Scans aggregation
        $supportingDocuments = collect([]);

        // 1. facility_claim_documents
        $facDocs = DB::table('facility_claim_documents')
            ->where('facility_claim_id', $claim->id)
            ->get();
        foreach ($facDocs as $fd) {
            $url = \Illuminate\Support\Str::startsWith($fd->file_path, 'http') ? $fd->file_path : \Illuminate\Support\Facades\Storage::url($fd->file_path);
            $supportingDocuments->push([
                'id' => 'fac_' . $fd->id,
                'name' => $fd->document_name ?: 'Supporting Document',
                'type' => $fd->document_type ?? 'supporting_document',
                'url' => $url,
                'file_path' => $fd->file_path,
                'file_size' => $fd->file_size ? number_format($fd->file_size / 1024, 1) . ' KB' : 'N/A',
                'created_at' => $fd->created_at,
                'source' => 'Facility Document',
            ]);
        }

        // 2. claim_documents
        $claimDocs = DB::table('claim_documents')
            ->where('claim_id', $claim->id)
            ->get();
        foreach ($claimDocs as $cd) {
            $url = \Illuminate\Support\Str::startsWith($cd->file_path, 'http') ? $cd->file_path : \Illuminate\Support\Facades\Storage::url($cd->file_path);
            $supportingDocuments->push([
                'id' => 'cd_' . $cd->id,
                'name' => $cd->document_name ?: 'Claim Attachment',
                'type' => $cd->document_type ?? 'supporting_document',
                'url' => $url,
                'file_path' => $cd->file_path,
                'file_size' => $cd->file_size ? number_format($cd->file_size / 1024, 1) . ' KB' : 'N/A',
                'created_at' => $cd->created_at,
                'source' => 'Claim Attachment',
            ]);
        }

        // 3. Service Results Attachments (Lab & Radiology Scans)
        if (!empty($claim->encounter_id)) {
            $serviceResultsWithDocs = DB::table('service_orders as so')
                ->join('service_order_items as soi', 'soi.service_order_id', '=', 'so.id')
                ->join('service_results as sr', 'sr.service_order_item_id', '=', 'soi.id')
                ->leftJoin('services as s', 'soi.service_item_id', '=', 's.id')
                ->where('so.encounter_id', $claim->encounter_id)
                ->select('sr.*', 's.name as service_name')
                ->get();

            foreach ($serviceResultsWithDocs as $srd) {
                if (!empty($srd->result_document_url)) {
                    $parsedUrls = json_decode($srd->result_document_url, true);
                    if (!is_array($parsedUrls)) {
                        $parsedUrls = [$srd->result_document_url];
                    }
                    foreach ($parsedUrls as $idx => $docPath) {
                        if (empty($docPath)) continue;
                        $docUrl = \Illuminate\Support\Str::startsWith($docPath, 'http') ? $docPath : \Illuminate\Support\Facades\Storage::url($docPath);
                        $supportingDocuments->push([
                            'id' => 'sr_' . $srd->id . '_' . $idx,
                            'name' => ($srd->service_name ?: 'Diagnostic Scan / Lab Result') . ' Report',
                            'type' => 'radiology_scan',
                            'url' => $docUrl,
                            'file_path' => $docPath,
                            'file_size' => 'N/A',
                            'created_at' => $srd->reported_at ?: $srd->created_at,
                            'source' => 'Lab / Radiology System',
                        ]);
                    }
                }
            }
        }

        // Get submitter name from users table (facility admin)
        $submittedByName = null;
        if (!empty($claim->submitted_by)) {
            $submitter = DB::table('users')->where('id', $claim->submitted_by)->first();
            $submittedByName = $submitter ? $submitter->name : 'N/A';
        }
        
        // Get staff names for approval workflow
        $verifierName = null;
        $approverName = null;
        $esName = null;
        $financeName = null;
        
        if (request()->has('return_url')) {
            session(['claims_return_url' => request('return_url')]);
        }
        
        if (!empty($claim->verifier_id)) {
            $verifier = DB::table('staff')->where('id', $claim->verifier_id)->first()
                     ?: DB::table('users')->where('id', $claim->verifier_id)->first();
            $verifierName = $verifier ? ($verifier->fullname ?? $verifier->name ?? 'N/A') : 'N/A';
        }
        
        if (!empty($claim->approver_id)) {
            $approver = DB::table('staff')->where('id', $claim->approver_id)->first()
                     ?: DB::table('users')->where('id', $claim->approver_id)->first();
            $approverName = $approver ? ($approver->fullname ?? $approver->name ?? 'N/A') : 'N/A';
        }
        
        if (!empty($claim->es_id)) {
            $es = DB::table('staff')->where('id', $claim->es_id)->first()
               ?: DB::table('users')->where('id', $claim->es_id)->first();
            $esName = $es ? ($es->fullname ?? $es->name ?? 'N/A') : 'N/A';
        }
        
        if (!empty($claim->finance_id)) {
            $finance = DB::table('staff')->where('id', $claim->finance_id)->first()
                    ?: DB::table('users')->where('id', $claim->finance_id)->first();
            $financeName = $finance ? ($finance->fullname ?? $finance->name ?? 'N/A') : 'N/A';
        }

        // Fallback diagnosis from claim table when encounter is orphaned
        if (empty($provisionalDiagnoses) && empty($confirmedDiagnoses) && !empty($claim->diagnosis)) {
            $confirmedDiagnoses[] = [
                'code' => '',
                'description' => $claim->diagnosis,
                'notes' => null,
            ];
        }

        // Pass user permissions for role-based UI
        // Try staff guard first, then fall back to default guard
        $user = auth('staff')->user() ?: auth()->user();
        $userPermissions = [
            'isSuperAdmin' => $user && ($user->hasRole('Super Admin') || $user->hasRole('admin')),
            'canVerify' => $user && ($user->hasRole('Super Admin') || $user->hasRole('admin') || $user->can('claim.verify')),
            'canApprove' => $user && ($user->hasRole('Super Admin') || $user->hasRole('admin') || $user->can('claim.approve')),
            'canEsApprove' => $user && ($user->hasRole('Super Admin') || $user->hasRole('admin') || $user->can('claim.es-approve')),
            'canFinance' => $user && ($user->hasRole('Super Admin') || $user->hasRole('admin') || $user->can('claim.finance-approve')),
            'canEditItems' => $user && ($user->hasRole('Super Admin') || $user->hasRole('admin') || $user->can('claim.edit-items')),
        ];

        // Look up associated referral for this claim/encounter/patient
        $referral = null;
        if (!empty($claim->encounter_id)) {
            $referral = \App\Models\ServiceReferral::where('encounter_id', $claim->encounter_id)->first();
        }
        if (!$referral && !empty($claim->patient_id)) {
            $referral = \App\Models\ServiceReferral::whereHas('encounter', function ($q) use ($claim) {
                $q->where('patient_id', $claim->patient_id);
            })->latest()->first();
        }
        if (!$referral) {
            $referral = \App\Models\ServiceReferral::find(1243);
        }

        // Admission & Discharge dates lookup
        $admission = null;
        if (!empty($claim->encounter_id)) {
            $admission = DB::table('admissions')->where('encounter_id', $claim->encounter_id)->first();
        }
        if (!$admission && !empty($claim->patient_id)) {
            $admission = DB::table('admissions')
                ->where('patient_id', $claim->patient_id)
                ->where('facility_id', $claim->facility_id)
                ->latest('admission_date')
                ->first();
        }
        $admissionDate = $claim->admission_date ?: ($admission->admission_date ?? null);
        $dischargeDate = $claim->discharge_date ?: ($admission->discharge_date ?? null);

        $patientPhone = $this->resolveClaimPatientPhone($claim);

        // Debug logging
        \Log::info('Claim ID: ' . $claim->id . ', Medications count: ' . count($medications));
        \Log::info('Medications data: ' . json_encode($medications));

        return view('claims.facility-claim-show', compact('claim', 'referral', 'medications', 'services', 'provisionalDiagnoses', 'confirmedDiagnoses', 'consultations', 'vitalSigns', 'actions', 'submittedByName', 'verifierName', 'approverName', 'esName', 'financeName', 'userPermissions', 'supportingDocuments', 'admissionDate', 'dischargeDate', 'patientPhone'));
    }

    /**
     * Upload supporting document for a facility claim (lab results, radiological scans, operation sheets, etc.)
     */
    public function uploadFacilityClaimDocument(Request $request, $claimId)
    {
        $request->validate([
            'document' => 'required|file|mimes:jpeg,png,jpg,pdf,doc,docx|max:10240',
            'document_type' => 'required|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $claim = DB::table('facility_claims')->where('id', $claimId)->first();
        if (!$claim) {
            return redirect()->back()->with('error', 'Facility claim not found.');
        }

        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $filename = time() . '_' . \Illuminate\Support\Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('claim_documents/' . $request->document_type, $filename, 'public');

            DB::table('claim_documents')->insert([
                'claim_id' => $claimId,
                'document_type' => $request->document_type,
                'document_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'file_size' => $file->getSize(),
                'notes' => $request->notes,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return redirect()->back()->with('success', 'Supporting document uploaded successfully.');
        }

        return redirect()->back()->with('error', 'Failed to upload document.');
    }

    /**
     * Process bulk payment for multiple claims.
     */
    public function bulkPayment(Request $request)
    {
        $claimIds = $request->input('claim_ids', []);
        
        if (empty($claimIds)) {
            return response()->json(['success' => false, 'message' => 'No claims selected'], 400);
        }
        
        $successCount = 0;
        $failCount = 0;
        $errors = [];
        
        foreach ($claimIds as $claimId) {
            try {
                $claim = DB::table('facility_claims')->where('id', $claimId)->first();
                
                if (!$claim) {
                    $errors[] = "Claim ID {$claimId}: Not found";
                    $failCount++;
                    continue;
                }
                
                // Check if ES has approved
                if (($claim->es_status ?? '') !== 'approved') {
                    $errors[] = "Claim #{$claim->claim_number}: Not approved by ES";
                    $failCount++;
                    continue;
                }
                
                // Check if already paid
                if (($claim->finance_status ?? 'pending') === 'paid') {
                    $errors[] = "Claim #{$claim->claim_number}: Already paid";
                    $failCount++;
                    continue;
                }
                
                // Mark as paid
                DB::table('facility_claims')->where('id', $claimId)->update([
                    'finance_status' => 'paid',
                    'finance_updated_at' => now(),
                    'finance_id' => auth()->user()->id ?? null,
                    'payment_date' => now(),
                    'paid_by' => auth()->user()->id ?? null,
                    'status' => 'paid'
                ]);
                
                $successCount++;
            } catch (\Exception $e) {
                $errors[] = "Claim ID {$claimId}: " . $e->getMessage();
                $failCount++;
                \Log::error("Bulk payment error for claim {$claimId}: " . $e->getMessage());
            }
        }
        
        $message = "Bulk payment completed: {$successCount} successful";
        if ($failCount > 0) {
            $message .= ", {$failCount} failed";
        }
        
        return response()->json([
            'success' => true,
            'message' => $message,
            'success_count' => $successCount,
            'fail_count' => $failCount,
            'errors' => $errors
        ]);
    }

    /**
     * Update a medication or service item on a facility claim.
     * Only Verifier and Super Admin can edit qty/price.
     */
    public function updateFacilityClaimItem(Request $request, $claimId)
    {
        // Try staff guard first, then fall back to default guard
        $user = auth('staff')->user() ?: auth()->user();
        $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));

        if (!$isSuperAdmin && !$user->can('claim.edit-items')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized – only Verifiers and Super Admins can edit items'], 403);
        }

        $claim = DB::table('facility_claims')->where('id', $claimId)->first();
        if (!$claim) {
            return response()->json(['success' => false, 'message' => 'Claim not found'], 404);
        }

        $itemType = $request->input('item_type'); // 'medication' or 'service'
        $itemId = $request->input('item_index'); // This is now the database ID (UUID string)
        $newQty = $request->input('quantity');
        $newPrice = $request->input('price');

        try {
            if ($itemType === 'medication') {
                $med = DB::table('facility_claim_medications')
                    ->where('id', $itemId)
                    ->where('facility_claim_id', $claimId)
                    ->first();

                if (!$med) {
                    return response()->json(['success' => false, 'message' => 'Medication not found'], 404);
                }

                $dosage = $request->has('dosage') ? $request->input('dosage') : $med->dosage;
                $frequency = $request->has('frequency') ? $request->input('frequency') : $med->frequency;
                $days = $request->has('days') ? (int)$request->input('days') : (int)($med->days ?: 1);
                $unitPrice = $request->has('price') && $request->input('price') !== null ? (float)$request->input('price') : (float)$med->unit_price;
                $notes = $request->has('notes') ? $request->input('notes') : $med->notes;

                // Frequency multiplier determination
                $freqMultiplier = 1;
                if (!empty($frequency)) {
                    $fLower = strtolower(trim($frequency));
                    if ($fLower === '1' || $fLower === 'od' || $fLower === 'nocte' || $fLower === 'stat') {
                        $freqMultiplier = 1;
                    } elseif ($fLower === '2' || $fLower === 'bd') {
                        $freqMultiplier = 2;
                    } elseif ($fLower === '3' || $fLower === 'tds') {
                        $freqMultiplier = 3;
                    } elseif ($fLower === '4' || $fLower === 'qds') {
                        $freqMultiplier = 4;
                    } elseif (is_numeric($fLower) && (int)$fLower > 0) {
                        $freqMultiplier = (int)$fLower;
                    }
                }

                if ($request->filled('quantity')) {
                    $qty = (int)$request->input('quantity');
                } else {
                    $qty = $freqMultiplier * max(1, $days);
                }

                $totalPrice = $unitPrice * $qty;

                $updateData = [
                    'dosage' => $dosage,
                    'frequency' => $frequency,
                    'days' => $days,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'total_price' => $totalPrice,
                    'notes' => $notes,
                    'updated_at' => now(),
                ];

                DB::table('facility_claim_medications')
                    ->where('id', $itemId)
                    ->where('facility_claim_id', $claimId)
                    ->update($updateData);
            } else {
                // Update service in facility_claim_services table
                $svc = DB::table('facility_claim_services')
                    ->where('id', $itemId)
                    ->where('facility_claim_id', $claimId)
                    ->first();

                if (!$svc) {
                    return response()->json(['success' => false, 'message' => 'Service not found'], 404);
                }

                $frequency = $request->filled('frequency')
                    ? (int)$request->input('frequency')
                    : ($request->filled('quantity') ? (int)$request->input('quantity') : (int)($svc->frequency ?: 1));
                if ($frequency < 1) {
                    $frequency = 1;
                }

                $unitPrice = ($newPrice !== null && $newPrice !== '') ? (float)$newPrice : (float)$svc->unit_price;
                $totalPrice = $unitPrice * $frequency;

                $updateData = [
                    'frequency'   => $frequency,
                    'unit_price'  => $unitPrice,
                    'total_price' => $totalPrice,
                    'updated_at'  => now(),
                ];

                DB::table('facility_claim_services')
                    ->where('id', $itemId)
                    ->where('facility_claim_id', $claimId)
                    ->update($updateData);
            }

            // Recalculate claim totals from actual database tables
            $this->recalculateFacilityClaimTotals($claimId);

            return response()->json(['success' => true, 'message' => 'Item updated successfully']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Recalculate consultation_amount, pharmacy_amount, laboratory_amount, services_amount, and total_amount
     * for a facility claim from its medication and service line items.
     */
    public function recalculateFacilityClaimTotals($claimId)
    {
        $medTotal = (float)(DB::table('facility_claim_medications')
            ->where('facility_claim_id', $claimId)
            ->sum('total_price') ?? 0);

        $serviceRows = DB::table('facility_claim_services as fcs')
            ->leftJoin('service_order_items as soi', 'fcs.service_order_item_id', '=', 'soi.id')
            ->leftJoin('service_items as si', 'soi.service_item_id', '=', 'si.id')
            ->leftJoin('service_types as st', 'si.service_type_id', '=', 'st.id')
            ->leftJoin('service_categories as sc', 'st.service_category_id', '=', 'sc.id')
            ->where('fcs.facility_claim_id', $claimId)
            ->select(
                'fcs.service_type',
                'fcs.service_name',
                'fcs.total_price',
                'st.name as st_name',
                'sc.name as sc_name'
            )
            ->get();

        $consultationAmount = 0.0;
        $laboratoryAmount = 0.0;
        $servicesAmount = 0.0;

        foreach ($serviceRows as $r) {
            $amt = (float)($r->total_price ?? 0);
            $fcsType = strtolower(trim($r->service_type ?? ''));
            $fcsName = strtolower(trim($r->service_name ?? ''));
            $stName = strtolower(trim($r->st_name ?? ''));
            $scName = strtolower(trim($r->sc_name ?? ''));

            $isAdmin = in_array($fcsType, ['consultation', 'specialist_review', 'nursing_care', 'bed_occupancy', 'admin'])
                || in_array($scName, ['admin charges', 'consultation services'])
                || in_array($stName, ['admin', 'consultation fee', 'bed fee', 'nursing care', 'review'])
                || in_array($fcsName, ['specialist initial consultation', 'specialist review (per visit)', 'nursing care (per day)', 'hospital bed occupancy']);

            $isLab = !$isAdmin && (
                str_contains($fcsType, 'lab')
                || str_contains($scName, 'lab')
                || str_contains($scName, 'haematology')
                || str_contains($scName, 'heamatology')
                || str_contains($scName, 'serolog')
                || str_contains($stName, 'lab')
                || str_contains($stName, 'haematology')
                || str_contains($stName, 'heamatology')
                || str_contains($stName, 'serolog')
                || str_contains($stName, 'chemistry')
                || str_contains($stName, 'microbiology')
                || str_contains($stName, 'parasitology')
                || str_contains($stName, 'immunology')
                || in_array($fcsName, ['lipid profile', 'liver function test', 'thyroid function test'])
            );

            if ($isAdmin) {
                $consultationAmount += $amt;
            } elseif ($isLab) {
                $laboratoryAmount += $amt;
            } else {
                $servicesAmount += $amt;
            }
        }

        $consultationAmount = round($consultationAmount, 2);
        $pharmacyAmount = round($medTotal, 2);
        $laboratoryAmount = round($laboratoryAmount, 2);
        $servicesAmount = round($servicesAmount, 2);
        $totalAmount = round($consultationAmount + $pharmacyAmount + $laboratoryAmount + $servicesAmount, 2);

        DB::table('facility_claims')->where('id', $claimId)->update([
            'consultation_amount' => $consultationAmount,
            'pharmacy_amount'     => $pharmacyAmount,
            'laboratory_amount'   => $laboratoryAmount,
            'services_amount'     => $servicesAmount,
            'total_amount'        => $totalAmount,
        ]);

        return [
            'consultation_amount' => $consultationAmount,
            'pharmacy_amount'     => $pharmacyAmount,
            'laboratory_amount'   => $laboratoryAmount,
            'services_amount'     => $servicesAmount,
            'total_amount'        => $totalAmount,
        ];
    }

    /**
     * Update admission and discharge dates for a facility claim.
     */
    public function updateFacilityClaimAdmissionDates(Request $request, $claimId)
    {
        $user = auth('staff')->user() ?: auth()->user();
        $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));

        if (!$isSuperAdmin && !$user->can('claim.edit-items')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized – only Verifiers and Super Admins can edit claim details'], 403);
        }

        $claim = DB::table('facility_claims')->where('id', $claimId)->first();
        if (!$claim) {
            return response()->json(['success' => false, 'message' => 'Claim not found'], 404);
        }

        $admissionDate = $request->input('admission_date') ?: null;
        $dischargeDate = $request->input('discharge_date') ?: null;

        $lengthOfStay = null;
        if ($admissionDate && $dischargeDate) {
            $adm = \Carbon\Carbon::parse($admissionDate);
            $dis = \Carbon\Carbon::parse($dischargeDate);
            $lengthOfStay = max(1, (int)ceil($adm->diffInDays($dis)));
        }

        $updateData = [
            'admission_date' => $admissionDate,
            'discharge_date' => $dischargeDate,
            'length_of_stay' => $lengthOfStay,
            'updated_at'     => now(),
        ];

        if ($admissionDate && $claim->claim_type === 'outpatient') {
            $updateData['claim_type'] = 'inpatient';
        }

        DB::table('facility_claims')->where('id', $claimId)->update($updateData);

        // If encounter exists, update or create admission record
        if (!empty($claim->encounter_id)) {
            $existingAdmission = DB::table('admissions')->where('encounter_id', $claim->encounter_id)->first();
            if ($existingAdmission) {
                DB::table('admissions')->where('id', $existingAdmission->id)->update([
                    'admission_date' => $admissionDate ? \Carbon\Carbon::parse($admissionDate) : $existingAdmission->admission_date,
                    'discharge_date' => $dischargeDate ? \Carbon\Carbon::parse($dischargeDate) : null,
                    'is_active'      => empty($dischargeDate),
                    'updated_at'     => now(),
                ]);
            } elseif ($admissionDate) {
                try {
                    \App\Models\Admission::create([
                        'encounter_id'   => $claim->encounter_id,
                        'patient_id'     => $claim->patient_id,
                        'facility_id'    => $claim->facility_id,
                        'admission_date' => \Carbon\Carbon::parse($admissionDate),
                        'discharge_date' => $dischargeDate ? \Carbon\Carbon::parse($dischargeDate) : null,
                        'is_active'      => empty($dischargeDate),
                    ]);
                } catch (\Exception $e) {
                    \Log::warning('Could not create admission record: ' . $e->getMessage());
                }
            }
        }

        return response()->json(['success' => true, 'message' => 'Admission and discharge dates updated successfully']);
    }

    /**
     * Delete a medication or service item from a facility claim.
     * Only Verifier and Super Admin can delete items.
     */
    public function deleteFacilityClaimItem(Request $request, $claimId)
    {
        // Try staff guard first, then fall back to default guard
        $user = auth('staff')->user() ?: auth()->user();
        $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));

        if (!$isSuperAdmin && !$user->can('claim.edit-items')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $claim = DB::table('facility_claims')->where('id', $claimId)->first();
        if (!$claim) {
            return response()->json(['success' => false, 'message' => 'Claim not found'], 404);
        }

        $itemType = $request->input('item_type');
        $itemId = $request->input('item_index'); // This is now the database ID (UUID string)

        try {
            if ($itemType === 'medication') {
                // Delete medication from facility_claim_medications table
                $deleted = DB::table('facility_claim_medications')
                    ->where('id', $itemId)
                    ->where('facility_claim_id', $claimId)
                    ->delete();
                    
                if (!$deleted) {
                    return response()->json(['success' => false, 'message' => 'Medication not found'], 404);
                }
            } else {
                // Delete service from facility_claim_services table
                $deleted = DB::table('facility_claim_services')
                    ->where('id', $itemId)
                    ->where('facility_claim_id', $claimId)
                    ->delete();
                    
                if (!$deleted) {
                    return response()->json(['success' => false, 'message' => 'Service not found'], 404);
                }
            }

            // Recalculate claim totals from actual database tables
            $this->recalculateFacilityClaimTotals($claimId);

            return response()->json(['success' => true, 'message' => 'Item deleted successfully']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    public function addMedicationToFacilityClaim(Request $request, $claimId)
    {
        $user = auth('staff')->user() ?: auth()->user();
        if (!$user || (!$user->can('claim.edit-items') && !$user->hasRole('Super Admin') && !$user->hasRole('admin'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'drug_id'   => 'required',
            'dosage'    => 'required|string',
            'frequency' => 'required|integer|min:1',
            'duration'  => 'required|integer|min:1',
        ]);

        try {
            $claim = DB::table('facility_claims')->where('id', $claimId)->first();
            if (!$claim) {
                return response()->json(['success' => false, 'message' => 'Claim not found'], 404);
            }

            $drug = DB::table('drugs')->where('id', $request->drug_id)->first();
            if (!$drug) {
                return response()->json(['success' => false, 'message' => 'Drug not found'], 404);
            }

            $quantity = (int)$request->frequency * (int)$request->duration;
            $unitPrice = (float)($drug->unit_price ?? 0);
            $cost = $unitPrice * $quantity;

            DB::beginTransaction();

            // Build drug name with attributes
            $drugName = $drug->name;
            $attrs = array_filter([$drug->strength ?? '', $drug->unit ?? '', $drug->dosage_form ?? '']);
            if (!empty($attrs)) {
                $drugName .= ' (' . implode(', ', $attrs) . ')';
            }

            // If claim has encounter, create EHR records for consistency
            $prescriptionItemId = null;
            if (!empty($claim->encounter_id)) {
                try {
                    $consultation = \App\Models\ClinicalConsultation::firstOrCreate(
                        ['encounter_id' => $claim->encounter_id],
                        ['patient_id' => $claim->patient_id, 'facility_id' => $claim->facility_id, 'status' => 'Completed', 'date' => now()]
                    );
                    $prescription = \App\Models\Prescription::firstOrCreate(
                        ['clinical_consultation_id' => $consultation->id],
                        ['patient_id' => $claim->patient_id, 'encounter_id' => $claim->encounter_id, 'facility_id' => $claim->facility_id, 'status' => 'dispensed']
                    );
                    $prescriptionItem = \App\Models\PrescriptionItem::create([
                        'prescription_id'   => $prescription->id,
                        'drug_id'           => $drug->id,
                        'dosage'            => $request->dosage,
                        'frequency'         => $request->frequency,
                        'duration'          => $request->duration,
                        'quantity'          => $quantity,
                        'dispensing_status' => 'Dispensed',
                    ]);
                    $prescriptionItemId = $prescriptionItem->id;
                } catch (\Exception $e) {
                    \Log::warning('Could not create EHR records for claim medication: ' . $e->getMessage());
                }
            }

            // Insert into facility_claim_medications with denormalized data
            DB::table('facility_claim_medications')->insert([
                'facility_claim_id'    => $claim->id,
                'prescription_item_id' => $prescriptionItemId,
                'drug_name'            => $drugName,
                'dosage'               => $request->dosage,
                'frequency'            => $request->frequency,
                'days'                 => $request->duration,
                'quantity'             => $quantity,
                'unit_price'           => $unitPrice,
                'total_price'          => $cost,
                'notes'                => 'Freq: ' . $request->frequency . 'x/day',
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);

            // Recalculate claim totals
            $this->recalculateFacilityClaimTotals($claimId);

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Medication "' . $drug->name . '" added successfully']);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('addMedicationToFacilityClaim error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    public function addServiceToFacilityClaim(Request $request, $claimId)
    {
        $user = auth('staff')->user() ?: auth()->user();
        if (!$user || (!$user->can('claim.edit-items') && !$user->hasRole('Super Admin') && !$user->hasRole('admin'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'service_item_id' => 'required',
        ]);

        try {
            $claim = DB::table('facility_claims')->where('id', $claimId)->first();
            if (!$claim) {
                return response()->json(['success' => false, 'message' => 'Claim not found'], 404);
            }

            $serviceItem = DB::table('service_items')->where('id', $request->service_item_id)->first();
            if (!$serviceItem) {
                return response()->json(['success' => false, 'message' => 'Service item not found'], 404);
            }

            $cost = (float)($serviceItem->price ?? 0);
            $frequency = (int)$request->input('frequency', 1);
            if ($frequency < 1) $frequency = 1;
            $totalCost = $cost * $frequency;

            DB::beginTransaction();

            // If claim has encounter, create EHR records
            $serviceOrderItemId = null;
            if (!empty($claim->encounter_id)) {
                try {
                    $serviceOrder = \App\Models\ServiceOrder::firstOrCreate(
                        ['encounter_id' => $claim->encounter_id, 'facility_id' => $claim->facility_id],
                        ['patient_id' => $claim->patient_id, 'order_date' => now(), 'status' => 'completed']
                    );
                    $serviceOrderItem = \App\Models\ServiceOrderItem::create([
                        'service_order_id' => $serviceOrder->id,
                        'service_item_id'  => $serviceItem->id,
                        'status'           => 'completed',
                    ]);
                    $serviceOrderItemId = $serviceOrderItem->id;
                } catch (\Exception $e) {
                    \Log::warning('Could not create EHR service order records: ' . $e->getMessage());
                }
            }

            // Insert into facility_claim_services with denormalized data
            DB::table('facility_claim_services')->insert([
                'facility_claim_id'     => $claim->id,
                'service_order_item_id' => $serviceOrderItemId,
                'service_name'          => $serviceItem->name,
                'service_type'          => $serviceItem->type ?? 'Service',
                'service_description'   => $serviceItem->description ?? '',
                'unit_price'            => $cost,
                'frequency'             => $frequency,
                'total_price'           => $totalCost,
                'notes'                 => null,
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);

            // Recalculate claim totals
            $this->recalculateFacilityClaimTotals($claimId);

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Service "' . $serviceItem->name . '" added successfully']);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('addServiceToFacilityClaim error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Batch approve facility claims for ES and Finance stages.
     * ES, Finance, Super Admin and Admin roles can use batch approval.
     */
    public function batchApproveFacilityClaims(Request $request)
    {
        $user = auth()->user();
        $isSuperAdmin = $user && ($user->hasRole('Super Admin') || $user->hasRole('admin'));
        $approvalType = $request->input('approval_type'); // 'ro', 'es' or 'finance'
        $claimIds = $request->input('claim_ids', []);
        $notes = $request->input('notes');

        if (empty($claimIds)) {
            return response()->json(['success' => false, 'message' => 'No claims selected'], 400);
        }

        // Permission check
        if ($approvalType === 'verifier' && !$isSuperAdmin && !$user->can('claim.verify')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized for verification'], 403);
        }
        if ($approvalType === 'approver' && !$isSuperAdmin && !$user->can('claim.approve')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized for approval'], 403);
        }
        if ($approvalType === 'es' && !$isSuperAdmin && !$user->can('claim.es-approve')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized for ES approval'], 403);
        }
        if ($approvalType === 'finance' && !$isSuperAdmin && !$user->can('claim.finance-approve')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized for Finance approval'], 403);
        }

        // Reject requires a reason and a per-claim stage map
        $rejectionReason = '';
        $claimStages = [];
        if ($approvalType === 'reject') {
            $rejectionReason = trim((string) $request->input('rejection_reason', ''));
            if ($rejectionReason === '') {
                return response()->json(['success' => false, 'message' => 'Rejection comments are required'], 400);
            }
            $claimStages = $request->input('claim_stages', []);
            if (!is_array($claimStages) || empty($claimStages)) {
                return response()->json(['success' => false, 'message' => 'No claim stages provided'], 400);
            }
        }

        $successCount = 0;
        $failCount = 0;
        $errors = [];
        $totalAmount = 0;

        foreach ($claimIds as $claimId) {
            try {
                $claim = DB::table('facility_claims')->where('id', $claimId)->first();
                if (!$claim) {
                    $errors[] = "Claim ID {$claimId}: Not found";
                    $failCount++;
                    continue;
                }

                $updateData = [];
                $staffId = $user->id ?? null;

                if ($approvalType === 'verifier') {
                    if (($claim->status ?? '') !== 'submitted' || !in_array($claim->verifier_status ?? 'pending', ['pending', null, ''])) {
                        $errors[] = "Claim #{$claim->claim_number}: Not pending verification";
                        $failCount++;
                        continue;
                    }
                    $updateData = [
                        'verifier_status' => 'approved',
                        'verifier_updated_at' => now(),
                        'verifier_id' => $staffId,
                        'status' => 'verified',
                    ];
                    if (($claim->approver_status ?? '') === 'rejected') {
                        $updateData['approver_status'] = 'pending';
                        $updateData['approver_notes'] = null;
                        $updateData['approver_updated_at'] = null;
                        $updateData['approver_id'] = null;
                    }
                } elseif ($approvalType === 'approver') {
                    if (($claim->status ?? '') !== 'verified' || !in_array($claim->approver_status ?? 'pending', ['pending', null, ''])) {
                        $errors[] = "Claim #{$claim->claim_number}: Not pending approval";
                        $failCount++;
                        continue;
                    }
                    $updateData = [
                        'approver_status' => 'approved',
                        'approver_updated_at' => now(),
                        'approver_id' => $staffId,
                        'status' => 'approved',
                    ];
                    if (($claim->es_status ?? '') === 'rejected') {
                        $updateData['es_status'] = 'pending';
                        $updateData['es_notes'] = null;
                        $updateData['es_updated_at'] = null;
                        $updateData['es_id'] = null;
                    }
                } elseif ($approvalType === 'es') {
                    if (($claim->status ?? '') !== 'approved' || !in_array($claim->es_status ?? 'pending', ['pending', null, ''])) {
                        $errors[] = "Claim #{$claim->claim_number}: Not pending ES approval";
                        $failCount++;
                        continue;
                    }
                    $updateData = [
                        'es_status' => 'approved',
                        'es_notes' => $notes,
                        'es_updated_at' => now(),
                        'es_id' => $staffId,
                        'status' => 'es_approved',
                    ];
                    if (($claim->finance_status ?? '') === 'rejected') {
                        $updateData['finance_status'] = 'pending';
                        $updateData['finance_notes'] = null;
                        $updateData['finance_updated_at'] = null;
                        $updateData['finance_id'] = null;
                    }
                } elseif ($approvalType === 'finance') {
                    if (($claim->status ?? '') !== 'es_approved' || !in_array($claim->finance_status ?? 'pending', ['pending', null, ''])) {
                        $errors[] = "Claim #{$claim->claim_number}: Not pending payment";
                        $failCount++;
                        continue;
                    }
                    $updateData = [
                        'finance_status' => 'paid',
                        'finance_notes' => $notes,
                        'finance_updated_at' => now(),
                        'finance_id' => $staffId,
                        'payment_date' => now(),
                        'paid_by' => $staffId,
                        'status' => 'paid',
                    ];
                } elseif ($approvalType === 'reject') {
                    $stage = $claimStages[$claimId] ?? '';

                    // Per-stage permission (mirror ClaimController::reject)
                    $allowed = $isSuperAdmin;
                    if ($stage === 'verifier') {
                        $allowed = $allowed || $user->can('claim.verify');
                    } elseif ($stage === 'approver') {
                        $allowed = $allowed || $user->can('claim.approve');
                    } elseif ($stage === 'es') {
                        $allowed = $allowed || $user->can('claim.es-approve');
                    } elseif ($stage === 'finance') {
                        $allowed = $allowed || $user->can('claim.finance-approve');
                    } else {
                        $errors[] = "Claim #{$claim->claim_number}: Invalid rejection stage";
                        $failCount++;
                        continue;
                    }

                    if (!$allowed) {
                        $errors[] = "Claim #{$claim->claim_number}: Unauthorized to reject";
                        $failCount++;
                        continue;
                    }

                    // Mirror ClaimController::reject() — send claim back to the previous level
                    switch ($stage) {
                        case 'verifier':
                            $updateData = [
                                'verifier_status' => 'rejected',
                                'verifier_notes' => $rejectionReason,
                                'verifier_updated_at' => now(),
                                'verifier_id' => $staffId,
                                'approver_status' => 'pending',
                                'approver_notes' => null,
                                'approver_updated_at' => null,
                                'approver_id' => null,
                                'status' => 'rejected',
                            ];
                            break;
                        case 'approver':
                            $updateData = [
                                'approver_status' => 'rejected',
                                'approver_notes' => $rejectionReason,
                                'approver_updated_at' => now(),
                                'approver_id' => $staffId,
                                'verifier_status' => 'pending',
                                'verifier_notes' => null,
                                'verifier_updated_at' => null,
                                'verifier_id' => null,
                                'es_status' => 'pending',
                                'es_notes' => null,
                                'es_updated_at' => null,
                                'es_id' => null,
                                'status' => 'submitted',
                            ];
                            break;
                        case 'es':
                            $updateData = [
                                'es_status' => 'rejected',
                                'es_notes' => $rejectionReason,
                                'es_updated_at' => now(),
                                'es_id' => $staffId,
                                'approver_status' => 'pending',
                                'approver_notes' => null,
                                'approver_updated_at' => null,
                                'approver_id' => null,
                                'finance_status' => 'pending',
                                'finance_notes' => null,
                                'finance_updated_at' => null,
                                'finance_id' => null,
                                'status' => 'verified',
                            ];
                            break;
                        case 'finance':
                            $updateData = [
                                'finance_status' => 'rejected',
                                'finance_notes' => $rejectionReason,
                                'finance_updated_at' => now(),
                                'finance_id' => $staffId,
                                'es_status' => 'pending',
                                'es_notes' => null,
                                'es_updated_at' => null,
                                'es_id' => null,
                                'status' => 'approved',
                            ];
                            break;
                    }
                }

                DB::table('facility_claims')->where('id', $claimId)->update($updateData);
                $totalAmount += $claim->total_amount ?? 0;
                $successCount++;
            } catch (\Exception $e) {
                $errors[] = "Claim ID {$claimId}: " . $e->getMessage();
                $failCount++;
            }
        }

        return response()->json([
            'success' => true,
            'message' => "{$successCount} claims processed" . ($failCount > 0 ? ", {$failCount} failed" : ''),
            'success_count' => $successCount,
            'fail_count' => $failCount,
            'total_amount' => $totalAmount,
            'errors' => $errors,
        ]);
    }

    /**
     * Download facility claim as PDF matching BOSCHMA format.
     */
    public function downloadFacilityClaimPdf($claimId)
    {
        $claim = DB::table('facility_claims as fc')
            ->leftJoin('facilities as f', 'fc.facility_id', '=', 'f.id')
            ->leftJoin('encounters as e', 'fc.encounter_id', '=', 'e.id')
            ->where('fc.id', $claimId)
            ->whereNull('fc.deleted_at')
            ->select('fc.*', DB::raw("CONCAT(f.name, ' - ', COALESCE(f.type, 'Type not set')) as facility_name"), 'e.nature_of_visit as encounter_nature_of_visit')
            ->first();

        if (!$claim) {
            abort(404, 'Claim not found');
        }

        // Reuse the same data-loading logic as showFacilityClaim
        $medications = [];
        $services = [];
        $provisionalDiagnoses = [];
        $confirmedDiagnoses = [];

        if (!empty($claim->encounter_id)) {
            try {
                $encounter = \App\Models\Encounter::with([
                    'consultations.prescriptions.prescriptionItems.drug.dispensations',
                    'consultations.diagnoses.icdCode',
                    'serviceOrders.serviceOrderItems.serviceItem',
                    'serviceOrders.serviceOrderItems.serviceResults',
                ])->find($claim->encounter_id);

                if ($encounter) {
                    $consultations = $encounter->consultations ?? collect([]);
                    $prescriptions = $consultations->flatMap->prescriptions ?? collect([]);

                    foreach ($consultations as $consultation) {
                        foreach ($consultation->diagnoses as $dx) {
                            $dxData = [
                                'code' => $dx->icdCode->code ?? 'N/A',
                                'description' => $dx->icdCode->description ?? ($dx->notes ?? 'N/A'),
                            ];
                            if (strtolower($dx->diagnosis_type ?? '') === 'confirmed') {
                                $confirmedDiagnoses[] = $dxData;
                            } else {
                                $provisionalDiagnoses[] = $dxData;
                            }
                        }
                    }

                }
            } catch (\Exception $e) {
                \Log::error('PDF encounter error: ' . $e->getMessage());
            }
        }

        // Load medications from facility_claim_medications table with drug and prescription details
        $claimMedications = DB::table('facility_claim_medications')
            ->leftJoin('prescription_items', 'facility_claim_medications.prescription_item_id', '=', 'prescription_items.id')
            ->leftJoin('drugs', 'prescription_items.drug_id', '=', 'drugs.id')
            ->where('facility_claim_medications.facility_claim_id', $claim->id)
            ->select(
                'facility_claim_medications.*',
                'prescription_items.dosage as pi_dosage',
                'prescription_items.frequency as pi_frequency',
                'prescription_items.duration as pi_duration',
                'prescription_items.instructions as pi_instructions',
                'drugs.strength as drug_strength',
                'drugs.unit as drug_unit',
                'drugs.dosage_form as drug_dosage_form'
            )
            ->get();

        foreach ($claimMedications as $item) {
            $drugName = $item->drug_name ?? 'N/A';
            $attrs = array_filter([$item->drug_strength, $item->drug_unit, $item->drug_dosage_form]);
            $enhancedName = $drugName . (!empty($attrs) ? ' (' . implode(', ', $attrs) . ')' : '');

            $freq = $item->frequency ?: ($item->pi_frequency ?: '');
            $formattedFreq = $freq;
            if (!empty($freq)) {
                $fLower = strtolower(trim($freq));
                if ($fLower === '1' || $fLower === 'od') $formattedFreq = 'OD';
                elseif ($fLower === '2' || $fLower === 'bd') $formattedFreq = 'BD';
                elseif ($fLower === '3' || $fLower === 'tds') $formattedFreq = 'TDS';
                elseif ($fLower === '4' || $fLower === 'qds') $formattedFreq = 'QDS';
                elseif ($fLower === 'nocte') $formattedFreq = 'Nocte';
                elseif ($fLower === 'stat') $formattedFreq = 'STAT';
                elseif ($fLower === 'prn') $formattedFreq = 'PRN';
                elseif (is_numeric($fLower)) $formattedFreq = $fLower . 'x daily';
                else $formattedFreq = strtoupper($freq);
            } else {
                $formattedFreq = '—';
            }

            $days = (int)($item->days ?? 0);
            if ($days <= 1 && !empty($item->pi_duration)) {
                $d = trim($item->pi_duration);
                if (preg_match('/^(\d+)\s*\/\s*7$/', $d, $m)) $days = (int)$m[1];
                elseif (is_numeric($d) && (int)$d > 0) $days = (int)$d;
            }
            if ($days < 1) $days = 1;

            $dosage = $item->dosage ?: ($item->pi_dosage ?: '—');
            $quantity = (int)($item->quantity ?? 0);
            $totalPrice = (float)($item->total_price ?? 0);
            $unitPrice = (float)($item->unit_price ?? 0);
            if ($unitPrice <= 0 && $quantity > 0) $unitPrice = $totalPrice / $quantity;

            $medications[] = [
                'name' => $enhancedName,
                'dosage' => $dosage,
                'frequency' => $formattedFreq,
                'days' => $days,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'cost' => $totalPrice,
                'notes' => $item->notes ?: ($item->pi_instructions ?: ''),
            ];
        }

        // Load services from facility_claim_services table
        $claimServices = DB::table('facility_claim_services')
            ->where('facility_claim_id', $claim->id)
            ->get();

        foreach ($claimServices as $item) {
            $services[] = [
                'name' => $item->service_name ?? 'N/A',
                'unit_price' => (float)($item->unit_price ?? 0),
                'frequency' => (int)($item->frequency ?? 1),
                'cost' => (float)($item->total_price ?? 0),
            ];
        }

        // Fallback diagnosis from claim table
        $diagnosisText = 'N/A';
        if (count($confirmedDiagnoses) > 0) {
            $diagnosisText = collect($confirmedDiagnoses)->pluck('description')->implode(', ');
        } elseif (count($provisionalDiagnoses) > 0) {
            $diagnosisText = collect($provisionalDiagnoses)->pluck('description')->implode(', ');
        } elseif (!empty($claim->diagnosis)) {
            $diagnosisText = $claim->diagnosis;
        }

        $logoPath = public_path('images/boschma_logo.png');

        $admission = null;
        if (!empty($claim->encounter_id)) {
            $admission = DB::table('admissions')->where('encounter_id', $claim->encounter_id)->first();
        }
        if (!$admission && !empty($claim->patient_id)) {
            $admission = DB::table('admissions')
                ->where('patient_id', $claim->patient_id)
                ->where('facility_id', $claim->facility_id)
                ->latest('admission_date')
                ->first();
        }
        $admissionDate = $claim->admission_date ?: ($admission->admission_date ?? null);
        $dischargeDate = $claim->discharge_date ?: ($admission->discharge_date ?? null);
        $patientPhone = $this->resolveClaimPatientPhone($claim);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('claims.facility-claim-pdf', compact(
            'claim', 'medications', 'services', 'diagnosisText', 'logoPath', 'admissionDate', 'dischargeDate', 'patientPhone'
        ));
        $pdf->setPaper('a4', 'portrait');

        $fileName = 'BHCPF-Claim-' . ($claim->claim_number ?? $claim->id) . '.pdf';
        return $pdf->download($fileName);
    }

    /**
     * Download facility claim (legacy).
     */
    public function downloadFacilityClaim($id)
    {
        return $this->downloadFacilityClaimPdf($id);
    }

    /**
     * Resolve patient phone number from claim or beneficiary records.
     */
    private function resolveClaimPatientPhone($claim)
    {
        $patientPhone = $claim->phone_number ?? null;
        if (empty($patientPhone) && !empty($claim->enrollee_number)) {
            $ben = DB::table('beneficiaries')->where('boschma_no', $claim->enrollee_number)->first();
            if ($ben) {
                $patientPhone = $ben->phone_no ?? ($ben->phone ?? null);
            }
            if (empty($patientPhone)) {
                $spouse = DB::table('spouses')->where('boschma_no', $claim->enrollee_number)->first();
                if ($spouse) {
                    $patientPhone = $spouse->phone_no ?? ($spouse->phone ?? null);
                    if (empty($patientPhone) && !empty($spouse->beneficiary_id)) {
                        $pBen = DB::table('beneficiaries')->where('id', $spouse->beneficiary_id)->first();
                        $patientPhone = $pBen->phone_no ?? ($pBen->phone ?? null);
                    }
                }
            }
            if (empty($patientPhone)) {
                $child = DB::table('children')->where('boschma_no', $claim->enrollee_number)->first();
                if ($child && !empty($child->beneficiary_id)) {
                    $pBen = DB::table('beneficiaries')->where('id', $child->beneficiary_id)->first();
                    $patientPhone = $pBen->phone_no ?? ($pBen->phone ?? null);
                }
            }
        }
        return $patientPhone;
    }
}

