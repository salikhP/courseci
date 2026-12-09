<?php

namespace App\Services;

use App\Enums\GradingStatus;
use App\Models\Course;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

class Gradebook
{
    /**
     * @param  ModelCollection<int, User>  $students
     * @return Collection<int, GradebookStudent>
     */
    public function students(Course $course, ModelCollection $students): Collection
    {
        $items = $course->gradeItems()->with([
            'assignment',
            'grades' => fn ($query) => $query->whereIn('student_id', $students->modelKeys()),
        ])->orderBy('id')->get();
        $latest = Submission::query()->select([
            'id', 'student_id', 'assignment_id', 'attempt_number', 'status', 'submitted_at',
        ])->whereIn('student_id', $students->modelKeys())
            ->whereIn('assignment_id', $items->pluck('assignment.id')->filter())
            ->where('attempt_number', function (Builder $query): void {
                $query->from('submissions', 'attempts')->selectRaw('MAX(attempt_number)')
                    ->whereColumn('attempts.assignment_id', 'submissions.assignment_id')
                    ->whereColumn('attempts.student_id', 'submissions.student_id');
            })->get()->keyBy(fn (Submission $submission): string => $submission->student_id.':'.$submission->assignment_id);
        $now = now();

        return $students->map(function (User $student) use ($items, $latest, $now): GradebookStudent {
            $earned = $gradedMax = $totalMax = $gradedCount = $totalCount = 0;
            $entries = [];

            foreach ($items as $item) {
                $grade = $item->grades->firstWhere('student_id', $student->id);
                $submission = $latest->get($student->id.':'.$item->assignment?->id);
                $state = match (true) {
                    $grade !== null => 'graded',
                    $item->archived_at !== null => 'archived',
                    $item->assignment === null => 'ungraded',
                    $submission !== null && in_array($submission->status, [GradingStatus::Queued, GradingStatus::Running], true) => 'grading',
                    $submission !== null => 'awaiting_review',
                    $item->assignment->opens_at?->greaterThan($now) => 'upcoming',
                    $item->assignment->due_at?->lessThan($now) => 'missing',
                    $item->assignment->due_at !== null && $item->assignment->due_at->lessThanOrEqualTo($now->copy()->addHours(48)) => 'due_soon',
                    default => 'open',
                };
                $entries[] = [
                    'grade_item' => $item,
                    'grade' => $grade,
                    'state' => $state,
                    'latest_submission_id' => $submission?->id,
                    'technical_status' => $submission?->status->value,
                    'is_late' => $submission !== null && $item->assignment?->due_at !== null
                        && $submission->submitted_at->greaterThan($item->assignment->due_at),
                ];

                if ($item->archived_at === null) {
                    $maximum = $this->cents($item->max_score);
                    $totalMax += $maximum;
                    $totalCount++;

                    if ($grade !== null) {
                        $earned += $this->cents($grade->score);
                        $gradedMax += $maximum;
                        $gradedCount++;
                    }
                }
            }

            return new GradebookStudent($student, $entries, [
                'earned_score' => $this->decimal($earned),
                'graded_max_score' => $this->decimal($gradedMax),
                'total_max_score' => $this->decimal($totalMax),
                'graded_count' => $gradedCount,
                'total_count' => $totalCount,
                'average_percent' => $gradedMax > 0 ? round($earned / $gradedMax * 100, 2) : null,
                'semester_percent' => $totalMax > 0 ? round($earned / $totalMax * 100, 2) : 0,
            ]);
        });
    }

    private function cents(string $value): int
    {
        [$whole, $fraction] = explode('.', $value);

        return (int) $whole * 100 + (int) $fraction;
    }

    private function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
