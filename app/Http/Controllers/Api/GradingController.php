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

    private function book(Request $request, AcademicOffering $offering): array
    {
        $report = $this->report($offering);
        if ($report) {
            return ['success' => true,
                'offering' => json_decode($report->offering_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'scheme' => json_decode($report->scheme_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'report' => ['id' => $report->id, 'status' => 'closed', 'closed_at' => $report->closed_at, 'closed_by' => $report->closed_by],
                'data' => DB::table('grade_report_entries')->where('grade_report_id', $report->id)
                    ->orderBy('enrollment_detail_id')->get()->map(fn ($row) => json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR))->values()];
        }
        $scheme = $this->scheme($offering);
        $components = $scheme?->components ?? collect();
        $recorded = StudentGrade::query()->whereIn('grade_component_id', $components->pluck('id'))->select('enrollment_detail_id');
        $details = $this->details($request, $offering)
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

    public function index(Request $request, int $id)
    {
        return response()->json($this->book($request, $this->offering($request, $id)));
    }

    public function configure(Request $request, int $id)
    {
        $data = $request->validate([
            'passing_grade' => 'required|numeric|between:0,20|decimal:0,2',
            'minimum_attendance' => 'required|integer|between:0,100',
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

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'grades' => 'required|array|min:1|max:500',
            'grades.*.enrollment_detail_id' => 'required|integer|min:1',
            'grades.*.grade_component_id' => 'required|integer|min:1',
            'grades.*.score' => 'required|numeric|between:0,20|decimal:0,2',
        ]);
        return DB::transaction(function () use ($request, $id, $data) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $offering = $this->offering($request, $id, true);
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
            }
            foreach ($data['grades'] as $row) {
                StudentGrade::updateOrCreate(['grade_component_id' => $row['grade_component_id'], 'enrollment_detail_id' => $row['enrollment_detail_id']], ['score' => $row['score'], 'recorded_by' => $request->user()->id]);
            }
            return response()->json($this->book($request, $offering));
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
}
