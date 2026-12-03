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

class TeacherLogbookTest extends TestCase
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

    private function login(array $a, string $role = 'teacher'): User
    {
        $person = $role === 'teacher' ? $a['teacherPerson'] : $a['studentPerson'];
        $user = $this->member($a['institution'], $role, $person->id);
        $this->actingAs($user);
        return $user;
    }

    private function url(array $a): string
    {
        return '/api/me/teacher/logbook/'.$a['session'];
    }

    private function payload(int $version = 0): array
    {
        return ['topic' => 'Consultas SQL', 'activities' => 'Ejercicios', 'observations' => 'Repasar joins', 'expected_version' => $version];
    }

    public function test_teacher_creates_and_updates_own_logbook_without_changing_session_or_attendance(): void
    {
        $a = $this->addCourseData($this->scenario());
        $user = $this->login($a); $h = $this->headers($a['institution']);
        DB::table('teacher_attendances')->insert(['class_session_id' => $a['session'], 'teacher_id' => $a['teacher']->id, 'status' => 'present']);
        $this->putJson($this->url($a), $this->payload(), $h)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($this->url($a), array_replace($this->payload(1), ['topic' => 'SQL avanzado']), $h)->assertOk()->assertJsonPath('data.version', 2);
        $this->assertDatabaseCount('teacher_logbook_entries', 1);
        $this->assertDatabaseHas('teacher_logbook_entries', ['teacher_id' => $a['teacher']->id, 'class_session_id' => $a['session'], 'updated_by' => $user->id, 'topic' => 'SQL avanzado']);
        $this->assertDatabaseHas('class_sessions', ['id' => $a['session'], 'topic' => null, 'status' => 'completed']);
        $this->assertDatabaseHas('teacher_attendances', ['class_session_id' => $a['session'], 'teacher_id' => $a['teacher']->id, 'status' => 'present']);
        $this->getJson('/api/me/teacher/logbook', $h)->assertOk()->assertJsonPath('data.0.logbook_topic', 'SQL avanzado')->assertJsonPath('data.0.logbook_version', 2);
    }

    public function test_conflicting_version_is_rejected(): void
    {
        $a = $this->addCourseData($this->scenario()); $this->login($a); $h = $this->headers($a['institution']);
        $this->putJson($this->url($a), $this->payload(), $h)->assertOk();
        $this->putJson($this->url($a), array_replace($this->payload(), ['topic' => 'Sobrescritura']), $h)->assertStatus(409);
        $this->assertDatabaseHas('teacher_logbook_entries', ['topic' => 'Consultas SQL', 'version' => 1]);
    }

    public function test_incomplete_sessions_and_invalid_payload_are_rejected(): void
    {
        $a = $this->addCourseData($this->scenario()); $this->login($a); $h = $this->headers($a['institution']);
        $this->putJson($this->url($a), [], $h)->assertUnprocessable();
        foreach (['scheduled', 'cancelled'] as $status) {
            DB::table('class_sessions')->where('id', $a['session'])->update(['status' => $status]);
            $this->putJson($this->url($a), $this->payload(), $h)->assertStatus(409);
        }
        $this->assertDatabaseCount('teacher_logbook_entries', 0);
    }

    public function test_unassigned_and_foreign_sessions_are_rejected(): void
    {
        $a = $this->addCourseData($this->scenario('A')); $b = $this->addCourseData($this->scenario('B'));
        $this->login($a); $h = $this->headers($a['institution']);
        $this->putJson($this->url($b), $this->payload(), $h)->assertNotFound();
        $this->putJson($this->url($b), $this->payload(), $this->headers($b['institution']))->assertForbidden();
        $a['assignment']->delete();
        $this->putJson($this->url($a), $this->payload(), $h)->assertNotFound();
        $this->assertDatabaseCount('teacher_logbook_entries', 0);
    }

    public function test_co_teachers_have_separate_entries(): void
    {
        $a = $this->addCourseData($this->scenario()); $this->login($a); $h = $this->headers($a['institution']);
        $this->putJson($this->url($a), $this->payload(), $h)->assertOk();
        $person = Person::create(['institution_id' => $a['institution']->id, 'first_name' => 'Otro', 'last_name' => 'Docente', 'document_type' => 'DNI', 'document_number' => 'LOG-OTHER']);
        $teacher = Teacher::create(['person_id' => $person->id, 'institution_id' => $a['institution']->id, 'employee_code' => 'LOG-OTHER', 'is_active' => true]);
        TeachingAssignment::create(['teacher_id' => $teacher->id, 'academic_offering_id' => $a['offering']->id, 'role' => 'Titular']);
        $this->actingAs($this->member($a['institution'], 'teacher', $person->id));
        $this->getJson('/api/me/teacher/logbook', $h)->assertOk()->assertJsonPath('data.0.logbook_topic', null);
        $this->putJson($this->url($a), array_replace($this->payload(), ['topic' => 'Otro tema']), $h)->assertOk();
        $this->assertDatabaseCount('teacher_logbook_entries', 2);
        $this->assertDatabaseHas('teacher_logbook_entries', ['teacher_id' => $a['teacher']->id, 'topic' => 'Consultas SQL']);
    }

    public function test_student_unlinked_and_inactive_teacher_cannot_write(): void
    {
        $a = $this->addCourseData($this->scenario()); $h = $this->headers($a['institution']);
        $this->putJson($this->url($a), $this->payload(), $h)->assertUnauthorized();
        $this->login($a, 'student');
        $this->putJson($this->url($a), $this->payload(), $h)->assertForbidden();
        $this->actingAs($this->member($a['institution'], 'teacher'));
        $this->putJson($this->url($a), $this->payload(), $h)->assertForbidden();
        $this->login($a); $a['teacher']->update(['is_active' => false]);
        $this->putJson($this->url($a), $this->payload(), $h)->assertForbidden();
        $this->assertDatabaseCount('teacher_logbook_entries', 0);
    }
}
