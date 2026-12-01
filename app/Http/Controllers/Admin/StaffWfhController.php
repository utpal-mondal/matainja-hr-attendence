<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\Staff;
use App\Models\WfhRequest;
use App\Services\WfhService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Work from home added by an admin for an employee. It is stored as an
 * already-approved WFH request, so check-in, the app and payroll treat it
 * like one the employee asked for. Rules live in WfhService (shared with
 * the API).
 */
class StaffWfhController extends AdminController
{
    public function __construct(private WfhService $wfh) {}

    public function store(Request $request, Staff $staff): RedirectResponse
    {
        if (in_array($staff->employment_status, WfhService::INACTIVE_STATUSES, true)) {
            return back()->with('error', "{$staff->full_name} is {$staff->employment_status}; work from home can't be added.");
        }

        $today = $this->today()->toDateString();
        $data = $request->validateWithBag('wfh', [
            'from_date' => ['required', 'date', 'after_or_equal:'.$today],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'from_date.after_or_equal' => 'Work from home can start today at the earliest. For a past day, correct the attendance instead.',
            'to_date.after_or_equal' => 'The end date must be on or after the start date.',
        ]);

        try {
            $wfh = $this->wfh->addApproved($staff, $data['from_date'], $data['to_date'], $data['reason'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors(), 'wfh');
        }
        AuditLog::record('wfh.added_by_admin', $wfh, null, $wfh->toArray());

        $message = "{$staff->full_name} can work from home {$this->wfh->period($wfh)}.";
        // Added from the attendance list: go back there, keeping its date and filters.
        if ($request->input('return_to') === 'attendance') {
            return back()->with('success', $message);
        }

        return redirect()->to(route('admin.staff.edit', $staff).'#wfh')->with('success', $message);
    }

    /**
     * Cancel work from home that hasn't ended. If it already started, it
     * ends yesterday instead, so the days already worked keep their record.
     */
    public function cancel(Staff $staff, WfhRequest $wfhRequest): RedirectResponse
    {
        $before = $wfhRequest->toArray();
        try {
            $shortened = $this->wfh->cancel($wfhRequest);
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }
        AuditLog::record('wfh.cancelled_by_admin', $wfhRequest, $before, $wfhRequest->fresh()->toArray());

        $message = $shortened
            ? "Work from home for {$staff->full_name} now ends {$wfhRequest->to_date->format('d M Y')}; they're back in the office from today."
            : "Work from home {$this->wfh->period($wfhRequest)} for {$staff->full_name} cancelled.";

        return redirect()->to(route('admin.staff.edit', $staff).'#wfh')->with('success', $message);
    }
}
