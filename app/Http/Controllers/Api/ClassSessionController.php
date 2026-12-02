<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicSchedule;
use App\Models\ClassSession;
use App\Models\Institution;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClassSessionController extends Controller
{
    private const RELATIONS = [
        'academicSchedule.academicOffering.academicUnit',
        'academicSchedule.academicOffering.academicPeriod',
        'academicSchedule.academicOffering.campus',
    ];

    private function institutionId(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    private function schedules(Request $request): Builder
    {
        $id = $this->institutionId($request);
        return AcademicSchedule::query()->whereHas('academicOffering', fn ($q) => $q
            ->whereHas('academicUnit', fn ($u) => $u->where('institution_id', $id))
            ->whereHas('academicPeriod', fn ($p) => $p->where('institution_id', $id))
            ->where(fn ($o) => $o->whereNull('campus_id')
                ->orWhereHas('campus', fn ($c) => $c->where('institution_id', $id))));
    }

    private function scoped(Request $request): Builder
    {
        return ClassSession::query()->whereIn('academic_schedule_id', $this->schedules($request)->select('id'));
    }

    public function index(Request $request)
    {
        $filters = $request->validate(['academic_schedule_id' => 'sometimes|integer', 'session_date' => 'sometimes|date_format:Y-m-d']);
        $query = $this->scoped($request);
        if (isset($filters['academic_schedule_id'])) $query->where('academic_schedule_id', $filters['academic_schedule_id']);
        if (isset($filters['session_date'])) $query->whereDate('session_date', $filters['session_date']);
        return response()->json(['success' => true, 'data' => $query->with(self::RELATIONS)
            ->orderBy('session_date')->orderBy('start_time')->get()]);
    }

    public function show(Request $request, $id)
    {
        return response()->json(['success' => true, 'data' => $this->scoped($request)->with(self::RELATIONS)->findOrFail($id)]);
    }

    private function lockInstitution(Request $request): void
    {
        Institution::query()->whereKey($this->institutionId($request))->lockForUpdate()->firstOrFail();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'academic_schedule_id' => 'required|integer',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $data['start_date']);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $data['end_date']);
        if ($start->diffInDays($end) > 365) {
            throw ValidationException::withMessages(['end_date' => 'El rango máximo es de 366 días inclusive.']);
        }
        $result = DB::transaction(function () use ($request, $data, $start, $end) {
            $this->lockInstitution($request);
            $schedule = $this->schedules($request)->with(['academicOffering.academicUnit', 'academicOffering.academicPeriod'])
                ->lockForUpdate()->find($data['academic_schedule_id']);
            if (!$schedule || !$schedule->is_active || !$schedule->academicOffering?->is_active ||
                !$schedule->academicOffering?->academicUnit?->is_active || !$schedule->academicOffering?->academicPeriod?->is_active) {
                throw ValidationException::withMessages(['academic_schedule_id' => 'El horario no es válido o está inactivo.']);
            }
            $period = $schedule->academicOffering->academicPeriod;
            if ($start->toDateString() < $period->start_date->toDateString() || $end->toDateString() > $period->end_date->toDateString()) {
                throw ValidationException::withMessages(['start_date' => 'El rango debe estar dentro del periodo académico.']);
            }
            $created = []; $existing = 0; $matched = 0;
            for ($date = $start; $date->lte($end); $date = $date->addDay()) {
                if ($date->dayOfWeekIso !== (int) $schedule->day_of_week) continue;
                $matched++;
                if (ClassSession::query()->where('academic_schedule_id', $schedule->id)->whereDate('session_date', $date->toDateString())->exists()) {
                    $existing++; continue;
                }
                $created[] = ClassSession::create([
                    'academic_schedule_id' => $schedule->id, 'session_date' => $date->toDateString(),
                    'start_time' => $schedule->start_time, 'end_time' => $schedule->end_time, 'status' => 'scheduled',
                ])->load(self::RELATIONS);
            }
            if (!$matched) throw ValidationException::withMessages(['start_date' => 'El rango no contiene el día semanal del horario.']);
            return ['data' => $created, 'created' => count($created), 'existing' => $existing];
        });
        return response()->json(['success' => true, ...$result], $result['created'] ? 201 : 200);
    }

    public function update(Request $request, $id)
    {
        $data = $request->validate([
            'status' => 'required|in:scheduled,completed,cancelled',
            'topic' => 'sometimes|nullable|string|max:255',
            'observations' => 'sometimes|nullable|string|max:10000',
        ]);
        $session = DB::transaction(function () use ($request, $id, $data) {
            $this->lockInstitution($request);
            $session = $this->scoped($request)->lockForUpdate()->findOrFail($id);
            if ($session->status !== 'scheduled' && $session->status !== $data['status']) {
                abort(409, 'No se puede reabrir ni cambiar el estado de una sesión finalizada.');
            }
            $session->update($data);
            return $session->fresh()->load(self::RELATIONS);
        });
        return response()->json(['success' => true, 'data' => $session]);
    }
}
