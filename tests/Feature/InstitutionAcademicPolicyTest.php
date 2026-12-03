<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstitutionAcademicPolicyTest extends TestCase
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
    private function policy(int $version = 0, float $grade = 13.5, int $attendance = 80): array
    {
        return ['expected_version' => $version, 'passing_grade' => $grade, 'minimum_attendance' => $attendance];
    }

    public function test_default_values_are_read_without_creating_rows(): void
    {
        $c = $this->context(); $this->login($c);
        $this->getJson('/api/academic-policy')->assertOk()->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.passing_grade', 11)->assertJsonPath('data.minimum_attendance', 70);
        $this->assertDatabaseCount('institution_academic_policies', 0);
    }

    public function test_update_is_versioned_and_isolated_per_institution(): void
    {
        $a = $this->context('A'); $b = $this->context('B'); $user = $this->login($a);
        $this->putJson('/api/academic-policy', $this->policy())->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by', $user->id);
        $this->putJson('/api/academic-policy', $this->policy())->assertStatus(409);
        $this->putJson('/api/academic-policy', $this->policy(1, 14, 85))->assertOk()->assertJsonPath('data.version', 2);
        $this->login($b);
        $this->getJson('/api/academic-policy')->assertOk()->assertJsonPath('data.version', 0);
        $this->assertDatabaseCount('institution_academic_policies', 1);
        $this->assertDatabaseHas('institution_academic_policies', ['institution_id' => $a['institution']->id, 'minimum_attendance' => 85, 'version' => 2]);
    }

    public function test_only_institution_admin_can_read_or_write(): void
    {
        $a = $this->context('A'); $b = $this->context('B');
        foreach (['teacher', 'student', 'registrar', 'member'] as $role) {
            $this->login($a, $role);
            $this->getJson('/api/academic-policy')->assertForbidden();
            $this->putJson('/api/academic-policy', $this->policy())->assertForbidden();
        }
        $this->login($a);
        $this->withHeader('X-Institution-Id', (string) $b['institution']->id)->putJson('/api/academic-policy', $this->policy())->assertForbidden();
        $this->assertDatabaseCount('institution_academic_policies', 0);
    }

    public function test_invalid_values_and_tenant_override_are_rejected(): void
    {
        $a = $this->context(); $this->login($a);
        $this->putJson('/api/academic-policy', $this->policy(0, 21, 101))->assertUnprocessable();
        $this->putJson('/api/academic-policy', $this->policy() + ['institution_id' => 999])->assertUnprocessable();
        $this->assertDatabaseCount('institution_academic_policies', 0);
    }

    public function test_new_scheme_can_adopt_versioned_defaults(): void
    {
        $a = $this->context(); $this->login($a);
        $this->putJson('/api/academic-policy', $this->policy())->assertOk();
        $payload = array_replace($this->config(), ['passing_grade' => 13.5, 'minimum_attendance' => 80,
            'use_institution_defaults' => true, 'policy_version' => 0]);
        $this->putJson($this->url($a).'/scheme', $payload)->assertStatus(409);
        $payload['policy_version'] = 1;
        $this->putJson($this->url($a).'/scheme', $payload)->assertOk()->assertJsonPath('scheme.passing_grade', '13.50')
            ->assertJsonPath('scheme.minimum_attendance', 80);
        $this->putJson($this->url($a).'/scheme', $payload)->assertStatus(409);
    }

    public function test_policy_changes_do_not_mutate_existing_schemes_or_grades(): void
    {
        $a = $this->context(); $this->login($a); $components = $this->setupBook($a);
        $this->putJson($this->url($a), ['grades' => [$this->mark($a, $components[0], 16), $this->mark($a, $components[1], 12)]])->assertOk();
        $this->putJson('/api/academic-policy', $this->policy())->assertOk();
        $this->getJson($this->url($a))->assertOk()->assertJsonPath('scheme.passing_grade', '11.00')
            ->assertJsonPath('scheme.minimum_attendance', 70)->assertJsonPath('data.0.final_grade', 13.6);
        $this->assertDatabaseCount('student_grades', 2);
    }
}
