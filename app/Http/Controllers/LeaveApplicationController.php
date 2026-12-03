<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\PublicHoliday;
use App\Models\LeaveType;
use App\Models\WorkingDay;
use App\Services\LeaveCalculationService;
use App\Services\LeaveLedgerService;
use App\Services\LeaveWorkflowService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LeaveApplicationController extends Controller
{
    public function __construct(
        protected LeaveCalculationService $calculationService,
        protected LeaveWorkflowService $workflowService,
        protected LeaveLedgerService $ledgerService
    ) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        $employee = $user->employee;

        if (!$employee) {
            return redirect()->route('dashboard')->with('error', 'No employee profile linked to your user account.');
        }

        $query = LeaveApplication::with(['leaveType', 'approvals.approver'])
            ->where('employee_id', $employee->id);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('leave_type_id')) {
            $query->where('leave_type_id', $request->leave_type_id);
        }

        $applications = $query->orderBy('created_at', 'desc')->paginate(15);
        $leaveTypes = $employee->leaveTypesForGender(LeaveType::where('is_active', true)->get());

        return view('leave.index', compact('applications', 'leaveTypes', 'employee'));
    }

    public function create()
    {
        $user = Auth::user();
        $employee = $user->employee;

        if (!$employee) {
            return redirect()->route('dashboard')->with('error', 'Employee profile not found.');
        }

        $leaveTypes = $employee->leaveTypesForGender(LeaveType::where('is_active', true)->get());

        $existingLeaveDates = [];
        $activeApplications = LeaveApplication::where('employee_id', $employee->id)
            ->whereIn('status', ['pending_team_lead', 'pending_manager', 'pending_hr', 'approved', 'cancellation_requested'])
            ->get(['start_date', 'end_date', 'status']);

        foreach ($activeApplications as $application) {
            $dateStatus = in_array($application->status, ['approved', 'cancellation_requested'], true)
                ? 'approved'
                : 'pending';

            foreach (CarbonPeriod::create($application->start_date, $application->end_date) as $date) {
                $dateKey = $date->toDateString();
                if (!isset($existingLeaveDates[$dateKey]) || $dateStatus === 'approved') {
                    $existingLeaveDates[$dateKey] = $dateStatus;
                }
            }
        }

        $calendarHolidays = PublicHoliday::get(['date'])
            ->map(fn ($holiday) => $holiday->date->toDateString())
            ->values()
            ->all();
        $workingDayNumbers = WorkingDay::whereBetween('day_of_week', [1, 5])
            ->where('is_working_day', true)
            ->pluck('day_of_week')
            ->map(fn ($day) => (int) $day)
            ->all();
        if (empty($workingDayNumbers)) {
            $workingDayNumbers = [1, 2, 3, 4, 5];
        }
        $todayDate = Carbon::today()->toDateString();
        $maxAnnualStartDate = Carbon::parse($todayDate)->addDays(2)->toDateString();
        $defaultLeaveDate = Carbon::parse($todayDate);
        for ($daysChecked = 0; $daysChecked < 370; $daysChecked++) {
            $dateKey = $defaultLeaveDate->toDateString();
            $isConfiguredWorkday = in_array($defaultLeaveDate->dayOfWeek, $workingDayNumbers, true);
            if ($isConfiguredWorkday && !in_array($dateKey, $calendarHolidays, true) && !isset($existingLeaveDates[$dateKey])) {
                break;
            }
            $defaultLeaveDate->addDay();
        }
        $defaultLeaveDate = $defaultLeaveDate->toDateString();

        return view('leave.create', compact(
            'employee',
            'leaveTypes',
            'existingLeaveDates',
            'calendarHolidays',
            'workingDayNumbers',
            'todayDate',
            'maxAnnualStartDate',
            'defaultLeaveDate'
        ));
    }

    /**
     * Live AJAX endpoint for interactive date calculation and validations.
     */
    public function calculateAjax(Request $request)
    {
        $user = Auth::user();
        $employee = $user->employee;

        if (!$employee) {
            return response()->json(['error' => 'Employee profile not found'], 404);
        }

        $request->validate([
            'leave_type_id' => 'required|exists:leave_types,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'is_half_day' => 'nullable',
            'half_day_type' => 'nullable|string',
            'is_emergency' => 'nullable',
        ]);

        $leaveType = LeaveType::findOrFail($request->leave_type_id);
        abort_unless($employee->leaveTypesForGender(collect([$leaveType]))->isNotEmpty(), 403, 'This leave type is not available for your gender.');
        $startDate = $request->start_date;
        $endDate = $request->end_date;
        $isHalfDay = filter_var($request->is_half_day, FILTER_VALIDATE_BOOLEAN);
        $halfDayType = $request->half_day_type;
        $isEmergency = filter_var($request->is_emergency, FILTER_VALIDATE_BOOLEAN);

        $result = $this->calculationService->calculate(
            employee: $employee,
            leaveType: $leaveType,
            startDate: $startDate,
            endDate: $endDate,
            isHalfDay: $isHalfDay,
            halfDayType: $halfDayType,
            isEmergency: $isEmergency
        );

        // Fetch balance
        $balance = $this->ledgerService->getOrCreateBalance($employee, $leaveType, Carbon::parse($startDate)->year);
        $result['available_balance'] = $balance->available_days;
        $result['available_balance_year'] = Carbon::parse($startDate)->year;
        $result['has_sufficient_balance'] = $leaveType->code === 'unpaid' || ($balance->available_days >= $result['total_days']);

        return response()->json($result);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $employee = $user->employee;

        if (!$employee) {
            return redirect()->route('dashboard')->with('error', 'No employee record linked.');
        }

        $validated = $request->validate([
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['nullable'],
            'half_day_type' => ['nullable', 'in:morning,afternoon'],
            'is_emergency' => ['nullable'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
        ]);

        $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
        if ($employee->leaveTypesForGender(collect([$leaveType]))->isEmpty()) {
            return back()->withInput()->withErrors(['leave_type_id' => 'This leave type is not available for your gender.']);
        }
        $reasonIsRequired = $request->boolean('is_emergency')
            || $leaveType->requires_reason
            || $leaveType->is_emergency_type;

        if ($reasonIsRequired) {
            $validated['reason'] = $request->validate([
                'reason' => ['required', 'string', 'min:5', 'max:2000'],
            ])['reason'];
        } else {
            $validated['reason'] = $request->input('reason') ?: null;
        }

        $isEmergencyApplication = $request->boolean('is_emergency')
            || $leaveType->is_emergency_type
            || $leaveType->code === 'emergency';
        $medicalDocumentRequired = $leaveType->isMedicalLeave();
        $maternityDocumentRequired = $leaveType->isMaternityLeave();
        $validated['manual_attachment_expected'] = false;
        $daysDiff = Carbon::parse($validated['start_date'])->diffInDays(Carbon::parse($validated['end_date'])) + 1;
        $attachmentRequired = $medicalDocumentRequired
            || $maternityDocumentRequired
            || ($leaveType->requires_attachment
                && $daysDiff > $leaveType->attachment_required_after_days
                && ($leaveType->code !== 'annual' || $isEmergencyApplication));

        if ($attachmentRequired && !$request->hasFile('attachment')) {
            $documentDescription = $maternityDocumentRequired
                ? 'A maternity supporting document'
                : ($medicalDocumentRequired ? 'A medical supporting document' : 'A supporting document');

            return back()->withInput()->withErrors([
                'attachment' => "{$documentDescription} is required. Upload it before submitting your request.",
            ]);
        }

        try {
            $application = $this->workflowService->submitApplication(
                employee: $employee,
                leaveType: $leaveType,
                validatedData: $validated,
                attachmentFile: $request->file('attachment'),
                authUserId: $user->id
            );

            return redirect()->route('leave.show', $application->id)
                ->with('success', "Leave application {$application->application_number} submitted successfully!");
        } catch (Exception $e) {
            return back()->withInput()->withErrors(['general' => $e->getMessage()]);
        }
    }

    public function show($id)
    {
        $application = LeaveApplication::with([
            'employee.user',
            'employee.department',
            'employee.team',
            'coverEmployee',
            'leaveType',
            'applicationDays',
            'approvals.approver',
            'comments.user',
            'attachments.uploader',
            'rejectedByUser',
            'cancelledByUser',
        ])->findOrFail($id);

        $user = Auth::user();
        $employee = $user->employee;

        // Authorization check: Employee can view own, Team Lead can view supervisees, HR can view all
        $isOwner = $employee && $application->employee_id === $employee->id;
        $isCover = $employee && $application->cover_employee_id === $employee->id;
        $isTeamLead = $user->role === 'team_lead' && ($application->employee->team_lead_id === $user->id || $application->employee->team_id === $employee?->team_id);
        $isHr = $user->isHr();
        $isManager = $user->isManager();
        $isAssignedManager = $isManager && (
            (in_array($application->status, ['pending_manager', 'pending_team_lead'], true) && in_array((int) $application->employee_id, array_map('intval', Employee::managerEmployeeIds($user)), true))
            || ($application->status === 'pending_team_lead' && (int) $application->employee->team_lead_id === (int) $user->id)
        );

        if (!$isOwner && !$isCover && !$isTeamLead && !$isHr && !$isManager) {
            abort(403, 'Unauthorized access to leave application.');
        }

        $isAssignedTeamLead = $isTeamLead || ($isManager && $application->status === 'pending_team_lead' && (int) $application->employee->team_lead_id === (int) $user->id);
        $coverCandidates = $isAssignedTeamLead && $application->status === 'pending_team_lead'
            ? Employee::coverageCandidatesFor($application, $user->id)
            : collect();

        $canManageLeave = $isHr;
        return view('leave.show', compact('application', 'isOwner', 'isCover', 'isTeamLead', 'isHr', 'isManager', 'isAssignedManager', 'canManageLeave', 'coverCandidates'));
    }

    public function requestCancellation(Request $request, $id)
    {
        $request->validate([
            'cancellation_reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $application = LeaveApplication::findOrFail($id);
        $user = Auth::user();
        $employee = $user->employee;

        $isOwner = $employee && $application->employee_id === $employee->id;
        $isHr = $user->isHr();
        if (!$isOwner && !$isHr) {
            abort(403, 'Unauthorized');
        }

        try {
            if ($isHr) {
                $this->workflowService->cancelByHr($application, $request->cancellation_reason, $user->id);
            } else {
                $this->workflowService->requestCancellation($application, $request->cancellation_reason, $user->id);
            }
            return back()->with('success', $application->status === 'withdrawn'
                ? 'Leave request withdrawn and reserved days released.'
                : 'Leave request cancelled and the leave balance adjusted.');
        } catch (Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function updateManaged(Request $request, $id)
    {
        abort_unless(Auth::user()->isHr(), 403, 'Unauthorized');
        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['nullable', 'boolean'],
            'half_day_type' => ['nullable', 'in:morning,afternoon'],
            'is_emergency' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $application = LeaveApplication::with(['employee', 'leaveType'])->findOrFail($id);
        try {
            $this->workflowService->updateByHr($application, $validated, Auth::id());
            return redirect()->route('leave.show', $id)->with('success', 'Leave application updated and its balance recalculated.');
        } catch (Exception $e) {
            return back()->withInput()->withErrors(['general' => $e->getMessage()]);
        }
    }

    public function destroyManaged(Request $request, $id)
    {
        abort_unless(Auth::user()->isHr(), 403, 'Unauthorized');
        $validated = $request->validate(['deletion_reason' => ['required', 'string', 'min:5', 'max:500']]);
        $application = LeaveApplication::with(['employee', 'leaveType', 'attachments'])->findOrFail($id);
        try {
            $number = $application->application_number;
            $this->workflowService->deleteByHr($application, Auth::id(), $validated['deletion_reason']);
            return redirect()->route('leave.index')->with('success', "Leave application {$number} deleted and its balance adjusted.");
        } catch (Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function history(Request $request)
    {
        $user = Auth::user();
        $employee = $user->employee;

        if (!$employee) {
            return redirect()->route('dashboard')->with('error', 'Employee record not found.');
        }

        $year = $request->input('year', Carbon::now()->year);

        $applications = LeaveApplication::with(['leaveType', 'approvals.approver'])
            ->where('employee_id', $employee->id)
            ->whereYear('start_date', $year)
            ->orderBy('start_date', 'desc')
            ->get();

        $transactions = $employee->transactions()
            ->with(['leaveType', 'creator'])
            ->whereIn('leave_type_id', $employee->leaveTypesForGender(LeaveType::where('is_active', true)->get())->pluck('id'))
            ->whereYear('created_at', $year)
            ->orderBy('id', 'desc')
            ->get();

        return view('leave.history', compact('employee', 'applications', 'transactions', 'year'));
    }
}
