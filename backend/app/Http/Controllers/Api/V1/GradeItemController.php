<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Assignment\IndexAssignmentRequest;
use App\Http\Requests\Api\V1\GradeItem\StoreGradeItemRequest;
use App\Http\Requests\Api\V1\GradeItem\UpdateGradeItemRequest;
use App\Http\Resources\Api\V1\GradeItemResource;
use App\Models\Course;
use App\Models\GradeItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GradeItemController extends Controller
{
    public function index(IndexAssignmentRequest $request, Course $course): AnonymousResourceCollection
    {
        $items = $course->gradeItems()->with('assignment');
        match ($request->string('status', 'active')->toString()) {
            'active' => $items->whereNull('archived_at'),
            'archived' => $items->whereNotNull('archived_at'),
            'all' => $items,
        };

        return GradeItemResource::collection($items->orderByDesc('created_at')->orderByDesc('id')
            ->paginate()->withQueryString());
    }

    public function show(Course $course, GradeItem $gradeItem): GradeItemResource
    {
        Gate::authorize('view', $gradeItem);

        return new GradeItemResource($gradeItem->load('assignment'));
    }

    public function store(StoreGradeItemRequest $request, Course $course): JsonResponse
    {
        $item = DB::transaction(function () use ($request, $course): GradeItem {
            $course = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('create', [GradeItem::class, $course]);

            return $course->gradeItems()->create($request->safe()->only(['title', 'description', 'max_score']));
        });

        return (new GradeItemResource($item->load('assignment')))->response()->setStatusCode(201);
    }

    public function update(UpdateGradeItemRequest $request, Course $course, GradeItem $gradeItem): GradeItemResource
    {
        $item = DB::transaction(function () use ($request, $course, $gradeItem): GradeItem {
            $item = $this->lockManualItem($course, $gradeItem);
            Gate::authorize('update', $item);
            $request->validateChanges($item);
            $item->update($request->safe()->only(['title', 'description', 'max_score']));

            return $item;
        });

        return new GradeItemResource($item);
    }

    public function destroy(Course $course, GradeItem $gradeItem): Response
    {
        Gate::authorize('delete', $gradeItem);
        DB::transaction(function () use ($course, $gradeItem): void {
            $item = $this->lockManualItem($course, $gradeItem);
            Gate::authorize('delete', $item);

            if ($item->archived_at === null) {
                $item->update(['archived_at' => now()]);
            }
        });

        return response()->noContent();
    }

    private function lockManualItem(Course $course, GradeItem $gradeItem): GradeItem
    {
        $course = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
        $item = $course->gradeItems()->whereKey($gradeItem->id)->lockForUpdate()->firstOrFail();
        $item->setRelation('course', $course)->load('assignment');

        if ($item->assignment !== null) {
            throw ValidationException::withMessages([
                'grade_item' => 'Use the assignment endpoint to edit or archive a programming grade item.',
            ]);
        }

        return $item;
    }
}
