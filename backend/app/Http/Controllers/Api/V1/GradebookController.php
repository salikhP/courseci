<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\GradebookStudentResource;
use App\Models\Course;
use App\Models\User;
use App\Services\Gradebook;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class GradebookController extends Controller
{
    public function index(Course $course, Gradebook $gradebook): AnonymousResourceCollection
    {
        Gate::authorize('viewGradebook', $course);
        $students = $course->students()->orderBy('users.name')->orderBy('users.id')->paginate();
        $students->setCollection($gradebook->students($course, $students->getCollection()));

        return GradebookStudentResource::collection($students);
    }

    public function show(Course $course, User $student, Gradebook $gradebook): GradebookStudentResource
    {
        Gate::authorize('viewGradebook', $course);

        return new GradebookStudentResource($gradebook->students($course, $student->newCollection([$student]))->first());
    }

    public function progress(Request $request, Course $course, Gradebook $gradebook): GradebookStudentResource
    {
        Gate::authorize('viewProgress', $course);
        $student = $request->user();

        return new GradebookStudentResource($gradebook->students($course, $student->newCollection([$student]))->first());
    }
}
