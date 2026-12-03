<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Consultas personales y bitacora del titular de la membresia seleccionada.
 * Requiere auth:sanctum, institution.access e institution.role:teacher/student.
 * Nunca acepta un identificador de docente/estudiante elegido por el cliente.
 */
class MyAcademicController extends Controller
{
    private function linkedPerson(Request $request, string $role): array
    {
        $institutionId = $request->attributes->get('institution_id');

        if (! is_int($institutionId) || $institutionId < 1 || ! $request->user()) {
            abort(403, 'Contexto institucional no autorizado.');
        }

        $personId = DB::table('institution_user as iu')
            ->join('people as p', 'p.id', '=', 'iu.person_id')
            ->where('iu.institution_id', $institutionId)
            ->where('iu.user_id', $request->user()->getAuthIdentifier())
            ->where('iu.is_active', true)
            ->where('iu.role', $role)
            ->where('p.institution_id', $institutionId)
            ->value('iu.person_id');

        if ($personId === null) {
            abort(403, 'Tu membresia no tiene una persona valida vinculada a esta institucion.');
        }

        return [$institutionId, (int) $personId];
    }

    private function teacherFor(Request $request): array
    {
        [$institutionId, $personId] = $this->linkedPerson($request, 'teacher');

        $teacher = DB::table('teachers as t')
            ->join('people as p', 'p.id', '=', 't.person_id')
            ->where('p.institution_id', $institutionId)
            ->where('t.person_id', $personId)
            ->where('t.institution_id', $institutionId)
            ->first(['t.id', 't.person_id', 't.institution_id', 't.employee_code',
                't.specialization', 't.is_active', 'p.first_name', 'p.last_name', 'p.email', 'p.phone']);

        if ($teacher === null) {
            abort(404, 'No existe una ficha docente vinculada a tu membresia.');
        }

        return [$institutionId, $teacher];
    }

    private function studentFor(Request $request): array
    {
        [$institutionId, $personId] = $this->linkedPerson($request, 'student');

        $student = DB::table('students as s')
            ->join('people as p', 'p.id', '=', 's.person_id')
            ->where('s.person_id', $personId)
            ->where('p.institution_id', $institutionId)
            ->first(['s.id', 's.person_id', 's.student_code', 's.admission_date', 's.status', 'p.first_name', 'p.last_name', 'p.email', 'p.phone']);

        if ($student === null) {
            abort(404, 'No existe una ficha de estudiante vinculada a tu membresia.');
        }

        return [$institutionId, $student];
    }

    public function teacher(Request $request): JsonResponse
    {
        [, $teacher] = $this->teacherFor($request);

        return response()->json(['data' => $teacher]);
    }

    public function teachingAssignments(Request $request): JsonResponse
    {
        [$institutionId, $teacher] = $this->teacherFor($request);

        $page = DB::table('teaching_assignments as ta')
            ->join('academic_offerings as ao', 'ao.id', '=', 'ta.academic_offering_id')
            ->join('academic_units as au', 'au.id', '=', 'ao.academic_unit_id')
            ->join('academic_periods as ap', 'ap.id', '=', 'ao.academic_period_id')
            ->leftJoin('campuses as c', 'c.id', '=', 'ao.campus_id')
            ->where('ta.teacher_id', $teacher->id)
            ->where('au.institution_id', $institutionId)
            ->where('ap.institution_id', $institutionId)
            ->where(function ($query) use ($institutionId) {
                $query->whereNull('ao.campus_id')->orWhere('c.institution_id', $institutionId);
            })
            ->select([
                'ta.id', 'ta.academic_offering_id', 'ta.role', 'ao.section',
                'au.name as academic_unit_name', 'ap.name as academic_period_name',
                'c.name as campus_name',
            ])
            ->orderBy('ta.id')
            ->paginate(25);

        return response()->json($page);
    }

    public function student(Request $request): JsonResponse
    {
        [, $student] = $this->studentFor($request);

        return response()->json(['data' => $student]);
    }

