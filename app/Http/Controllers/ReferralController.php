<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\ServiceReferral;
use App\Models\Facility;
use DataTables;
use Auth;

class ReferralController extends Controller
{
    /**
     * Display a listing of referrals.
     */
    public function index(Request $request)
    {
        if (request()->ajax()) {
            // Keep the page's referral search separate from DataTables'
            // built-in column/global filtering. Accept standard search too
            // for compatibility with older clients.
            $searchInput = $request->input('search');
            $legacySearch = is_array($searchInput)
                ? ($searchInput['value'] ?? '')
                : $searchInput;
            $search = trim((string) $request->input('referral_search', $legacySearch));
            // Enrollee and file numbers are identifiers; match them from the
            // beginning so MySQL can use their indexes. Keep contains-search
            // behavior for ordinary names and other free text.
            $searchPattern = str_contains($search, '/') ? $search . '%' : "%{$search}%";

            $query = ServiceReferral::with([
                'encounter.patient', 
                'fromFacility', 
                'toFacility', 
                'serviceItem', 
                'authorization',
                'approverStaff',
                'approverUser',
                'rejecterStaff',
                'rejecterUser'
            ])
                ->when(request('program_id'), function ($q, $programId) {
                    $q->whereHas('encounter', function ($q) use ($programId) {
                        $q->where('program_id', $programId);
                    });
                })
                ->when(request('start_date'), function ($q, $startDate) {
                    $q->whereDate('created_at', '>=', $startDate);
                })
                ->when(request('end_date'), function ($q, $endDate) {
                    $q->whereDate('created_at', '<=', $endDate);
                })
                ->when(request('status'), function ($q, $status) {
                    if (in_array($status, ['pending', 'approved', 'rejected'])) {
                        $q->where('approval_status', $status);
                    } elseif ($status === 'completed') {
                        $q->where('status', '!=', 'pending');
                    }
                })
                ->when(request('referral_type'), function ($q, $type) {
                    $q->where('referral_type', $type);
                })
                ->when(request('from_facility_id'), function ($q, $fromFacilityId) {
                    $q->where('from_facility_id', $fromFacilityId);
                })
                ->when(request('to_facility_id'), function ($q, $toFacilityId) {
                    $q->where('to_facility_id', $toFacilityId);
                })
                ->when($search !== '', function ($q) use ($searchPattern) {
                    $q->where(function ($sub) use ($searchPattern) {
                        $sub->whereHas('authorization', function ($a) use ($searchPattern) {
                            $a->where('authorization_code', 'like', $searchPattern);
                        })
                        ->orWhereHas('encounter.patient', function ($p) use ($searchPattern) {
                            $p->where('enrollee_number', 'like', $searchPattern)
                              ->orWhere('file_number', 'like', $searchPattern)
                              ->orWhereExists(function ($sub2) use ($searchPattern) {
                                  $sub2->select(\DB::raw(1))
                                       ->from('beneficiaries')
                                       ->whereColumn('beneficiaries.boschma_no', 'patients.enrollee_number')
                                       ->where('beneficiaries.fullname', 'like', $searchPattern);
                              })
                              ->orWhereExists(function ($sub2) use ($searchPattern) {
                                  $sub2->select(\DB::raw(1))
                                       ->from('spouses')
                                       ->whereColumn('spouses.boschma_no', 'patients.enrollee_number')
                                       ->where('spouses.name', 'like', $searchPattern);
                              })
                              ->orWhereExists(function ($sub2) use ($searchPattern) {
                                  $sub2->select(\DB::raw(1))
                                       ->from('children')
                                       ->whereColumn('children.boschma_no', 'patients.enrollee_number')
                                       ->where('children.name', 'like', $searchPattern);
                              });
                        });
                    });
                });

            // Calculate all header counts in one scan instead of running four
            // identical, potentially expensive search counts.
            $statsRow = (clone $query)
                ->reorder()
                ->selectRaw(
                    'COUNT(*) AS total, '
                    . 'SUM(CASE WHEN approval_status = ? THEN 1 ELSE 0 END) AS accepted, '
                    . 'SUM(CASE WHEN status != ? THEN 1 ELSE 0 END) AS completed, '
                    . 'SUM(CASE WHEN approval_status = ? THEN 1 ELSE 0 END) AS pending',
                    ['approved', 'pending', 'pending']
                )
                ->first();
            $stats = [
                'total' => (int) ($statsRow->total ?? 0),
                'accepted' => (int) ($statsRow->accepted ?? 0),
                'completed' => (int) ($statsRow->completed ?? 0),
                'pending' => (int) ($statsRow->pending ?? 0),
            ];

            $referrals = $query->orderBy('created_at', 'desc');

            return DataTables::of($referrals)
                ->with('stats', $stats)
                // The custom search has already narrowed this query, and its
                // aggregate above gives the exact result count. Reuse it for
                // DataTables instead of executing the same count twice more.
                ->setTotalRecords($stats['total'])
                ->setFilteredRecords($stats['total'])
                ->filterColumn('encounter.patient.firstname', function($query, $keyword) {
                    $pattern = str_contains($keyword, '/') ? $keyword . '%' : "%{$keyword}%";
                    $query->whereHas('encounter.patient', function($q) use ($pattern) {
                        $q->where('enrollee_number', 'LIKE', $pattern)
                          ->orWhere('file_number', 'LIKE', $pattern)
                          ->orWhereExists(function($sub) use ($pattern) {
                              $sub->select(\DB::raw(1))
                                  ->from('beneficiaries')
                                  ->whereColumn('beneficiaries.boschma_no', 'patients.enrollee_number')
                                  ->where('beneficiaries.fullname', 'LIKE', $pattern);
                          })
                          ->orWhereExists(function($sub) use ($pattern) {
                              $sub->select(\DB::raw(1))
                                  ->from('spouses')
                                  ->whereColumn('spouses.boschma_no', 'patients.enrollee_number')
                                  ->where('spouses.name', 'LIKE', $pattern);
                          })
                          ->orWhereExists(function($sub) use ($pattern) {
                              $sub->select(\DB::raw(1))
                                  ->from('children')
                                  ->whereColumn('children.boschma_no', 'patients.enrollee_number')
                                  ->where('children.name', 'LIKE', $pattern);
                          });
                    });
                })
                ->addColumn('referral_info', function($referral) {
                    if ($referral->authorization) {
                        return "<div class='text-primary fw-bold'>" . $referral->authorization->authorization_code . "</div>" .
                               "<small class='text-success'>✓ Valid</small>";
                    }
                    return '<span class="text-muted">N/A</span>';
                })
                ->addColumn('patient_info', function($referral) {
                    if ($referral->encounter && $referral->encounter->patient) {
                        $patient = $referral->encounter->patient;
                        $enrolleeDetails = $patient->enrolleeDetails; // This is an accessor
                        $fullname = $enrolleeDetails ? ($enrolleeDetails->fullname ?? $enrolleeDetails->name ?? 'N/A') : 'N/A';
                        $fileNumber = $patient->file_number ?? 'N/A';
                        
                        return "<div><strong>{$fullname}</strong></div>" .
                               "<small>File #: {$fileNumber}</small>";
                    }
                    return 'N/A';
                })
                ->addColumn('facility_info', function($referral) {
                    $fromName = $referral->fromFacility ? $referral->fromFacility->name : 'Unknown';
                    $toName = $referral->toFacility ? $referral->toFacility->name : 'Unknown';
                    $fromType = $referral->fromFacility?->type ?: 'Type not set';
                    $toType = $referral->toFacility?->type ?: 'Type not set';
                    
                    return "<div class='small text-muted'>From:</div>" .
                           "<strong>{$fromName}</strong><div class='small text-muted'>{$fromType}</div>" .
                           "<div class='small text-muted'>To:</div>" .
                           "<strong>{$toName}</strong><div class='small text-muted'>{$toType}</div>";
                })
                ->addColumn('status_badge', function($referral) {
                    $badges = $referral->status_badge;
                    
                    if ($referral->approval_status === 'approved') {
                        $badges .= ' <span class="badge bg-success mt-1">Approved</span>';
                    } elseif ($referral->approval_status === 'rejected') {
                        $badges .= ' <span class="badge bg-danger mt-1">Rejected</span>';
                    } else {
                        $badges .= ' <span class="badge bg-warning mt-1">Pending Approval</span>';
                    }
                    
                    if (($referral->approval_status === 'rejected' || $referral->status === 'rejected') && !empty($referral->rejection_reason)) {
                        $badges .= '<div class="mt-1 text-danger small text-wrap" style="white-space: normal; min-width: 140px; max-width: 240px; line-height: 1.25; font-size: 11px;">' .
                                   '<strong>Reason:</strong> ' . e($referral->rejection_reason) . 
                                   '</div>';
                    }
                    
                    return $badges;
                })
                ->addColumn('approved_by', function($referral) {
                    if ($referral->approval_status === 'approved') {
                        $name = $referral->approved_by_name;
                        $date = $referral->approved_at ? $referral->approved_at->format('d M Y H:i') : null;
                        if ($name) {
                            return "<div><strong>{$name}</strong></div>" .
                                   ($date ? "<small class='text-muted'>{$date}</small>" : "");
                        }
                        return '<span class="badge bg-success">Approved</span>';
                    } elseif ($referral->approval_status === 'rejected') {
                        $name = $referral->rejected_by_name;
                        $date = $referral->rejected_at ? $referral->rejected_at->format('d M Y H:i') : null;
                        if ($name) {
                            return "<div><strong class='text-danger'>{$name}</strong></div>" .
                                   "<small class='text-danger'>Rejected" . ($date ? " ({$date})" : "") . "</small>";
                        }
                        return '<span class="badge bg-danger">Rejected</span>';
                    }
                    return '<span class="text-muted">Pending</span>';
                })
                ->addColumn('date', function($referral) {
                    return $referral->created_at->format('d M Y H:i');
                })
                ->addColumn('action', function($referral) {
                    $actions = '<div class="btn-group">';
                    $actions .= '<a href="' . route('referrals.show', $referral->id) . '" class="btn btn-sm btn-info" title="View Details"><i class="ti-eye"></i></a>';
                    $actions .= '<a href="' . route('referrals.pdf', $referral->id) . '" class="btn btn-sm btn-primary" title="Download PDF" target="_blank"><i class="ti-download"></i></a>';

                    $actor = Auth::guard('staff')->user() ?? Auth::user();
                    $canApprove = $actor && $actor->can('referral.approve');
                    $canReject  = $actor && $actor->can('referral.reject');

                    if ($referral->approval_status === 'pending') {
                        if ($canApprove) {
                            $actions .= '<button type="button" class="btn btn-sm btn-success" title="Approve" onclick="showApproveModal('.$referral->id.')"><i class="ti-check"></i></button>';
                        }
                        if ($canReject) {
                            $actions .= '<button type="button" class="btn btn-sm btn-danger" title="Reject" onclick="showRejectModal('.$referral->id.')"><i class="ti-close"></i></button>';
                        }
                    }
                    $actions .= '</div>';
                    return $actions;
                })
                ->rawColumns(['referral_info', 'patient_info', 'facility_info', 'status_badge', 'approved_by', 'action'])
                ->make(true);
        }

        // Get initial statistics for all referrals (admin sees everything)
        $stats = [
            'total' => ServiceReferral::count(),
            'accepted' => ServiceReferral::where('approval_status', 'approved')->count(),
            'completed' => ServiceReferral::where('status', '!=', 'pending')->count(),
            'pending' => ServiceReferral::where('approval_status', 'pending')->count(),
        ];

        $programs = \App\Models\Program::active()->orderBy('name')->get();
        $facilities = \App\Models\Facility::orderBy('name')->get();

        return view('referrals.index', compact('stats', 'programs', 'facilities'));
    }

