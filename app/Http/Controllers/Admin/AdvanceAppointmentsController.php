<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceSubcategory;
use App\Models\ServiceCityPrice;
use App\Models\City;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Yajra\DataTables\DataTables;
use App\Models\TeamMember;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\AdvanceAppointmentsExport;
use Maatwebsite\Excel\Facades\Excel;

class AdvanceAppointmentsController extends Controller
{
    protected $error_message, $exception_error_code, $validator_error_code, $controller_name;

    public function __construct()
    {
        $this->error_message = config('custom.common_error_message');
        $this->exception_error_code = config('custom.exception_error_code');
        $this->validator_error_code = config('custom.validator_error_code');
        $this->controller_name = "Admin/AdvanceAppointmentsController";
    }

    public function index(Request $request)
    {
        $function_name = 'index';
        try {
            $teamMembers = TeamMember::where('status', 1)->get();
            $cities = City::select('id', 'name')->where('status', 0)->get();

            $month = $request->has('month') ? $request->month : date('m');
            $year = $request->has('year') ? $request->year : date('Y');

            $query = Appointment::query();
            if ($month != 'all') {
                $query->whereMonth('appointment_date', $month);
            }
            if ($year != 'all') {
                $query->whereYear('appointment_date', $year);
            }

            // Statistics based on filtered query
            $totalAppointments = (clone $query)->count();
            $pendingAppointments = (clone $query)->where('status', 1)->count();
            $assignedAppointments = (clone $query)->where('status', 2)->count();
            $completedAppointments = (clone $query)->where('status', 3)->count();
            $todayAppointments = Appointment::whereDate('appointment_date', today()->toDateString())->count();
            $tomorrowAppointments = Appointment::whereDate('appointment_date', today()->addDay()->toDateString())->count();
            $rejectedAppointments = (clone $query)->where('status', 4)->count();

            // Calculate total revenue for filtered completed appointments
            $totalRevenue = (clone $query)->where('status', 3)->get()->sum(function ($appointment) {
                return (float) ($appointment->services_data['summary']['grand_total'] ?? 0);
            });

            // Calculate company revenue for filtered completed appointments
            $companyRevenue = (clone $query)->where('status', 3)->sum('company_amount');

            return view('admin.advance-appointments.index', compact(
                'teamMembers',
                'cities',
                'totalAppointments',
                'pendingAppointments',
                'assignedAppointments',
                'completedAppointments',
                'totalRevenue',
                'companyRevenue',
                'todayAppointments',
                'tomorrowAppointments',
                'rejectedAppointments',
                'month',
                'year'
            ));
        } catch (\Exception $e) {
            logCatchException($e, $this->controller_name, $function_name);
            return response()->json(['error' => $this->error_message], $this->exception_error_code);
        }
    }

    public function create()
    {
        try {

            $cities = City::select('id', 'name')->where('status', 0)->get();

            return view('admin.advance-appointments.create', compact('cities'));
        } catch (\Exception $e) {
            dd($e->getMessage());
        }
    }

    public function getCityServices($cityId)
    {
        $records = \App\Models\ServiceCityMaster::where('city_id', $cityId)
            ->where('status', 1)
            ->get();

        if ($records->isEmpty()) {
            return response()->json([]);
        }

        $categories = \App\Models\ServiceCategory::whereIn('id', $records->pluck('category_id'))->get();
        $subCategories = \App\Models\ServiceSubcategory::whereIn('id', $records->pluck('sub_category_id')->filter())->get();
        $services = \App\Models\ServiceMaster::whereIn('id', $records->pluck('service_master_id'))->get();

        $variants = \App\Models\ServiceMasterVariant::whereIn('service_master_id', $services->pluck('id'))->get();
        $variantPrices = \App\Models\ServiceCityVariantPrice::where('city_id', $cityId)
            ->whereIn('service_master_id', $services->pluck('id'))
            ->get();

        $data = [];

        foreach ($categories as $category) {
            $data[$category->id] = [
                'id' => $category->id,
                'name' => $category->name,
                'services' => [],
                'subcategories' => []
            ];
        }

        foreach ($records as $record) {
            $service = $services->where('id', $record->service_master_id)->first();
            if (!$service) continue;

            $serviceData = [
                'id' => $service->id,
                'name' => $service->name,
                'price' => $record->price,
                'discount_price' => $record->discount_price,
                'duration' => $service->duration,
                'has_variants' => $service->has_variants,
                'variants' => []
            ];

            if ($service->has_variants) {
                $serviceVariants = $variants->where('service_master_id', $service->id);
                foreach ($serviceVariants as $v) {
                    $vp = $variantPrices->where('variant_id', $v->id)->first();
                    $serviceData['variants'][] = [
                        'id' => $v->id,
                        'name' => $v->name,
                        'price' => $vp ? $vp->price : $v->price,
                        'discount_price' => $vp ? $vp->discount_price : $v->discount_percentage,
                        'duration' => $v->duration
                    ];
                }
            }

            if (!$record->sub_category_id) {
                $data[$record->category_id]['services'][] = $serviceData;
            } else {
                if (!isset($data[$record->category_id]['subcategories'][$record->sub_category_id])) {
                    $sub = $subCategories->where('id', $record->sub_category_id)->first();
                    if (!$sub) continue;

                    $data[$record->category_id]['subcategories'][$record->sub_category_id] = [
                        'id' => $sub->id,
                        'name' => $sub->name,
                        'services' => []
                    ];
                }
                $data[$record->category_id]['subcategories'][$record->sub_category_id]['services'][] = $serviceData;
            }
        }

        return response()->json($data);
    }


