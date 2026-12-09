<?php

namespace App\Http\Resources\Api\V1;

use App\Services\GradebookStudent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GradebookStudent */
class GradebookStudentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $items = array_map(fn (array $entry): array => [
            'grade_item' => new GradeItemResource($entry['grade_item']),
            'grade' => $entry['grade'] === null ? null : new GradeResource($entry['grade']),
            'state' => $entry['state'],
            'latest_submission_id' => $entry['latest_submission_id'],
            'technical_status' => $entry['technical_status'],
            'is_late' => $entry['is_late'],
        ], $this->items);

        return [
            'student' => new StudentSummaryResource($this->student),
            /** @var list<array{grade_item: GradeItemResource, grade: GradeResource|null, state: string, latest_submission_id: int|null, technical_status: string|null, is_late: bool}> */
            'items' => $items,
            /** @var array{earned_score: string, graded_max_score: string, total_max_score: string, graded_count: int, total_count: int, average_percent: float|null, semester_percent: float} */
            'progress' => $this->progress,
        ];
    }
}