    public function enrollments(Request $request): JsonResponse
    {
        [$institutionId, $student] = $this->studentFor($request);

        $page = DB::table('enrollments as e')
            ->join('academic_periods as ap', 'ap.id', '=', 'e.academic_period_id')
            ->join('academic_records as ar', 'ar.id', '=', 'e.academic_record_id')
            ->join('academic_programs as pr', 'pr.id', '=', 'ar.academic_program_id')
            ->join('academic_plans as pl', 'pl.id', '=', 'ar.academic_plan_id')
            ->where('e.student_id', $student->id)
            ->where('ar.student_id', $student->id)
            ->where('ap.institution_id', $institutionId)
            ->where('pr.institution_id', $institutionId)
            ->whereColumn('pl.academic_program_id', 'pr.id')
            ->select([
                'e.id', 'e.academic_period_id', 'e.academic_record_id',
                'e.enrollment_date', 'e.status', 'ap.name as academic_period_name',
                'pr.name as academic_program_name',
            ])
            ->orderByDesc('e.id')
            ->paginate(25);

        return response()->json($page);
    }

    public function academicRecords(Request $request): JsonResponse
    {
        [$institutionId, $student] = $this->studentFor($request);

        $page = DB::table('academic_records as ar')
            ->join('academic_programs as pr', 'pr.id', '=', 'ar.academic_program_id')
            ->join('academic_plans as pl', 'pl.id', '=', 'ar.academic_plan_id')
            ->where('ar.student_id', $student->id)
            ->where('pr.institution_id', $institutionId)
            ->whereColumn('pl.academic_program_id', 'pr.id')
            ->select([
                'ar.id', 'ar.academic_program_id', 'ar.academic_plan_id',
                'ar.start_date', 'ar.end_date', 'ar.status',
                'pr.name as academic_program_name', 'pl.name as academic_plan_name',
            ])
            ->orderByDesc('ar.id')
            ->paginate(25);

        return response()->json($page);
    }

    // Queries are anchored to the authenticated membership, not client identifiers.
    private function offeringsForInstitution(int $institutionId): \Illuminate\Database\Query\Builder
    {
        return DB::table('academic_offerings as ao')
            ->join('academic_units as au', 'au.id', '=', 'ao.academic_unit_id')
            ->join('academic_periods as ap', 'ap.id', '=', 'ao.academic_period_id')
            ->leftJoin('campuses as c', 'c.id', '=', 'ao.campus_id')
            ->where('au.institution_id', $institutionId)->where('ap.institution_id', $institutionId)
            ->where(fn ($q) => $q->whereNull('ao.campus_id')->orWhere('c.institution_id', $institutionId));
    }

    private function courseColumns(): array
    {
        return ['ao.id as academic_offering_id', 'ao.section', 'ao.capacity', 'ao.is_active as offering_active',
            'au.name as academic_unit_name', 'au.code as academic_unit_code',
            'ap.id as academic_period_id', 'ap.name as academic_period_name',
            'ap.start_date as period_start_date', 'ap.end_date as period_end_date', 'c.name as campus_name'];
    }