    public function edit($id)
    {
        try {

            $appointment = Appointment::findOrFail(decryptId($id));
            $cities = City::select('id', 'name')->where('status', 0)->get();

            return view('admin.advance-appointments.edit', compact(
                'appointment',
                'cities'
            ));
        } catch (\Exception $e) {
            dd($e->getMessage());
        }
    }

    public function view($id)
    {
        try {

            $appointment = Appointment::leftJoin('cities as ct', 'ct.id', '=', 'appointments.city_id')
                ->select('appointments.*', 'ct.name as city_name')
                ->where('appointments.id', $id)
                ->firstOrFail();

            $servicesJson = $appointment->services_data ?? [];

            $client      = $servicesJson['client'] ?? [];
            $appData     = $servicesJson['appointment'] ?? [];
            $services    = $servicesJson['services'] ?? [];
            $summary     = $servicesJson['summary'] ?? [];

            $memberIds = $appointment->assigned_to
                ? explode(',', $appointment->assigned_to)
                : [];

            $memberIds = array_map('intval', $memberIds);

            $teamMembers = TeamMember::whereIn('id', $memberIds)
                ->select('name', 'experience_years')
                ->get()
                ->map(function($m) {
                    return $m->name . ' (' . ($m->experience_years ?? 0) . ' Yr Exp)';
                })
                ->toArray();

            $walletTx = \App\Models\WalletTransaction::where('reference_id', $appointment->id)
                ->where('type', 'debit')
                ->where('description', 'like', '%Booking%')
                ->first();
            $walletUsed = $walletTx ? $walletTx->amount : 0;
            
            $user = \App\Models\User::where('mobile_number', $appointment->phone)->first();
            $walletBalance = $user ? $user->wallet_balance : 0;
            
            $couponCode = null;
            $couponUsage = \App\Models\CouponUsage::where('appointment_id', $appointment->id)->first();
            if ($couponUsage) {
                $coupon = \App\Models\CouponCode::find($couponUsage->coupon_id);
                $couponCode = $coupon ? $coupon->code : null;
            }

            return response()->json([
                'data' => [
                    'id'              => $appointment->id,
                    'order_number'    => $appointment->order_number,
                    'first_name'    => $appointment->first_name,
                    'last_name'    => $appointment->last_name,
                    'phone'    => $appointment->phone,
                    'email'    => $appointment->email,
                    'appointment_date'    => $appointment->appointment_date,
                    'appointment_time'    => $appointment->appointment_time,
                    'service_address'    => $appointment->service_address,
                    'special_notes'    => $appointment->special_notes,
                    'status'          => $appointment->status,
                    'company_amount'  => $appointment->company_amount,
                    'city_name'       => $appointment->city_name,
                    'created_at'      => $appointment->created_at,
                    'updated_at'      => $appointment->updated_at,
                    'payment_type'              => $appointment->payment_type,
                    'user_payment_status'       => $appointment->user_payment_status,
                    'beautician_payment_status' => $appointment->beautician_payment_status,

                    'client'          => $client,
                    'appointment'     => $appData,
                    'services'        => $services,
                    'summary'         => $summary,

                    'team_members'    => $teamMembers,
                    'wallet_used'     => $walletUsed,
                    'wallet_balance'  => $walletBalance,
                    'coupon_code'     => $couponCode,
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function viewReview($id)
    {
        try {
            $reviews = \App\Models\CustomerReview::query()
                ->leftJoin('service_categories as sc', 'sc.id', '=', 'customer_reviews.category_id')
                ->where('customer_reviews.appointment_id', $id)
                ->select('customer_reviews.*', 'sc.name as category_name')
                ->get();

            if ($reviews->isEmpty()) {
                return response()->json(['error' => 'No review found for this appointment.'], 404);
            }

            $firstReview = $reviews->first();
            $photos = $firstReview->photos ? (is_string($firstReview->photos) ? json_decode($firstReview->photos, true) : $firstReview->photos) : [];
            if (!is_array($photos)) $photos = [];
            $fullPhotoUrls = array_map(function ($photo) {
                return asset('uploads/review/photos/' . $photo);
            }, $photos);

            $categoryRatings = $reviews->map(function ($review) {
                return [
                    'category_id' => $review->category_id,
                    'category_name' => $review->category_name,
                    'rating' => (float) $review->rating,
                ];
            });

            // Re-use logic for beautician
            $appointment = Appointment::find($id);
            $beautician = null;
            if ($appointment && !empty($appointment->assigned_to)) {
                $assignedIds = explode(',', $appointment->assigned_to);
                $firstBeautician = \App\Models\TeamMember::find($assignedIds[0]);
                if ($firstBeautician) {
                    $beautician = [
                        'name' => $firstBeautician->name,
                        'role' => $firstBeautician->role ?? 'Beautician',
                        'photo' => $firstBeautician->icon ? asset('uploads/team-member/' . $firstBeautician->icon) : asset('assets/images/default-avatar.png'),
                    ];
                }
            }

            $data = [
                'appointment_id' => $firstReview->appointment_id,
                'overall_rating' => (float) $firstReview->overall_rating,
                'review' => $firstReview->review,
                'photos' => $fullPhotoUrls,
                'category_ratings' => $categoryRatings,
                'beautician' => $beautician,
                'created_at' => $firstReview->created_at ? new \DateTime($firstReview->created_at) : null,
                'customer_name' => $firstReview->customer_name
            ];

            return response()->json(['data' => $data], 200);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getDataAppointments(Request $request)
    {
        $function_name = 'getDataAppointments';
        try {
            if ($request->ajax()) {
                $appointments = Appointment::query()
                    ->leftJoin('service_categories as sc', 'sc.id', '=', 'appointments.service_category_id')
                    ->leftJoin('cities as c', 'appointments.city_id', '=', 'c.id')
                    ->select(
                        'appointments.*',
                        'sc.name as service_category_name'
                    )
                    ->orderBy('appointments.appointment_date', 'DESC');

                // Only apply month/year filter if we are NOT filtering by a specific date or type (stat box that defines a date)
                if (!$request->appointment_date && !in_array($request->filter_type, ['today', 'tomorrow'])) {
                    if ($request->month && $request->month != 'all') {
                        $appointments->whereMonth('appointments.appointment_date', $request->month);
                    }

                    if ($request->year && $request->year != 'all') {
                        $appointments->whereYear('appointments.appointment_date', $request->year);
                    }
                }

                if ($request->filter_type) {
                    if ($request->filter_type == 'today') {
                        $appointments->whereDate('appointments.appointment_date', today()->toDateString());
                    } elseif ($request->filter_type == 'tomorrow') {
                        $appointments->whereDate('appointments.appointment_date', today()->addDay()->toDateString());
                    } elseif ($request->filter_type == 'unassigned') {
                        $appointments->where(function($q) {
                            $q->whereNull('appointments.assigned_to')->orWhere('appointments.assigned_to', '');
                        });
                    } elseif (in_array($request->filter_type, ['1', '2', '3', '4'])) {
                        $appointments->where('appointments.status', $request->filter_type);
                    } elseif ($request->filter_type == 'pending') {
                        $appointments->where('appointments.status', 1);
                    }
                    // 'total' is handled by not adding any additional where clauses here
                }

                if ($request->status !== null && $request->status !== '') {
                    $appointments->where('appointments.status', $request->status);
                }

                if ($request->has('order_no') && $request->order_no != '') {
                    $appointments->where('appointments.order_number', 'like', '%' . $request->order_no . '%');
                }

                if ($request->appointment_date) {
                    $appointments->whereDate('appointments.appointment_date', $request->appointment_date);
                }

                if ($request->appointment_time) {
                    $appointments->whereTime('appointments.appointment_time', $request->appointment_time);
                }

                if ($request->created_date) {
                    $appointments->whereDate('appointments.created_at', $request->created_date);
                }

                if ($request->city_id) {
                    $appointments->where('appointments.city_id', $request->city_id);
                }

                if ($request->team_member_id) {
                    $appointments->whereRaw("FIND_IN_SET(?, appointments.assigned_to)", [$request->team_member_id]);
                }

                return DataTables::of($appointments)
                    ->editColumn('order_number', function ($appointment) {
                        $shortOrder = substr($appointment->order_number, 0, 4) . '...' . substr($appointment->order_number, -3);
                        return '<div class="d-flex align-items-center gap-1">
                                    <span class="d-none">' . $appointment->order_number . '</span>
                                    <span class="fw-bolder text-primary copy-order-btn" data-order="' . $appointment->order_number . '" title="Click to copy: ' . $appointment->order_number . '" style="letter-spacing: 0.5px; font-size: 0.9rem; cursor:pointer;">' . $shortOrder . '</span>
                                </div>';
                    })
                    ->addColumn('service_name', function ($appointment) {
                        $serviceNames = [];
                        if (!empty($appointment->service_id)) {
                            $serviceIds = explode(',', $appointment->service_id);
                            $services = Service::whereIn('id', $serviceIds)->pluck('name')->toArray();
                            $serviceNames = $services;
                        }
                        return implode(', ', $serviceNames);
                    })
                    ->addColumn('assigned_to_name', function ($appointment) {
                        $memberNames = [];
                        if (!empty($appointment->assigned_to)) {
                            $memberIds = explode(',', $appointment->assigned_to);
                            $members = TeamMember::whereIn('id', $memberIds)->pluck('name')->toArray();
                            
                            $html = '<div class="d-flex flex-wrap gap-25">';
                            foreach($members as $name) {
                                $html .= '<span class="badge rounded-pill bg-light-primary text-primary border-primary" style="padding: 0.6em 1.2em; font-weight: 700; font-size: 0.95rem;">
                                            <i class="bi bi-person-fill me-50" style="font-size: 1.1rem;"></i> ' . $name . '
                                         </span>';
                            }
                            $html .= '</div>';
                            return $html;
                        }
                        return '<span class="badge rounded-pill bg-light-secondary text-secondary" style="padding: 0.6em 1.2em; font-size: 0.95rem;">
                                    <i class="bi bi-person-x me-50" style="font-size: 1.1rem;"></i> Not Assigned
                                </span>';
                    })
                    ->addColumn('schedule', function ($appointment) {
                        $date = \Carbon\Carbon::parse($appointment->appointment_date)->format('d-m-Y');
                        $time = !empty($appointment->appointment_time) ? \Carbon\Carbon::parse($appointment->appointment_time)->format('h:i A') : '';
                        return '<div style="line-height: 1.2;"><b>'.$date.'</b><br><span class="text-muted" style="font-size: 0.95rem; font-weight: 600;">'.$time.'</span></div>';
                    })
                    ->addColumn('grand_total', function ($appointment) {
                        $grandTotal = 0;
                        if (!empty($appointment->services_data) && isset($appointment->services_data['summary']['grand_total'])) {
                            $grandTotal = (float) $appointment->services_data['summary']['grand_total'];
                        }

                        if ($grandTotal <= 1500) {
                            $defaultPercent = 20;
                        } elseif ($grandTotal <= 2500) {
                            $defaultPercent = 25;
                        } else {
                            $defaultPercent = 30;
                        }

                        return '<div class="grand-total-generator" data-id="' . $appointment->id . '" data-total="' . $grandTotal . '">
                                    <div class="total-amount-text">₹' . number_format($grandTotal, 2) . '</div>
                                    <div class="comp-control-bar">
                                        <div class="comp-percent-box">
                                            <input type="number" step="0.01" min="0" max="100" class="comp-percent-input" value="' . $defaultPercent . '" title="Company Percentage">
                                            <span class="comp-percent-symbol">%</span>
                                        </div>
                                        <button type="button" class="btn-generate-comp-amount" title="Generate Company Amount">
                                            <i class="bi bi-lightning-charge-fill"></i>
                                            <span>Generate</span>
                                        </button>
                                    </div>
                                </div>';
                    })
                    ->addColumn('company_amount', function ($appointment) {
                        return '<div class="editable-amount-wrapper" data-id="'.$appointment->id.'">
                                    <span class="amount-display fw-bolder text-primary" style="cursor: pointer; border-bottom: 1px dashed #7367f0;">₹' . number_format($appointment->company_amount ?? 0, 2) . '</span>
                                    <input type="number" step="0.01" class="form-control form-control-sm amount-input d-none" value="'.($appointment->company_amount ?? 0).'" style="width: 100px; display: inline-block;">
                                </div>';
                    })
                    ->addColumn('status', function ($appointment) {
                        $statusBadge = '';
                        switch ($appointment->status) {
                            case '1':
                                $statusBadge = '<span class="badge badge-glow bg-warning text-dark">Pending</span>';
                                break;
                            case '2':
                                $statusBadge = '<span class="badge badge-glow bg-info text-dark">Assigned</span>';
                                break;
                            case '3':
                                $statusBadge = '<span class="badge badge-glow bg-success">Completed</span>';
                                break;
                            case '4':
                                $statusBadge = '<span class="badge badge-glow bg-danger">Rejected</span>';
                                break;
                            default:
                                $statusBadge = '<span class="badge badge-glow bg-secondary">Unknown</span>';
                        }

                        $dropdown = '<div class="dropdown">
                            <button type="button" class="btn btn-sm dropdown-toggle hide-arrow p-0" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
                                ' . $statusBadge . '
                            </button>
                            <div class="dropdown-menu dropdown-menu-end shadow" style="background-color: #ffffff !important; z-index: 9999;">
                                <a class="dropdown-item status-change" href="javascript:void(0);" data-id="' . $appointment->id . '" data-change-status="1">
                                    <i class="bi bi-clock-history me-50 text-warning"></i>
                                    <span>Pending</span>
                                </a>
                                <a class="dropdown-item status-change" href="javascript:void(0);" data-id="' . $appointment->id . '" data-change-status="2">
                                    <i class="bi bi-person-check me-50 text-info"></i>
                                    <span>Assigned</span>
                                </a>
                                <a class="dropdown-item status-change" href="javascript:void(0);" data-id="' . $appointment->id . '" data-change-status="3">
                                    <i class="bi bi-check2-circle me-50 text-success"></i>
                                    <span>Completed</span>
                                </a>
                                <a class="dropdown-item status-change" href="javascript:void(0);" data-id="' . $appointment->id . '" data-change-status="4">
                                    <i class="bi bi-x-circle me-50 text-danger"></i>
                                    <span>Rejected</span>
                                </a>
                            </div>
                        </div>';

                        return $dropdown;
                    })
                    ->addColumn('payment_type', function ($appointment) {
                        $type = $appointment->payment_type ?? 'cash';
                        if ($type === 'online') {
                            return '<span class="badge-payment-type" 
                                        data-id="' . $appointment->id . '" 
                                        data-type="online"
                                        style="cursor:pointer; display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:50px; background:linear-gradient(135deg,#00c6ff,#0072ff); color:#fff; font-weight:700; font-size:0.82rem; box-shadow:0 3px 8px rgba(0,114,255,0.3);">
                                        <i class="bi bi-credit-card-2-front"></i> Online
                                    </span>';
                        }
                        return '<span class="badge-payment-type" 
                                    data-id="' . $appointment->id . '" 
                                    data-type="cash"
                                    style="cursor:pointer; display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:50px; background:linear-gradient(135deg,#28c76f,#20a760); color:#fff; font-weight:700; font-size:0.82rem; box-shadow:0 3px 8px rgba(40,199,111,0.3);">
                                    <i class="bi bi-cash-coin"></i> Cash
                                </span>';
                    })
                    ->addColumn('user_payment_status', function ($appointment) {
                        $statusBadge = '';
                        switch ($appointment->user_payment_status) {
                            case 'paid':
                                $statusBadge = '<span class="badge badge-glow bg-success">Paid</span>';
                                break;
                            case 'failed':
                                $statusBadge = '<span class="badge badge-glow bg-danger">Failed</span>';
                                break;
                            default:
                                $statusBadge = '<span class="badge badge-glow bg-warning text-dark">Pending</span>';
                        }
                        return '<div class="dropdown">
                            <button type="button" class="btn btn-sm dropdown-toggle hide-arrow p-0" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
                                ' . $statusBadge . '
                            </button>
                            <div class="dropdown-menu dropdown-menu-end shadow" style="background-color: #ffffff !important; z-index: 9999;">
                                <a class="dropdown-item status-change-user" href="javascript:void(0);" data-id="' . $appointment->id . '" data-status="pending"><i class="bi bi-clock me-50 text-warning"></i><span>Pending</span></a>
                                <a class="dropdown-item status-change-user" href="javascript:void(0);" data-id="' . $appointment->id . '" data-status="paid"><i class="bi bi-check-circle me-50 text-success"></i><span>Paid</span></a>
                                <a class="dropdown-item status-change-user" href="javascript:void(0);" data-id="' . $appointment->id . '" data-status="failed"><i class="bi bi-x-circle me-50 text-danger"></i><span>Failed</span></a>
                            </div>
                        </div>';
                    })
                    ->addColumn('beautician_payment_status', function ($appointment) {
                        $statusBadge = ($appointment->beautician_payment_status == 'paid') 
                                        ? '<span class="badge badge-glow bg-success">Paid</span>' 
                                        : '<span class="badge badge-glow bg-warning text-dark">Pending</span>';

                        return '<div class="dropdown">
                            <button type="button" class="btn btn-sm dropdown-toggle hide-arrow p-0" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
                                ' . $statusBadge . '
                            </button>
                            <div class="dropdown-menu dropdown-menu-end shadow" style="background-color: #ffffff !important; z-index: 9999;">
                                <a class="dropdown-item status-change-beautician" href="javascript:void(0);" data-id="' . $appointment->id . '" data-status="pending"><i class="bi bi-clock me-50 text-warning"></i><span>Pending</span></a>
                                <a class="dropdown-item status-change-beautician" href="javascript:void(0);" data-id="' . $appointment->id . '" data-status="paid"><i class="bi bi-check-circle me-50 text-success"></i><span>Paid</span></a>
                            </div>
                        </div>';
                    })
                    ->addColumn('action', function ($appointment) {
                        $action_array = [
                            'is_simple_action' => 1,
                            'delete_id' => $appointment->id,
                            'edit_route' => route('admin.advance-appointments.edit', encryptId($appointment->id)),
                            // 'current_status' => $appointment->status,
                            'hidden_id' => $appointment->id,
                            'assign_id' => $appointment->id,
                            'view_id' => $appointment->id,
                            'pdf_id' => $appointment->id,
                            'current_members' => $appointment->assigned_to,
                            'review_appointment_id' => $appointment->status == 3 ? $appointment->id : null,
                        ];
                        return view('admin.render-view.datable-action', [
                            'action_array' => $action_array
                        ])->render();
                    })
                    ->rawColumns(['action', 'order_number', 'service_name', 'status', 'assigned_to_name', 'company_amount', 'grand_total', 'schedule', 'payment_type', 'user_payment_status', 'beautician_payment_status'])
                    ->make(true);
            }
        } catch (\Exception $e) {
            logCatchException($e, $this->controller_name, $function_name);
            return response()->json(['error' => $this->error_message], $this->exception_error_code);
        }
    }

    public function store(Request $request)
    {
        $id = $request->input('edit_value', 0);

        try {
            $rules = [
                'city_id'             => 'required|integer|exists:cities,id',
                'service_category_id' => 'nullable|integer|exists:service_categories,id',
                // 'service_id'          => 'required|array',
                // 'service_id.*'        => 'integer|exists:services,id',
                'first_name'          => 'required|string|max:50',
                'last_name'           => 'nullable|string|max:50',
                'email'               => 'nullable|email|max:100',
                'phone'               => 'nullable|string|max:20',
                'price'               => 'nullable|numeric',
                'discount_price'      => 'nullable|numeric',
                'service_address'     => 'nullable|string|max:255',
                'appointment_date'    => 'nullable|date',
                'appointment_time'    => 'nullable',
                'special_notes'       => 'nullable|string',
                'status'              => 'required|in:1,2,3,4', // 1=Pending, 2=Assigned, 3=Completed, 4=Rejected
                'assigned_to'         => 'nullable|string|max:150',
                'assigned_by'         => 'nullable|string|max:100',
                'company_amount'      => 'nullable|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                logValidationException($this->controller_name, 'store', $validator);
                return response()->json(['message' => $validator->errors()->first()], $this->validator_error_code);
            }

            $servicesJson = json_decode($request->services_json, true);
            $serviceIds = [];
            if(isset($servicesJson['services'])){
                foreach($servicesJson['services'] as $srv) {
                    if(isset($srv['service_master_id']) && $srv['type'] == 'service') {
                        $serviceIds[] = $srv['service_master_id'];
                    }
                }
            }
            $serviceIdsString = implode(',', array_unique($serviceIds));

            $orderNumber = '#BD' . Str::upper(Str::random(8));

            $data = [
                'city_id' => $request->city_id,
                'service_category_id' => $request->service_category_id,
                'service_sub_category_id' => $request->service_sub_category_id,
                'service_id'          => $serviceIdsString,
                'order_number'        => $orderNumber,
                'first_name'          => $request->first_name,
                'last_name'           => $request->last_name,
                'email'               => $request->email,
                'phone'               => $request->phone,
                'quantity'            => $request->quantity ?? 1,
                'price'               => isset($servicesJson['summary']['grand_total']) ? $servicesJson['summary']['grand_total'] : $request->price,
                'discount_price'      => isset($servicesJson['summary']['discount_amount']) ? $servicesJson['summary']['discount_amount'] : $request->discount_price,
                'service_address'     => $request->service_address,
                'appointment_date'    => $request->appointment_date,
                'appointment_time'    => $request->appointment_time,
                'special_notes'       => $request->special_notes,
                'services_data'      => $servicesJson,
                'status'              => $request->status,
                'company_amount'      => $request->company_amount,
                //'assigned_to'         => $request->assigned_to,
                //'assigned_by'         => $request->assigned_by,
            ];

            if ($id == 0) {
                Appointment::create($data);
                return response()->json(['success' => true, 'message' => "Appointment added successfully"]);
            } else {
                Appointment::where('id', $id)->update($data);
                return response()->json(['success' => true, 'message' => "Appointment updated successfully"]);
            }
        } catch (\Exception $e) {
            logCatchException($e, $this->controller_name, 'store');
            return response()->json(['error' => $this->error_message], $this->exception_error_code);
        }
    }


    public function changeStatus($id, $status)
    {
        $function_name = 'changeStatus';
        try {
            $appointment = Appointment::find($id);
            if ($appointment && $status == 3 && $appointment->status != 3) {
                // If it's being marked completed
                $user = \App\Models\User::where('mobile_number', $appointment->phone)->first();
                $userId = $user ? $user->id : null;
                $userName = $user ? $user->name : 'User';

                \App\Services\NotificationService::trigger($userId, 'order_completed', [
                    '{order_id}' => $appointment->order_number,
                    '{user_name}' => $userName
                ], $appointment->id);

                if ($user && $user->referred_by) {
                    // Check if this is their very first completed appointment after joining the app
                    $completedCount = Appointment::where('phone', $appointment->phone)
                        ->where('status', 3)
                        ->where('created_at', '>=', $user->created_at)
                        ->count();
                    if ($completedCount == 0) {
                        // Give referrer bonus
                        $referrer = \App\Models\User::find($user->referred_by);
                        if ($referrer) {
                            $referrerBonus = \App\Models\AppSetting::where('key', 'referral_reward_amount')->value('value') ?? 50;
                            if ($referrerBonus > 0) {
                                $referrer->increment('wallet_balance', $referrerBonus);
                                $wt = \App\Models\WalletTransaction::create([
                                    'user_id' => $referrer->id,
                                    'type' => 'credit',
                                    'amount' => $referrerBonus,
                                    'description' => 'Referral Bonus for ' . $user->name,
                                    'reference_id' => $user->id
                                ]);

                                \App\Services\NotificationService::trigger($referrer->id, 'referral_bonus', [
                                    '{amount}' => $referrerBonus,
                                    '{user_name}' => $referrer->name
                                ], $wt->id);
                            }
                        }
                    }
                }
            }
            
            if ($appointment && $status == 4 && $appointment->status != 4) {
                $user = \App\Models\User::where('mobile_number', $appointment->phone)->first();
                $userId = $user ? $user->id : null;
                $userName = $user ? $user->name : 'User';

                \App\Services\NotificationService::trigger($userId, 'order_cancelled', [
                    '{order_id}' => $appointment->order_number,
                    '{user_name}' => $userName
                ], $appointment->id);

                // Check if wallet was used
                $walletTx = \App\Models\WalletTransaction::where('reference_id', $appointment->id)
                    ->where('type', 'debit')
                    ->where('description', 'like', '%Booking ' . $appointment->order_number . '%')
                    ->first();
                    
                if ($walletTx) {
                    $user = \App\Models\User::find($walletTx->user_id);
                    if ($user) {
                        $refundAmount = $walletTx->amount;
                        $user->increment('wallet_balance', $refundAmount);
                        \App\Models\WalletTransaction::create([
                            'user_id' => $user->id,
                            'type' => 'credit',
                            'amount' => $refundAmount,
                            'description' => 'Refund for Cancelled Booking ' . $appointment->order_number,
                            'reference_id' => $appointment->id
                        ]);
                    }
                }
            }
            
            if ($appointment) {
                $appointment->status = $status;
                $appointment->save();
            }

            return response()->json(['message' => trans('admin_string.msg_status_change')]);
        } catch (\Exception $e) {
            logger()->error("$function_name: " . $e->getMessage());
            return response()->json(['error' => $this->error_message], $this->exception_error_code);
        }
    }

    public function destroy(int $id)
    {
        $function_name = 'destroy';
        try {
            $appointment = Appointment::where('id', $id)->first();
            if ($appointment) {
                $appointment->delete();

                return response()->json([
                    'message' => 'Appointment deleted successfully'
                ]);
            } else {
                logger()->error("$function_name: Failed to delete appointment not found.");
                return response()->json(['error' => 'Failed to delete appointment not found.'], 500);
            }
        } catch (\Exception $e) {
            logger()->error("$function_name: " . $e->getMessage());
            return response()->json(['error' => $this->error_message], $this->exception_error_code);
        }
    }

    public function AssignMember(Request $request)
    {
        $function_name = 'AssignMember';
        try {
            $memberString = implode(',', $request->members);
            Appointment::where('id', $request->value_id)->update([
                'assigned_to' => $memberString,
                'assigned_by' => 'Admin',
                'status' => 2
            ]);

            $appointment = Appointment::find($request->value_id);
            if ($appointment) {
                $user = \App\Models\User::where('mobile_number', $appointment->phone)->first();
                $userId = $user ? $user->id : null;
                $userName = $user ? $user->name : 'User';

                \App\Services\NotificationService::trigger($userId, 'order_assigned', [
                    '{order_id}' => $appointment->order_number,
                    '{user_name}' => $userName
                ], $appointment->id);
            }

            return response()->json(['message' => 'Team member assign successfully']);
        } catch (\Exception $e) {
            logger()->error("$function_name: " . $e->getMessage());
            return response()->json(['error' => $this->error_message], $this->exception_error_code);
        }
    }

    public function getSubcategories($categoryId)
    {
        try {
            $subcategories = ServiceSubcategory::where('service_category_id', $categoryId)
                ->where('status', 1)
                ->get();

            return response()->json($subcategories);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to sub category data');
        }
    }

    public function downloadPdf($id)
    {
        try {
            $appointment = Appointment::leftJoin('cities as ct', 'ct.id', '=', 'appointments.city_id')
                ->select('appointments.*', 'ct.name as city_name')
                ->where('appointments.id', $id)
                ->firstOrFail();

            $servicesData = $appointment->services_data;
            if (is_string($servicesData)) {
                $servicesData = json_decode($servicesData, true);
            }

            $services = isset($servicesData['services']) ? $servicesData['services'] : [];
            $summary = isset($servicesData['summary']) ? $servicesData['summary'] : null;

            $memberIds = $appointment->assigned_to ? explode(',', $appointment->assigned_to) : [];
            $teamMembers = TeamMember::whereIn('id', $memberIds)->pluck('name')->toArray();

            $data = [
                'appointment'   => $appointment,
                'services'      => $services,
                'summary'       => $summary,
                'team_members'  => $teamMembers,
            ];

            $pdf = PDF::loadView('admin.advance-appointments.pdf', $data)->setPaper('a4', 'portrait');

            $fileName = 'Invoice_'
                . ($appointment->order_number ?? 'APT')
                . '_'
                . (!empty($appointment->appointment_date)
                    ? \Carbon\Carbon::parse($appointment->appointment_date)->format('d-m-Y')
                    : date('d-m-Y'))
                . '.pdf';
            return $pdf->download($fileName);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to generate PDF: ' . $e->getMessage());
        }
    }

    public function updateAmount(Request $request)
    {
        try {
            $appointment = Appointment::findOrFail($request->id);
            $appointment->update([
                'company_amount' => $request->amount
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Amount updated successfully',
                'formatted_amount' => '₹' . number_format($request->amount, 2)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update amount: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updatePaymentType(Request $request)
    {
        try {
            $appointment = Appointment::findOrFail($request->id);
            $appointment->update([
                'payment_type' => $request->payment_type
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Payment type updated successfully',
                'payment_type' => $appointment->payment_type
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update payment type: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updatePaymentStatus(Request $request)
    {
        try {
            $appointment = Appointment::find($request->id);
            if ($appointment) {
                if ($request->type == 'user') {
                    $appointment->user_payment_status = $request->status;
                } elseif ($request->type == 'beautician') {
                    $appointment->beautician_payment_status = $request->status;
                }
                $appointment->save();
                return response()->json(['success' => true, 'message' => "Payment status updated successfully"]);
            }
            return response()->json(['success' => false, 'message' => "Appointment not found"]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }
    public function export(Request $request)
    {
        try {
            $month = $request->has('month') ? $request->month : date('m');
            $year = $request->has('year') ? $request->year : date('Y');

            $fileName = 'Appointments_Report_';
            if ($month != 'all') {
                $fileName .= date('F', mktime(0, 0, 0, $month, 1)) . '_';
            }
            if ($year != 'all') {
                $fileName .= $year;
            } else {
                $fileName .= 'All_Years';
            }
            $fileName .= '.xlsx';

            return Excel::download(new AdvanceAppointmentsExport($month, $year), $fileName);
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to export appointments: ' . $e->getMessage());
        }
    }
}
