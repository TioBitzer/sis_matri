<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicOffering;
use App\Models\EnrollmentDetail;
use App\Models\GradingScheme;
use App\Models\Institution;
use App\Models\StudentGrade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GradingController extends Controller
{
    private function tenant(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    private function offering(Request $request, int $id, bool $lock = false): AcademicOffering
    {
        $tenant = $this->tenant($request);
        $q = AcademicOffering::query()
            ->whereHas('academicUnit', fn ($u) => $u->where('institution_id', $tenant))
            ->whereHas('academicPeriod', fn ($p) => $p->where('institution_id', $tenant))
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereHas('campus', fn ($c) => $c->where('institution_id', $tenant)))
            ->with(['academicUnit', 'academicPeriod', 'campus']);
        if ($lock) $q->lockForUpdate();
        return $q->findOrFail($id);
    }

    private function details(Request $request, AcademicOffering $offering): Builder
    {
        $tenant = $this->tenant($request);
        return EnrollmentDetail::query()->where('academic_offering_id', $offering->id)
            ->whereHas('enrollment', fn ($e) => $e
                ->where('academic_period_id', $offering->academic_period_id)
                ->whereHas('student.person', fn ($p) => $p->where('institution_id', $tenant))
                ->whereHas('academicRecord', fn ($r) => $r
                    ->whereColumn('academic_records.student_id', 'enrollments.student_id')
                    ->whereHas('academicProgram', fn ($p) => $p->where('institution_id', $tenant))
                    ->whereHas('academicPlan.academicProgram', fn ($p) => $p->where('institution_id', $tenant))));
    }

    private function scheme(AcademicOffering $offering): ?GradingScheme
    {
        return GradingScheme::query()->where('academic_offering_id', $offering->id)->with('components')->first();
    }

    private function writable(AcademicOffering $offering): void
    {
        abort_unless($offering->is_active && $offering->academicPeriod->is_active && $offering->academicUnit->is_active, 409, 'La oferta, el curso y el periodo deben estar activos.');
    }

    private function report(AcademicOffering $offering): ?object
    {
        return DB::table('grade_reports')->where('academic_offering_id', $offering->id)->first();
    }

    private function assertOpen(AcademicOffering $offering): void
    {
        abort_if($this->report($offering), 409, 'El acta esta cerrada. No se pueden modificar las notas ni el esquema.');
    }

    private function attendanceFor($detail, $sessions, $marks): array
    {
        $counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'unmarked' => 0];
        $start = substr((string) $detail->enrollment->enrollment_date, 0, 10);
        foreach ($sessions as $session) {
            if (substr((string) $session->session_date, 0, 10) < $start) continue;
            $status = $marks->get($session->id)?->status;
            $counts[array_key_exists($status ?? '', $counts) ? $status : 'unmarked']++;
        }
        $denominator = $counts['present'] + $counts['late'] + $counts['absent'];
        $percentage = $denominator > 0 && $counts['unmarked'] === 0
            ? round(100 * ($counts['present'] + $counts['late']) / $denominator, 2) : null;
        return [...$counts, 'eligible_sessions' => array_sum($counts), 'percentage' => $percentage];
    }

    private function book(Request $request, AcademicOffering $offering, ?int $detailId = null): array
    {
        $report = $this->report($offering);
        if ($report) {
            return ['success' => true,
                'offering' => json_decode($report->offering_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'scheme' => json_decode($report->scheme_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'report' => ['id' => $report->id, 'status' => 'closed', 'closed_at' => $report->closed_at, 'closed_by' => $report->closed_by],
                'data' => DB::table('grade_report_entries')->where('grade_report_id', $report->id)
                    ->when($detailId !== null, fn ($q) => $q->where('enrollment_detail_id', $detailId))
                    ->orderBy('enrollment_detail_id')->get()->map(fn ($row) => json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR))->values()];
        }
        $scheme = $this->scheme($offering);
        $components = $scheme?->components ?? collect();
        $recorded = StudentGrade::query()->whereIn('grade_component_id', $components->pluck('id'))->select('enrollment_detail_id');
        $details = $this->details($request, $offering)
            ->when($detailId !== null, fn ($q) => $q->whereKey($detailId))
            ->where(fn ($q) => $q->whereIn('id', $recorded)->orWhere(fn ($a) => $a->where('status', 'active')->whereHas('enrollment', fn ($e) => $e->where('status', 'active'))))
            ->with('enrollment.student.person')->orderBy('id')->get();
        $marks = StudentGrade::query()->whereIn('grade_component_id', $components->pluck('id'))->whereIn('enrollment_detail_id', $details->pluck('id'))->get()->groupBy('enrollment_detail_id');
        $sessions = DB::table('class_sessions as cs')->join('academic_schedules as sc', 'cs.academic_schedule_id', '=', 'sc.id')
            ->where('sc.academic_offering_id', $offering->id)->where('cs.status', 'completed')
            ->get(['cs.id', 'cs.session_date']);
        $attendanceMarks = DB::table('student_attendances')->whereIn('class_session_id', $sessions->pluck('id'))
            ->whereIn('enrollment_detail_id', $details->pluck('id'))->get()->groupBy('enrollment_detail_id');
        $rows = $details->map(function ($detail) use ($scheme, $components, $marks, $sessions, $attendanceMarks) {
            $student = $detail->enrollment->student;
            $grades = ($marks->get($detail->id) ?? collect())->keyBy('grade_component_id');
            $sum = 0; $complete = $components->isNotEmpty();
            $scores = $components->map(function ($component) use ($grades, &$sum, &$complete) {
                $grade = $grades->get($component->id);
                if (!$grade) $complete = false;
                else $sum += (int) round((float) $grade->score * 100) * $component->weight;
                return ['grade_component_id' => $component->id, 'score' => $grade ? (float) $grade->score : null];
            })->values();
            $final = $complete ? round($sum / 10000, 2) : null;
            $attendance = $this->attendanceFor($detail, $sessions, ($attendanceMarks->get($detail->id) ?? collect())->keyBy('class_session_id'));
            $active = $detail->status === 'active' && $detail->enrollment->status === 'active';
            $condition = !$active ? 'inactive' : (($final === null || $attendance['percentage'] === null) ? 'pending'
                : ($attendance['percentage'] < $scheme->minimum_attendance ? 'dpi' : ($final >= (float) $scheme->passing_grade ? 'passed' : 'failed')));
            return [
                'enrollment_detail_id' => $detail->id,
                'student' => ['id' => $student->id, 'student_code' => $student->student_code, 'first_name' => $student->person->first_name, 'last_name' => $student->person->last_name],
                'enrollment_status' => $detail->enrollment->status,
                'detail_status' => $detail->status,
                'scores' => $scores,
                'final_grade' => $final,
                'attendance' => $attendance,
                'condition' => $condition,
                'grade_status' => $final === null ? 'pending' : ($final >= (float) $scheme->passing_grade ? 'passing_grade' : 'below_passing_grade'),
            ];
        })->values();
        return ['success' => true, 'offering' => $offering, 'scheme' => $scheme, 'report' => ['status' => 'open'], 'data' => $rows];
    }

    /** Internal use only: returns one verified student's result, never the administrative book. */
    public function personalDetailBook(Request $request, int $offeringId, int $detailId): array
    {
        $tenant = $this->tenant($request);
        $offering = $this->offering($request, $offeringId);
        $personId = DB::table('institution_user')->where('institution_id', $tenant)
            ->where('user_id', $request->user()->getAuthIdentifier())->where('role', 'student')
            ->where('is_active', true)->value('person_id');
        abort_if($personId === null, 403);
        abort_unless($this->details($request, $offering)->whereKey($detailId)
            ->whereHas('enrollment.student', fn ($q) => $q->where('person_id', $personId))->exists(), 404);
        $book = $this->book($request, $offering, $detailId);
        $row = $book['data']->first();
        if ($row !== null) unset($row['student']);
        return ['report_status' => $book['report']['status'],
            'closed_at' => $book['report']['closed_at'] ?? null,
            'scheme' => $book['scheme'], 'result' => $row];
    }

    public function index(Request $request, int $id)
    {
        return response()->json($this->book($request, $this->offering($request, $id)));
    }

    public function configure(Request $request, int $id)
    {
        $data = $request->validate([
            'passing_grade' => 'required|numeric|between:0,20|decimal:0,2',
            'minimum_attendance' => 'required|integer|between:0,100',
            'use_institution_defaults' => 'sometimes|boolean',
            'policy_version' => 'required_if:use_institution_defaults,1,true|integer|min:0|max:2147483647',
            'components' => 'required|array|min:1|max:20',
            'components.*.code' => 'required|string|max:20|regex:/^[A-Z0-9_-]+$/|distinct',
            'components.*.name' => 'required|string|max:120',
            'components.*.weight' => 'required|integer|between:1,100',
        ]);
        if ((int) array_sum(array_column($data['components'], 'weight')) !== 100) {
            throw ValidationException::withMessages(['components' => 'Las ponderaciones deben sumar 100%.']);
        }
        return DB::transaction(function () use ($request, $id, $data) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $offering = $this->offering($request, $id, true);
            $this->assertOpen($offering);
            $this->writable($offering);
            $scheme = $this->scheme($offering);
            if (!empty($data['use_institution_defaults'])) {
                abort_if($scheme, 409, 'Los valores institucionales solo se aplican al crear un esquema nuevo.');
                $policy = InstitutionAcademicPolicyController::defaultsFor($this->tenant($request));
                abort_unless(isset($data['policy_version']) && (int) $data['policy_version'] === $policy['version'], 409, 'La política cambió. Actualice los valores institucionales.');
                abort_unless((float) $data['passing_grade'] === $policy['passing_grade'] && (int) $data['minimum_attendance'] === $policy['minimum_attendance'], 409, 'Los valores no coinciden con la política institucional vigente.');
                $data['passing_grade'] = $policy['passing_grade'];
                $data['minimum_attendance'] = $policy['minimum_attendance'];
            }
            if ($scheme) {
                abort_if(StudentGrade::query()->whereIn('grade_component_id', $scheme->components->pluck('id'))->exists(), 409, 'No se modifica el esquema cuando ya existen notas.');
                $scheme->components()->delete();
                $scheme->update(['passing_grade' => $data['passing_grade'], 'minimum_attendance' => $data['minimum_attendance']]);
            } else {
                $scheme = GradingScheme::create(['academic_offering_id' => $offering->id, 'passing_grade' => $data['passing_grade'], 'minimum_attendance' => $data['minimum_attendance']]);
            }
            foreach (array_values($data['components']) as $position => $component) {
                $scheme->components()->create(['code' => $component['code'], 'name' => $component['name'], 'weight' => $component['weight'], 'position' => $position + 1]);
            }
            return response()->json($this->book($request, $offering));
        }, 3);
    }

    private function assertTeacherAssignment(Request $request, AcademicOffering $offering, bool $lock = false): void
    {
        $tenant = $this->tenant($request);
        $membership = DB::table('institution_user')->where('institution_id', $tenant)
            ->where('user_id', $request->user()->getAuthIdentifier())->where('role', 'teacher')->where('is_active', true);
        if ($lock) $membership->lockForUpdate();
        $person = $membership->first();
        abort_unless($person && $person->person_id && Institution::query()->whereKey($tenant)->where('is_active', true)->exists(), 403);
        $teachers = DB::table('teachers')->where('institution_id', $tenant)->where('person_id', $person->person_id)
            ->where('is_active', true)->whereExists(fn ($q) => $q->selectRaw('1')->from('people')
                ->whereColumn('people.id', 'teachers.person_id')->where('people.institution_id', $tenant));
        if ($lock) $teachers->lockForUpdate();
        $teacher = $teachers->first();
        abort_unless($teacher, 403, 'No hay una ficha docente activa vinculada.');
        $assignments = DB::table('teaching_assignments')->where('teacher_id', $teacher->id)->where('academic_offering_id', $offering->id);
        if ($lock) $assignments->lockForUpdate();
        abort_unless($assignments->first(), 404, 'Curso no asignado.');
    }

    private function teacherBook(Request $request, AcademicOffering $offering): array
    {
        $book = $this->book($request, $offering);
        $componentIds = collect(data_get($book, 'scheme.components', []))->pluck('id');
        return [...$book, 'writable' => $book['report']['status'] === 'open' && $offering->is_active
            && $offering->academicPeriod->is_active && $offering->academicUnit->is_active && $book['scheme'] !== null,
            'rubric_component_ids' => DB::table('grade_rubrics')->whereIn('grade_component_id', $componentIds)->pluck('grade_component_id')->map(fn ($id) => (int) $id)->values()];
    }

    public function teacherIndex(Request $request, int $id)
    {
        $offering = $this->offering($request, $id);
        $this->assertTeacherAssignment($request, $offering);
        return response()->json($this->teacherBook($request, $offering));
    }

    public function teacherUpdate(Request $request, int $id)
    {
        return $this->updateGrades($request, $id, true);
    }

    public function teacherShowRubric(Request $request, int $id, int $component)
    {
        $offering = $this->offering($request, $id);
        $this->assertTeacherAssignment($request, $offering);
        return response()->json($this->rubricPayload($request, $offering, $component));
    }

    public function teacherEvaluateRubric(Request $request, int $id, int $component, int $detail)
    {
        return $this->saveRubricEvaluation($request, $id, $component, $detail, true);
    }

    public function update(Request $request, int $id)
    {
        return $this->updateGrades($request, $id, false);
    }

    private function updateGrades(Request $request, int $id, bool $teacher)
    {
        $data = $request->validate([
            'grades' => 'required|array|min:1|max:500',
            'grades.*.enrollment_detail_id' => 'required|integer|min:1',
            'grades.*.grade_component_id' => 'required|integer|min:1',
            'grades.*.score' => 'required|numeric|between:0,20|decimal:0,2',
            ...($teacher ? ['grades.*.expected_score' => 'present|nullable|numeric|between:0,20|decimal:0,2'] : []),
        ]);
        return DB::transaction(function () use ($request, $id, $data, $teacher) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $offering = $this->offering($request, $id, true);
            if ($teacher) $this->assertTeacherAssignment($request, $offering, true);
            $this->assertOpen($offering);
            $this->writable($offering);
            $scheme = $this->scheme($offering);
            abort_unless($scheme, 409, 'Configure primero el esquema de evaluacion.');
            $componentIds = $scheme->components->pluck('id')->map(fn ($v) => (int) $v)->all();
            $detailIds = array_unique(array_map('intval', array_column($data['grades'], 'enrollment_detail_id')));
            $allowed = $this->details($request, $offering)->where('status', 'active')->whereHas('enrollment', fn ($e) => $e->where('status', 'active'))->whereIn('id', $detailIds)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($v) => (int) $v)->all();
            $seen = [];
            foreach ($data['grades'] as $row) {
                $detail = (int) $row['enrollment_detail_id']; $component = (int) $row['grade_component_id'];
                $key = $detail.':'.$component;
                if (isset($seen[$key]) || !in_array($detail, $allowed, true) || !in_array($component, $componentIds, true)) {
                    throw ValidationException::withMessages(['grades' => 'Hay notas duplicadas, evaluaciones ajenas o inscripciones no habilitadas.']);
                }
                $seen[$key] = true;
                if ($teacher) {
                    abort_if(DB::table('grade_rubrics')->where('grade_component_id', $component)->exists(), 409, 'Esta evaluacion tiene rubrica. Use la evaluacion por criterios.');
                    $current = StudentGrade::query()->where('grade_component_id', $component)->where('enrollment_detail_id', $detail)->first();
                    $expected = $row['expected_score'] === null ? null : (float) $row['expected_score'];
                    abort_if(($current ? (float) $current->score : null) !== $expected, 409, 'La nota cambio. Actualice antes de guardar.');
                }
            }
            foreach ($data['grades'] as $row) {
                $rubricScore = DB::table('grade_rubric_results as rr')->join('grade_rubrics as r', 'rr.grade_rubric_id', '=', 'r.id')
                    ->where('r.grade_component_id', $row['grade_component_id'])->where('rr.enrollment_detail_id', $row['enrollment_detail_id'])->value('rr.score');
                abort_if($rubricScore !== null && (float) $rubricScore !== (float) $row['score'], 409, 'Esta nota proviene de una rubrica. Corrijala desde Rubricas y Criterios.');
                StudentGrade::updateOrCreate(['grade_component_id' => $row['grade_component_id'], 'enrollment_detail_id' => $row['enrollment_detail_id']], ['score' => $row['score'], 'recorded_by' => $request->user()->id]);
            }
            return response()->json($teacher ? $this->teacherBook($request, $offering) : $this->book($request, $offering));
        }, 3);
    }
    public function close(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $offering = $this->offering($request, $id, true);
            $this->assertOpen($offering);
            $this->writable($offering);
            $book = $this->book($request, $offering);
            // FASE_JUSTIFICACIONES_V1
            abort_if(DB::table('attendance_justifications as j')->join('class_sessions as cs','cs.id','=','j.class_session_id')->join('academic_schedules as sc','sc.id','=','cs.academic_schedule_id')
                ->where('j.institution_id',$this->tenant($request))->where('j.type','student')->where('j.status','pending')->where('sc.academic_offering_id',$offering->id)->exists(),409,'Resuelva las solicitudes de justificación pendientes antes de cerrar el acta.');
            abort_unless($book['scheme'], 409, 'Configure primero el esquema de evaluacion.');
            abort_if(DB::table('class_sessions as cs')->join('academic_schedules as sc', 'cs.academic_schedule_id', '=', 'sc.id')
                ->where('sc.academic_offering_id', $offering->id)->where('cs.status', 'scheduled')->exists(), 409, 'Hay sesiones programadas pendientes de realizar o cancelar.');
            $active = $book['data']->filter(fn ($row) => $row['condition'] !== 'inactive');
            abort_if($active->isEmpty(), 409, 'No hay estudiantes activos en la seccion.');
            abort_if($active->contains(fn ($row) => $row['condition'] === 'pending'), 409, 'Hay estudiantes con notas o asistencia incompletas.');
            $now = now();
            $reportId = DB::table('grade_reports')->insertGetId([
                'academic_offering_id' => $offering->id,
                'grading_scheme_id' => $book['scheme']->id,
                'closed_by' => $request->user()->id, 'closed_at' => $now,
                'offering_snapshot' => json_encode($book['offering']->toArray(), JSON_THROW_ON_ERROR),
                'scheme_snapshot' => json_encode($book['scheme']->toArray(), JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($book['data'] as $row) {
                DB::table('grade_report_entries')->insert([
                    'grade_report_id' => $reportId, 'enrollment_detail_id' => $row['enrollment_detail_id'],
                    'snapshot' => json_encode($row, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            return response()->json($this->book($request, $offering));
        }, 3);
    }
    // FASE_RUBRICAS_V1
    private function rubricComponent(AcademicOffering $offering, int $component): void
    {
        abort_unless($this->scheme($offering)?->components->contains(fn ($c) => (int) $c->id === $component), 404);
    }

    private function rubricPayload(Request $request, AcademicOffering $offering, int $component): array
    {
        $this->rubricComponent($offering, $component);
        $book = $this->book($request, $offering);
        $rubric = DB::table('grade_rubrics')->where('grade_component_id', $component)->first();
        $criteria = $rubric ? json_decode($rubric->criteria, true, 512, JSON_THROW_ON_ERROR) : [];
        $rows = collect($book['data']);
        $results = $rubric ? DB::table('grade_rubric_results')->where('grade_rubric_id', $rubric->id)
            ->whereIn('enrollment_detail_id', $rows->pluck('enrollment_detail_id'))->get()->keyBy('enrollment_detail_id') : collect();
        return ['success' => true, 'component_id' => $component, 'report' => $book['report'],
            'writable' => $book['report']['status'] === 'open' && $offering->is_active && $offering->academicPeriod->is_active && $offering->academicUnit->is_active,
            'rubric' => $rubric ? ['id' => (int) $rubric->id, 'criteria' => $criteria, 'version' => (int) $rubric->version, 'locked' => DB::table('grade_rubric_results')->where('grade_rubric_id', $rubric->id)->exists()] : null,
            'data' => $rows->map(function ($row) use ($results, $component) {
                $result = $results->get($row['enrollment_detail_id']);
                $grade = collect($row['scores'])->firstWhere('grade_component_id', $component);
                return ['enrollment_detail_id' => $row['enrollment_detail_id'], 'student' => $row['student'],
                    'active' => $row['enrollment_status'] === 'active' && $row['detail_status'] === 'active',
                    'official_score' => $grade['score'] ?? null,
                    'evaluation' => $result ? ['selections' => json_decode($result->selections, true, 512, JSON_THROW_ON_ERROR), 'score' => (float) $result->score, 'feedback' => $result->feedback, 'version' => (int) $result->version, 'recorded_by' => $result->recorded_by] : null];
            })->values()];
    }

    public function showRubric(Request $request, int $id, int $component)
    {
        return response()->json($this->rubricPayload($request, $this->offering($request, $id), $component));
    }

    public function configureRubric(Request $request, int $id, int $component)
    {
        $data = $request->validate([
            'version' => 'required|integer|min:0',
            'criteria' => 'required|array|min:1|max:20',
            'criteria.*' => 'required|array:name,weight,levels',
            'criteria.*.name' => 'required|string|max:120|distinct',
            'criteria.*.weight' => 'required|integer|between:1,100',
            'criteria.*.levels' => 'required|array|size:4',
            'criteria.*.levels.*' => 'required|array:label,percentage,description',
            'criteria.*.levels.*.label' => 'required|string|max:60',
            'criteria.*.levels.*.percentage' => 'required|integer|between:0,100',
            'criteria.*.levels.*.description' => 'required|string|max:1000',
        ]);
        if (!array_is_list($data['criteria']) || (int) array_sum(array_column($data['criteria'], 'weight')) !== 100) {
            throw ValidationException::withMessages(['criteria' => 'Los pesos de los criterios deben sumar 100%.']);
        }
        foreach ($data['criteria'] as $criterion) {
            $levels = $criterion['levels'];
            $p = array_map('intval', array_column($levels, 'percentage'));
            if (!array_is_list($levels) || $p[0] !== 100 || $p[0] <= $p[1] || $p[1] <= $p[2] || $p[2] <= $p[3] || count(array_unique(array_column($levels, 'label'))) !== 4) {
                throw ValidationException::withMessages(['criteria' => 'Cada criterio requiere cuatro niveles distintos, descendentes desde 100%.']);
            }
        }
        return DB::transaction(function () use ($request, $id, $component, $data) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $offering = $this->offering($request, $id, true);
            $this->assertOpen($offering); $this->writable($offering); $this->rubricComponent($offering, $component);
            $current = DB::table('grade_rubrics')->where('grade_component_id', $component)->first();
            abort_if((int) ($current->version ?? 0) !== (int) $data['version'], 409, 'La rubrica cambio. Actualice antes de guardar.');
            abort_if($current && DB::table('grade_rubric_results')->where('grade_rubric_id', $current->id)->exists(), 409, 'La rubrica ya tiene evaluaciones y no se puede cambiar.');
            $values = ['criteria' => json_encode($data['criteria'], JSON_THROW_ON_ERROR), 'version' => (int) $data['version'] + 1, 'updated_at' => now()];
            if ($current) DB::table('grade_rubrics')->where('id', $current->id)->update($values);
            else DB::table('grade_rubrics')->insert([...$values, 'grade_component_id' => $component, 'created_at' => now()]);
            return response()->json($this->rubricPayload($request, $offering, $component));
        }, 3);
    }

    public function evaluateRubric(Request $request, int $id, int $component, int $detail)
    {
        return $this->saveRubricEvaluation($request, $id, $component, $detail, false);
    }

    private function saveRubricEvaluation(Request $request, int $id, int $component, int $detail, bool $teacher)
    {
        $data = $request->validate([
            'rubric_version' => 'required|integer|min:1', 'evaluation_version' => 'required|integer|min:0',
            'selections' => 'required|array|min:1|max:20', 'selections.*' => 'required|integer|between:0,3',
            'feedback' => 'nullable|string|max:4000',
            'expected_score' => 'present|nullable|numeric|between:0,20|decimal:0,2',
            'replace_existing' => 'required|boolean',
        ]);
        return DB::transaction(function () use ($request, $id, $component, $detail, $data, $teacher) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $offering = $this->offering($request, $id, true);
            if ($teacher) $this->assertTeacherAssignment($request, $offering, true);
            $this->assertOpen($offering); $this->writable($offering); $this->rubricComponent($offering, $component);
            $this->details($request, $offering)->where('status', 'active')->whereHas('enrollment', fn ($e) => $e->where('status', 'active'))->lockForUpdate()->findOrFail($detail);
            $rubric = DB::table('grade_rubrics')->where('grade_component_id', $component)->first();
            abort_unless($rubric && (int) $rubric->version === (int) $data['rubric_version'], 409, 'La rubrica no existe o cambio. Actualice.');
            $criteria = json_decode($rubric->criteria, true, 512, JSON_THROW_ON_ERROR);
            if (!array_is_list($data['selections']) || count($data['selections']) !== count($criteria)) {
                throw ValidationException::withMessages(['selections' => 'Seleccione un nivel para todos los criterios.']);
            }
            $sum = 0;
            foreach ($criteria as $index => $criterion) $sum += (int) $criterion['weight'] * (int) $criterion['levels'][(int) $data['selections'][$index]]['percentage'];
            $score = round($sum * 20 / 10000, 2);
            $keys = ['grade_rubric_id' => $rubric->id, 'enrollment_detail_id' => $detail];
            $existing = DB::table('grade_rubric_results')->where($keys)->first();
            abort_if((int) ($existing->version ?? 0) !== (int) $data['evaluation_version'], 409, 'La evaluacion cambio. Actualice.');
            $grade = StudentGrade::query()->where('grade_component_id', $component)->where('enrollment_detail_id', $detail)->first();
            $currentScore = $grade ? (float) $grade->score : null;
            $expected = $data['expected_score'] === null ? null : (float) $data['expected_score'];
            abort_if($currentScore !== $expected, 409, 'La nota oficial cambio. Actualice.');
            abort_if($currentScore !== null && $currentScore !== $score && !$data['replace_existing'], 409, 'Confirme el reemplazo de la nota oficial existente.');
            $values = ['selections' => json_encode(array_map('intval', $data['selections']), JSON_THROW_ON_ERROR), 'score' => $score, 'feedback' => $data['feedback'] ?? null, 'version' => (int) $data['evaluation_version'] + 1, 'recorded_by' => $request->user()->id, 'updated_at' => now()];
            if ($existing) DB::table('grade_rubric_results')->where($keys)->update($values);
            else DB::table('grade_rubric_results')->insert([...$keys, ...$values, 'created_at' => now()]);
            StudentGrade::updateOrCreate(['grade_component_id' => $component, 'enrollment_detail_id' => $detail], ['score' => $score, 'recorded_by' => $request->user()->id]);
            return response()->json($this->rubricPayload($request, $offering, $component));
        }, 3);
    }
}
