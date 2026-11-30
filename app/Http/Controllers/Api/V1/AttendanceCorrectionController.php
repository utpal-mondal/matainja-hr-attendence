<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AuditLog;
use App\Models\PayrollRun;
use App\Support\ApiResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\AttendanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceCorrectionController extends Controller
{
    public function __construct(private readonly AttendanceService $attendance) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = AttendanceCorrectionRequest::with(['staff', 'reviewer:id,name'])->latest();

        if (! $user->isAdmin()) {
            $teamIds = $user->hasRole('Manager')
                ? $user->staff?->subordinates()->pluck('id')->push($user->staff->id) ?? collect([-1])
                : collect([$user->staff?->id ?? -1]);
            $query->whereIn('staff_id', $teamIds);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return ApiResponder::success($query->paginate(20), 'Correction requests retrieved');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'work_date' => ['required', 'date', 'before_or_equal:today'],
            'attendance_id' => ['nullable', 'exists:attendance,id'],
            'requested_values' => ['required', 'array'],
            'requested_values.check_in_at' => ['nullable', 'date', 'before_or_equal:now'],
            // Either time alone is fine: the other one keeps the recorded value.
            'requested_values.check_out_at' => ['nullable', 'date', 'before_or_equal:now'],
            'reason' => ['required', 'string', 'max:2000'],
        ], [
            'requested_values.check_in_at.before_or_equal' => 'Check-in time cannot be in the future.',
            'requested_values.check_out_at.before_or_equal' => 'Check-out time cannot be in the future.',
        ]);

        $values = array_filter([
            'check_in_at' => $validated['requested_values']['check_in_at'] ?? null,
            'check_out_at' => $validated['requested_values']['check_out_at'] ?? null,
        ]);
        if ($values === []) {
            throw ValidationException::withMessages(['requested_values' => ['Enter the check-in or check-out time to correct.']]);
        }

        $staffId = $request->user()->staff->id;
        // Requests are allowed even when the month's payroll is locked or paid:
        // only an admin can approve those (see approve()).
        $workDate = Carbon::parse($validated['work_date'])->toDateString();

        // Compare with the recorded time for whichever side is not being changed.
        $recorded = Attendance::where('staff_id', $staffId)->whereDate('work_date', $workDate)->first();
        $in = $values['check_in_at'] ?? $recorded?->check_in_at;
        $out = $values['check_out_at'] ?? $recorded?->check_out_at;
        if (isset($values['check_out_at']) && ! $in) {
            throw ValidationException::withMessages(['requested_values.check_in_at' => ['No check-in is recorded for this day. Enter the check-in time too.']]);
        }
        if ($in && $out && Carbon::parse($out)->lte(Carbon::parse($in))) {
            throw ValidationException::withMessages(['requested_values.check_out_at' => ['Check-out time must be after check-in time.']]);
        }

        $alreadyPending = AttendanceCorrectionRequest::where('staff_id', $staffId)
            ->whereDate('work_date', $workDate)
            ->where('status', 'pending')
            ->exists();
        if ($alreadyPending) {
            throw ValidationException::withMessages(['work_date' => ['You already have a pending correction request for this date.']]);
        }

        $correction = AttendanceCorrectionRequest::create([
            'staff_id' => $staffId,
            'attendance_id' => $validated['attendance_id']
                ?? Attendance::where('staff_id', $staffId)->whereDate('work_date', $workDate)->value('id'),
            'work_date' => $workDate,
            'requested_values' => $values,
            'reason' => $validated['reason'],
        ]);

        return ApiResponder::success($correction, 'Correction request submitted', 201);
    }

    /**
     * Approve a correction. The approver may send "approved_values" (check_in_at
     * / check_out_at) to apply different times than the employee asked for;
     * without them the requested times are applied.
     */
    public function approve(Request $request, AttendanceCorrectionRequest $correction): JsonResponse
    {
        $validated = $request->validate([
            'approved_values' => ['nullable', 'array'],
            'approved_values.check_in_at' => ['nullable', 'date', 'before_or_equal:now'],
            'approved_values.check_out_at' => ['nullable', 'date', 'before_or_equal:now'],
        ], [
            'approved_values.check_in_at.before_or_equal' => 'Check-in time cannot be in the future.',
            'approved_values.check_out_at.before_or_equal' => 'Check-out time cannot be in the future.',
        ]);

        if ($correction->status !== 'pending') {
            return ApiResponder::error('This request has already been reviewed.', 409);
        }
        // Admins (Super Admin / HR Admin) may still correct a month whose
        // payroll is closed; managers may not.
        $closedRun = PayrollRun::closedFor($correction->work_date);
        if ($closedRun && ! $request->user()->isAdmin()) {
            $this->ensurePayrollOpen($correction->work_date->toDateString());
        }

        $requested = $correction->requested_values ?? [];
        $values = array_filter([
            'check_in_at' => $validated['approved_values']['check_in_at'] ?? null,
            'check_out_at' => $validated['approved_values']['check_out_at'] ?? null,
        ]) ?: $requested;

        DB::transaction(function () use ($correction, $request, $values, $requested) {
            $correction->update([
                'status' => 'approved',
                'approved_values' => $values,
                'reviewer_id' => $request->user()->id,
                'review_comment' => $request->input('comment'),
                'reviewed_at' => now(),
            ]);

            // Apply the correction and re-evaluate the day (status, shift,
            // late / worked / overtime minutes) like a punch. The original
            // punches stay in attendance_events.
            $attendance = $this->attendance->applyCorrection(
                $correction->staff,
                $correction->work_date->toDateString(),
                $values,
                $correction->attendance_id,
                ['correction_request_id' => $correction->id, 'by_user_id' => $request->user()->id, 'requested' => $requested],
            );

            if ($correction->attendance_id !== $attendance->id) {
                $correction->update(['attendance_id' => $attendance->id]);
            }
        });

        AuditLog::record('attendance.correction_approved', $correction, ['requested_values' => $requested], array_filter([
            'approved_values' => $values,
            'payroll_run_id' => $closedRun?->id,
            'payroll_status' => $closedRun?->status,
        ]));

        $message = $closedRun
            ? "Correction approved. The {$closedRun->label} payroll is {$closedRun->status}, so its payslips don't include this change. Reopen and recalculate it if pay should change."
            : 'Correction approved';

        return ApiResponder::success($correction->fresh(['attendance']), $message);
    }

    public function reject(Request $request, AttendanceCorrectionRequest $correction): JsonResponse
    {
        $request->validate(['comment' => ['required', 'string', 'max:1000']]);

        if ($correction->status !== 'pending') {
            return ApiResponder::error('This request has already been reviewed.', 409);
        }

        $correction->update([
            'status' => 'rejected',
            'reviewer_id' => $request->user()->id,
            'review_comment' => $request->input('comment'),
            'reviewed_at' => now(),
        ]);

        AuditLog::record('attendance.correction_rejected', $correction);

        return ApiResponder::success($correction->fresh(), 'Correction rejected');
    }

    /** Managers can't approve attendance changes in a month whose payroll is locked or paid. */
    private function ensurePayrollOpen(string $workDate): void
    {
        if ($run = PayrollRun::closedFor($workDate)) {
            throw ValidationException::withMessages(['work_date' => [
                "The {$run->label} payroll is {$run->status}, so attendance in that month can't change. Reopen the payroll first.",
            ]]);
        }
    }
}
