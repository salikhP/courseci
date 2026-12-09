<?php

namespace App\Http\Resources\Api\V1;

use App\Models\GradeItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GradeItem */
class GradeItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'assignment_id' => $this->assignment?->id,
            'title' => $this->title,
            'description' => $this->description,
            'max_score' => $this->max_score,
            'archived_at' => $this->archived_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
