<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PersonalJustificationTest extends TestCase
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
    private function studentRequest(array $c): array
    {
        $this->attendance($c,'absent');
        return ['type'=>'student','class_session_id'=>$c['session'],'attendance_id'=>DB::table('student_attendances')->where('class_session_id',$c['session'])->where('enrollment_detail_id',$c['detail'])->value('id'),'reason'=>'Solicitud de prueba'];
    }
    private function decide(int $id,string $status='approved')
    {
        return $this->patchJson('/api/justifications/'.$id.'/verdict',['status'=>$status,'reviewer_notes'=>'Revisión de prueba']);
    }
    private function personal(array $c, string $role, int $person): User
    {
        $user = $this->login($c, $role);
        $user->institutions()->updateExistingPivot($c['institution']->id, ['person_id'=>$person]);
        return $user;
    }
    private function studentPerson(array $c): int { return (int) DB::table('students')->where('id',$c['student'])->value('person_id'); }
    public function test_student_can_submit_and_admin_can_approve(): void
    {
        $c=$this->context(); $this->login($c); $v=$this->studentRequest($c);
        $u=$this->personal($c,'student',$this->studentPerson($c));
        $this->getJson('/api/me/justifications/candidates')->assertOk()->assertJsonPath('data.0.attendance_id',$v['attendance_id']);
        $id=$this->postJson('/api/me/justifications',$v)->assertCreated()->assertJsonPath('data.status','pending')->json('data.id');
        $this->assertDatabaseHas('attendance_justifications',['id'=>$id,'created_by'=>$u->id]);
        $this->assertDatabaseHas('student_attendances',['id'=>$v['attendance_id'],'status'=>'absent']);
        $this->postJson('/api/me/justifications',$v)->assertStatus(409);
        $this->getJson('/api/me/justifications/candidates')->assertOk()->assertJsonCount(0,'data');
        $this->decide($id)->assertForbidden();
        $this->login($c); $this->decide($id)->assertOk();
        $this->actingAs($u)->getJson('/api/me/justifications')->assertOk()->assertJsonPath('data.0.status','approved');
        $this->assertDatabaseHas('student_attendances',['id'=>$v['attendance_id'],'status'=>'excused']);
    }
    public function test_student_cannot_request_other_person_or_cross_tenant(): void
    {
        $a=$this->context('A'); $b=$this->context('B'); $this->login($b); $v=$this->studentRequest($b);
        $this->personal($a,'student',$this->studentPerson($a));
        $this->postJson('/api/me/justifications',$v)->assertNotFound();
        $this->getJson('/api/me/justifications')->assertOk()->assertJsonCount(0,'data');
        $this->getJson('/api/me/justifications/candidates')->assertOk()->assertJsonCount(0,'data');
        $this->withHeader('X-Institution-Id',(string)$b['institution']->id)->getJson('/api/me/justifications')->assertForbidden();
    }
    public function test_same_tenant_other_student_is_not_visible(): void
    {
        $c=$this->context(); $this->login($c); $v=$this->studentRequest($c);
        $id=$this->postJson('/api/justifications',$v)->assertCreated()->json('data.id');
        $person=DB::table('people')->insertGetId(['institution_id'=>$c['institution']->id,'first_name'=>'Otro','last_name'=>'Alumno','document_type'=>'DNI','document_number'=>'12345678']);
        DB::table('students')->insert(['person_id'=>$person,'student_code'=>'EST-OTHER','admission_date'=>'2026-01-01','status'=>'active']);
        $this->personal($c,'student',$person);
        $this->postJson('/api/me/justifications',$v)->assertNotFound();
        $this->getJson('/api/me/justifications')->assertOk()->assertJsonCount(0,'data');
        $this->getJson('/api/me/justifications/candidates')->assertOk()->assertJsonCount(0,'data');
        $this->personal($c,'student',$this->studentPerson($c));
        $this->getJson('/api/me/justifications')->assertOk()->assertJsonPath('data.0.id',$id);
    }
    public function test_teacher_can_submit_own_absence_and_not_student_request(): void
    {
        $c=$this->context(); $this->login($c); $v=$this->studentRequest($c); $i=$c['institution']->id;
        $person=DB::table('people')->insertGetId(['institution_id'=>$i,'first_name'=>'Docente','last_name'=>'Prueba','document_type'=>'DNI','document_number'=>'87654321']);
        $teacher=DB::table('teachers')->insertGetId(['institution_id'=>$i,'person_id'=>$person,'employee_code'=>'DOC-TEST','is_active'=>true]);
        DB::table('teaching_assignments')->insert(['teacher_id'=>$teacher,'academic_offering_id'=>$c['offering'],'role'=>'Titular']);
        $this->putJson('/api/class-sessions/'.$c['session'].'/teacher-attendances',['teacher_id'=>$teacher,'status'=>'absent'])->assertOk();
        $mark=DB::table('teacher_attendances')->where('teacher_id',$teacher)->value('id');
        $this->personal($c,'teacher',$person);
        $this->getJson('/api/me/justifications/candidates')->assertOk()->assertJsonPath('data.0.attendance_id',$mark);
        $this->postJson('/api/me/justifications',$v)->assertForbidden();
        $id=$this->postJson('/api/me/justifications',['type'=>'teacher','class_session_id'=>$c['session'],'attendance_id'=>$mark,'reason'=>'Motivo docente'])->assertCreated()->json('data.id');
        $this->getJson('/api/me/justifications')->assertOk()->assertJsonPath('data.0.id',$id);
    }
    public function test_closed_acta_is_not_eligible(): void
    {
        $c=$this->context(); $this->login($c); $v=$this->studentRequest($c); $this->completeGrades($c);
        $this->postJson($this->url($c).'/close')->assertOk();
        $this->personal($c,'student',$this->studentPerson($c));
        $this->getJson('/api/me/justifications/candidates')->assertOk()->assertJsonCount(0,'data');
        $this->postJson('/api/me/justifications',$v)->assertStatus(409);
    }
    public function test_unlinked_membership_and_admin_cannot_use_personal_routes(): void
    {
        $c=$this->context(); $this->login($c); $this->getJson('/api/me/justifications')->assertForbidden();
        $this->login($c,'student'); $this->getJson('/api/me/justifications')->assertForbidden();
        $this->getJson('/api/me/justifications/candidates')->assertForbidden();
        $this->postJson('/api/me/justifications',['type'=>'student','class_session_id'=>$c['session'],'attendance_id'=>1,'reason'=>'Prueba'])->assertForbidden();
    }
}
