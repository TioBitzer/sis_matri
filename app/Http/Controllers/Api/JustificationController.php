<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JustificationController extends Controller
{
    private function tenant(Request $request): int
    {
        $id = (int) $request->attributes->get('institution_id');
        abort_if($id < 1, 403);
        return $id;
    }

    private function lockAdmin(Request $request): int
    {
        $id = $this->tenant($request);
        abort_unless(DB::table('institutions')->where('id', $id)->where('is_active', true)->lockForUpdate()->first(), 403);
        abort_unless(DB::table('institution_user')->where('institution_id', $id)->where('user_id', $request->user()->id)->where('is_active', true)->where('role', 'institution_admin')->exists(), 403);
        return $id;
    }

    // Reutiliza el aislamiento institucional y el padrón de las APIs de asistencia.
    private function absence(Request $request, string $type, int $sessionId, int $markId): array
    {
        $response = $type === 'student'
            ? app(StudentAttendanceController::class)->index($request, $sessionId)
            : app(TeacherAttendanceController::class)->show($request, $sessionId);
        $payload = $response->getData(true);
        $session = $payload['session'];
        abort_unless($session['status'] === 'completed', 409, 'Solo se justifican faltas en sesiones realizadas.');
        $row = collect($payload['data'])->first(fn ($r) => (int) ($r['attendance']['id'] ?? 0) === $markId);
        abort_unless($row, 404, 'La marcación no corresponde a esta sesión o institución.');
        $table = $type === 'student' ? 'student_attendances' : 'teacher_attendances';
        $mark = DB::table($table)->where('id', $markId)->where('class_session_id', $sessionId)->lockForUpdate()->first();
        abort_unless($mark && $mark->status === 'absent', 409, 'La marcación debe seguir registrada como falta.');
        $offering = $session['academic_schedule']['academic_offering'];
        if ($type === 'student') {
            abort_if(DB::table('grade_reports')->where('academic_offering_id', $offering['id'])->exists(), 409, 'El acta está cerrada. No se puede justificar esta falta.');
        }
        return [$row, $session, $offering, $table];
    }

    public function index(Request $request)
    {
        $v = $request->validate(['status' => 'sometimes|in:pending,approved,rejected', 'type' => 'sometimes|in:student,teacher', 'per_page' => 'sometimes|integer|min:1|max:100']);
        $q = DB::table('attendance_justifications')->where('institution_id', $this->tenant($request));
        foreach (['status','type'] as $field) if (isset($v[$field])) $q->where($field, $v[$field]);
        return response()->json($q->orderByDesc('id')->paginate($v['per_page'] ?? 25));
    }

    public function store(Request $request)
    {
        $v = $request->validate(['type' => 'required|in:student,teacher', 'class_session_id' => 'required|integer|min:1', 'attendance_id' => 'required|integer|min:1', 'reason' => 'required|string|max:2000']);
        return DB::transaction(function () use ($request, $v) {
            $tenant = $this->lockAdmin($request);
            [$row,$session,$offering] = $this->absence($request, $v['type'], (int) $v['class_session_id'], (int) $v['attendance_id']);
            $fk = $v['type'] === 'student' ? 'student_attendance_id' : 'teacher_attendance_id';
            abort_if(DB::table('attendance_justifications')->where($fk, $v['attendance_id'])->exists(), 409, 'Ya existe una solicitud para esta falta.');
            $person = $row[$v['type']];
            $id = DB::table('attendance_justifications')->insertGetId([
                'institution_id' => $tenant, 'class_session_id' => $v['class_session_id'], 'type' => $v['type'],
                $fk => $v['attendance_id'], 'requester_name' => trim($person['first_name'].' '.$person['last_name']),
                'requester_code' => $person[$v['type'] === 'student' ? 'student_code' : 'employee_code'],
                'course_name' => $offering['academic_unit']['name'], 'section' => $offering['section'],
                'session_date' => substr($session['session_date'],0,10), 'reason' => $v['reason'], 'status' => 'pending',
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return response()->json(['data' => DB::table('attendance_justifications')->where('id',$id)->first()], 201);
        }, 3);
    }

    public function verdict(Request $request, int $id)
    {
        $v = $request->validate(['status' => 'required|in:approved,rejected', 'reviewer_notes' => 'required|string|max:2000']);
        return DB::transaction(function () use ($request, $id, $v) {
            $tenant = $this->lockAdmin($request);
            $item = DB::table('attendance_justifications')->where('institution_id',$tenant)->where('id',$id)->lockForUpdate()->first();
            abort_unless($item,404);
            abort_unless($item->status === 'pending',409,'La solicitud ya fue resuelta.');
            if ($v['status'] === 'approved') {
                $markId = (int) ($item->student_attendance_id ?? $item->teacher_attendance_id);
                [,,, $table] = $this->absence($request, $item->type, (int) $item->class_session_id, $markId);
                // Preserva observaciones y tema originales; el motivo queda en la solicitud.
                $changes = ['status' => 'excused', 'recorded_by' => $request->user()->id, 'updated_at' => now()];
                if ($item->type === 'teacher') {
                    $changes['check_in'] = null; $changes['check_out'] = null;
                    $changes['observations'] = DB::table($table)->where('id',$markId)->value('observations') ?: 'Justificación aprobada #'.$id;
                }
                DB::table($table)->where('id',$markId)->update($changes);
            }
            DB::table('attendance_justifications')->where('id',$id)->update(['status'=>$v['status'], 'reviewer_notes'=>$v['reviewer_notes'], 'reviewed_by'=>$request->user()->id, 'reviewed_at'=>now(), 'updated_at'=>now()]);
            return response()->json(['data'=>DB::table('attendance_justifications')->where('id',$id)->first()]);
        }, 3);
    }
}
