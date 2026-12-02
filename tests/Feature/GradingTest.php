<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GradingTest extends TestCase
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
    public function test_admin_can_configure_and_calculate_weighted_grades(): void {
        $c = $this->context(); $this->login($c);
        $this->getJson($this->url($c))->assertOk()->assertJsonPath('scheme', null);
        $components = $this->setupBook($c);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0], 16)]])->assertOk()->assertJsonPath('data.0.final_grade', null);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[1], 12)]])->assertOk()->assertJsonPath('data.0.final_grade', 13.6);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[1], 10)]])->assertOk()->assertJsonPath('data.0.final_grade', 12.4);
        $this->assertDatabaseCount('student_grades', 2);
    }
    public function test_zero_is_a_valid_score_and_not_missing(): void {
        $c = $this->context(); $this->login($c); $components = $this->setupBook($c);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0], 0), $this->mark($c, $components[1], 0)]])->assertOk()->assertJsonPath('data.0.grade_status', 'below_passing_grade');
    }
    public function test_invalid_weights_are_rejected(): void {
        $c = $this->context(); $this->login($c); $data = $this->config(); $data['components'][0]['weight'] = 30;
        $this->putJson($this->url($c).'/scheme', $data)->assertUnprocessable();
        $this->assertDatabaseCount('grading_schemes', 0);
    }
    public function test_invalid_scores_and_duplicate_pairs_are_rejected(): void {
        $c = $this->context(); $this->login($c); $components = $this->setupBook($c);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0], 21)]])->assertUnprocessable();
        $row = $this->mark($c, $components[0]);
        $this->putJson($this->url($c), ['grades' => [$row, $row]])->assertUnprocessable();
        $this->assertDatabaseCount('student_grades', 0);
    }
    public function test_scheme_cannot_change_after_grades(): void {
        $c = $this->context(); $this->login($c); $components = $this->setupBook($c);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0])]])->assertOk();
        $this->putJson($this->url($c).'/scheme', $this->config())->assertStatus(409);
    }
    public function test_foreign_offering_and_foreign_rows_are_rejected(): void {
        $a = $this->context('A'); $b = $this->context('B'); $this->login($b); $bc = $this->setupBook($b);
        $this->login($a); $ac = $this->setupBook($a);
        $this->getJson($this->url($b))->assertNotFound();
        $this->putJson($this->url($b).'/scheme', $this->config())->assertNotFound();
        $this->putJson($this->url($a), ['grades' => [$this->mark($a, $ac[0]), $this->mark($b, $ac[0])]])->assertUnprocessable();
        $this->putJson($this->url($a), ['grades' => [$this->mark($a, $bc[0])]])->assertUnprocessable();
        $this->assertDatabaseCount('student_grades', 0);
    }
    public function test_registrar_is_read_only_and_teacher_is_forbidden(): void {
        $c = $this->context(); $this->login($c, 'registrar');
        $this->getJson($this->url($c))->assertOk();
        $this->putJson($this->url($c).'/scheme', $this->config())->assertForbidden();
        $this->login($c, 'teacher'); $this->getJson($this->url($c))->assertForbidden();
    }
    public function test_cancelled_enrollment_cannot_receive_grade(): void {
        $c = $this->context(); $this->login($c); $components = $this->setupBook($c);
        DB::table('enrollment_details')->where('id', $c['detail'])->update(['status' => 'cancelled']);
        $this->putJson($this->url($c), ['grades' => [$this->mark($c, $components[0])]])->assertUnprocessable();
    }
}
