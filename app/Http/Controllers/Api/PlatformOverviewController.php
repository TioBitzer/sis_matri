<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PlatformOverviewController extends Controller
{
    // Descubrimiento de capacidad propia, no de otras cuentas.
    public function access(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'is_platform_admin' => $request->user()->is_platform_admin === true,
        ]])->header('Cache-Control', 'no-store');
    }

    private function institutionsQuery()
    {
        return Institution::query()->select([
            'institutions.id', 'institutions.name', 'institutions.code',
            'institutions.type', 'institutions.description', 'institutions.is_active',
            'institutions.created_at', 'institutions.updated_at',
        ])->withCount('campuses')
            ->selectSub(DB::table('students')->join('people', 'people.id', '=', 'students.person_id')
                ->whereColumn('people.institution_id', 'institutions.id')->selectRaw('count(*)'), 'students_count')
            ->selectSub(DB::table('teachers')->join('people', 'people.id', '=', 'teachers.person_id')
                ->whereColumn('teachers.institution_id', 'institutions.id')
                ->whereColumn('people.institution_id', 'institutions.id')->selectRaw('count(*)'), 'teachers_count');
    }

    public function institutions(Request $request): JsonResponse
    {
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
            'type' => ['nullable', 'string', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->institutionsQuery();
        $search = trim($input['search'] ?? '');
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('institutions.name', 'like', '%'.$search.'%')
                    ->orWhere('institutions.code', 'like', '%'.$search.'%');
            });
        }
        if (isset($input['status'])) {
            $query->where('institutions.is_active', $input['status'] === 'active');
        }
        if (isset($input['type'])) {
            $query->where('institutions.type', $input['type']);
        }
        $page = $query->orderBy('institutions.name')->orderBy('institutions.id')
            ->paginate($input['per_page'] ?? 25);
        return response()->json($page)->header('Cache-Control', 'no-store');
    }

    public function summary(): JsonResponse
    {
        // Censo de registros (incluye instituciones y registros inactivos).
        // No representa usuarios conectados, ni matriculas activas.
        $total = Institution::count();
        $active = Institution::where('is_active', true)->count();
        $students = DB::table('students')->join('people', 'people.id', '=', 'students.person_id')
            ->join('institutions', 'institutions.id', '=', 'people.institution_id')->count();
        $teachers = DB::table('teachers')->join('people', 'people.id', '=', 'teachers.person_id')
            ->join('institutions', 'institutions.id', '=', 'teachers.institution_id')
            ->whereColumn('people.institution_id', 'institutions.id')->count();
        return response()->json(['data' => [
            'institutions_total' => $total,
            'institutions_active' => $active,
            'institutions_inactive' => $total - $active,
            'campuses_total' => DB::table('campuses')->count(),
            'students_total' => $students,
            'teachers_total' => $teachers,
            'students_per_teacher' => $teachers > 0 ? round($students / $teachers, 2) : null,
            'institution_types' => Institution::query()->select('type')->selectRaw('count(*) as total')
                ->groupBy('type')->orderBy('type')->get(),
            'top_institutions' => $this->institutionsQuery()->orderByDesc('students_count')
                ->orderBy('institutions.id')->limit(5)->get(),
        ]])->header('Cache-Control', 'no-store');
    }
}
