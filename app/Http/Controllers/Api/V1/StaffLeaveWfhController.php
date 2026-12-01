<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\LeaveRequestResource;
use App\Models\AuditLog;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Models\WfhRequest;
use App\Services\AllowanceService;
use App\Services\LeaveService;
use App\Services\WfhService;
use App\Support\ApiResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Leave and work from home added (already approved) or cancelled by HR /
 * Super Admin for an employee, from the app. Same rules as the web panel
 * (LeaveService / WfhService).
 */
class StaffLeaveWfhController extends Controller
{
    public function __construct(private LeaveService $leave, private WfhService $wfh) {}

    /** POST /staff/{staff}/leave */
    public function storeLeave(Request $request, Staff $staff): JsonResponse
    {
        if (in_array($staff->employment_status, WfhService::INACTIVE_STATUSES, true)) {
            throw ValidationException::withMessages(['staff' => "{$staff->full_name} is {$staff->employment_status}; leave can't be added."]);
        }

        $data = $request->validate([
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'partial_day' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'to_date.after_or_equal' => 'The end date must be on or after the start date.',
        ]);

        $leave = $this->leave->addApproved($staff, LeaveType::findOrFail($data['leave_type_id']), $data['from_date'], $data['to_date'],
            $request->boolean('partial_day'), $data['reason'] ?? null, $request->user());
        AuditLog::record('leave.added_by_admin', $leave, null, $leave->toArray());

        return ApiResponder::success(
            new LeaveRequestResource($leave->load(['staff', 'leaveType', 'approvals.approver'])),
            "{$leave->leaveType->name} added for {$staff->full_name}",
            201
        );
    }

    /**
     * PUT /staff/{staff}/allowances — the yearly leave (per type) and WFH
     * days this employee may take. Returns the new balances.
     */
    public function setAllowances(Request $request, Staff $staff, AllowanceService $allowances): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'leave' => ['sometimes', 'array'],
            'leave.*.leave_type_id' => ['required', 'exists:leave_types,id'],
            'leave.*.days' => ['required', 'numeric', 'min:0', 'max:366'],
            'wfh_days' => ['nullable', 'numeric', 'min:0', 'max:366'],
        ]);
        $year = (int) $data['year'];
        $before = ['leave' => $allowances->leaveSummary($staff, $year)->all(), 'wfh' => $allowances->wfhSummary($staff, $year)];

        $allowances->set($staff, $year,
            collect($data['leave'] ?? [])->mapWithKeys(fn ($l) => [(int) $l['leave_type_id'] => $l['days']])->all(),
            $data['wfh_days'] ?? null);

        $after = ['leave' => $allowances->leaveSummary($staff, $year)->values()->all(), 'wfh' => $allowances->wfhSummary($staff, $year)];
        AuditLog::record('allowances.updated', $staff, $before, $after);

        return ApiResponder::success($after, "Allowances for {$staff->full_name} saved.");
    }

    /**
     * POST /allowances/defaults — every active employee without an allowance
     * for the year gets each paid leave type's "Max days / year" (and
     * wfh_days WFH days when given). Allowances already set are kept.
     */
    public function applyDefaults(Request $request, AllowanceService $allowances): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'wfh_days' => ['nullable', 'numeric', 'min:0', 'max:366'],
        ]);
        $count = $allowances->applyDefaults((int) $data['year'], isset($data['wfh_days']) ? (float) $data['wfh_days'] : null);
        AuditLog::record('allowances.defaults_applied', null, null, ['year' => (int) $data['year'], 'wfh_days' => $data['wfh_days'] ?? null, 'employees' => $count]);

        return ApiResponder::success(['employees' => $count], $count === 0
            ? 'Everyone already has an allowance for '.$data['year'].'.'
            : "Default allowance given to {$count} ".($count === 1 ? 'employee' : 'employees').'.');
    }

    /** POST /staff/{staff}/leave/{leaveRequest}/cancel — gives the days back. */
    public function cancelLeave(Staff $staff, LeaveRequest $leaveRequest): JsonResponse
    {
        $before = $leaveRequest->toArray();
        $this->leave->cancel($leaveRequest);
        AuditLog::record('leave.cancelled_by_admin', $leaveRequest, $before, $leaveRequest->fresh()->toArray());

        return ApiResponder::success(
            new LeaveRequestResource($leaveRequest->fresh(['staff', 'leaveType', 'approvals.approver'])),
            'Leave cancelled; the days are back in the balance.'
        );
    }

    /** POST /staff/{staff}/wfh */
    public function storeWfh(Request $request, Staff $staff): JsonResponse
    {
        $data = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $wfh = $this->wfh->addApproved($staff, $data['from_date'], $data['to_date'], $data['reason'] ?? null, $request->user());
        AuditLog::record('wfh.added_by_admin', $wfh, null, $wfh->toArray());

        return ApiResponder::success(
            $wfh->fresh(['staff', 'approver:id,name']),
            "{$staff->full_name} can work from home {$this->wfh->period($wfh)}.",
            201
        );
    }

    /**
     * POST /staff/{staff}/wfh/{wfhRequest}/cancel — upcoming WFH is
     * cancelled; WFH already under way now ends yesterday.
     */
    public function cancelWfh(Staff $staff, WfhRequest $wfhRequest): JsonResponse
    {
        $before = $wfhRequest->toArray();
        $shortened = $this->wfh->cancel($wfhRequest);
        AuditLog::record('wfh.cancelled_by_admin', $wfhRequest, $before, $wfhRequest->fresh()->toArray());

        return ApiResponder::success(
            $wfhRequest->fresh(['staff', 'approver:id,name']),
            $shortened
                ? "Work from home now ends {$wfhRequest->to_date->format('d M Y')}."
                : 'Work from home cancelled.'
        );
    }
}
