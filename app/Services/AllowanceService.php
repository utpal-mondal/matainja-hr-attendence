<?php

namespace App\Services;

use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Models\WfhAllowance;
use App\Models\WfhRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Yearly leave and work-from-home allowances that HR / Super Admin give each
 * employee, and what is left of them.
 *
 * - Leave: per leave type, entitlement = balance row's opening + accrued.
 *   Unpaid types (Loss of Pay) have no limit.
 * - WFH: wfh_allowances.days for the year. Counted days are weekdays
 *   (Mon-Fri) that are not the company-wide WFH weekday; pending and
 *   approved requests both use the allowance.
 *
 * Nothing is allowed until HR sets it: with no allowance the employee has
 * 0 days and can't apply.
 */
class AllowanceService
{
    public function __construct(private AttendanceService $attendance) {}

    public function isLimited(LeaveType $type): bool
    {
        return (bool) $type->paid;
    }

    /**
     * One row per leave type for the year.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function leaveSummary(Staff $staff, int $year): Collection
    {
        $rows = LeaveBalance::where('staff_id', $staff->id)->where('year', $year)->get()->keyBy('leave_type_id');

        return LeaveType::orderBy('name')->get()->map(function (LeaveType $type) use ($rows, $year) {
            $b = $rows->get($type->id);
            $entitled = (float) ($b?->opening ?? 0) + (float) ($b?->accrued ?? 0);
            $used = (float) ($b?->used ?? 0);
            $pending = (float) ($b?->pending ?? 0);
            $limited = $this->isLimited($type);

            return [
                'leave_type' => $type->only('id', 'name', 'code', 'paid', 'max_days'),
                'year' => $year,
                'limited' => $limited,
                'opening' => (float) ($b?->opening ?? 0),
                'accrued' => (float) ($b?->accrued ?? 0),
                'entitled' => $entitled,
                'used' => $used,
                'pending' => $pending,
                'available' => $limited ? max(0, $entitled - $used - $pending) : null,
            ];
        });
    }

    /** Refuses leave that needs more days than are left of the allowance. */
    public function ensureLeaveAvailable(Staff $staff, LeaveType $type, float $days, int $year, bool $byAdmin = false): void
    {
        if (! $this->isLimited($type)) {
            return;
        }
        $row = $this->leaveSummary($staff, $year)->firstWhere('leave_type.id', $type->id);
        $left = (float) ($row['available'] ?? 0);
        if ($days <= $left) {
            return;
        }

        $of = $this->days((float) $row['entitled']);
        $message = match (true) {
            (float) $row['entitled'] <= 0 && $byAdmin => "{$staff->full_name} has no {$type->name} allowance for {$year}. Set their allowance first.",
            (float) $row['entitled'] <= 0 => "You have no {$type->name} allowance for {$year}. Please contact HR.",
            $byAdmin => "{$staff->full_name} has only {$this->days($left)} of {$of} days of {$type->name} left in {$year}.",
            $left <= 0 => "You have used all your {$type->name} for {$year} (0 of {$of} days left).",
            default => "You have only {$this->days($left)} of {$of} days of {$type->name} left in {$year}.",
        };

        throw ValidationException::withMessages(['leave_type_id' => $message]);
    }

    /**
     * Days of a WFH range that count against the allowance, per year:
     * weekdays that are neither the company WFH weekday nor a holiday for
     * $staff.
     */
    public function wfhDays(string $from, string $to, ?int $onlyYear = null, ?Staff $staff = null): float
    {
        $skip = $this->attendance->wfhWeekdays();
        $holidays = array_flip(LeaveService::holidayDates(CarbonImmutable::parse($from), CarbonImmutable::parse($to), $staff));
        $days = 0;
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            if ($onlyYear !== null && $d->year !== $onlyYear) {
                continue;
            }
            if ($d->isoWeekday() >= 6 || in_array($d->isoWeekday(), $skip, true) || isset($holidays[$d->toDateString()])) {
                continue;
            }
            $days++;
        }

