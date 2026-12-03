<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassSession;
use App\Models\Institution;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\TeachingAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeacherAttendanceController extends Controller
{
    private const RELATIONS = ['academicSchedule.academicOffering.academicUnit', 'academicSchedule.academicOffering.academicPeriod', 'academicSchedule.academicOffering.campus'];

    private function tenant(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    private function sessions(Request $request): Builder
    {
        $id = $this->tenant($request);
        return ClassSession::query()->whereHas('academicSchedule.academicOffering', fn ($o) => $o
            ->whereHas('academicUnit', fn ($u) => $u->where('institution_id', $id))
            ->whereHas('academicPeriod', fn ($p) => $p->where('institution_id', $id))
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereHas('campus', fn ($c) => $c->where('institution_id', $id))))->with(self::RELATIONS);
    }

    private function teachers(Request $request): Builder
    {
        $id = $this->tenant($request);
        return Teacher::query()->where('institution_id', $id)->whereHas('person', fn ($p) => $p->where('institution_id', $id));
    }

    private function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    private function teacherData(Teacher $teacher): array
    {
        return ['id' => $teacher->id, 'employee_code' => $teacher->employee_code,
            'first_name' => $teacher->person->first_name, 'last_name' => $teacher->person->last_name,
            'specialization' => $teacher->specialization, 'is_active' => $teacher->is_active];
    }

    private function roster(Request $request, Collection $sessions): array
    {
        $offerIds = $sessions->map(fn ($s) => $s->academicSchedule->academic_offering_id)->unique()->values();
        $assignments = TeachingAssignment::query()->whereIn('academic_offering_id', $offerIds)
            ->whereIn('teacher_id', $this->teachers($request)->select('id'))->get()->groupBy('academic_offering_id');
        $marks = TeacherAttendance::query()->whereIn('class_session_id', $sessions->pluck('id'))
            ->whereIn('teacher_id', $this->teachers($request)->select('id'))->get()->groupBy('class_session_id');
        $teacherIds = $assignments->flatten(1)->pluck('teacher_id')->merge($marks->flatten(1)->pluck('teacher_id'))->unique();
        $teachers = $this->teachers($request)->whereIn('id', $teacherIds)->with('person')->get()->keyBy('id');
        $rows = []; $unassigned = [];
        foreach ($sessions as $session) {
            $assigned = ($assignments->get($session->academicSchedule->academic_offering_id) ?? collect())->keyBy('teacher_id');
            $recorded = ($marks->get($session->id) ?? collect())->keyBy('teacher_id');
            $ids = $assigned->keys()->merge($recorded->keys())->unique()->sort();
            if ($ids->isEmpty()) $unassigned[] = $session->id;
            foreach ($ids as $id) {
                $teacher = $teachers->get($id);
                if (!$teacher) continue;
                $mark = $recorded->get($id);
                $scheduled = $session->status === 'cancelled' ? 0 : max(0, $this->minutes($session->end_time) - $this->minutes($session->start_time));
                $worked = $mark && $mark->check_in && $mark->check_out && in_array($mark->status, ['present', 'late'], true)
                    ? max(0, $this->minutes($mark->check_out) - $this->minutes($mark->check_in)) : null;
                $rows[] = ['class_session_id' => $session->id, 'session' => $session, 'teacher' => $this->teacherData($teacher),
                    'assignment_role' => $assigned->get($id)?->role, 'currently_assigned' => $assigned->has($id),
                    'attendance' => $mark, 'scheduled_minutes' => $scheduled, 'recorded_minutes' => $worked,
                    'writable' => $session->status === 'completed' && ($recorded->has($id) || ($assigned->has($id) && $teacher->is_active))];
            }
        }
        return ['data' => $rows, 'unassigned_session_ids' => $unassigned];
    }

    public function show(Request $request, int $id)
    {
        $session = $this->sessions($request)->findOrFail($id);
        return response()->json(['success' => true, 'session' => $session, ...$this->roster($request, collect([$session]))]);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        if (CarbonImmutable::parse($v['from'])->diffInDays(CarbonImmutable::parse($v['to'])) > 92) {
            throw ValidationException::withMessages(['to' => 'Seleccione un rango de hasta 93 días.']);
        }
        $sessions = $this->sessions($request)->whereBetween('session_date', [$v['from'], $v['to']])->orderBy('session_date')->orderBy('start_time')->orderBy('id')->get();
        return response()->json(['success' => true, 'from' => $v['from'], 'to' => $v['to'], ...$this->roster($request, $sessions)]);
    }

    public function update(Request $request, int $id)
    {
        $v = $request->validate([
            'teacher_id' => 'required|integer|min:1', 'status' => 'required|in:present,late,absent,excused',
            'check_in' => 'nullable|date_format:H:i', 'check_out' => 'nullable|date_format:H:i',
            'topic' => 'nullable|string|max:255', 'observations' => 'nullable|string|max:2000',
        ]);
        return DB::transaction(function () use ($request, $id, $v) {
            Institution::query()->whereKey($this->tenant($request))->lockForUpdate()->firstOrFail();
            $session = $this->sessions($request)->lockForUpdate()->findOrFail($id);
            abort_unless($session->status === 'completed', 409, 'Solo se registran marcaciones en sesiones realizadas.');
            $teacher = $this->teachers($request)->lockForUpdate()->find($v['teacher_id']);
            $existing = $teacher ? TeacherAttendance::query()->where('class_session_id', $id)->where('teacher_id', $teacher->id)->lockForUpdate()->first() : null;
            $assigned = $teacher ? TeachingAssignment::query()->where('teacher_id', $teacher->id)->where('academic_offering_id', $session->academicSchedule->academic_offering_id)->lockForUpdate()->first() : null;
            if (!$teacher || (!$existing && (!$teacher->is_active || !$assigned))) {
                throw ValidationException::withMessages(['teacher_id' => 'El docente no está habilitado para esta sesión.']);
            }
            $in = $v['check_in'] ?? null; $out = $v['check_out'] ?? null;
            if (in_array($v['status'], ['present', 'late'], true)) {
                if (!$in || !$out || $this->minutes($out) <= $this->minutes($in)) {
                    throw ValidationException::withMessages(['check_out' => 'Indique entrada y salida posterior, dentro del mismo día.']);
                }
                if (($v['status'] === 'late') !== ($this->minutes($in) > $this->minutes($session->start_time))) {
                    throw ValidationException::withMessages(['status' => 'La tardanza debe coincidir con una entrada posterior al inicio programado.']);
                }
            } elseif ($in !== null || $out !== null) {
                throw ValidationException::withMessages(['check_in' => 'Una falta o justificación no admite marcaciones de entrada y salida.']);
            }
            if ($v['status'] === 'excused' && !trim($v['observations'] ?? '')) {
                throw ValidationException::withMessages(['observations' => 'Indique el motivo de la justificación.']);
            }
            // FASE_JUSTIFICACIONES_V1
            abort_if($existing && DB::table('attendance_justifications')->where('institution_id',$this->tenant($request))->where('teacher_attendance_id',$existing->id)->where('status','approved')->exists(),409,'Una falta justificada mediante solicitud aprobada no se puede editar directamente.');
            TeacherAttendance::updateOrCreate(['class_session_id' => $id, 'teacher_id' => $teacher->id], [
                'status' => $v['status'], 'check_in' => $in, 'check_out' => $out, 'topic' => $v['topic'] ?? null,
                'observations' => $v['observations'] ?? null, 'recorded_by' => $request->user()->id,
            ]);
            return response()->json(['success' => true, 'session' => $session, ...$this->roster($request, collect([$session]))]);
        }, 3);
    }
}
