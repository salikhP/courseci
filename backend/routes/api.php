<?php

use App\Http\Controllers\Api\V1\AssignmentController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\Auth\TokenController;
use App\Http\Controllers\Api\V1\CourseController;
use App\Http\Controllers\Api\V1\CurrentUserController;
use App\Http\Controllers\Api\V1\EnrollmentController;
use App\Http\Controllers\Api\V1\GradebookController;
use App\Http\Controllers\Api\V1\GradeController;
use App\Http\Controllers\Api\V1\GradeItemController;
use App\Http\Controllers\Api\V1\SubmissionController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('/register', RegisterController::class)
            ->middleware('throttle:registration')
            ->name('register');

        Route::post('/session', [SessionController::class, 'store'])
            ->middleware('throttle:authentication')
            ->name('session.store');

        Route::delete('/session', [SessionController::class, 'destroy'])
            ->middleware('auth:web')
            ->name('session.destroy');

        Route::post('/tokens', [TokenController::class, 'store'])
            ->middleware('throttle:authentication')
            ->name('tokens.store');

        Route::delete('/tokens/current', [TokenController::class, 'destroy'])
            ->middleware('auth:sanctum')
            ->name('tokens.destroy');
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/user', CurrentUserController::class)->name('user.show');

        Route::scopeBindings()->group(function (): void {
            Route::get('/courses/{course}/gradebook', [GradebookController::class, 'index'])->name('courses.gradebook.index');
            Route::get('/courses/{course}/gradebook/{student}', [GradebookController::class, 'show'])->name('courses.gradebook.show');
            Route::get('/courses/{course}/progress', [GradebookController::class, 'progress'])->name('courses.progress.show');

            Route::apiResource('courses.grade-items.grades', GradeController::class)
                ->only(['store', 'show']);
            Route::patch('/courses/{course}/grade-items/{grade_item}/grades/{grade}', [GradeController::class, 'update'])
                ->name('courses.grade-items.grades.update');
            Route::apiResource('courses.grade-items', GradeItemController::class)->except('update');
            Route::patch('/courses/{course}/grade-items/{grade_item}', [GradeItemController::class, 'update'])
                ->name('courses.grade-items.update');

            Route::apiResource('courses.assignments.submissions', SubmissionController::class)
                ->only(['index', 'show']);
            Route::post('/courses/{course}/assignments/{assignment}/submissions', [SubmissionController::class, 'store'])
                ->middleware('throttle:submissions')->name('courses.assignments.submissions.store');

            Route::patch('/courses/{course}/assignments/{assignment}', [AssignmentController::class, 'update'])
                ->name('courses.assignments.update');

            Route::apiResource('courses.assignments', AssignmentController::class)
                ->except('update');

            Route::apiResource('courses.enrollments', EnrollmentController::class)
                ->only(['index', 'store', 'destroy']);
        });

        Route::patch('/courses/{course}', [CourseController::class, 'update'])
            ->name('courses.update');

        Route::apiResource('courses', CourseController::class)->except('update');
    });
});