    /**
     * Display the specified referral.
     */
    public function show($id)
    {
        $referral = ServiceReferral::with([
            'encounter.patient',
            'fromFacility', 
            'toFacility', 
            'serviceItem',
            'authorization',
            'encounter.consultations.diagnoses.icdCode',
            'encounter.consultations.prescriptions.prescriptionItems.drug',
            'encounter.vitalSigns',
            'encounter.actions',
            'encounter.serviceOrders.serviceOrderItems'
        ])->findOrFail($id);

        // Determine if this is an outgoing referral (from current user's facility if they have one)
        $authUser = Auth::guard('staff')->user() ?? Auth::user();
        $facilityId = $authUser->facility_id ?? null;
        $isOutgoing = $facilityId
            ? $referral->from_facility_id == $facilityId
            : true; // Admin sees all as outgoing by default

        // Process encounter data for tabs
        $vitalSigns = $referral->encounter ? $referral->encounter->vitalSigns : collect([]);
        $consultations = $referral->encounter ? $referral->encounter->consultations : collect([]);
        $actions = $referral->encounter ? $referral->encounter->actions : collect([]);

        // Process medications (prescriptions)
        $medications = [];
        $pharmacyTotal = 0;
        if ($referral->encounter && $referral->encounter->consultations->count() > 0) {
            foreach ($referral->encounter->consultations as $consultation) {
                if ($consultation->prescriptions->count() > 0) {
                    foreach ($consultation->prescriptions as $prescription) {
                        if ($prescription->prescriptionItems->count() > 0) {
                            foreach ($prescription->prescriptionItems as $item) {
                                $cost = ($item->drug->price ?? 0) * ($item->quantity ?? 0);
                                $pharmacyTotal += $cost;
                                $medications[] = [
                                    'drug' => $item->drug,
                                    'item' => $item,
                                    'cost' => $cost,
                                    'dispensing_status' => $item->dispensing_status ?? 'pending'
                                ];
                            }
                        }
                    }
                }
            }
        }

        // Process laboratory tests
        $laboratoryTests = [];
        $labTotal = 0;
        if ($referral->encounter && $referral->encounter->serviceOrders->count() > 0) {
            foreach ($referral->encounter->serviceOrders as $order) {
                if ($order->serviceItem && $order->serviceItem->type === 'Laboratory') {
                    $price = $order->serviceItem->price ?? 0;
                    $labTotal += $price;
                    $laboratoryTests[] = [
                        'service' => $order->serviceItem,
                        'order' => $order,
                        'price' => $price,
                        'status' => $order->status ?? 'pending'
                    ];
                }
            }
        }

        // Process other services
        $services = [];
        $servicesTotal = 0;
        if ($referral->encounter && $referral->encounter->serviceOrders->count() > 0) {
            foreach ($referral->encounter->serviceOrders as $order) {
                if ($order->serviceItem && $order->serviceItem->type !== 'Laboratory') {
                    $price = $order->serviceItem->price ?? 0;
                    $servicesTotal += $price;
                    $services[] = [
                        'service' => $order->serviceItem,
                        'order' => $order,
                        'price' => $price,
                        'status' => $order->status ?? 'pending'
                    ];
                }
            }
        }

        $totalAmount = $pharmacyTotal + $labTotal + $servicesTotal;
        $facilities = Facility::orderBy('name')->orderBy('type')->get();

        return view('referrals.show', compact(
            'referral', 
            'isOutgoing',
            'vitalSigns',
            'consultations', 
            'actions',
            'medications',
            'laboratoryTests',
            'services',
            'pharmacyTotal',
            'labTotal',
            'servicesTotal',
            'totalAmount',
            'facilities'
        ));
    }

