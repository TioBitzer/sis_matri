<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassSession;
use App\Models\EnrollmentDetail;
use App\Models\Institution;
use App\Models\StudentAttendance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentAttendanceController extends Controller
{
    private function institutionId(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    private function session(Request $request, int $id, bool $lock = false): ClassSession
    {
        $tenant = $this->institutionId($request);
        $query = ClassSession::query()->whereHas('academicSchedule.academicOffering', fn ($o) => $o
            ->whereHas('academicUnit', fn ($u) => $u->where('institution_id', $tenant))
            ->whereHas('academicPeriod', fn ($p) => $p->where('institution_id', $tenant))
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereHas('campus', fn ($c) => $c->where('institution_id', $tenant))))
            ->with(['academicSchedule.academicOffering.academicUnit', 'academicSchedule.academicOffering.academicPeriod', 'academicSchedule.academicOffering.campus']);
        if ($lock) $query->lockForUpdate();
        return $query->findOrFail($id);
    }

    private function details(Request $request, ClassSession $session): Builder
    {
        $tenant = $this->institutionId($request);
        $offering = $session->academicSchedule->academicOffering;
        $recorded = StudentAttendance::query()->where('class_session_id', $session->id)->select('enrollment_detail_id');
        return EnrollmentDetail::query()
            ->where('academic_offering_id', $offering->id)
            ->whereHas('enrollment', fn ($e) => $e
                ->where('academic_period_id', $offering->academic_period_id)
                ->whereHas('student.person', fn ($p) => $p->where('institution_id', $tenant))
                ->whereHas('academicRecord', fn ($r) => $r
                    ->whereColumn('academic_records.student_id', 'enrollments.student_id')
                    ->whereHas('academicProgram', fn ($p) => $p->where('institution_id', $tenant))
                    ->whereHas('academicPlan.academicProgram', fn ($p) => $p->where('institution_id', $tenant))))
            ->where(fn ($q) => $q->whereIn('id', $recorded)->orWhere(fn ($a) => $a
                ->where('status', 'active')
                ->whereHas('enrollment', fn ($e) => $e->where('status', 'active')
                    ->whereDate('enrollment_date', '<=', $session->session_date->toDateString()))));
    }

    private function roster(Request $request, ClassSession $session): array
    {
        $details = $this->details($request, $session)->with('enrollment.student.person')->orderBy('id')->get();
        $marks = StudentAttendance::query()->where('class_session_id', $session->id)
            ->whereIn('enrollment_detail_id', $details->pluck('id'))->get()->keyBy('enrollment_detail_id');
        return $details->map(function ($detail) use ($marks) {
            $student = $detail->enrollment->student;
            $mark = $marks->get($detail->id);
            return [
                'enrollment_detail_id' => $detail->id,
                'student' => [
                    'id' => $student->id,
                    'student_code' => $student->student_code,
                    'first_name' => $student->person->first_name,
                    'last_name' => $student->person->last_name,
                ],
                'enrollment_status' => $detail->enrollment->status,
                'detail_status' => $detail->status,
                'attendance' => $mark,
            ];
        })->values()->all();
    }

    public function index(Request $request, int $id)
    {
        $session = $this->session($request, $id);
        return response()->json(['success' => true, 'session' => $session, 'data' => $this->roster($request, $session)]);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'attendances' => 'required|array|min:1|max:500',
            'attendances.*.enrollment_detail_id' => 'required|integer|distinct',
            'attendances.*.status' => 'required|in:present,absent,late,excused',
            'attendances.*.observations' => 'nullable|string|max:2000',
        ]);
        return DB::transaction(function () use ($request, $id, $data) {
            Institution::query()->whereKey($this->institutionId($request))->lockForUpdate()->firstOrFail();
            $session = $this->session($request, $id, true);
            abort_unless($session->status === 'completed', 409, 'Solo se registra asistencia en sesiones realizadas.');
            $ids = array_map(fn ($row) => (int) $row['enrollment_detail_id'], $data['attendances']);
            $allowed = $this->details($request, $session)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($ids) !== count($allowed) || array_diff($ids, $allowed)) {
                throw ValidationException::withMessages(['attendances' => 'Hay inscripciones que no corresponden a esta sesión o no están habilitadas.']);
            }
            // FASE_JUSTIFICACIONES_V1: las resoluciones aprobadas no se reescriben.
            abort_if(DB::table('attendance_justifications as j')->join('student_attendances as a','a.id','=','j.student_attendance_id')
                ->where('j.institution_id',$this->institutionId($request))->where('j.status','approved')
                ->where('a.class_session_id',$session->id)->whereIn('a.enrollment_detail_id',$ids)->exists(),409,'Una falta justificada mediante solicitud aprobada no se puede editar directamente.');
            foreach ($data['attendances'] as $row) {
                StudentAttendance::updateOrCreate([
                    'class_session_id' => $session->id,
                    'enrollment_detail_id' => $row['enrollment_detail_id'],
                ], [
                    'status' => $row['status'],
                    'observations' => $row['observations'] ?? null,
                    'recorded_by' => $request->user()->id,
                ]);
            }
            return response()->json(['success' => true, 'session' => $session, 'data' => $this->roster($request, $session)]);
        }, 3);
    }
}
