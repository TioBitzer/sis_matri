<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GradeRubricTest extends TestCase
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
    private function rubricUrl(array $c, array $component): string { return $this->url($c).'/components/'.$component['id'].'/rubric'; }
    private function rubricConfig(int $version = 0): array {
        $levels = array_map(fn ($p) => ['label' => 'Nivel '.$p, 'percentage' => $p, 'description' => 'Descripcion '.$p], [100,80,50,0]);
        return ['version' => $version, 'criteria' => [['name' => 'Diseno', 'weight' => 60, 'levels' => $levels], ['name' => 'Pruebas', 'weight' => 40, 'levels' => $levels]]];
    }
    private function evaluation($expected = null, bool $replace = false, int $version = 0): array {
        return ['rubric_version' => 1, 'evaluation_version' => $version, 'selections' => [1,2], 'feedback' => 'Revisar pruebas', 'expected_score' => $expected, 'replace_existing' => $replace];
    }
    public function test_rubric_sync_and_manual_edit_guard(): void {
        $c = $this->context(); $this->login($c); $components = $this->setupBook($c); $url = $this->rubricUrl($c,$components[0]);
        $this->getJson($url)->assertOk()->assertJsonPath('rubric', null);
        $this->putJson($url,$this->rubricConfig())->assertOk()->assertJsonPath('rubric.version',1);
        $this->putJson($url.'/evaluations/'.$c['detail'],$this->evaluation())->assertOk()->assertJsonPath('data.0.official_score',13.6)->assertJsonPath('data.0.evaluation.score',13.6)->assertJsonPath('rubric.locked',true);
        $this->assertDatabaseCount('grade_rubric_results',1);
        $this->putJson($this->url($c),['grades'=>[$this->mark($c,$components[0],12)]])->assertStatus(409);
        $this->putJson($url,$this->rubricConfig(1))->assertStatus(409);
        $this->putJson($url.'/evaluations/'.$c['detail'],$this->evaluation(13.6,false,1))->assertOk()->assertJsonPath('data.0.evaluation.version',2);
        $this->assertDatabaseCount('grade_rubric_results',1);
    }
    public function test_existing_grade_requires_confirmation_and_current_version(): void {
        $c=$this->context(); $this->login($c); $components=$this->completeGrades($c); $url=$this->rubricUrl($c,$components[0]);
        $this->putJson($url,$this->rubricConfig())->assertOk(); $eval=$url.'/evaluations/'.$c['detail'];
        $this->putJson($eval,$this->evaluation(16))->assertStatus(409);
        $this->putJson($eval,$this->evaluation(15,true))->assertStatus(409);
        $this->assertDatabaseCount('grade_rubric_results',0);
        $this->putJson($eval,$this->evaluation(16,true))->assertOk()->assertJsonPath('data.0.official_score',13.6);
        $this->putJson($eval,$this->evaluation(13.6,true))->assertStatus(409);
    }
    public function test_invalid_weights_levels_and_missing_selections(): void {
        $c=$this->context(); $this->login($c); $components=$this->setupBook($c); $url=$this->rubricUrl($c,$components[0]);
        $bad=$this->rubricConfig(); $bad['criteria'][0]['weight']=50; $this->putJson($url,$bad)->assertUnprocessable();
        $bad=$this->rubricConfig(); $bad['criteria'][0]['levels'][1]['percentage']=100; $this->putJson($url,$bad)->assertUnprocessable();
        $this->putJson($url,$this->rubricConfig())->assertOk();
        $bad=$this->evaluation(); $bad['selections']=[0]; $this->putJson($url.'/evaluations/'.$c['detail'],$bad)->assertUnprocessable();
        $this->assertDatabaseCount('grade_rubric_results',0);
    }
    public function test_foreign_component_detail_and_role_rejected(): void {
        $a=$this->context('A'); $b=$this->context('B'); $this->login($b); $bc=$this->setupBook($b);
        $this->login($a); $ac=$this->setupBook($a); $url=$this->rubricUrl($a,$ac[0]);
        $this->getJson($this->rubricUrl($b,$bc[0]))->assertNotFound();
        $this->getJson($this->rubricUrl($a,$bc[0]))->assertNotFound();
        $this->putJson($url,$this->rubricConfig())->assertOk();
        $this->putJson($url.'/evaluations/'.$b['detail'],$this->evaluation())->assertNotFound();
        $this->login($a,'registrar'); $this->getJson($url)->assertOk(); $this->putJson($url,$this->rubricConfig(1))->assertForbidden();
        $this->putJson($url.'/evaluations/'.$a['detail'],$this->evaluation())->assertForbidden();
    }
    public function test_closed_acta_prevents_rubric_changes(): void {
        $c=$this->context(); $this->login($c); $components=$this->completeGrades($c); $url=$this->rubricUrl($c,$components[0]);
        $this->putJson($url,$this->rubricConfig())->assertOk();
        $this->putJson($url.'/evaluations/'.$c['detail'],$this->evaluation(16,true))->assertOk();
        $this->attendance($c,'present'); $this->postJson($this->url($c).'/close')->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('writable',false)->assertJsonPath('data.0.official_score',13.6);
        $this->putJson($url,$this->rubricConfig(1))->assertStatus(409);
        $this->putJson($url.'/evaluations/'.$c['detail'],$this->evaluation(13.6,true,1))->assertStatus(409);
    }
}
