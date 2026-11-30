<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\V1\AttendanceCorrectionController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\WfhController;
use App\Models\AttendanceCorrectionRequest;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\WfhRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Leave, WFH and attendance-correction approvals. Decisions are delegated to
 * the API controllers so balances, audit logs and attendance fixes follow
 * exactly the same rules as approvals made in the mobile app.
 */
class ApprovalController extends AdminController
{
    public const KINDS = ['leave' => 'Leave', 'wfh' => 'Work from home', 'correction' => 'Attendance corrections'];

    public function index(Request $request): View
    {
        $kind = array_key_exists($request->query('kind'), self::KINDS) ? $request->query('kind') : 'leave';
        $status = $request->query('status', 'pending');

        $query = match ($kind) {
            'leave' => LeaveRequest::with(['staff.department:id,name', 'leaveType:id,name', 'approvals.approver:id,name']),
            'wfh' => WfhRequest::with(['staff.department:id,name', 'approver:id,name']),
            'correction' => AttendanceCorrectionRequest::with(['staff.department:id,name', 'attendance', 'reviewer:id,name']),
        };

        $items = $query
            ->when($status === 'pending', fn ($q) => $q->where('status', 'pending'), fn ($q) => $q->where('status', '!=', 'pending'))
            ->latest()
            ->paginate(20)->withQueryString();

        return view('admin.approvals.index', [
            'kind' => $kind,
            'status' => $status,
            'items' => $items,
            'kinds' => self::KINDS,
            'pendingCounts' => [
                'leave' => LeaveRequest::where('status', 'pending')->count(),
                'wfh' => WfhRequest::where('status', 'pending')->count(),
                'correction' => AttendanceCorrectionRequest::where('status', 'pending')->count(),
            ],
            'tz' => $this->tz(),
            // "2026-11" => run, for months whose attendance can no longer change.
            'closedPayrolls' => $kind === 'correction'
                ? PayrollRun::where('status', '!=', 'draft')->get()->keyBy(fn (PayrollRun $run) => sprintf('%04d-%02d', $run->year, $run->month))
                : collect(),
        ]);
    }

    public function decide(Request $request, string $kind, int $id, string $decision): RedirectResponse
    {
        $request->validate([
            'comment' => [$decision === 'reject' ? 'required' : 'nullable', 'string', 'max:1000'],
        ], ['comment.required' => 'Please add a reason when rejecting.']);

        // The leave API reads "comments"; WFH and corrections read "comment".
        $request->merge(['comments' => $request->input('comment')]);

        if ($kind === 'correction' && $decision === 'approve') {
            $this->mergeEditedCorrectionTimes($request);
        }

        $response = match ($kind) {
            'leave' => app(LeaveController::class)->{$decision}($request, LeaveRequest::findOrFail($id)),
            'wfh' => app(WfhController::class)->{$decision}($request, WfhRequest::findOrFail($id)),
            'correction' => app(AttendanceCorrectionController::class)->{$decision}($request, AttendanceCorrectionRequest::findOrFail($id)),
        };

        return $this->backFromApi($response, $decision === 'approve' ? 'Approved.' : 'Rejected.');
    }

    /**
     * The approve dialog lets the admin adjust a correction's times. They are
     * entered in office time and passed on as "approved_values" in the app
     * timezone, like the times employees request.
     */
    private function mergeEditedCorrectionTimes(Request $request): void
    {
        if (! $request->hasAny(['check_in_at', 'check_out_at'])) {
            return;
        }

        $request->validate([
            'check_in_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'required_without:check_out_at'],
            'check_out_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], [
            'check_in_at.required_without' => 'Enter the check-in time, check-out time, or both.',
        ]);

        $tz = $this->tz();
        $now = CarbonImmutable::now($tz);
        $parse = fn (?string $value) => $value ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $value, $tz)->startOfMinute() : null;
        $in = $parse($request->input('check_in_at'));
        $out = $parse($request->input('check_out_at'));

        if ($in?->gt($now) || $out?->gt($now)) {
            throw ValidationException::withMessages(['check_in_at' => 'Corrected times cannot be in the future.']);
        }
        if ($in && $out && $out->lte($in)) {
            throw ValidationException::withMessages(['check_out_at' => 'Check-out must be after check-in.']);
        }

        $appTz = config('app.timezone');
        $request->merge(['approved_values' => array_filter([
            'check_in_at' => $in?->setTimezone($appTz)->format('Y-m-d H:i:s'),
            'check_out_at' => $out?->setTimezone($appTz)->format('Y-m-d H:i:s'),
        ])]);
    }
}
