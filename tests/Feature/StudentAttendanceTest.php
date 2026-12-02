<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function context(string $suffix = 'A', string $status = 'completed'): array
    {
        $institution = Institution::create(['name' => 'Asistencia '.$suffix, 'code' => 'ATT-'.$suffix, 'type' => 'institute', 'is_active' => true]);
        $i = $institution->id;
        $unit = DB::table('academic_units')->insertGetId(['institution_id' => $i, 'name' => 'Curso '.$suffix, 'code' => 'U-'.$suffix, 'is_active' => true]);
        $period = DB::table('academic_periods')->insertGetId(['institution_id' => $i, 'name' => 'Periodo '.$suffix, 'code' => 'P-'.$suffix, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $campus = DB::table('campuses')->insertGetId(['institution_id' => $i, 'name' => 'Sede '.$suffix, 'code' => 'C-'.$suffix]);
        $program = DB::table('academic_programs')->insertGetId(['institution_id' => $i, 'name' => 'Programa '.$suffix, 'code' => 'PRO-'.$suffix, 'is_active' => true]);
        $plan = DB::table('academic_plans')->insertGetId(['academic_program_id' => $program, 'name' => 'Plan '.$suffix, 'version' => '1', 'is_active' => true]);
        $person = DB::table('people')->insertGetId(['institution_id' => $i, 'first_name' => 'Estudiante', 'last_name' => $suffix, 'document_type' => 'DNI', 'document_number' => str_pad((string) $i, 8, '0', STR_PAD_LEFT)]);
        $student = DB::table('students')->insertGetId(['person_id' => $person, 'student_code' => 'EST-'.$suffix, 'admission_date' => '2026-01-01', 'status' => 'active']);
        $record = DB::table('academic_records')->insertGetId(['student_id' => $student, 'academic_program_id' => $program, 'academic_plan_id' => $plan, 'start_date' => '2026-01-01', 'status' => 'active']);
        $offering = DB::table('academic_offerings')->insertGetId(['academic_unit_id' => $unit, 'academic_period_id' => $period, 'campus_id' => $campus, 'section' => 'A', 'capacity' => 30, 'is_active' => true]);
        $enrollment = DB::table('enrollments')->insertGetId(['student_id' => $student, 'academic_period_id' => $period, 'academic_record_id' => $record, 'enrollment_date' => '2026-01-01', 'status' => 'active']);
        $detail = DB::table('enrollment_details')->insertGetId(['enrollment_id' => $enrollment, 'academic_offering_id' => $offering, 'status' => 'active']);
        $schedule = DB::table('academic_schedules')->insertGetId(['academic_offering_id' => $offering, 'day_of_week' => 1, 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'is_active' => true]);
        $session = DB::table('class_sessions')->insertGetId(['academic_schedule_id' => $schedule, 'session_date' => '2026-01-05', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'status' => $status]);
        return compact('institution', 'student', 'enrollment', 'detail', 'session', 'offering', 'unit', 'period', 'campus');
    }

    private function login(array $c, string $role = 'institution_admin'): User
    {
        $user = User::factory()->create();
        $user->institutions()->attach($c['institution']->id, ['is_active' => true, 'role' => $role]);
        $this->actingAs($user)->withHeader('X-Institution-Id', (string) $c['institution']->id);
        return $user;
    }

    private function endpoint(array $c): string
    {
        return '/api/class-sessions/'.$c['session'].'/student-attendances';
    }

    private function payload(array $c, string $status = 'present'): array
    {
        return ['attendances' => [['enrollment_detail_id' => $c['detail'], 'status' => $status]]];
    }

    public function test_admin_can_read_roster_and_save_attendance(): void
    {
        $a = $this->context(); $user = $this->login($a);
        $this->getJson($this->endpoint($a))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.enrollment_detail_id', $a['detail'])->assertJsonPath('data.0.attendance', null);
        $this->putJson($this->endpoint($a), $this->payload($a))->assertOk()->assertJsonPath('data.0.attendance.status', 'present');
        $this->assertDatabaseHas('student_attendances', ['class_session_id' => $a['session'], 'enrollment_detail_id' => $a['detail'], 'recorded_by' => $user->id]);
    }

    public function test_correction_does_not_duplicate_attendance(): void
    {
        $a = $this->context(); $this->login($a);
        $this->putJson($this->endpoint($a), $this->payload($a))->assertOk();
        $this->putJson($this->endpoint($a), $this->payload($a, 'late'))->assertOk()->assertJsonPath('data.0.attendance.status', 'late');
        $this->assertDatabaseCount('student_attendances', 1);
    }

    public function test_foreign_session_is_not_accessible(): void
    {
        $a = $this->context('A'); $b = $this->context('B'); $this->login($a);
        $this->getJson($this->endpoint($b))->assertNotFound();
        $this->putJson($this->endpoint($b), $this->payload($b))->assertNotFound();
    }

    public function test_foreign_detail_rejects_entire_batch(): void
    {
        $a = $this->context('A'); $b = $this->context('B'); $this->login($a);
        $payload = ['attendances' => [...$this->payload($a)['attendances'], ...$this->payload($b)['attendances']]];
        $this->putJson($this->endpoint($a), $payload)->assertUnprocessable()->assertJsonValidationErrors('attendances');
        $this->assertDatabaseCount('student_attendances', 0);
    }

    public function test_detail_from_another_section_is_rejected(): void
    {
        $a = $this->context(); $this->login($a);
        $offering = DB::table('academic_offerings')->insertGetId(['academic_unit_id' => $a['unit'], 'academic_period_id' => $a['period'], 'campus_id' => $a['campus'], 'section' => 'B', 'capacity' => 30, 'is_active' => true]);
        $other = DB::table('enrollment_details')->insertGetId(['enrollment_id' => $a['enrollment'], 'academic_offering_id' => $offering, 'status' => 'active']);
        $this->putJson($this->endpoint($a), $this->payload(['detail' => $other]))->assertUnprocessable();
        $this->assertDatabaseCount('student_attendances', 0);
    }

    public function test_invalid_status_and_duplicate_rows_are_rejected(): void
    {
        $a = $this->context(); $this->login($a);
        $this->putJson($this->endpoint($a), $this->payload($a, 'unknown'))->assertUnprocessable();
        $row = $this->payload($a)['attendances'][0];
        $this->putJson($this->endpoint($a), ['attendances' => [$row, $row]])->assertUnprocessable();
        $this->assertDatabaseCount('student_attendances', 0);
    }

    public function test_scheduled_and_cancelled_sessions_cannot_receive_attendance(): void
    {
        $a = $this->context('A', 'scheduled'); $this->login($a);
        $this->putJson($this->endpoint($a), $this->payload($a))->assertStatus(409);
        DB::table('class_sessions')->where('id', $a['session'])->update(['status' => 'cancelled']);
        $this->putJson($this->endpoint($a), $this->payload($a))->assertStatus(409);
    }

    public function test_registrar_can_read_but_cannot_write(): void
    {
        $a = $this->context(); $this->login($a, 'registrar');
        $this->getJson($this->endpoint($a))->assertOk();
        $this->putJson($this->endpoint($a), $this->payload($a))->assertForbidden();
    }

    public function test_guest_and_teacher_cannot_access_in_initial_version(): void
    {
        $a = $this->context();
        $this->getJson($this->endpoint($a))->assertUnauthorized();
        $this->login($a, 'teacher');
        $this->getJson($this->endpoint($a))->assertForbidden();
        $this->putJson($this->endpoint($a), $this->payload($a))->assertForbidden();
    }

    public function test_existing_attendance_survives_enrollment_cancellation(): void
    {
        $a = $this->context(); $this->login($a);
        $this->putJson($this->endpoint($a), $this->payload($a))->assertOk();
        DB::table('enrollment_details')->where('id', $a['detail'])->update(['status' => 'cancelled']);
        DB::table('enrollments')->where('id', $a['enrollment'])->update(['status' => 'cancelled']);
        $this->getJson($this->endpoint($a))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.attendance.status', 'present');
    }

    public function test_unmarked_inactive_or_late_enrollment_is_not_eligible(): void
    {
        $a = $this->context(); $this->login($a);
        DB::table('enrollments')->where('id', $a['enrollment'])->update(['enrollment_date' => '2026-01-06']);
        $this->getJson($this->endpoint($a))->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($this->endpoint($a), $this->payload($a))->assertUnprocessable();
        DB::table('enrollments')->where('id', $a['enrollment'])->update(['enrollment_date' => '2026-01-01']);
        DB::table('enrollment_details')->where('id', $a['detail'])->update(['status' => 'cancelled']);
        $this->getJson($this->endpoint($a))->assertOk()->assertJsonCount(0, 'data');
        $this->putJson($this->endpoint($a), $this->payload($a))->assertUnprocessable();
    }
}
