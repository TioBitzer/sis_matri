<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InstitutionAcademicPolicyController extends Controller
{
    private function tenant(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    /** Internal read, called only with an institution already authorized by middleware. */
    public static function defaultsFor(int $institutionId): array
    {
        $row = DB::table('institution_academic_policies')->where('institution_id', $institutionId)->first();
        return [
            'institution_id' => $institutionId,
            'passing_grade' => $row ? (float) $row->passing_grade : 11.0,
            'minimum_attendance' => $row ? (int) $row->minimum_attendance : 70,
            'version' => $row ? (int) $row->version : 0,
            'updated_by' => $row?->updated_by,
            'updated_at' => $row?->updated_at,
        ];
    }

    public function show(Request $request)
    {
        return response()->json(['success' => true, 'data' => self::defaultsFor($this->tenant($request))]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'passing_grade' => 'required|numeric|between:0,20|decimal:0,2',
            'minimum_attendance' => 'required|integer|between:0,100',
            'expected_version' => 'required|integer|min:0|max:2147483646',
            'institution_id' => 'prohibited',
        ]);
        $id = $this->tenant($request);
        return DB::transaction(function () use ($request, $data, $id) {
            abort_unless(Institution::query()->whereKey($id)->where('is_active', true)->lockForUpdate()->first(), 403);
            abort_unless(DB::table('institution_user')->where('institution_id', $id)
                ->where('user_id', $request->user()->id)->where('role', 'institution_admin')
                ->where('is_active', true)->exists(), 403);
            $current = self::defaultsFor($id);
            abort_unless($current['version'] === (int) $data['expected_version'], 409, 'La política cambió. Actualice antes de guardar.');
            $values = ['passing_grade' => $data['passing_grade'], 'minimum_attendance' => $data['minimum_attendance'],
                'version' => $current['version'] + 1, 'updated_by' => $request->user()->id, 'updated_at' => now()];
            if ($current['version'] === 0) {
                DB::table('institution_academic_policies')->insert(['institution_id' => $id, 'created_at' => now(), ...$values]);
            } else {
                DB::table('institution_academic_policies')->where('institution_id', $id)->update($values);
            }
            return response()->json(['success' => true, 'data' => self::defaultsFor($id)]);
        }, 3);
    }
}
