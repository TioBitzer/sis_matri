<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicSchedule;
use App\Models\AcademicOffering;
use App\Models\Institution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcademicScheduleController extends Controller
{
    private const RELATIONS = [
        'academicOffering.academicUnit',
        'academicOffering.academicPeriod',
        'academicOffering.campus',
    ];

    private function institutionId(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    private function offerings(int $institutionId): Builder
    {
        return AcademicOffering::query()
            ->whereHas('academicUnit', fn ($q) => $q->where('institution_id', $institutionId))
            ->whereHas('academicPeriod', fn ($q) => $q->where('institution_id', $institutionId))
            ->where(fn ($q) => $q->whereNull('campus_id')
                ->orWhereHas('campus', fn ($c) => $c->where('institution_id', $institutionId)));
    }

    private function scoped(Request $request): Builder
    {
        return AcademicSchedule::query()->whereIn('academic_offering_id',
            $this->offerings($this->institutionId($request))->select('id'));
    }

    public function index(Request $request)
    {
        return response()->json(['success' => true, 'data' => $this->scoped($request)
            ->with(self::RELATIONS)->orderBy('day_of_week')->orderBy('start_time')->get()]);
    }

    public function show(Request $request, $id)
    {
        return response()->json(['success' => true, 'data' => $this->scoped($request)
            ->with(self::RELATIONS)->findOrFail($id)]);
    }

    private function data(Request $request): array
    {
        $data = $request->validate([
            'academic_offering_id' => 'required|integer',
            'day_of_week' => 'required|integer|min:1|max:7',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'classroom' => 'nullable|string|max:100',
            'is_active' => 'sometimes|boolean',
        ]);
        $data['start_time'] .= ':00';
        $data['end_time'] .= ':00';
        $data['classroom'] = isset($data['classroom']) ? trim(preg_replace('/\s+/u', ' ', $data['classroom'])) : null;
        $data['classroom'] = $data['classroom'] === '' ? null : $data['classroom'];
        return $data;
    }

    private function lockInstitution(Request $request): void
    {
        Institution::query()->whereKey($this->institutionId($request))->lockForUpdate()->firstOrFail();
    }

    private function room(?string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value ?? '')));
    }

    private function validateSlot(Request $request, array $data, ?AcademicSchedule $current = null): void
    {
        $offering = $this->offerings($this->institutionId($request))
            ->with(['academicUnit', 'academicPeriod'])->find($data['academic_offering_id']);
        if (!$offering || ($data['is_active'] && (!$offering->is_active ||
            !$offering->academicUnit?->is_active || !$offering->academicPeriod?->is_active))) {
            throw ValidationException::withMessages(['academic_offering_id' => 'La oferta no es válida o está inactiva.']);
        }
        $sameDay = $this->scoped($request)->where('day_of_week', $data['day_of_week']);
        if ($current) $sameDay->where('id', '!=', $current->id);
        if ((clone $sameDay)->where('academic_offering_id', $offering->id)
            ->where('start_time', $data['start_time'])->exists()) {
            throw ValidationException::withMessages(['start_time' => 'Existe un horario duplicado.']);
        }
        if (!$data['is_active']) return;
        $period = $offering->academicPeriod;
        $candidates = $sameDay->where('is_active', true)
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->whereHas('academicOffering.academicPeriod', fn ($q) => $q
                ->whereDate('start_date', '<=', $period->end_date)
                ->whereDate('end_date', '>=', $period->start_date))
            ->with('academicOffering')->get();
        $teacherIds = DB::table('teaching_assignments')->where('academic_offering_id', $offering->id)->pluck('teacher_id');
        $otherTeacherOfferings = DB::table('teaching_assignments')->whereIn('teacher_id', $teacherIds)
            ->pluck('academic_offering_id')->map(fn ($id) => (int) $id)->all();
        foreach ($candidates as $candidate) {
            if ((int) $candidate->academic_offering_id === (int) $offering->id) {
                throw ValidationException::withMessages(['start_time' => 'Existe un horario superpuesto en esta oferta.']);
            }
            if (in_array((int) $candidate->academic_offering_id, $otherTeacherOfferings, true)) {
                throw ValidationException::withMessages(['start_time' => 'Un docente asignado tiene otro horario superpuesto.']);
            }
            if ($offering->campus_id !== null && (int) $offering->campus_id === (int) $candidate->academicOffering->campus_id
                && $this->room($data['classroom']) !== '' && $this->room($data['classroom']) === $this->room($candidate->classroom)) {
                throw ValidationException::withMessages(['classroom' => 'El aula está ocupada en ese horario.']);
            }
        }
    }

    public function store(Request $request)
    {
        $data = $this->data($request);
        // Se conserva el contrato original: los horarios nuevos nacen activos.
        $data['is_active'] = true;
        $schedule = DB::transaction(function () use ($request, $data) {
            $this->lockInstitution($request);
            $this->validateSlot($request, $data);
            return AcademicSchedule::create($data);
        });
        return response()->json(['success' => true, 'data' => $schedule->load(self::RELATIONS)], 201);
    }

    public function update(Request $request, $id)
    {
        $data = $this->data($request);
        $schedule = DB::transaction(function () use ($request, $id, $data) {
            $this->lockInstitution($request);
            $schedule = $this->scoped($request)->lockForUpdate()->findOrFail($id);
            $data['is_active'] = (bool) ($data['is_active'] ?? $schedule->is_active);
            // No alterar la identidad de horarios que ya tienen sesiones históricas.
            if ($schedule->classSessions()->exists() && (
                (int) $schedule->academic_offering_id !== (int) $data['academic_offering_id'] ||
                (int) $schedule->day_of_week !== (int) $data['day_of_week'] ||
                $schedule->start_time !== $data['start_time'] || $schedule->end_time !== $data['end_time'] ||
                $this->room($schedule->classroom) !== $this->room($data['classroom'])
            )) abort(409, 'No se puede cambiar un horario con sesiones asociadas. Desactívelo y cree otro.');
            $this->validateSlot($request, $data, $schedule);
            $schedule->update($data);
            return $schedule->fresh()->load(self::RELATIONS);
        });
        return response()->json(['success' => true, 'data' => $schedule]);
    }

    public function deactivate(Request $request, $id)
    {
        $schedule = DB::transaction(function () use ($request, $id) {
            $this->lockInstitution($request);
            $schedule = $this->scoped($request)->lockForUpdate()->findOrFail($id);
            $schedule->update(['is_active' => false]);
            return $schedule->fresh()->load(self::RELATIONS);
        });
        return response()->json(['success' => true, 'data' => $schedule]);
    }
}
