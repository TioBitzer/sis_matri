<?php

use App\Http\Controllers\Api\StudentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AcademicProgramController;
use App\Http\Controllers\Api\AcademicPlanController;
use App\Http\Controllers\Api\AcademicLevelController;
use App\Http\Controllers\Api\AcademicCurriculumItemController;
use App\Http\Controllers\Api\AcademicPeriodController;
use App\Http\Controllers\Api\AcademicOfferingController;
use App\Http\Controllers\Api\TeachingAssignmentController;
use App\Http\Controllers\Api\AcademicRecordController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\EnrollmentDetailController;
use App\Http\Controllers\Api\AcademicUnitController;
use App\Http\Controllers\Api\CampusController;
use App\Http\Controllers\Api\InstitutionController;
use App\Http\Controllers\Api\PersonController;
use App\Http\Controllers\Api\TeacherController;


Route::get('/user', function (Request $request) {
    // Contrato SPA estable: no exponer atributos internos del modelo User.
    return response()->json($request->user()->only(['id', 'name', 'email']));
})->middleware('auth:sanctum');

// FASE 5B: instituciones activas de la cuenta (sin X-Institution-Id).
Route::get('/me/institutions', [\App\Http\Controllers\Api\MyInstitutionsController::class, 'index'])
    ->middleware('auth:sanctum');

Route::get('/test', function () {
    return response()->json([
        'message' => 'API funcionando correctamente'
    ]);
});

