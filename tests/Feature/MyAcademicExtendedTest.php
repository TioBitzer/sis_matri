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

class MyAcademicExtendedTest extends TestCase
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

    private function paths(): array
    {
        return ['/api/me/student/courses', '/api/me/student/schedules', '/api/me/student/grades', '/api/me/student/attendance',
            '/api/me/teacher/courses', '/api/me/teacher/courses/1', '/api/me/teacher/schedules', '/api/me/teacher/logbook'];
    }

    public function test_extended_routes_are_get_only_and_auth_required(): void
    {
        $a = $this->scenario();
        foreach ($this->paths() as $path) {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
            $this->assertContains('auth:sanctum', $route->gatherMiddleware());
            $this->assertContains('institution.access', $route->gatherMiddleware());
            $this->assertContains('institution.role:'.(str_contains($path, '/student/') ? 'student' : 'teacher'), $route->gatherMiddleware());
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->getJson($path, $this->headers($a['institution']))->assertUnauthorized();
        }
    }

    public function test_student_courses_and_schedule_are_scoped_even_with_forged_query_parameters(): void
    {
        $a = $this->addCourseData($this->scenario('A'));
        $b = $this->addCourseData($this->scenario('B'));
        $this->otherStudent($a);
        $this->studentLogin($a);
        $h = $this->headers($a['institution']);
        $this->getJson('/api/me/student/courses?student_id='.$b['student']->id, $h)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.enrollment_detail_id', $a['detail']);
        $this->getJson('/api/me/student/schedules', $h)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.schedule_id', $a['schedule']);
        $this->getJson('/api/me/student/courses', $this->headers($b['institution']))->assertForbidden();
        DB::table('enrollment_details')->where('id', $a['detail'])->update(['status' => 'cancelled']);
        $this->getJson('/api/me/student/schedules', $h)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_attendance_only_returns_own_marks_and_preserves_unmarked_sessions(): void
    {
        $a = $this->addCourseData($this->scenario());
        $other = $this->otherStudent($a);
        DB::table('student_attendances')->insert(['class_session_id' => $a['session'], 'enrollment_detail_id' => $other, 'status' => 'absent']);
        $this->studentLogin($a);
        $h = $this->headers($a['institution']);
        $this->getJson('/api/me/student/attendance', $h)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attendance_status', null);
        DB::table('student_attendances')->insert(['class_session_id' => $a['session'], 'enrollment_detail_id' => $a['detail'], 'status' => 'late']);
        $this->getJson('/api/me/student/attendance', $h)->assertOk()->assertJsonPath('data.0.attendance_status', 'late');
        DB::table('class_sessions')->where('id', $a['session'])->update(['session_date' => '2026-02-23']);
        $this->getJson('/api/me/student/attendance', $h)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_student_grades_use_own_detail_only_and_keep_zero_scores(): void
    {
        $a = $this->addCourseData($this->scenario()); $other = $this->otherStudent($a); $component = $this->scheme($a);
        DB::table('student_grades')->insert([['grade_component_id' => $component, 'enrollment_detail_id' => $a['detail'], 'score' => 0],
            ['grade_component_id' => $component, 'enrollment_detail_id' => $other, 'score' => 19]]);
        $this->studentLogin($a);
        $this->getJson('/api/me/student/grades?enrollment_detail_id='.$other, $this->headers($a['institution']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.report_status', 'open')
            ->assertJsonPath('data.0.result.enrollment_detail_id', $a['detail'])->assertJsonPath('data.0.result.final_grade', 0)
            ->assertJsonPath('data.0.result.grade_status', 'below_passing_grade')->assertJsonMissingPath('data.0.result.student');
    }

    public function test_student_grades_use_closed_snapshot_and_do_not_leak_other_entries(): void
    {
        $a = $this->addCourseData($this->scenario()); $other = $this->otherStudent($a); $component = $this->scheme($a);
        DB::table('student_grades')->insert([['grade_component_id' => $component, 'enrollment_detail_id' => $a['detail'], 'score' => 17],
            ['grade_component_id' => $component, 'enrollment_detail_id' => $other, 'score' => 19]]);
        DB::table('student_attendances')->insert([['class_session_id' => $a['session'], 'enrollment_detail_id' => $a['detail'], 'status' => 'present'],
            ['class_session_id' => $a['session'], 'enrollment_detail_id' => $other, 'status' => 'present']]);
        $h = $this->headers($a['institution']);
        $this->actingAs($this->member($a['institution'], 'institution_admin'));
        $this->postJson('/api/academic-offerings/'.$a['offering']->id.'/gradebook/close', [], $h)->assertOk();
        DB::table('student_grades')->where('enrollment_detail_id', $a['detail'])->update(['score' => 1]);
        $this->studentLogin($a);
        $this->getJson('/api/me/student/grades', $h)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.report_status', 'closed')->assertJsonPath('data.0.result.final_grade', 17)
            ->assertJsonMissingPath('data.0.result.student')->assertJsonMissingPath('data.0.closed_by');
    }

    public function test_teacher_can_only_read_assigned_courses_and_own_logbook(): void
    {
        $a = $this->addCourseData($this->scenario('A')); $b = $this->addCourseData($this->scenario('B'));
        $other = AcademicOffering::create(['academic_unit_id' => $a['offering']->academic_unit_id, 'academic_period_id' => $a['periodId'],
            'section' => 'B', 'capacity' => 30, 'is_active' => true]);
        $p = Person::create(['institution_id' => $a['institution']->id, 'first_name' => 'Otro', 'last_name' => 'Profesor',
            'document_type' => 'DNI', 'document_number' => 'OTHER-T']);
        $t = Teacher::create(['person_id' => $p->id, 'institution_id' => $a['institution']->id, 'employee_code' => 'OTHER-T', 'is_active' => true]);
        TeachingAssignment::create(['academic_offering_id' => $a['offering']->id, 'teacher_id' => $t->id, 'role' => 'Titular']);
        DB::table('teacher_attendances')->insert(['class_session_id' => $a['session'], 'teacher_id' => $t->id, 'status' => 'absent']);
        $this->teacherLogin($a); $h = $this->headers($a['institution']);
        $this->getJson('/api/me/teacher/courses', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/me/teacher/courses/'.$a['offering']->id, $h)->assertOk()->assertJsonPath('data.academic_offering_id', $a['offering']->id);
        $this->getJson('/api/me/teacher/courses/'.$other->id, $h)->assertNotFound();
        $this->getJson('/api/me/teacher/courses/'.$b['offering']->id, $h)->assertNotFound();
        $this->getJson('/api/me/teacher/schedules', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.schedule_id', $a['schedule']);
        $this->getJson('/api/me/teacher/logbook', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.attendance_status', null);
        DB::table('teacher_attendances')->insert(['class_session_id' => $a['session'], 'teacher_id' => $a['teacher']->id, 'status' => 'present']);
        $this->getJson('/api/me/teacher/logbook', $h)->assertOk()->assertJsonPath('data.0.attendance_status', 'present');
    }

    public function test_wrong_roles_and_unlinked_members_are_denied(): void
    {
        $a = $this->scenario(); $h = $this->headers($a['institution']);
        $this->studentLogin($a);
        foreach (array_slice($this->paths(), 4) as $path) $this->getJson($path, $h)->assertForbidden();
        $this->teacherLogin($a);
        foreach (array_slice($this->paths(), 0, 4) as $path) $this->getJson($path, $h)->assertForbidden();
        $this->actingAs($this->member($a['institution'], 'student'));
        foreach (array_slice($this->paths(), 0, 4) as $path) $this->getJson($path, $h)->assertForbidden();
    }

    public function test_corrupt_cross_tenant_offerings_are_not_visible(): void
    {
        $a = $this->addCourseData($this->scenario('A')); $b = $this->addCourseData($this->scenario('B'));
        DB::table('enrollment_details')->insert(['enrollment_id' => $a['enrollment']->id, 'academic_offering_id' => $b['offering']->id, 'status' => 'active']);
        DB::table('teaching_assignments')->insert(['teacher_id' => $a['teacher']->id, 'academic_offering_id' => $b['offering']->id, 'role' => 'Titular']);
        $h = $this->headers($a['institution']); $this->studentLogin($a);
        $this->getJson('/api/me/student/courses', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/me/student/grades', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->teacherLogin($a);
        $this->getJson('/api/me/teacher/courses', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/me/teacher/courses/'.$b['offering']->id, $h)->assertNotFound();
    }
}
