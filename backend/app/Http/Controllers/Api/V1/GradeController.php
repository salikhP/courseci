<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Grade\StoreGradeRequest;
use App\Http\Requests\Api\V1\Grade\UpdateGradeRequest;
use App\Http\Resources\Api\V1\GradeResource;
use App\Models\Course;
use App\Models\Grade;
use App\Models\GradeItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GradeController extends Controller
{
    public function show(Course $course, GradeItem $gradeItem, Grade $grade): GradeResource
    {
        Gate::authorize('view', $grade);

        return new GradeResource($grade);
    }

    public function store(StoreGradeRequest $request, Course $course, GradeItem $gradeItem): JsonResponse
    {
        $grade = DB::transaction(function () use ($request, $course, $gradeItem): Grade {
            $item = $this->lockItem($course, $gradeItem);
            Gate::authorize('create', [Grade::class, $item]);
            $studentId = $request->integer('student_id');
            $this->requireEnrollment($item, $studentId);

            if ($item->grades()->where('student_id', $studentId)->exists()) {
                throw ValidationException::withMessages(['student_id' => 'This student already has a final grade. Adjust the existing grade instead.']);
            }

            $submission = $request->validateGrade($item, $studentId);

            return $item->grades()->create([
                ...$request->safe()->only(['score', 'feedback']),
                'student_id' => $studentId,
                'submission_id' => $submission?->id,
                'grader_id' => $request->user()->id,
                'graded_at' => now(),
            ]);
        });

        return (new GradeResource($grade))->response()->setStatusCode(201);
    }

    public function update(UpdateGradeRequest $request, Course $course, GradeItem $gradeItem, Grade $grade): GradeResource
    {
        $grade = DB::transaction(function () use ($request, $course, $gradeItem, $grade): Grade {
            $item = $this->lockItem($course, $gradeItem);
            $grade = $item->grades()->whereKey($grade->id)->lockForUpdate()->firstOrFail();
            $grade->setRelation('gradeItem', $item);
            Gate::authorize('update', $grade);
            $this->requireEnrollment($item, $grade->student_id);
            $submission = $request->validateGrade($item, $grade->student_id, $grade);
            $grade->update([
                ...$request->safe()->only(['score', 'feedback']),
                'submission_id' => $submission?->id,
                'grader_id' => $request->user()->id,
                'graded_at' => now(),
            ]);

            return $grade;
        });

        return new GradeResource($grade);
    }

    private function lockItem(Course $course, GradeItem $gradeItem): GradeItem
    {
        $course = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
        $assignment = $gradeItem->assignment()->lockForUpdate()->first();
        $item = $course->gradeItems()->whereKey($gradeItem->id)->lockForUpdate()->firstOrFail();
        $item->setRelation('course', $course)->setRelation('assignment', $assignment);

        return $item;
    }

    private function requireEnrollment(GradeItem $item, int $studentId): void
    {
        if ($item->course->enrollments()->where('student_id', $studentId)->lockForUpdate()->first() === null) {
            throw ValidationException::withMessages(['student_id' => 'Choose a student enrolled in this course.']);
        }
    }
}
