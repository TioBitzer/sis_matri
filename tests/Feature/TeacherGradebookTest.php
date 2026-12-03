<?php

namespace Tests\Feature;

use App\Models\AcademicOffering;
use App\Models\AcademicPlan;
use App\Models\AcademicProgram;
use App\Models\AcademicRecord;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\Person;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TeacherGradebookTest extends TestCase
{
    use RefreshDatabase;

    private const TEACHER_URL = '/api/me/teacher';
    private const ASSIGNMENTS_URL = '/api/me/teacher/assignments';
    private const STUDENT_URL = '/api/me/student';
    private const ENROLLMENTS_URL = '/api/me/student/enrollments';
    private const RECORDS_URL = '/api/me/student/academic-records';

    private function scenario(string $suffix = 'A'): array
    {
        $institution = Institution::create([
            'name' => 'Institucion Mi Portal '.$suffix,
            'code' => 'ME-'.$suffix,
            'type' => 'institute',
            'is_active' => true,
        ]);
        $teacherPerson = Person::create([
            'institution_id' => $institution->id,
            'first_name' => 'Docente',
            'last_name' => $suffix,
            'document_type' => 'DNI',
            'document_number' => 'ME-T-'.$suffix,
        ]);
        $teacher = Teacher::create([
            'institution_id' => $institution->id,
            'person_id' => $teacherPerson->id,
            'employee_code' => 'ME-EMP-'.$suffix,
            'is_active' => true,
        ]);
        $studentPerson = Person::create([
            'institution_id' => $institution->id,
            'first_name' => 'Estudiante',
            'last_name' => $suffix,
            'document_type' => 'DNI',
            'document_number' => 'ME-S-'.$suffix,
        ]);
        $student = Student::create([
            'person_id' => $studentPerson->id,
            'student_code' => 'ME-ST-'.$suffix,
            'status' => 'active',
        ]);
        $unitId = DB::table('academic_units')->insertGetId([
            'institution_id' => $institution->id,
            'name' => 'Unidad '.$suffix,
            'code' => 'ME-UNIT-'.$suffix,
            'is_active' => true,
        ]);
        $periodId = DB::table('academic_periods')->insertGetId([
            'institution_id' => $institution->id,
            'name' => 'Periodo '.$suffix,
            'code' => 'ME-PER-'.$suffix,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $offering = AcademicOffering::create([
            'academic_unit_id' => $unitId,
            'academic_period_id' => $periodId,
            'section' => 'A',
            'capacity' => 30,
            'is_active' => true,
        ]);
        $assignment = TeachingAssignment::create([
            'teacher_id' => $teacher->id,
            'academic_offering_id' => $offering->id,
            'role' => 'Titular',
        ]);
        $program = AcademicProgram::create([
            'institution_id' => $institution->id,
            'name' => 'Programa '.$suffix,
            'code' => 'ME-PR-'.$suffix,
            'is_active' => true,
        ]);
        $plan = AcademicPlan::create([
            'academic_program_id' => $program->id,
            'name' => 'Plan '.$suffix,
            'version' => '1.0',
            'is_active' => true,
        ]);
        $record = AcademicRecord::create([
            'student_id' => $student->id,
            'academic_program_id' => $program->id,
            'academic_plan_id' => $plan->id,
            'start_date' => '2026-01-01',
            'status' => 'active',
        ]);
        $enrollment = Enrollment::create([
            'student_id' => $student->id,
            'academic_period_id' => $periodId,
            'academic_record_id' => $record->id,
            'enrollment_date' => '2026-03-01',
            'status' => 'active',
        ]);

        return compact('institution', 'teacherPerson', 'teacher', 'studentPerson',
            'student', 'assignment', 'record', 'enrollment', 'offering', 'periodId', 'program', 'plan');
    }

    private function member(Institution $institution, string $role, ?int $personId = null, bool $active = true): User
    {
        $user = User::factory()->create();
        $user->institutions()->attach($institution->id, [
            'role' => $role,
            'person_id' => $personId,
            'is_active' => $active,
        ]);

        return $user;
    }

    private function headers(Institution $institution): array
    {
        return ['X-Institution-Id' => (string) $institution->id];
    }

    private function addCourseData(array $a): array
    {
        $detail = DB::table('enrollment_details')->insertGetId(['enrollment_id' => $a['enrollment']->id,
            'academic_offering_id' => $a['offering']->id, 'status' => 'active']);
        $schedule = DB::table('academic_schedules')->insertGetId(['academic_offering_id' => $a['offering']->id,
            'day_of_week' => 1, 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'is_active' => true]);
        $session = DB::table('class_sessions')->insertGetId(['academic_schedule_id' => $schedule,
            'session_date' => '2026-03-02', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'status' => 'completed']);
        return $a + compact('detail', 'schedule', 'session');
    }

    private function otherStudent(array $a): int
    {
        $person = Person::create(['institution_id' => $a['institution']->id, 'first_name' => 'Otro',
            'last_name' => 'Alumno', 'document_type' => 'DNI', 'document_number' => 'ME-OTHER']);
        $student = Student::create(['person_id' => $person->id, 'student_code' => 'ME-OTHER', 'status' => 'active']);
        $record = AcademicRecord::create(['student_id' => $student->id, 'academic_program_id' => $a['program']->id,
            'academic_plan_id' => $a['plan']->id, 'start_date' => '2026-01-01', 'status' => 'active']);
        $enrollment = Enrollment::create(['student_id' => $student->id, 'academic_period_id' => $a['periodId'],
            'academic_record_id' => $record->id, 'enrollment_date' => '2026-03-01', 'status' => 'active']);
        return DB::table('enrollment_details')->insertGetId(['enrollment_id' => $enrollment->id,
            'academic_offering_id' => $a['offering']->id, 'status' => 'active']);
    }

    private function scheme(array $a): int
    {
        $scheme = DB::table('grading_schemes')->insertGetId(['academic_offering_id' => $a['offering']->id,
            'passing_grade' => 11, 'minimum_attendance' => 70]);
        return DB::table('grade_components')->insertGetId(['grading_scheme_id' => $scheme,
            'code' => 'EF', 'name' => 'Examen final', 'weight' => 100, 'position' => 1]);
    }

    private function studentLogin(array $a): void
    {
        $this->actingAs($this->member($a['institution'], 'student', $a['studentPerson']->id));
    }

    private function teacherLogin(array $a): void
    {
        $this->actingAs($this->member($a['institution'], 'teacher', $a['teacherPerson']->id));
    }

    private function url(array $a): string
    {
        return '/api/me/teacher/courses/'.$a['offering']->id.'/gradebook';
    }

    private function mark(array $a, int $component, $score = 16, $expected = null): array
    {
        return ['grades' => [['enrollment_detail_id' => $a['detail'], 'grade_component_id' => $component,
            'score' => $score, 'expected_score' => $expected]]];
    }

    public function test_teacher_reads_and_writes_assigned_book_with_actor_and_expected_score(): void
    {
        $a = $this->addCourseData($this->scenario()); $c = $this->scheme($a); $this->teacherLogin($a); $h = $this->headers($a['institution']);
        $this->getJson($this->url($a), $h)->assertOk()->assertJsonPath('writable', true)->assertJsonCount(1, 'data');
        $this->putJson($this->url($a), $this->mark($a, $c, 0), $h)->assertOk()->assertJsonPath('data.0.final_grade', 0);
        $this->putJson($this->url($a), $this->mark($a, $c, 18, 0), $h)->assertOk()->assertJsonPath('data.0.final_grade', 18);
        $this->assertDatabaseHas('student_grades', ['grade_component_id'=>$c, 'enrollment_detail_id'=>$a['detail'], 'score'=>18, 'recorded_by'=>auth()->id()]);
        $this->putJson($this->url($a), $this->mark($a, $c, 12, 0), $h)->assertStatus(409);
        $this->assertDatabaseHas('student_grades', ['grade_component_id'=>$c, 'score'=>18]);
    }

    public function test_unassigned_foreign_and_revoked_courses_are_not_accessible(): void
    {
        $a = $this->addCourseData($this->scenario('A')); $b = $this->addCourseData($this->scenario('B')); $c = $this->scheme($a);
        $other = AcademicOffering::create(['academic_unit_id'=>$a['offering']->academic_unit_id,'academic_period_id'=>$a['periodId'],'section'=>'B','capacity'=>30,'is_active'=>true]);
        $this->teacherLogin($a); $h=$this->headers($a['institution']);
        $this->getJson('/api/me/teacher/courses/'.$other->id.'/gradebook',$h)->assertNotFound();
        $this->putJson($this->url($b),$this->mark($a,$c),$h)->assertNotFound();
        $this->getJson($this->url($b),$this->headers($b['institution']))->assertForbidden();
        $a['assignment']->delete();
        $this->putJson($this->url($a),$this->mark($a,$c),$h)->assertNotFound();
        $this->assertDatabaseCount('student_grades',0);
    }

    public function test_other_roles_and_inactive_teacher_cannot_write(): void
    {
        $a=$this->addCourseData($this->scenario()); $c=$this->scheme($a); $h=$this->headers($a['institution']);
        $this->putJson($this->url($a),$this->mark($a,$c),$h)->assertUnauthorized();
        $this->studentLogin($a); $this->putJson($this->url($a),$this->mark($a,$c),$h)->assertForbidden();
        $this->actingAs($this->member($a['institution'],'institution_admin')); $this->getJson($this->url($a),$h)->assertForbidden();
        $this->teacherLogin($a); $a['teacher']->update(['is_active'=>false]);
        $this->putJson($this->url($a),$this->mark($a,$c),$h)->assertForbidden();
        $this->assertDatabaseCount('student_grades',0);
    }

    public function test_foreign_details_components_invalid_scores_and_duplicates_rejected_atomically(): void
    {
        $a=$this->addCourseData($this->scenario('A')); $b=$this->addCourseData($this->scenario('B')); $c=$this->scheme($a); $foreign=$this->scheme($b);
        $this->teacherLogin($a); $h=$this->headers($a['institution']); $url=$this->url($a);
        $this->putJson($url,$this->mark($a,$foreign),$h)->assertUnprocessable();
        $this->putJson($url,$this->mark($b,$c),$h)->assertUnprocessable();
        $this->putJson($url,$this->mark($a,$c,21),$h)->assertUnprocessable();
        $valid=$this->mark($a,$c)['grades'][0]; $bad=$valid; unset($bad['expected_score']);
        $this->putJson($url,['grades'=>[$bad]],$h)->assertUnprocessable();
        $this->putJson($url,['grades'=>[$valid,$valid]],$h)->assertUnprocessable();
        $this->assertDatabaseCount('student_grades',0);
        DB::table('enrollment_details')->where('id',$a['detail'])->update(['status'=>'cancelled']);
        $this->putJson($url,$this->mark($a,$c),$h)->assertUnprocessable();
    }

    public function test_closed_report_is_read_only_and_admin_operations_remain_forbidden(): void
    {
        $a=$this->addCourseData($this->scenario()); $c=$this->scheme($a); $h=$this->headers($a['institution']);
        $this->teacherLogin($a); $this->putJson($this->url($a),$this->mark($a,$c),$h)->assertOk();
        $admin='/api/academic-offerings/'.$a['offering']->id.'/gradebook';
        $this->putJson($admin.'/scheme',[],$h)->assertForbidden(); $this->postJson($admin.'/close',[],$h)->assertForbidden();
        $this->putJson($admin.'/components/'.$c.'/rubric',[],$h)->assertForbidden();
        DB::table('student_attendances')->insert(['class_session_id'=>$a['session'],'enrollment_detail_id'=>$a['detail'],'status'=>'present']);
        $this->actingAs($this->member($a['institution'],'institution_admin')); $this->postJson($admin.'/close',[],$h)->assertOk();
        $this->teacherLogin($a); $this->getJson($this->url($a),$h)->assertOk()->assertJsonPath('writable',false)->assertJsonPath('report.status','closed');
        $this->putJson($this->url($a),$this->mark($a,$c,12,16),$h)->assertStatus(409);
    }

    public function test_teacher_rubric_uses_server_score_versions_and_blocks_manual_bypass(): void
    {
        $a=$this->addCourseData($this->scenario()); $c=$this->scheme($a); $h=$this->headers($a['institution']);
        $levels=[]; foreach ([100,75,50,0] as $i=>$p) $levels[]=['label'=>'Nivel '.$i,'percentage'=>$p,'description'=>'Descripcion '.$i];
        $admin='/api/academic-offerings/'.$a['offering']->id.'/gradebook/components/'.$c.'/rubric';
        $this->actingAs($this->member($a['institution'],'institution_admin'));
        $this->putJson($admin,['version'=>0,'criteria'=>[['name'=>'Calidad','weight'=>100,'levels'=>$levels]]],$h)->assertOk();
        $this->teacherLogin($a); $url=$this->url($a).'/components/'.$c.'/rubric';
        $this->getJson($url,$h)->assertOk()->assertJsonPath('rubric.version',1);
        $this->putJson($this->url($a),$this->mark($a,$c),$h)->assertStatus(409);
        $payload=['rubric_version'=>1,'evaluation_version'=>0,'selections'=>[1],'expected_score'=>null,'replace_existing'=>false];
        $this->putJson($url.'/evaluations/'.$a['detail'],$payload,$h)->assertOk()->assertJsonPath('data.0.evaluation.score',15);
        $this->putJson($url.'/evaluations/'.$a['detail'],$payload,$h)->assertStatus(409);
        $this->assertDatabaseHas('student_grades',['grade_component_id'=>$c,'score'=>15,'recorded_by'=>auth()->id()]);
    }
}