Route::get('/students', [StudentController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/students/{id}', [StudentController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/students', [StudentController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/students/{id}', [StudentController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::delete('/students/{id}', [StudentController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);

Route::middleware(['auth:sanctum', 'institution.access'])
    ->group(function () {
        Route::get('academic-programs', [AcademicProgramController::class, 'index'])->middleware('institution.role:institution_admin,registrar');
        Route::post('academic-programs', [AcademicProgramController::class, 'store'])->middleware('institution.role:institution_admin');
        Route::get('academic-programs/{id}', [AcademicProgramController::class, 'show'])->middleware('institution.role:institution_admin,registrar');
        Route::put('academic-programs/{id}', [AcademicProgramController::class, 'update'])->middleware('institution.role:institution_admin');
        Route::delete('academic-programs/{id}', [AcademicProgramController::class, 'destroy'])->middleware('institution.role:institution_admin');
    });

Route::middleware(['auth:sanctum', 'institution.access'])
    ->group(function () {
        Route::get('/academic-plans', [AcademicPlanController::class, 'index'])->middleware('institution.role:institution_admin,registrar');
        Route::post('/academic-plans', [AcademicPlanController::class, 'store'])->middleware('institution.role:institution_admin');
        Route::get('/academic-plans/{id}', [AcademicPlanController::class, 'show'])->middleware('institution.role:institution_admin,registrar');
        Route::put('/academic-plans/{id}', [AcademicPlanController::class, 'update'])->middleware('institution.role:institution_admin');
        Route::delete('/academic-plans/{id}', [AcademicPlanController::class, 'destroy'])->middleware('institution.role:institution_admin');
    });
Route::middleware(['auth:sanctum', 'institution.access'])
    ->group(function () {
        Route::get('/academic-levels', [AcademicLevelController::class, 'index'])->middleware('institution.role:institution_admin,registrar');
        Route::post('/academic-levels', [AcademicLevelController::class, 'store'])->middleware('institution.role:institution_admin');
        Route::get('/academic-levels/{id}', [AcademicLevelController::class, 'show'])->middleware('institution.role:institution_admin,registrar');
        Route::put('/academic-levels/{id}', [AcademicLevelController::class, 'update'])->middleware('institution.role:institution_admin');
        Route::delete('/academic-levels/{id}', [AcademicLevelController::class, 'destroy'])->middleware('institution.role:institution_admin');
    });
Route::get('/academic-curriculum-items', [AcademicCurriculumItemController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/academic-curriculum-items', [AcademicCurriculumItemController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-curriculum-items/{id}', [AcademicCurriculumItemController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/academic-curriculum-items/{id}', [AcademicCurriculumItemController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::delete('/academic-curriculum-items/{id}', [AcademicCurriculumItemController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-periods', [AcademicPeriodController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/academic-periods', [AcademicPeriodController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-periods/{id}', [AcademicPeriodController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/academic-periods/{id}', [AcademicPeriodController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::delete('/academic-periods/{id}', [AcademicPeriodController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-offerings', [AcademicOfferingController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/academic-offerings', [AcademicOfferingController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-offerings/{id}', [AcademicOfferingController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/academic-offerings/{id}', [AcademicOfferingController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::delete('/academic-offerings/{id}', [AcademicOfferingController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/teaching-assignments', [TeachingAssignmentController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::post('/teaching-assignments', [TeachingAssignmentController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/teaching-assignments/{id}', [TeachingAssignmentController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::put('/teaching-assignments/{id}', [TeachingAssignmentController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::delete('/teaching-assignments/{id}', [TeachingAssignmentController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-records', [AcademicRecordController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/academic-records', [AcademicRecordController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/academic-records/{id}', [AcademicRecordController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/academic-records/{id}', [AcademicRecordController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::delete('/academic-records/{id}', [AcademicRecordController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/enrollments', [EnrollmentController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/enrollments', [EnrollmentController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
// FASE6B_OFERTAS_ELEGIBLES_V1
Route::get('/enrollments/{id}/available-offerings', [\App\Http\Controllers\Api\EligibleEnrollmentOfferingsController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/enrollments/{id}', [EnrollmentController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/enrollments/{id}', [EnrollmentController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::delete('/enrollments/{id}', [EnrollmentController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/enrollment-details', [EnrollmentDetailController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/enrollment-details', [EnrollmentDetailController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/enrollment-details/{id}', [EnrollmentDetailController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/enrollment-details/{id}', [EnrollmentDetailController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::delete('/enrollment-details/{id}', [EnrollmentDetailController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/academic-units', [AcademicUnitController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/academic-units', [AcademicUnitController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/academic-units/{id}', [AcademicUnitController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/academic-units/{id}', [AcademicUnitController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::delete('/academic-units/{id}', [AcademicUnitController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::middleware(['auth:sanctum', 'institution.access'])
    ->group(function () {
        Route::get('/campuses', [CampusController::class, 'index'])->middleware('institution.role:institution_admin,registrar');
        Route::post('/campuses', [CampusController::class, 'store'])->middleware('institution.role:institution_admin');
        Route::get('/campuses/{id}', [CampusController::class, 'show'])->middleware('institution.role:institution_admin,registrar');
        Route::put('/campuses/{id}', [CampusController::class, 'update'])->middleware('institution.role:institution_admin');
        Route::delete('/campuses/{id}', [CampusController::class, 'destroy'])->middleware('institution.role:institution_admin');
    });
Route::get('/institutions', [InstitutionController::class, 'index'])->middleware(['auth:sanctum', 'institution.access']);
Route::post('/institutions', [InstitutionController::class, 'store'])->middleware(['auth:sanctum', \App\Http\Middleware\EnsurePlatformAdmin::class]);
Route::get('/institutions/{id}', [InstitutionController::class, 'show'])->middleware(['auth:sanctum', 'institution.access']);
Route::put('/institutions/{id}', [InstitutionController::class, 'update'])->middleware(['auth:sanctum', \App\Http\Middleware\EnsurePlatformAdmin::class]);
Route::delete('/institutions/{id}', [InstitutionController::class, 'destroy'])->middleware(['auth:sanctum', \App\Http\Middleware\EnsurePlatformAdmin::class]);
Route::get('/people', [PersonController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::get('/people/{id}', [PersonController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/people', [PersonController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/people/{id}', [PersonController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::delete('/people/{id}', [PersonController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/teachers', [TeacherController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::post('/teachers', [TeacherController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::get('/teachers/{id}', [TeacherController::class, 'show'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/teachers/{id}', [TeacherController::class, 'update'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::delete('/teachers/{id}', [TeacherController::class, 'destroy'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);


// FASE 3A: gestion segura de membresias (solo administradores institucionales).
Route::middleware([
    'auth:sanctum',
    'institution.access',
    'institution.role:institution_admin',
])->group(function (): void {
    Route::get('/institution-memberships', [\App\Http\Controllers\Api\InstitutionMembershipController::class, 'index']);
    Route::get('/institution-memberships/{id}', [\App\Http\Controllers\Api\InstitutionMembershipController::class, 'show']);
    Route::post('/institution-memberships', [\App\Http\Controllers\Api\InstitutionMembershipController::class, 'store']);
    Route::patch('/institution-memberships/{id}', [\App\Http\Controllers\Api\InstitutionMembershipController::class, 'update']);
    Route::delete('/institution-memberships/{id}', [\App\Http\Controllers\Api\InstitutionMembershipController::class, 'destroy']);
});

// FASE 3C: solo lectura de auditoria institucional
Route::get('/institution-membership-audits', [\App\Http\Controllers\Api\InstitutionMembershipAuditController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);

// FASE 4A: CONSULTAS PERSONALES SEGURAS (solo lectura).
Route::middleware(['auth:sanctum', 'institution.access'])->group(function () {
    Route::get('/me/teacher', [\App\Http\Controllers\Api\MyAcademicController::class, 'teacher'])->middleware('institution.role:teacher');
    Route::get('/me/teacher/assignments', [\App\Http\Controllers\Api\MyAcademicController::class, 'teachingAssignments'])->middleware('institution.role:teacher');
    Route::get('/me/student', [\App\Http\Controllers\Api\MyAcademicController::class, 'student'])->middleware('institution.role:student');
    Route::get('/me/student/enrollments', [\App\Http\Controllers\Api\MyAcademicController::class, 'enrollments'])->middleware('institution.role:student');
    Route::get('/me/student/academic-records', [\App\Http\Controllers\Api\MyAcademicController::class, 'academicRecords'])->middleware('institution.role:student');
});


// FASE_HORARIOS_V1
Route::middleware([
    'auth:sanctum',
    'institution.access',
])->group(function () {
    Route::get(
        '/academic-schedules',
        [\App\Http\Controllers\Api\AcademicScheduleController::class, 'index']
    )->middleware('institution.role:institution_admin,registrar');

    Route::get(
        '/academic-schedules/{id}',
        [\App\Http\Controllers\Api\AcademicScheduleController::class, 'show']
    )->middleware('institution.role:institution_admin,registrar');

    Route::post(
        '/academic-schedules',
        [\App\Http\Controllers\Api\AcademicScheduleController::class, 'store']
    )->middleware('institution.role:institution_admin');
});

// FASE_HORARIOS_V2
Route::middleware(['auth:sanctum', 'institution.access'])->group(function () {
    Route::put('/academic-schedules/{id}', [\App\Http\Controllers\Api\AcademicScheduleController::class, 'update'])
        ->middleware('institution.role:institution_admin');
    Route::patch('/academic-schedules/{id}/deactivate', [\App\Http\Controllers\Api\AcademicScheduleController::class, 'deactivate'])
        ->middleware('institution.role:institution_admin');
    Route::get('/class-sessions', [\App\Http\Controllers\Api\ClassSessionController::class, 'index'])
        ->middleware('institution.role:institution_admin,registrar');
    Route::get('/class-sessions/{id}', [\App\Http\Controllers\Api\ClassSessionController::class, 'show'])
        ->middleware('institution.role:institution_admin,registrar');
    Route::post('/class-sessions', [\App\Http\Controllers\Api\ClassSessionController::class, 'store'])
        ->middleware('institution.role:institution_admin');
    Route::put('/class-sessions/{id}', [\App\Http\Controllers\Api\ClassSessionController::class, 'update'])
        ->middleware('institution.role:institution_admin');
});

// FASE_ASISTENCIA_ESTUDIANTIL_V1
Route::middleware(['auth:sanctum', 'institution.access'])->group(function () {
    Route::get('/class-sessions/{id}/student-attendances', [\App\Http\Controllers\Api\StudentAttendanceController::class, 'index'])
        ->whereNumber('id')->middleware('institution.role:institution_admin,registrar');
    Route::put('/class-sessions/{id}/student-attendances', [\App\Http\Controllers\Api\StudentAttendanceController::class, 'update'])
        ->whereNumber('id')->middleware('institution.role:institution_admin');
});

// FASE_CALIFICACIONES_V1
Route::middleware(['auth:sanctum', 'institution.access'])->group(function () {
    Route::get('/academic-offerings/{id}/gradebook', [\App\Http\Controllers\Api\GradingController::class, 'index'])->whereNumber('id')->middleware('institution.role:institution_admin,registrar');
    Route::put('/academic-offerings/{id}/gradebook/scheme', [\App\Http\Controllers\Api\GradingController::class, 'configure'])->whereNumber('id')->middleware('institution.role:institution_admin');
    Route::put('/academic-offerings/{id}/gradebook', [\App\Http\Controllers\Api\GradingController::class, 'update'])->whereNumber('id')->middleware('institution.role:institution_admin');
});

// FASE_CALIFICACIONES_V2
Route::post('/academic-offerings/{id}/gradebook/close', [\App\Http\Controllers\Api\GradingController::class, 'close'])->whereNumber('id')->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);

// FASE_ASISTENCIA_DOCENTE_V1
Route::middleware(['auth:sanctum', 'institution.access'])->group(function () {
    Route::get('/teacher-attendances', [\App\Http\Controllers\Api\TeacherAttendanceController::class, 'index'])->middleware('institution.role:institution_admin,registrar');
    Route::get('/class-sessions/{id}/teacher-attendances', [\App\Http\Controllers\Api\TeacherAttendanceController::class, 'show'])->whereNumber('id')->middleware('institution.role:institution_admin,registrar');
    Route::put('/class-sessions/{id}/teacher-attendances', [\App\Http\Controllers\Api\TeacherAttendanceController::class, 'update'])->whereNumber('id')->middleware('institution.role:institution_admin');
});

// FASE_RUBRICAS_V1
Route::get('/academic-offerings/{id}/gradebook/components/{component}/rubric', [\App\Http\Controllers\Api\GradingController::class, 'showRubric'])->whereNumber('id')->whereNumber('component')->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin,registrar']);
Route::put('/academic-offerings/{id}/gradebook/components/{component}/rubric', [\App\Http\Controllers\Api\GradingController::class, 'configureRubric'])->whereNumber('id')->whereNumber('component')->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::put('/academic-offerings/{id}/gradebook/components/{component}/rubric/evaluations/{detail}', [\App\Http\Controllers\Api\GradingController::class, 'evaluateRubric'])->whereNumber('id')->whereNumber('component')->whereNumber('detail')->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);

// FASE_JUSTIFICACIONES_V1
Route::get('/justifications', [\App\Http\Controllers\Api\JustificationController::class, 'index'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::post('/justifications', [\App\Http\Controllers\Api\JustificationController::class, 'store'])->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);
Route::patch('/justifications/{id}/verdict', [\App\Http\Controllers\Api\JustificationController::class, 'verdict'])->whereNumber('id')->middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin']);

// FASE 16.1: consultas personales, sin permisos administrativos.
Route::middleware(['auth:sanctum', 'institution.access'])->group(function () {
    Route::get('/me/student/courses', [\App\Http\Controllers\Api\MyAcademicController::class, 'studentCourses'])->middleware('institution.role:student');
    Route::get('/me/student/schedules', [\App\Http\Controllers\Api\MyAcademicController::class, 'studentSchedules'])->middleware('institution.role:student');
    Route::get('/me/student/grades', [\App\Http\Controllers\Api\MyAcademicController::class, 'studentGrades'])->middleware('institution.role:student');
    Route::get('/me/student/attendance', [\App\Http\Controllers\Api\MyAcademicController::class, 'studentAttendance'])->middleware('institution.role:student');
    Route::get('/me/teacher/courses', [\App\Http\Controllers\Api\MyAcademicController::class, 'teacherCourses'])->middleware('institution.role:teacher');
    Route::get('/me/teacher/courses/{id}', [\App\Http\Controllers\Api\MyAcademicController::class, 'teacherCourse'])->whereNumber('id')->middleware('institution.role:teacher');
    Route::get('/me/teacher/schedules', [\App\Http\Controllers\Api\MyAcademicController::class, 'teacherSchedules'])->middleware('institution.role:teacher');
    Route::get('/me/teacher/logbook', [\App\Http\Controllers\Api\MyAcademicController::class, 'teacherLogbook'])->middleware('institution.role:teacher');
});

// FASE 17.1: administracion global separada del contexto institucional.
Route::get('/me/platform-access', [\App\Http\Controllers\Api\PlatformOverviewController::class, 'access'])
    ->middleware('auth:sanctum');
Route::middleware(['auth:sanctum', \App\Http\Middleware\EnsurePlatformAdmin::class])->prefix('platform')->group(function () {
    Route::get('/summary', [\App\Http\Controllers\Api\PlatformOverviewController::class, 'summary']);
    Route::get('/institutions', [\App\Http\Controllers\Api\PlatformOverviewController::class, 'institutions']);
});

// FASE 18.1: libro y evaluaciones de cursos asignados al docente.
Route::middleware(['auth:sanctum', 'institution.access', 'institution.role:teacher'])->group(function () {
    Route::get('/me/teacher/courses/{id}/gradebook', [\App\Http\Controllers\Api\GradingController::class, 'teacherIndex'])->whereNumber('id');
    Route::put('/me/teacher/courses/{id}/gradebook', [\App\Http\Controllers\Api\GradingController::class, 'teacherUpdate'])->whereNumber('id');
    Route::get('/me/teacher/courses/{id}/gradebook/components/{component}/rubric', [\App\Http\Controllers\Api\GradingController::class, 'teacherShowRubric'])->whereNumber('id')->whereNumber('component');
    Route::put('/me/teacher/courses/{id}/gradebook/components/{component}/rubric/evaluations/{detail}', [\App\Http\Controllers\Api\GradingController::class, 'teacherEvaluateRubric'])->whereNumber('id')->whereNumber('component')->whereNumber('detail');
});

// FASE 18.2: bitacora propia del docente, independiente de las marcas de asistencia.
Route::put('/me/teacher/logbook/{id}', [\App\Http\Controllers\Api\MyAcademicController::class, 'updateTeacherLogbook'])
    ->whereNumber('id')->middleware(['auth:sanctum', 'institution.access', 'institution.role:teacher']);

// FASE 18.3: solicitudes personales; la resolucion sigue siendo administrativa.
Route::middleware(['auth:sanctum', 'institution.access', 'institution.role:student,teacher'])->prefix('me/justifications')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\JustificationController::class, 'personalIndex']);
    Route::get('/candidates', [\App\Http\Controllers\Api\JustificationController::class, 'personalCandidates']);
    Route::post('/', [\App\Http\Controllers\Api\JustificationController::class, 'personalStore']);
});


// Fase 18.4: políticas de referencia institucionales, sin efectos retroactivos.
Route::middleware(['auth:sanctum', 'institution.access', 'institution.role:institution_admin'])->group(function () {
    Route::get('/academic-policy', [\App\Http\Controllers\Api\InstitutionAcademicPolicyController::class, 'show']);
    Route::put('/academic-policy', [\App\Http\Controllers\Api\InstitutionAcademicPolicyController::class, 'update']);
});