        return (float) $days;
    }

    /** @return array{year: int, allowed: float, used: float, pending: float, available: float} */
    public function wfhSummary(Staff $staff, int $year, ?int $ignoreRequestId = null): array
    {
        $allowed = (float) (WfhAllowance::where('staff_id', $staff->id)->where('year', $year)->value('days') ?? 0);
        $used = 0.0;
        $pending = 0.0;
        WfhRequest::where('staff_id', $staff->id)->whereIn('status', ['approved', 'pending'])
            ->when($ignoreRequestId, fn ($q) => $q->whereKeyNot($ignoreRequestId))
            ->whereDate('from_date', '<=', "{$year}-12-31")->whereDate('to_date', '>=', "{$year}-01-01")
            ->get()
            ->each(function (WfhRequest $w) use ($year, $staff, &$used, &$pending) {
                $n = $this->wfhDays($w->from_date->toDateString(), $w->to_date->toDateString(), $year, $staff);
                $w->status === 'approved' ? $used += $n : $pending += $n;
            });

        return [
            'year' => $year,
            'allowed' => $allowed,
            'used' => $used,
            'pending' => $pending,
            'available' => max(0, $allowed - $used - $pending),
        ];
    }

    /** Refuses WFH that needs more days than are left (checked per year it touches). */
    public function ensureWfhAvailable(Staff $staff, string $from, string $to, bool $byAdmin = false): void
    {
        $fromYear = CarbonImmutable::parse($from)->year;
        $toYear = CarbonImmutable::parse($to)->year;
        for ($year = $fromYear; $year <= $toYear; $year++) {
            $need = $this->wfhDays($from, $to, $year, $staff);
            if ($need <= 0) {
                continue;
            }
            $s = $this->wfhSummary($staff, $year);
            if ($need <= $s['available']) {
                continue;
            }
            $message = match (true) {
                $s['allowed'] <= 0 && $byAdmin => "{$staff->full_name} has no work from home allowance for {$year}. Set their allowance first.",
                $s['allowed'] <= 0 => "You have no work from home allowance for {$year}. Please contact HR.",
                $byAdmin => "{$staff->full_name} has only {$this->days($s['available'])} of {$this->days($s['allowed'])} work from home days left in {$year}.",
                $s['available'] <= 0 => "You have used all your work from home days for {$year} (0 of {$this->days($s['allowed'])} left).",
                default => "You have only {$this->days($s['available'])} of {$this->days($s['allowed'])} work from home days left in {$year}; this request needs {$this->days($need)}.",
            };
            throw ValidationException::withMessages(['from_date' => $message]);
        }
    }

    /**
     * Sets an employee's allowances for a year.
     *
     * @param  array<int, float|int|string|null>  $leave  leave type id => days (null = leave unchanged)
     */
    public function set(Staff $staff, int $year, array $leave, float|int|string|null $wfhDays): void
    {
        DB::transaction(function () use ($staff, $year, $leave, $wfhDays) {
            foreach ($leave as $typeId => $days) {
                if ($days === null || $days === '') {
                    continue;
                }
                LeaveBalance::updateOrCreate(
                    ['staff_id' => $staff->id, 'leave_type_id' => (int) $typeId, 'year' => $year],
                    ['opening' => (float) $days, 'accrued' => 0],
                );
            }
            if ($wfhDays !== null && $wfhDays !== '') {
                WfhAllowance::updateOrCreate(['staff_id' => $staff->id, 'year' => $year], ['days' => (float) $wfhDays]);
            }
        });
    }

    /**
     * Gives every active employee without an allowance for [year] the
     * default: each paid leave type's "Max days / year", and [wfhDays] WFH
     * days when given. Allowances already set are kept.
     *
     * @return int employees that got at least one default
     */
    public function applyDefaults(int $year, float|int|null $wfhDays): int
    {
        $types = LeaveType::where('paid', true)->whereNotNull('max_days')->where('max_days', '>', 0)->get();
        $count = 0;
        Staff::whereNotIn('employment_status', WfhService::INACTIVE_STATUSES)->orWhereNull('employment_status')->each(
            function (Staff $staff) use ($types, $year, $wfhDays, &$count) {
                $changed = false;
                foreach ($types as $type) {
                    $b = LeaveBalance::firstOrNew(['staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => $year],
                        ['opening' => 0, 'accrued' => 0, 'used' => 0, 'pending' => 0]);
                    if ((float) $b->opening + (float) $b->accrued <= 0) {
                        $b->opening = $type->max_days;
                        $b->save();
                        $changed = true;
                    }
                }
                if ($wfhDays !== null && ! WfhAllowance::where('staff_id', $staff->id)->where('year', $year)->exists()) {
                    WfhAllowance::create(['staff_id' => $staff->id, 'year' => $year, 'days' => $wfhDays]);
                    $changed = true;
                }
                $count += $changed ? 1 : 0;
            });

        return $count;
    }

    private function days(float $d): string
    {
        return rtrim(rtrim(number_format($d, 1), '0'), '.');
    }
}
