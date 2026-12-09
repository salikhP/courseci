<?php

namespace App\Http\Requests\Api\V1\Grade;

use App\Enums\GradingStatus;
use App\Models\Grade;
use App\Models\GradeItem;
use App\Models\Submission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class StoreGradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $item = $this->route('grade_item');

        return $item instanceof GradeItem && ($this->user()?->can('create', [Grade::class, $item]) ?? false);
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'student_id' => ['required', 'integer', 'min:1'],
            'submission_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'score' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'feedback' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }

    /** Validate database-dependent rules inside the grading transaction. */
    public function validateGrade(GradeItem $item, int $studentId, ?Grade $grade = null): ?Submission
    {
        $score = $this->exists('score') ? $this->input('score') : $grade?->score;

        if ((float) $score > (float) $item->max_score) {
            throw ValidationException::withMessages(['score' => 'The score must not exceed the maximum score.']);
        }

        $submissionId = $this->exists('submission_id') ? $this->input('submission_id') : $grade?->submission_id;

        if ($item->assignment === null) {
            if ($submissionId !== null) {
                throw ValidationException::withMessages(['submission_id' => 'Manual grade items cannot reference a submission.']);
            }

            return null;
        }

        $submission = $item->assignment->submissions()->where('student_id', $studentId)
            ->whereKey($submissionId)->lockForUpdate()->first();

        if ($submission === null) {
            throw ValidationException::withMessages(['submission_id' => 'Choose a submission belonging to this student and assignment.']);
        }

        if (in_array($submission->status, [GradingStatus::Queued, GradingStatus::Running], true)) {
            throw ValidationException::withMessages(['submission_id' => 'Wait until automated grading has finished.']);
        }

        return $submission;
    }
}