    /**
     * Change the destination facility for a referral.
     */
    public function updateDestination(Request $request, $id)
    {
        $validated = $request->validate([
            'to_facility_id' => 'required|integer|exists:facilities,id',
        ]);

        $referral = ServiceReferral::findOrFail($id);
        $destination = Facility::findOrFail($validated['to_facility_id']);
        $oldDestination = $referral->toFacility;

        if ((int) $destination->id === (int) $referral->from_facility_id) {
            return back()->withErrors([
                'to_facility_id' => 'The destination facility must be different from the referring facility.',
            ])->withInput();
        }

        if ($request->boolean('apply_to_all_same_destination')) {
            $updatedCount = ServiceReferral::where('to_facility_id', $referral->to_facility_id)
                ->where('referral_type', ServiceReferral::TYPE_PATIENT)
                ->where('status', ServiceReferral::STATUS_PENDING)
                ->where('approval_status', 'approved')
                ->whereNull('service_item_id')
                ->update([
                    'to_facility_id' => $destination->id,
                    'updated_at' => now(),
                ]);

            return redirect()->route('referrals.index')
                ->with('success', "Destination changed for {$updatedCount} active referrals from " . ($oldDestination->name ?? 'the previous facility') . ' to ' . $destination->name . ' (' . ($destination->type ?: 'Type not set') . ').');
        }

        $referral->update(['to_facility_id' => $destination->id]);

        return redirect()->route('referrals.index')
            ->with('success', 'Referral destination changed to ' . $destination->name . ' (' . ($destination->type ?: 'Type not set') . ').');
    }

