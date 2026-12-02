<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GradeReportTest extends TestCase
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


    private function url(array $c): string { return '/api/academic-offerings/'.$c['offering'].'/gradebook'; }
    private function config(): array {
        return ['passing_grade' => 11, 'minimum_attendance' => 70, 'components' => [
            ['code' => 'EC1', 'name' => 'Evaluacion 1', 'weight' => 40],
            ['code' => 'EP', 'name' => 'Examen parcial', 'weight' => 60],
        ]];
    }
    private function setupBook(array $c): array {
        return $this->putJson($this->url($c).'/scheme', $this->config())->assertOk()->json('scheme.components');
    }
    private function mark(array $c, array $component, $score = 16): array {
        return ['enrollment_detail_id' => $c['detail'], 'grade_component_id' => $component['id'], 'score' => $score];
    }
    private function completeGrades(array $c): array {
        $components = $this->setupBook($c);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0]), $this->mark($c, $components[1])]])->assertOk();
        return $components;
    }
    private function attendance(array $c, string $status): void {
        $this->putJson('/api/class-sessions/'.$c['session'].'/student-attendances', ['attendances' => [['enrollment_detail_id' => $c['detail'], 'status' => $status]]])->assertOk();
    }
    public function test_close_persists_snapshot_and_blocks_edits(): void {
        $c = $this->context(); $user = $this->login($c); $components = $this->completeGrades($c);
        $this->attendance($c, 'late');
        $this->postJson($this->url($c).'/close')->assertOk()->assertJsonPath('report.status', 'closed')->assertJsonPath('data.0.condition', 'passed');
        $this->assertDatabaseHas('grade_reports', ['academic_offering_id' => $c['offering'], 'closed_by' => $user->id]);
        $this->assertDatabaseCount('grade_report_entries', 1);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0], 0)]])->assertStatus(409);
        $this->putJson($this->url($c).'/scheme', $this->config())->assertStatus(409);
        $this->postJson($this->url($c).'/close')->assertStatus(409);
        DB::table('student_attendances')->where('class_session_id', $c['session'])->update(['status' => 'absent']);
        $this->getJson($this->url($c))->assertOk()->assertJsonPath('data.0.attendance.late', 1)->assertJsonPath('data.0.condition', 'passed');
    }
    public function test_missing_attendance_prevents_close(): void {
        $c = $this->context(); $this->login($c); $this->completeGrades($c);
        $this->getJson($this->url($c))->assertOk()->assertJsonPath('data.0.attendance.unmarked', 1)->assertJsonPath('data.0.attendance.percentage', null);
        $this->postJson($this->url($c).'/close')->assertStatus(409);
        $this->assertDatabaseCount('grade_reports', 0);
    }
    public function test_missing_grades_prevent_close(): void {
        $c = $this->context(); $this->login($c); $this->setupBook($c); $this->attendance($c, 'present');
        $this->postJson($this->url($c).'/close')->assertStatus(409);
    }
    public function test_dpi_with_complete_absence(): void {
        $c = $this->context(); $this->login($c); $this->completeGrades($c); $this->attendance($c, 'absent');
        $this->getJson($this->url($c))->assertOk()->assertJsonPath('data.0.condition', 'dpi');
        $this->postJson($this->url($c).'/close')->assertOk()->assertJsonPath('data.0.condition', 'dpi');
    }
    public function test_excused_only_has_no_denominator(): void {
        $c = $this->context(); $this->login($c); $this->completeGrades($c); $this->attendance($c, 'excused');
        $this->getJson($this->url($c))->assertOk()->assertJsonPath('data.0.attendance.excused', 1)->assertJsonPath('data.0.attendance.percentage', null);
        $this->postJson($this->url($c).'/close')->assertStatus(409);
    }
    public function test_scheduled_sessions_prevent_close(): void {
        $c = $this->context('A', 'scheduled'); $this->login($c); $this->completeGrades($c);
        $this->postJson($this->url($c).'/close')->assertStatus(409);
    }
    public function test_foreign_and_registrar_cannot_close(): void {
        $a = $this->context('A'); $b = $this->context('B'); $this->login($a);
        $this->postJson($this->url($b).'/close')->assertNotFound();
        $this->login($a, 'registrar'); $this->postJson($this->url($a).'/close')->assertForbidden();
    }
}
