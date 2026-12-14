<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeSalaryRate;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FamilyAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make(string $code, string $email, string $name, ?array $permissions = null): Employee
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email, 'company_id' => null, 'role' => 'employee', 'active' => true, 'permissions' => $permissions]);

        return Employee::create(['user_id' => $user->id, 'employee_code' => $code, 'active' => true, 'shift_start' => '09:00', 'shift_end' => '18:00', 'working_minutes' => 480, 'half_day_minutes' => 240, 'grace_minutes' => 15, 'weekly_offs' => []]);
    }

    private function family(?array $kamleshPermissions = null): array
    {
        return [
            $this->make('002', 'kamleshbhai@gmail.com', 'kamleshbhai', $kamleshPermissions),
            $this->make('003', 'kamleshbhaiwife@gmail.com', 'kamleshbhaiwife'),
            $this->make('004', 'kamleshbhaigirs@gmail.com', 'Kamleshbhai Daughter'),
            $this->make('001', 'nitin@example.com', 'Nitin'),
        ];
    }

    public function test_kamlesh_saves_three_together_with_half_parts_audit_and_no_selfie(): void
    {
        [$k, $w, $d, $nitin] = $this->family();
        $this->actingAs($k->user)->getJson('/api/me')->assertOk()->assertJsonPath('can_record_family_attendance', true);
        $this->actingAs($k->user)->getJson('/api/attendance/family-today')->assertOk()
            ->assertJsonPath('date', '2026-12-14')->assertJsonCount(3, 'employees')
            ->assertJsonPath('employees.0.employee_code', '002')->assertJsonMissing(['employee_code' => '001']);

        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $k->id, 'day_type' => 'full_day'],
            ['employee_id' => $w->id, 'day_type' => 'half_day', 'half_day_part' => 'second_half'],
            ['employee_id' => $d->id, 'day_type' => 'absent'],
        ]])->assertOk()->assertJsonCount(3, 'saved');

        $this->assertDatabaseHas('attendance_records', ['employee_id' => $k->id, 'status' => 'present', 'work_minutes' => 480, 'recorded_by' => $k->user_id, 'selfie_path' => null, 'clock_in_latitude' => null]);
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $w->id, 'status' => 'half_day', 'half_day_part' => 'second_half', 'work_minutes' => 240, 'recorded_by' => $k->user_id]);
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $d->id, 'status' => 'absent', 'work_minutes' => 0, 'recorded_by' => $k->user_id]);
        $this->assertDatabaseMissing('attendance_records', ['employee_id' => $nitin->id]);
        $this->assertStringContainsString('Kamleshbhai login', AttendanceRecord::where('employee_id', $w->id)->value('entry_reason'));

        // Same-day correction, first half.
        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['attendance_date' => '2026-12-14', 'entries' => [
            ['employee_id' => $w->id, 'day_type' => 'half_day', 'half_day_part' => 'first_half'],
        ]])->assertOk();
        $this->assertSame(1, AttendanceRecord::where('employee_id', $w->id)->count());
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $w->id, 'half_day_part' => 'first_half']);
    }

    public function test_past_date_nitin_tamper_and_other_employee_are_rejected(): void
    {
        [$k, $w, $d, $nitin] = $this->family();
        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['attendance_date' => '2026-12-13', 'entries' => [
            ['employee_id' => $k->id, 'day_type' => 'full_day'],
        ]])->assertUnprocessable();
        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $k->id, 'day_type' => 'full_day'],
            ['employee_id' => $nitin->id, 'day_type' => 'full_day'],
        ]])->assertUnprocessable();
        $this->assertSame(0, AttendanceRecord::count());
        $this->actingAs($nitin->user)->getJson('/api/attendance/family-today')->assertForbidden();
        $this->actingAs($w->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $w->id, 'day_type' => 'full_day'],
        ]])->assertForbidden();
    }

    public function test_role_permissions_stay_the_authority(): void
    {
        // Assigned view_stock works, unassigned view_attendance stays denied.
        [$k] = $this->family(['clock_attendance', 'view_stock']);
        $this->actingAs($k->user)->getJson('/api/stock/items')->assertOk();
        $this->actingAs($k->user)->getJson('/api/attendance')->assertForbidden();
        $this->actingAs($k->user)->getJson('/api/attendance/family-today')->assertOk();

        // Admin removes clock_attendance: family page closes too.
        $k->user->update(['permissions' => ['view_stock']]);
        $this->actingAs($k->user->fresh())->getJson('/api/attendance/family-today')->assertForbidden();
        $this->actingAs($k->user->fresh())->getJson('/api/stock/items')->assertOk();
    }

    public function test_admin_still_works_and_approved_full_leave_is_not_overwritten(): void
    {
        [$k, $w, $d, $nitin] = $this->family();
        $admin = User::factory()->create(['role' => 'super_admin', 'active' => true]);
        $this->actingAs($admin)->postJson('/api/attendance/quick-mark', [
            'employee_id' => $nitin->id, 'attendance_date' => '2026-12-13', 'day_type' => 'full_day',
        ])->assertSuccessful();

        $type = LeaveType::create(['name' => 'Casual', 'paid' => true, 'active' => true]);
        LeaveRequest::create(['employee_id' => $d->id, 'leave_type_id' => $type->id, 'date_from' => '2026-12-14', 'date_to' => '2026-12-14', 'day_part' => 'full_day', 'reason' => 'Family work', 'status' => 'approved']);
        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $d->id, 'day_type' => 'full_day'],
        ]])->assertUnprocessable();
        $this->assertDatabaseMissing('attendance_records', ['employee_id' => $d->id]);
    }

    public function test_kamlesh_has_no_self_clock_or_break_flow_but_family_and_others_stay(): void
    {
        Storage::fake('local');
        [$k, $w, $d, $nitin] = $this->family();
        $this->actingAs($k->user)->getJson('/api/me')->assertOk()
            ->assertJsonPath('family_attendance_only', true)
            ->assertJsonPath('can_record_family_attendance', true);
        $this->actingAs($nitin->user)->getJson('/api/me')->assertOk()
            ->assertJsonPath('family_attendance_only', false);

        // Valid payloads, still rejected server-side for Kamleshbhai.
        $this->actingAs($k->user)->withHeader('Accept', 'application/json')->post('/api/attendance/clock-in', [
            'selfie' => UploadedFile::fake()->image('selfie.jpg'), 'latitude' => 22.3, 'longitude' => 70.8,
        ])->assertForbidden();
        $this->actingAs($k->user)->postJson('/api/attendance/clock-out', [
            'latitude' => 22.3, 'longitude' => 70.8, 'work_done' => 'Work', 'learned' => 'Learning',
        ])->assertForbidden();
        $this->actingAs($k->user)->postJson('/api/attendance/break-in')->assertForbidden();
        $this->actingAs($k->user)->withHeader('Accept', 'application/json')->post('/api/attendance/break-out', [
            'selfie' => UploadedFile::fake()->image('break.jpg'),
        ])->assertForbidden();
        $this->assertSame(0, AttendanceRecord::count());

        // Family Attendance still works.
        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $k->id, 'day_type' => 'full_day'],
            ['employee_id' => $w->id, 'day_type' => 'full_day'],
            ['employee_id' => $d->id, 'day_type' => 'absent'],
        ]])->assertOk()->assertJsonCount(3, 'saved');

        // Another employee clock-in is unchanged.
        $this->actingAs($nitin->user)->withHeader('Accept', 'application/json')->post('/api/attendance/clock-in', [
            'selfie' => UploadedFile::fake()->image('nitin.jpg'), 'latitude' => 22.3, 'longitude' => 70.8,
        ])->assertSuccessful();

        // Permission removed: family page closes, self clock does not come back.
        $k->user->update(['permissions' => ['view_stock']]);
        $this->actingAs($k->user->fresh())->getJson('/api/attendance/family-today')->assertForbidden();
        $this->actingAs($k->user->fresh())->withHeader('Accept', 'application/json')->post('/api/attendance/clock-in', [
            'selfie' => UploadedFile::fake()->image('selfie.jpg'), 'latitude' => 22.3, 'longitude' => 70.8,
        ])->assertForbidden();
    }

    public function test_family_attendance_flows_into_existing_salary_module(): void
    {
        [$k, $w, $d] = $this->family();
        $admin = User::factory()->create(['role' => 'super_admin', 'active' => true]);
        // Test data only: each employee keeps their own mode and rates.
        EmployeeSalaryRate::create(['employee_id' => $k->id, 'effective_month' => '2026-12-01', 'salary_mode' => 'daily', 'monthly_salary' => 0, 'full_day_rate' => 500, 'half_day_rate' => 250, 'created_by' => $admin->id]);
        EmployeeSalaryRate::create(['employee_id' => $w->id, 'effective_month' => '2026-12-01', 'salary_mode' => 'daily', 'monthly_salary' => 0, 'full_day_rate' => 400, 'half_day_rate' => 200, 'created_by' => $admin->id]);
        EmployeeSalaryRate::create(['employee_id' => $d->id, 'effective_month' => '2026-12-01', 'salary_mode' => 'daily', 'monthly_salary' => 0, 'full_day_rate' => 300, 'half_day_rate' => 150, 'created_by' => $admin->id]);

        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $k->id, 'day_type' => 'full_day'],
            ['employee_id' => $w->id, 'day_type' => 'half_day', 'half_day_part' => 'first_half'],
            ['employee_id' => $d->id, 'day_type' => 'absent'],
        ]])->assertOk();

        $rows = collect($this->actingAs($admin)->getJson('/api/salaries?month=2026-12')->assertOk()->json('rows'))->keyBy('employee.employee_code');
        $this->assertEquals(500, $rows['002']['final_payable']);
        $this->assertEquals(200, $rows['003']['final_payable']);
        $this->assertEquals(0, $rows['004']['final_payable']);
        $this->assertSame('daily', $rows['003']['salary_mode']);

        // Same-day correction half to full: one record, salary updates, no double count.
        $this->actingAs($k->user)->postJson('/api/attendance/family-today', ['entries' => [
            ['employee_id' => $w->id, 'day_type' => 'full_day'],
        ]])->assertOk();
        $this->assertSame(1, AttendanceRecord::where('employee_id', $w->id)->count());
        $rows = collect($this->actingAs($admin)->getJson('/api/salaries?month=2026-12')->assertOk()->json('rows'))->keyBy('employee.employee_code');
        $this->assertEquals(400, $rows['003']['final_payable']);
    }
}
