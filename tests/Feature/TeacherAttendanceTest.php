<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeacherAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function context(string $suffix = 'A', string $status = 'completed'): array
    {
        $institution = Institution::create(['name' => 'Docentes '.$suffix, 'code' => 'TA-'.$suffix, 'type' => 'institute', 'is_active' => true]);
        $i = $institution->id;
        $unit = DB::table('academic_units')->insertGetId(['institution_id' => $i, 'name' => 'Curso '.$suffix, 'code' => 'U-'.$suffix, 'is_active' => true]);
        $period = DB::table('academic_periods')->insertGetId(['institution_id' => $i, 'name' => 'Periodo '.$suffix, 'code' => 'P-'.$suffix, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $campus = DB::table('campuses')->insertGetId(['institution_id' => $i, 'name' => 'Sede '.$suffix, 'code' => 'C-'.$suffix]);
        $person = DB::table('people')->insertGetId(['institution_id' => $i, 'first_name' => 'Docente', 'last_name' => $suffix, 'document_type' => 'DNI', 'document_number' => str_pad((string) $i, 8, '0', STR_PAD_LEFT)]);
        $teacher = DB::table('teachers')->insertGetId(['person_id' => $person, 'institution_id' => $i, 'employee_code' => 'DOC-'.$suffix, 'is_active' => true]);
        $offering = DB::table('academic_offerings')->insertGetId(['academic_unit_id' => $unit, 'academic_period_id' => $period, 'campus_id' => $campus, 'section' => 'A', 'capacity' => 30, 'is_active' => true]);
        $assignment = DB::table('teaching_assignments')->insertGetId(['teacher_id' => $teacher, 'academic_offering_id' => $offering, 'role' => 'Titular']);
        $schedule = DB::table('academic_schedules')->insertGetId(['academic_offering_id' => $offering, 'day_of_week' => 1, 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'is_active' => true]);
        $session = DB::table('class_sessions')->insertGetId(['academic_schedule_id' => $schedule, 'session_date' => '2026-01-05', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'status' => $status]);
        return compact('institution', 'teacher', 'assignment', 'offering', 'session');
    }

    private function login(array $c, string $role = 'institution_admin'): User
    {
        $user = User::factory()->create();
        $user->institutions()->attach($c['institution']->id, ['is_active' => true, 'role' => $role]);
        $this->actingAs($user)->withHeader('X-Institution-Id', (string) $c['institution']->id);
        return $user;
    }
    private function url(array $c): string { return '/api/class-sessions/'.$c['session'].'/teacher-attendances'; }
    private function payload(array $c): array { return ['teacher_id' => $c['teacher'], 'status' => 'present', 'check_in' => '08:00', 'check_out' => '10:00', 'topic' => 'Introducción']; }

    public function test_admin_can_read_and_register_attendance(): void
    {
        $c = $this->context(); $user = $this->login($c);
        $this->getJson($this->url($c))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.attendance', null)->assertJsonPath('data.0.scheduled_minutes', 120);
        $this->putJson($this->url($c), $this->payload($c))->assertOk()->assertJsonPath('data.0.attendance.status', 'present')->assertJsonPath('data.0.recorded_minutes', 120);
        $this->assertDatabaseHas('teacher_attendances', ['class_session_id' => $c['session'], 'teacher_id' => $c['teacher'], 'recorded_by' => $user->id]);
    }
    public function test_correction_does_not_duplicate(): void
    {
        $c = $this->context(); $this->login($c);
        $this->putJson($this->url($c), $this->payload($c))->assertOk();
        $this->putJson($this->url($c), array_replace($this->payload($c), ['status' => 'late', 'check_in' => '08:15']))->assertOk()->assertJsonPath('data.0.recorded_minutes', 105);
        $this->assertDatabaseCount('teacher_attendances', 1);
    }
    public function test_invalid_times_and_status_are_rejected(): void
    {
        $c = $this->context(); $this->login($c);
        foreach ([['check_out' => '07:00'], ['check_in' => '08:30'], ['status' => 'unknown'], ['check_out' => null], ['status' => 'absent']] as $changes) {
            $this->putJson($this->url($c), array_replace($this->payload($c), $changes))->assertUnprocessable();
        }
        $this->assertDatabaseCount('teacher_attendances', 0);
    }
    public function test_absence_and_justification_have_no_marked_hours(): void
    {
        $c = $this->context(); $this->login($c);
        $payload = ['teacher_id' => $c['teacher'], 'status' => 'absent'];
        $this->putJson($this->url($c), $payload)->assertOk()->assertJsonPath('data.0.recorded_minutes', null);
        $payload['status'] = 'excused';
        $this->putJson($this->url($c), $payload)->assertUnprocessable();
        $this->putJson($this->url($c), $payload + ['observations' => 'Justificación de prueba'])->assertOk()->assertJsonPath('data.0.attendance.status', 'excused');
    }
    public function test_foreign_tenant_and_unassigned_teacher_rejected(): void
    {
        $a = $this->context('A'); $b = $this->context('B'); $this->login($a);
        $this->getJson($this->url($b))->assertNotFound();
        $this->putJson($this->url($b), $this->payload($b))->assertNotFound();
        $this->putJson($this->url($a), $this->payload($b))->assertUnprocessable();
        DB::table('teaching_assignments')->where('id', $a['assignment'])->delete();
        $this->putJson($this->url($a), $this->payload($a))->assertUnprocessable();
    }
    public function test_history_survives_assignment_removal(): void
    {
        $c = $this->context(); $this->login($c);
        $this->putJson($this->url($c), $this->payload($c))->assertOk();
        DB::table('teaching_assignments')->where('id', $c['assignment'])->delete();
        $this->getJson($this->url($c))->assertOk()->assertJsonPath('data.0.currently_assigned', false)->assertJsonPath('data.0.attendance.status', 'present');
    }
    public function test_unfinished_sessions_and_permissions(): void
    {
        $c = $this->context('A', 'scheduled');
        $this->getJson($this->url($c))->assertUnauthorized();
        $this->login($c); $this->putJson($this->url($c), $this->payload($c))->assertStatus(409);
        DB::table('class_sessions')->where('id', $c['session'])->update(['status' => 'cancelled']);
        $this->putJson($this->url($c), $this->payload($c))->assertStatus(409);
        $this->login($c, 'registrar'); $this->getJson($this->url($c))->assertOk(); $this->putJson($this->url($c), $this->payload($c))->assertForbidden();
        $this->login($c, 'teacher'); $this->getJson($this->url($c))->assertForbidden();
    }
    public function test_supervision_is_scoped_and_date_filtered(): void
    {
        $a = $this->context('A'); $b = $this->context('B'); $this->login($a);
        $this->getJson('/api/teacher-attendances?from=2026-01-01&to=2026-01-31')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.teacher.id', $a['teacher'])->assertJsonPath('data.0.attendance', null);
        $this->getJson('/api/teacher-attendances?from=2026-02-01&to=2026-02-28')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/teacher-attendances?from=2026-01-01&to=2026-12-31')->assertUnprocessable();
    }
}
