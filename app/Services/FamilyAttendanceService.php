<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One-screen attendance for Kamleshbhai's family, approved by Jay on
 * 2026-12-14. The app role/permission system stays the authority for every
 * module: this flow needs the existing clock_attendance permission, and it
 * grants or denies nothing else. Scope is fixed to the three employees
 * below, each verified by BOTH login email and employee code, today only
 * (Asia/Kolkata), no selfie, photo or location.
 */
class FamilyAttendanceService
{
    public const ACTOR_EMAIL = 'kamleshbhai@gmail.com';

    /** employee_code => login email, as shown in the live employee list. */
    public const MEMBERS = [
        '002' => 'kamleshbhai@gmail.com',
        '003' => 'kamleshbhaiwife@gmail.com',
        '004' => 'kamleshbhaigirs@gmail.com',
    ];

    public function __construct(private readonly AttendanceService $attendance) {}

    public function canUse(?User $user): bool
    {
        return $user !== null
            && $user->active
            && strtolower(trim((string) $user->email)) === self::ACTOR_EMAIL
            && $user->hasPermission('clock_attendance');
    }

    /**
     * Jay, 2026-12-14: Kamleshbhai gets no Time In / Time Out / break flow,
     * he only fills Family Attendance. Identity is login email plus
     * employee code 002, independent of permissions, so removing
     * clock_attendance closes the family page without bringing the self
     * clock flow back. Every other module still follows the role and
     * permissions Jay assigns.
     */
    public function isFamilyOnlyActor(?User $user): bool
    {
        return $user !== null
            && $user->active
            && strtolower(trim((string) $user->email)) === self::ACTOR_EMAIL
            && $user->employee?->employee_code === '002';
    }

    public function authorize(User $user): void
    {
        abort_unless($this->canUse($user), 403);
    }

    public function today(): string
    {
        return Carbon::now('Asia/Kolkata')->toDateString();
    }

    /** @return array<string, Employee> keyed by employee code */
    public function members(): array
    {
        $employees = Employee::with('user:id,name,email,active')
            ->whereIn('employee_code', array_keys(self::MEMBERS))
            ->get()
            ->keyBy('employee_code');

        foreach (self::MEMBERS as $code => $email) {
            $employee = $employees->get($code);
            if (! $employee || strtolower(trim((string) $employee->user?->email)) !== $email) {
                abort(409, "Family attendance setup mismatch for employee {$code}. Please ask admin to check the employee list.");
            }
        }

        return $employees->all();
    }

    public function overview(User $actor): array
    {
        $this->authorize($actor);
        $date = $this->today();
        $rows = [];
        foreach ($this->members() as $code => $employee) {
            $record = AttendanceRecord::where('employee_id', $employee->id)->whereDate('attendance_date', $date)->first();
            $leave = $this->approvedLeave($employee, $date);
            $rows[] = [
                'employee_id' => $employee->id,
                'employee_code' => $code,
                'name' => $employee->user?->name,
                'designation' => $employee->designation,
                'active' => (bool) ($employee->active && $employee->user?->active),
                'status' => $record?->status,
                'half_day_part' => $record?->half_day_part,
                'recorded_by' => $record?->recorded_by,
                'approved_leave' => $leave ? ['day_part' => $leave->day_part] : null,
            ];
        }

        return ['date' => $date, 'employees' => $rows];
    }

    public function save(User $actor, array $data): array
    {
        $this->authorize($actor);
        $date = $this->today();
        if (! empty($data['attendance_date']) && $data['attendance_date'] !== $date) {
            throw ValidationException::withMessages(['attendance_date' => 'Only today attendance can be filled here. Past dates are admin only.']);
        }

        $members = collect($this->members())->keyBy('id');
        $entries = $data['entries'] ?? [];
        $seen = [];
        foreach ($entries as $entry) {
            $id = (int) ($entry['employee_id'] ?? 0);
            if (! $members->has($id)) {
                throw ValidationException::withMessages(['entries' => 'This page can mark only Kamleshbhai family attendance.']);
            }
            if (isset($seen[$id])) {
                throw ValidationException::withMessages(['entries' => 'Each employee can appear only once.']);
            }
            $seen[$id] = true;
            if (($entry['day_type'] ?? '') === 'half_day' && ! in_array($entry['half_day_part'] ?? '', ['first_half', 'second_half'], true)) {
                throw ValidationException::withMessages(['entries' => 'Please select First Half or Second Half.']);
            }
            $leave = $this->approvedLeave($members->get($id), $date);
            if ($leave?->day_part === 'full_day') {
                throw ValidationException::withMessages(['entries' => 'Approved full-day leave cannot be changed here. Please ask admin.']);
            }
        }

        return DB::transaction(function () use ($actor, $date, $entries, $members) {
            $saved = [];
            foreach ($entries as $entry) {
                $employee = $members->get((int) $entry['employee_id']);
                $record = $this->attendance->quickMark($employee, [
                    'attendance_date' => $date,
                    'day_type' => $entry['day_type'],
                    'half_day_part' => $entry['half_day_part'] ?? null,
                    'entry_reason' => 'Family attendance marked by Kamleshbhai login ('.self::ACTOR_EMAIL.'): '.str_replace('_', ' ', $entry['day_type'])
                        .(($entry['day_type'] === 'half_day') ? ' ('.str_replace('_', ' ', $entry['half_day_part']).')' : ''),
                ], $actor);
                $saved[] = [
                    'employee_id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'status' => $record->status,
                    'half_day_part' => $record->half_day_part,
                    'recorded_by' => $record->recorded_by,
                ];
            }

            return ['date' => $date, 'saved' => $saved];
        });
    }

    private function approvedLeave(Employee $employee, string $date): ?LeaveRequest
    {
        return LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('date_from', '<=', $date)
            ->whereDate('date_to', '>=', $date)
            ->first();
    }
}