    private function studentCourseQuery(int $institutionId, int $studentId): \Illuminate\Database\Query\Builder
    {
        return $this->offeringsForInstitution($institutionId)
            ->join('enrollment_details as ed', 'ed.academic_offering_id', '=', 'ao.id')
            ->join('enrollments as e', 'e.id', '=', 'ed.enrollment_id')
            ->join('academic_records as ar', 'ar.id', '=', 'e.academic_record_id')
            ->join('academic_programs as pr', 'pr.id', '=', 'ar.academic_program_id')
            ->join('academic_plans as pl', 'pl.id', '=', 'ar.academic_plan_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('people as p', 'p.id', '=', 's.person_id')
            ->where('e.student_id', $studentId)->where('p.institution_id', $institutionId)
            ->where('pr.institution_id', $institutionId)->whereColumn('pl.academic_program_id', 'pr.id')
            ->whereColumn('ar.student_id', 'e.student_id')->whereColumn('e.academic_period_id', 'ao.academic_period_id');
    }

    private function teacherCourseQuery(int $institutionId, int $teacherId): \Illuminate\Database\Query\Builder
    {
        return $this->offeringsForInstitution($institutionId)->whereExists(function ($q) use ($teacherId) {
            $q->selectRaw('1')->from('teaching_assignments as assigned')
                ->whereColumn('assigned.academic_offering_id', 'ao.id')->where('assigned.teacher_id', $teacherId);
        });
    }

    private function studentCourseColumns(): array
    {
        return [...$this->courseColumns(), 'ed.id as enrollment_detail_id', 'ed.status as detail_status',
            'e.id as enrollment_id', 'e.status as enrollment_status', 'e.enrollment_date', 'pr.name as academic_program_name'];
    }

    private function schedules($query): \Illuminate\Database\Query\Builder
    {
        return $query->join('academic_schedules as sc', 'sc.academic_offering_id', '=', 'ao.id')
            ->where('sc.is_active', true)->where('ao.is_active', true)->where('ap.is_active', true)
            ->where('au.is_active', true);
    }

    private function scheduleColumns(): array
    {
        return [...$this->courseColumns(), 'sc.id as schedule_id', 'sc.day_of_week', 'sc.start_time', 'sc.end_time', 'sc.classroom'];
    }

    public function studentCourses(Request $request): JsonResponse
    {
        [$tenant, $student] = $this->studentFor($request);
        return response()->json($this->studentCourseQuery($tenant, $student->id)
            ->select($this->studentCourseColumns())->orderByDesc('e.id')->orderBy('ed.id')->paginate(25));
    }

    public function studentSchedules(Request $request): JsonResponse
    {
        [$tenant, $student] = $this->studentFor($request);
        $ids = $this->studentCourseQuery($tenant, $student->id)->where('e.status', 'active')->where('ed.status', 'active')->select('ao.id');
        $query = $this->offeringsForInstitution($tenant)->whereIn('ao.id', $ids);
        return response()->json($this->schedules($query)->select($this->scheduleColumns())
            ->orderBy('sc.day_of_week')->orderBy('sc.start_time')->orderBy('sc.id')->paginate(25));
    }

    public function studentAttendance(Request $request): JsonResponse
    {
        [$tenant, $student] = $this->studentFor($request);
        $query = $this->studentCourseQuery($tenant, $student->id)
            ->join('academic_schedules as sc', 'sc.academic_offering_id', '=', 'ao.id')
            ->join('class_sessions as cs', 'cs.academic_schedule_id', '=', 'sc.id')
            ->leftJoin('student_attendances as sa', function ($join) {
                $join->on('sa.class_session_id', '=', 'cs.id')->on('sa.enrollment_detail_id', '=', 'ed.id');
            })->where('cs.status', 'completed')->whereColumn('cs.session_date', '>=', 'e.enrollment_date')
            ->where(function ($q) { $q->where(fn ($a) => $a->where('ed.status', 'active')->where('e.status', 'active'))->orWhereNotNull('sa.id'); });
        return response()->json($query->select([...$this->studentCourseColumns(), 'cs.id as session_id', 'cs.session_date',
            'cs.start_time', 'cs.end_time', 'cs.topic', 'sc.classroom', 'sa.status as attendance_status'])
            ->orderByDesc('cs.session_date')->orderByDesc('cs.id')->orderBy('ed.id')->paginate(25));
    }

    public function studentGrades(Request $request): JsonResponse
    {
        [$tenant, $student] = $this->studentFor($request);
        $page = $this->studentCourseQuery($tenant, $student->id)->select($this->studentCourseColumns())
            ->orderByDesc('e.id')->orderBy('ed.id')->paginate(25);
        $grading = app(GradingController::class);
        $page->through(function ($course) use ($grading, $request) {
            // Only the detail already resolved through the authenticated student is passed here.
            return [...(array) $course, ...$grading->personalDetailBook($request, (int) $course->academic_offering_id, (int) $course->enrollment_detail_id)];
        });
        return response()->json($page);
    }

    public function teacherCourses(Request $request): JsonResponse
    {
        [$tenant, $teacher] = $this->teacherFor($request);
        return response()->json($this->teacherCourseQuery($tenant, $teacher->id)->select($this->courseColumns())
            ->orderByDesc('ap.start_date')->orderBy('ao.id')->paginate(25));
    }

    public function teacherCourse(Request $request, int $id): JsonResponse
    {
        [$tenant, $teacher] = $this->teacherFor($request);
        $course = $this->teacherCourseQuery($tenant, $teacher->id)->where('ao.id', $id)->first($this->courseColumns());
        abort_if($course === null, 404, 'Curso no asignado.');
        return response()->json(['data' => $course]);
    }

    public function teacherSchedules(Request $request): JsonResponse
    {
        [$tenant, $teacher] = $this->teacherFor($request);
        return response()->json($this->schedules($this->teacherCourseQuery($tenant, $teacher->id))
            ->select($this->scheduleColumns())->orderBy('sc.day_of_week')->orderBy('sc.start_time')->orderBy('sc.id')->paginate(25));
    }

    public function teacherLogbook(Request $request): JsonResponse
    {
        [$tenant, $teacher] = $this->teacherFor($request);
        $query = $this->teacherCourseQuery($tenant, $teacher->id)
            ->join('academic_schedules as sc', 'sc.academic_offering_id', '=', 'ao.id')
            ->join('class_sessions as cs', 'cs.academic_schedule_id', '=', 'sc.id')
            ->leftJoin('teacher_attendances as ta', function ($join) use ($teacher) {
                $join->on('ta.class_session_id', '=', 'cs.id')->where('ta.teacher_id', $teacher->id);
            })
            ->leftJoin('teacher_logbook_entries as lb', function ($join) use ($teacher) {
                $join->on('lb.class_session_id', '=', 'cs.id')->where('lb.teacher_id', $teacher->id);
            });
        return response()->json($query->select([...$this->courseColumns(), 'cs.id as session_id', 'cs.session_date',
            'cs.start_time', 'cs.end_time', 'cs.status as session_status', 'cs.topic as session_topic', 'sc.classroom',
            'ta.status as attendance_status', 'ta.check_in', 'ta.check_out', 'ta.topic as recorded_topic',
            'lb.topic as logbook_topic', 'lb.activities as logbook_activities', 'lb.observations as logbook_observations',
            'lb.version as logbook_version', 'lb.updated_at as logbook_updated_at'])
            ->orderByDesc('cs.session_date')->orderByDesc('cs.id')->paginate(25));
    }

    public function updateTeacherLogbook(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'topic' => 'required|string|max:255',
            'activities' => 'nullable|string|max:10000',
            'observations' => 'nullable|string|max:10000',
            'expected_version' => 'required|integer|min:0',
        ]);
        [$tenant] = $this->teacherFor($request);
        $entry = DB::transaction(function () use ($request, $id, $data, $tenant) {
            // Same lock order as session administration. Serialize first writes as well.
            $institution = DB::table('institutions')->where('id', $tenant)->lockForUpdate()->first();
            abort_unless($institution && $institution->is_active, 403, 'Institucion no activa.');
            [, $teacher] = $this->teacherFor($request);
            abort_unless($teacher->is_active, 403, 'Docente inactivo.');
            $session = $this->teacherCourseQuery($tenant, $teacher->id)
                ->join('academic_schedules as sc', 'sc.academic_offering_id', '=', 'ao.id')
                ->join('class_sessions as cs', 'cs.academic_schedule_id', '=', 'sc.id')
                ->where('cs.id', $id)->first(['cs.id', 'cs.status']);
            abort_if($session === null, 404, 'Sesion no asignada.');
            $session = DB::table('class_sessions')->where('id', $id)->lockForUpdate()->first();
            abort_if($session === null, 404, 'Sesion no encontrada.');
            abort_unless($session->status === 'completed', 409, 'Solo se permite registrar bitacoras de sesiones realizadas.');
            $query = DB::table('teacher_logbook_entries')->where('class_session_id', $id)->where('teacher_id', $teacher->id);
            $existing = (clone $query)->lockForUpdate()->first();
            $version = $existing ? (int) $existing->version : 0;
            abort_if($version !== (int) $data['expected_version'], 409, 'La bitacora cambio. Actualiza antes de guardar.');
            $values = [
                'topic' => $data['topic'], 'activities' => $data['activities'] ?? null,
                'observations' => $data['observations'] ?? null,
                'version' => $version + 1, 'updated_by' => $request->user()->getAuthIdentifier(), 'updated_at' => now(),
            ];
            if ($existing) {
                $query->update($values);
            } else {
                DB::table('teacher_logbook_entries')->insert($values + [
                    'class_session_id' => $id, 'teacher_id' => $teacher->id, 'created_at' => now(),
                ]);
            }
            return $query->first();
        });
        return response()->json(['data' => $entry]);
    }
}
