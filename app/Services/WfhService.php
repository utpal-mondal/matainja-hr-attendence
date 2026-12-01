<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Staff;
use App\Models\User;
use App\Models\WfhRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Work from home added or cancelled by an admin (web panel and API alike).
 * It is stored as an already-approved WFH request, so check-in, the app and
 * payroll treat it like one the employee asked for.
 */
class WfhService
{
    /** Employees who can no longer work, so get no new leave or WFH. */
    public const INACTIVE_STATUSES = ['resigned', 'terminated'];

    /** Office "today" (first branch timezone, else the app timezone). */
    public function today(): CarbonImmutable
    {
        $tz = once(fn () => Branch::query()->whereNotNull('timezone')->where('timezone', '!=', '')
            ->orderBy('id')->value('timezone') ?: config('app.timezone'));

        return CarbonImmutable::now($tz)->startOfDay();
    }

    public function addApproved(Staff $staff, string $fromDate, string $toDate, ?string $reason, User $approver): WfhRequest
    {
        if (in_array($staff->employment_status, self::INACTIVE_STATUSES, true)) {
            throw ValidationException::withMessages(['staff' => "{$staff->full_name} is {$staff->employment_status}; work from home can't be added."]);
        }

        $from = Carbon::parse($fromDate)->toDateString();
        $to = Carbon::parse($toDate)->toDateString();
        if ($from < $this->today()->toDateString()) {
            throw ValidationException::withMessages(['from_date' => 'Work from home can start today at the earliest. For a past day, correct the attendance instead.']);
        }
        if ($to < $from) {
            throw ValidationException::withMessages(['to_date' => 'The end date must be on or after the start date.']);
        }

        $overlap = $staff->wfhRequests()->where('status', 'approved')
            ->whereDate('from_date', '<=', $to)->whereDate('to_date', '>=', $from)
            ->orderBy('from_date')->first();
        if ($overlap) {
            throw ValidationException::withMessages([
                'from_date' => "Already working from home {$this->period($overlap)}. Pick other dates or cancel that one first.",
            ]);
        }
        app(AllowanceService::class)->ensureWfhAvailable($staff, $from, $to, byAdmin: true);

        return $staff->wfhRequests()->create([
            'from_date' => $from,
            'to_date' => $to,
            'reason' => $reason,
            'status' => 'approved',
            'approver_id' => $approver->id,
            'approver_comment' => 'Added by admin',
            'decided_at' => now(),
        ]);
    }

    /**
     * Cancel work from home that hasn't ended. If it already started, it
     * ends yesterday instead, so the days already worked keep their record.
     *
     * @return bool true when it was shortened rather than cancelled
     */
    public function cancel(WfhRequest $wfh): bool
    {
        $today = $this->today();
        if ($wfh->status !== 'approved' || $wfh->to_date->lt($today)) {
            throw ValidationException::withMessages(['wfh' => 'Only current or upcoming approved work from home can be cancelled.']);
        }

        if ($wfh->from_date->lt($today)) {
            $wfh->update(['to_date' => $today->subDay()->toDateString()]);

            return true;
        }
        $wfh->update(['status' => 'cancelled']);

        return false;
    }

    /** "on 26 Nov 2026" or "from 26 Nov to 28 Nov 2026". */
    public function period(WfhRequest $wfh): string
    {
        return $wfh->from_date->isSameDay($wfh->to_date)
            ? 'on '.$wfh->from_date->format('d M Y')
            : 'from '.$wfh->from_date->format('d M').' to '.$wfh->to_date->format('d M Y');
    }
}
