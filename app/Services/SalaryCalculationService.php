<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\SalaryAdjustment;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SalaryCalculationService
{
    public function __construct(private readonly AttendanceReportService $attendanceReports) {}

    public function report(string $month, ?Employee $onlyEmployee = null): array
    {
        [$start, $end] = $this->monthRange($month);
        $employees = Employee::with([
            'user:id,name',
            'salaryRates' => fn ($query) => $query->whereDate('effective_month', '<=', $start)->with('creator:id,name'),
        ])->when($onlyEmployee, fn ($query) => $query->whereKey($onlyEmployee->id))
            ->where(fn ($query) => $query->whereNull('joining_date')->orWhereDate('joining_date', '<=', $end))
            ->orderBy('employee_code')->get();

        $employeeIds = $employees->pluck('id');
        $adjustments = SalaryAdjustment::with(['creator:id,name', 'canceller:id,name', 'company:id,name'])
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('salary_month', $start)
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('employee_id');
        $holidays = Holiday::where('active', true)->whereBetween('holiday_date', [$start, $end])
            ->get()->keyBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString());
        $leaves = LeaveRequest::whereIn('employee_id', $employeeIds)->where('status', 'approved')
            ->whereDate('date_from', '<=', $end)->whereDate('date_to', '>=', $start)
            ->get()->groupBy('employee_id');
        $attendance = collect($this->attendanceReports->build($month, $onlyEmployee?->id)['rows'])->keyBy(fn ($row) => $row['employee']->id);

        $rows = $employees->map(fn (Employee $employee) => $this->calculateEmployee(
            $employee,
            $start,
            $end,
            $holidays,
            $leaves->get($employee->id, collect()),
            $adjustments->get($employee->id, collect()),
            $attendance->get($employee->id),
        ))->values();

        $totals = [
            'configured_employees' => $rows->where('configured', true)->count(),
            'unconfigured_employees' => $rows->where('configured', false)->count(),
            'base_salary' => $this->sumMoney($rows, 'monthly_salary'),
            'prorated_gross' => $this->sumMoney($rows, 'prorated_gross'),
            'leave_deduction' => $this->sumMoney($rows, 'leave_deduction'),
            'absent_deduction' => $this->sumMoney($rows, 'absent_deduction'),
            'half_day_deduction' => $this->sumMoney($rows, 'half_day_deduction'),
            'total_attendance_deduction' => $this->sumMoney($rows, 'total_attendance_deduction'),
            'additions' => $this->sumMoney($rows, 'additions'),
            'deductions' => $this->sumMoney($rows, 'deductions'),
            'final_payable' => $this->sumMoney($rows, 'final_payable'),
        ];

        return [
            'month' => $month,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'period_status' => $start->isSameMonth(now()) ? 'provisional' : 'final_calculation',
            'totals' => $totals,
            'rows' => $rows->all(),
        ];
    }

    public function assertAllowedMonth(string $month): Carbon
    {
        [$start] = $this->monthRange($month);
        if ($start->isAfter(now()->startOfMonth())) {
            throw ValidationException::withMessages(['month' => 'Future salary months are not allowed.']);
        }

        return $start;
    }

    private function monthRange(string $month): array
    {
        try {
            $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['month' => 'The month must use YYYY-MM format.']);
        }
        if ($start->format('Y-m') !== $month) {
            throw ValidationException::withMessages(['month' => 'The month must use YYYY-MM format.']);
        }
        if ($start->isAfter(now()->startOfMonth())) {
            throw ValidationException::withMessages(['month' => 'Future salary months are not allowed.']);
        }

        return [$start, $start->copy()->endOfMonth()];
    }

    private function calculateEmployee(
        Employee $employee,
        Carbon $start,
        Carbon $end,
        Collection $holidays,
        Collection $leaves,
        Collection $adjustments,
        ?array $attendance,
    ): array {
        $rate = $employee->salaryRates->sortByDesc('effective_month')->first();
        $salaryMode = $rate?->salary_mode ?? 'monthly';
        $isDailyMode = $salaryMode === 'daily';
        $isFixedMode = $salaryMode === 'fixed';
        $monthlyCents = $rate ? $this->toCents((float) ($rate->monthly_salary ?? 0)) : 0;
        $fullDayRateCents = $rate ? $this->toCents((float) ($rate->full_day_rate ?? 0)) : 0;
        $halfDayRateCents = $rate ? $this->toCents((float) ($rate->half_day_rate ?? 0)) : 0;
        $scheduledHalfUnits = 0;
        $eligibleHalfUnits = 0;
        $leaveHalfUnits = 0;
        $absentHalfUnits = 0;
        $halfDayDeductionHalfUnits = 0;
        $joiningDate = $employee->joining_date?->copy()->startOfDay();
        $attendanceDays = collect($attendance['days'] ?? [])->keyBy('date');
        $daily = [];

        foreach (CarbonPeriod::create($start, $end) as $date) {
            $dateString = $date->toDateString();
            $holiday = $holidays->get($dateString);
            $weeklyOff = in_array($date->dayOfWeek, $employee->weekly_offs ?? [], true);
            $scheduleUnits = $weeklyOff || $holiday?->type === 'full_day' ? 0 : ($holiday ? 1 : 2);
            $eligible = ! $joiningDate || $date->gte($joiningDate);
            $leave = $leaves->first(fn (LeaveRequest $item) => $item->date_from->lte($date) && $item->date_to->gte($date));
            $deductibleUnits = $eligible ? $this->deductibleLeaveUnits($leave, $holiday, $scheduleUnits) : 0;

            $attendanceDay = $attendanceDays->get($dateString, []);
            $isPastOrToday = $date->lte(now()->startOfDay());
            $dayStatus = $attendanceDay['status'] ?? ($eligible ? ($isPastOrToday ? 'absent' : 'pending') : 'before_joining');

            $scheduledHalfUnits += $scheduleUnits;
            $dayAbsentUnits = 0;
            $dayHalfCutUnits = 0;

            if ($eligible) {
                $eligibleHalfUnits += $scheduleUnits;

                if ($isPastOrToday && $scheduleUnits > 0) {
                    if ($deductibleUnits > 0) {
                        $leaveHalfUnits += $deductibleUnits;
                    } elseif ($dayStatus === 'absent' || $dayStatus === 'missing_clock_out') {
                        $absentHalfUnits += $scheduleUnits;
                        $dayAbsentUnits = $scheduleUnits / 2;
                    } elseif ($dayStatus === 'half_day' || $dayStatus === 'short_day') {
                        $halfDayDeductionHalfUnits += 1;
                        $dayHalfCutUnits = 0.5;
                    }
                }
            }

            $daily[] = [
                'date' => $dateString,
                'status' => $dayStatus,
                'scheduled_units' => $scheduleUnits / 2,
                'leave_units' => $deductibleUnits / 2,
                'absent_units' => $dayAbsentUnits,
                'half_day_cut_units' => $dayHalfCutUnits,
                'leave_part' => $leave?->day_part,
                'half_day_part' => $attendanceDay['half_day_part'] ?? null,
                'holiday' => $holiday?->name,
                'holiday_type' => $holiday?->type,
                'weekly_off' => $weeklyOff,
                'clock_in' => $attendanceDay['clock_in'] ?? null,
                'clock_out' => $attendanceDay['clock_out'] ?? null,
                'urgent_out_count' => $attendanceDay['urgent_out_count'] ?? 0,
                'urgent_deduction' => $attendanceDay['urgent_deduction'] ?? 0.0,
                'breaks' => $attendanceDay['breaks'] ?? [],
            ];
        }

        $summary = $attendance['summary'] ?? [];
        $urgentBreakDeductionCents = $this->toCents($summary['urgent_out_deduction'] ?? 0);

        $grossCents = $rate && $scheduledHalfUnits > 0
            ? (int) round($monthlyCents * $eligibleHalfUnits / $scheduledHalfUnits, 0, PHP_ROUND_HALF_UP)
            : 0;
        $leaveCents = $rate && $scheduledHalfUnits > 0
            ? (int) round($monthlyCents * $leaveHalfUnits / $scheduledHalfUnits, 0, PHP_ROUND_HALF_UP)
            : 0;
        $absentCents = $rate && $scheduledHalfUnits > 0
            ? (int) round($monthlyCents * $absentHalfUnits / $scheduledHalfUnits, 0, PHP_ROUND_HALF_UP)
            : 0;
        $halfDayCents = $rate && $scheduledHalfUnits > 0
            ? (int) round($monthlyCents * $halfDayDeductionHalfUnits / $scheduledHalfUnits, 0, PHP_ROUND_HALF_UP)
            : 0;
        $totalAttendanceDeductionCents = $leaveCents + $absentCents + $halfDayCents;

        // Daily fixed-rate mode: salary is earned only for attended days.
        // Full present day = full_day_rate, half/short day = half_day_rate.
        // Leave, absent, holidays and weekly offs simply earn nothing (no cuts).
        $fullDaysCount = (float) ($summary['present'] ?? 0);
        $halfDaysCount = (int) ($summary['half_days'] ?? 0) + (int) ($summary['short_days'] ?? 0);
        if ($isDailyMode) {
            $grossCents = (int) round($fullDaysCount * $fullDayRateCents, 0, PHP_ROUND_HALF_UP) + $halfDaysCount * $halfDayRateCents;
            $leaveCents = 0;
            $absentCents = 0;
            $halfDayCents = 0;
            $totalAttendanceDeductionCents = 0;
        }

        // Fixed salary with day-wise counting: base is the fixed monthly amount
        // (prorated only for joining date), and cuts use the fixed day rates:
        // absent/leave day = full day rate, half day = full rate minus half rate.
        if ($isFixedMode) {
            $leaveCents = (int) round($leaveHalfUnits / 2 * $fullDayRateCents, 0, PHP_ROUND_HALF_UP);
            $absentCents = (int) round($absentHalfUnits / 2 * $fullDayRateCents, 0, PHP_ROUND_HALF_UP);
            $halfDayCents = $halfDayDeductionHalfUnits * max(0, $fullDayRateCents - $halfDayRateCents);
            $totalAttendanceDeductionCents = $leaveCents + $absentCents + $halfDayCents;
        }

        $activeAdjustments = $adjustments->whereNull('cancelled_at');
        $additionCents = $activeAdjustments->where('type', 'addition')->sum(fn (SalaryAdjustment $item) => $this->toCents($item->amount));
        $deductionCents = $activeAdjustments->where('type', 'deduction')->sum(fn (SalaryAdjustment $item) => $this->toCents($item->amount)) + $urgentBreakDeductionCents;
        $finalCents = max(0, $grossCents - $totalAttendanceDeductionCents + $additionCents - $deductionCents);

        return [
            'employee' => [
                'id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'name' => $employee->user->name,
                'active' => $employee->active,
                'joining_date' => $employee->joining_date?->toDateString(),
            ],
            'configured' => (bool) $rate,
            'salary_mode' => $isDailyMode ? 'daily' : ($isFixedMode ? 'fixed' : 'monthly'),
            'full_day_rate' => $this->money($fullDayRateCents),
            'half_day_rate' => $this->money($halfDayRateCents),
            'full_days_count' => $fullDaysCount,
            'rate' => $rate ? [
                'id' => $rate->id,
                'effective_month' => $rate->effective_month->format('Y-m'),
                'salary_mode' => $isDailyMode ? 'daily' : ($isFixedMode ? 'fixed' : 'monthly'),
                'monthly_salary' => $this->money($monthlyCents),
                'full_day_rate' => $this->money($fullDayRateCents),
                'half_day_rate' => $this->money($halfDayRateCents),
                'created_by' => $rate->creator?->name,
            ] : null,
            'monthly_salary' => $this->money($monthlyCents),
            'scheduled_units' => $scheduledHalfUnits / 2,
            'eligible_units' => $eligibleHalfUnits / 2,
            'leave_units' => $leaveHalfUnits / 2,
            'daily_rate' => ($isDailyMode || $isFixedMode) ? $this->money($fullDayRateCents) : ($scheduledHalfUnits ? $this->money((int) round($monthlyCents * 2 / $scheduledHalfUnits)) : 0.00),
            'prorated_gross' => $this->money($grossCents),
            'leave_deduction' => $this->money($leaveCents),
            'absent_deduction' => $this->money($absentCents),
            'half_day_deduction' => $this->money($halfDayCents),
            'total_attendance_deduction' => $this->money($totalAttendanceDeductionCents),
            'absent_days' => $absentHalfUnits / 2,
            'half_days_count' => $isDailyMode ? $halfDaysCount : $halfDayDeductionHalfUnits,
            'additions' => $this->money($additionCents),
            'deductions' => $this->money($deductionCents),
            'final_payable' => $this->money($finalCents),
            'attendance' => [
                'present' => (float) ($summary['present'] ?? 0),
                'half_days' => (int) ($summary['half_days'] ?? 0),
                'short_days' => (int) ($summary['short_days'] ?? 0),
                'absent' => (float) ($summary['absent'] ?? 0),
                'approved_leave' => (float) ($summary['leave'] ?? 0),
                'holidays' => (float) ($summary['holidays'] ?? 0),
                'weekly_offs' => (int) ($summary['weekly_offs'] ?? 0),
                'urgent_out_count' => (int) ($summary['urgent_out_count'] ?? 0),
                'urgent_out_deduction' => (float) ($summary['urgent_out_deduction'] ?? 0),
            ],
            'adjustments' => $adjustments->map(fn (SalaryAdjustment $item) => [
                'id' => $item->id,
                'type' => $item->type,
                'amount' => $this->money($this->toCents($item->amount)),
                'reason' => $item->reason,
                'work_date' => $item->work_date?->toDateString(),
                'company' => $item->company ? ['id' => $item->company->id, 'name' => $item->company->name] : null,
                'add_to_shared_expenses' => (bool) $item->add_to_shared_expenses,
                'created_at' => $item->created_at?->toIso8601String(),
                'created_by' => $item->creator?->name,
                'cancelled' => (bool) $item->cancelled_at,
                'cancelled_at' => $item->cancelled_at?->toIso8601String(),
                'cancelled_by' => $item->canceller?->name,
                'cancellation_reason' => $item->cancellation_reason,
                'replaces_adjustment_id' => $item->replaces_adjustment_id,
            ])->values()->all(),
            'days' => $daily,
        ];
    }

    private function deductibleLeaveUnits(?LeaveRequest $leave, ?Holiday $holiday, int $scheduleUnits): int
    {
        if (! $leave || $scheduleUnits === 0) {
            return 0;
        }
        if ($leave->day_part === 'full_day') {
            return $scheduleUnits;
        }
        if (! $holiday || $holiday->type === 'full_day') {
            return min(1, $scheduleUnits);
        }

        return $leave->day_part === $holiday->type ? 0 : min(1, $scheduleUnits);
    }

    private function sumMoney(Collection $rows, string $field): float
    {
        return $this->money($rows->sum(fn ($row) => $this->toCents($row[$field])));
    }

    private function toCents(string|float|int $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    private function money(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