    public function approve(Request $request, $id)
    {
        $referral = ServiceReferral::findOrFail($id);
        $referral->approval_status = 'approved';
        $referral->approved_by = Auth::id();
        $referral->approved_at = now();
        $referral->save();

        return redirect()->route('referrals.index')->with('success', 'Referral approved successfully.');
    }

    public function reject(Request $request, $id)
    {
        $request->validate([
            'rejection_reason' => 'required|string|max:1000'
        ]);

        $referral = ServiceReferral::findOrFail($id);
        $referral->approval_status = 'rejected';
        $referral->rejected_by = Auth::id();
        $referral->rejected_at = now();
        $referral->rejection_reason = $request->rejection_reason;
        $referral->save();

        return redirect()->route('referrals.index')->with('success', 'Referral rejected successfully.');
    }

    public function downloadPdf($id)
    {
        $referral = ServiceReferral::with([
            'encounter.patient.enrolleeDetails',
            'fromFacility',
            'toFacility',
            'authorization',
            'serviceItem',
            'encounter.consultations.diagnoses.icdCode',
            'encounter.serviceOrders.serviceOrderItems.serviceItem',
        ])->findOrFail($id);

        $data = [
            'referral' => $referral,
        ];

        $pdf = app('dompdf.wrapper')->loadView('referrals._referral_pdf', $data);

        if (request()->has('download')) {
            return $pdf->download("referral_{$id}.pdf");
        }

        return $pdf->stream("referral_{$id}.pdf");
    }
}
