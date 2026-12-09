<?php

namespace Tests\Feature\Api\V1;

use App\Enums\GradingStatus;
use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradeItem;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GradeControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_without_authentication(): void
    {
        $this->postJson('/api/v1/courses/1/grade-items/1/grades', [])->assertUnauthorized();
        $this->patchJson('/api/v1/courses/1/grade-items/1/grades/1', [])->assertUnauthorized();
        $this->getJson('/api/v1/courses/1/grade-items/1/grades/1')->assertUnauthorized();
    }

    public function test_owner_assigns_manual_grade_with_server_controlled_audit_fields(): void
    {
        $this->travelTo('2026-11-23T12:00:00Z');
        [$item, $student] = $this->enrolledItem();

        $response = $this->actingAs($item->course->teacher)->postJson($this->url($item), [
            'student_id' => $student->id, 'score' => '18.25', 'feedback' => 'Good work',
            'grader_id' => $student->id, 'graded_at' => '2000-01-01', 'grade_item_id' => 99999,
        ]);

        $response->assertCreated()->assertExactJson(['data' => [
            'id' => $response->json('data.id'), 'grade_item_id' => $item->id, 'student_id' => $student->id,
            'submission_id' => null, 'score' => '18.25', 'feedback' => 'Good work',
            'grader_id' => $item->course->teacher_id, 'graded_at' => '2026-11-23T12:00:00.000000Z',
        ]]);
        $this->assertDatabaseHas('grades', [
            'id' => $response->json('data.id'), 'score' => '18.25', 'student_id' => $student->id,
            'grader_id' => $item->course->teacher_id, 'graded_at' => '2026-11-23 12:00:00',
        ]);
    }

    #[DataProvider('finishedStatuses')]
    public function test_owner_can_grade_any_finished_technical_result(string $status): void
    {
        [$item, $student] = $this->enrolledItem();
        $assignment = Assignment::factory()->for($item)->create();
        $submission = Submission::factory()->for($assignment)->for($student, 'student')->create(['status' => $status]);

        $this->actingAs($item->course->teacher)->postJson($this->url($item), [
            'student_id' => $student->id, 'submission_id' => $submission->id, 'score' => 0,
        ])->assertCreated()->assertJsonPath('data.score', '0.00')->assertJsonPath('data.submission_id', $submission->id);
        $this->assertDatabaseHas('grades', ['submission_id' => $submission->id, 'score' => '0.00']);
        $this->assertSame($status, $submission->fresh()->status->value);
    }

    /** @return array<string, array{string}> */
    public static function finishedStatuses(): array
    {
        return ['passed' => ['passed'], 'failed' => ['failed'], 'timeout' => ['timed_out'], 'infrastructure failure' => ['system_error']];
    }

    public function test_owner_adjusts_grade_preserving_identity_and_refreshing_audit(): void
    {
        $this->travelTo('2026-11-23T12:00:00Z');
        [$item, $student] = $this->enrolledItem();
        $grade = Grade::factory()->for($item)->for($student, 'student')->create(['score' => '5.00']);
        $createdAt = $grade->created_at;
        $this->travel(1)->hour();

        $this->actingAs($item->course->teacher)->patchJson($this->url($item).'/'.$grade->id, [
            'score' => '25.50', 'feedback' => null, 'grader_id' => $student->id,
        ])->assertOk()->assertJsonPath('data.id', $grade->id)->assertJsonPath('data.score', '25.50')
            ->assertJsonPath('data.feedback', null)->assertJsonPath('data.grader_id', $item->course->teacher_id)
            ->assertJsonPath('data.graded_at', '2026-11-23T13:00:00.000000Z');
        $this->assertDatabaseCount('grades', 1);
        $this->assertSame($createdAt->toISOString(), $grade->fresh()->created_at->toISOString());
        $this->assertDatabaseHas('grades', ['id' => $grade->id, 'score' => '25.50', 'graded_at' => '2026-11-23 13:00:00']);
    }

    public function test_adjustment_can_reference_a_later_attempt_without_deleting_history(): void
    {
        [$item, $student] = $this->enrolledItem();
        $assignment = Assignment::factory()->for($item)->create();
        $first = Submission::factory()->for($assignment)->for($student, 'student')->create(['status' => GradingStatus::Failed]);
        $second = Submission::factory()->for($assignment)->for($student, 'student')->create(['attempt_number' => 2, 'status' => GradingStatus::Passed]);
        $grade = Grade::factory()->forSubmission($first)->create(['score' => '5.00']);

        $this->actingAs($item->course->teacher)->patchJson($this->url($item).'/'.$grade->id, [
            'submission_id' => $second->id, 'score' => '20.00',
        ])->assertOk()->assertJsonPath('data.submission_id', $second->id);
        $this->assertModelExists($first);
        $this->assertDatabaseHas('grades', ['id' => $grade->id, 'submission_id' => $second->id, 'score' => '20.00']);
    }

    #[DataProvider('invalidScores')]
    public function test_returns_422_for_invalid_score_without_saving(mixed $score, string $message): void
    {
        [$item, $student] = $this->enrolledItem();

        $this->actingAs($item->course->teacher)->postJson($this->url($item), [
            'student_id' => $student->id, 'score' => $score,
        ])->assertUnprocessable()->assertJsonValidationErrors('score')->assertJsonPath('errors.score.0', $message);
        $this->assertDatabaseCount('grades', 0);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidScores(): array
    {
        return [
            'negative' => [-1, 'The score field must be at least 0.'],
            'above maximum' => ['25.51', 'The score must not exceed the maximum score.'],
            'precision' => ['1.001', 'The score field must have 0-2 decimal places.'],
            'text' => ['many', 'The score field must be a number.'],
            'null' => [null, 'The score field is required.'],
            'database precision' => ['1000000.00', 'The score field must not be greater than 999999.99.'],
        ];
    }

    public function test_required_fields_and_feedback_length_are_validated(): void
    {
        [$item] = $this->enrolledItem();

        $this->actingAs($item->course->teacher)->postJson($this->url($item), ['feedback' => str_repeat('a', 10001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['student_id', 'score', 'feedback']);
        $this->assertDatabaseCount('grades', 0);
    }

    public function test_returns_422_for_unenrolled_student_and_duplicate_final_grade(): void
    {
        [$item, $student] = $this->enrolledItem();
        $other = User::factory()->student()->create();
        $this->actingAs($item->course->teacher)->postJson($this->url($item), ['student_id' => $other->id, 'score' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $grade = Grade::factory()->for($item)->for($student, 'student')->create(['score' => '5.00']);
        $this->postJson($this->url($item), ['student_id' => $student->id, 'score' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $this->assertDatabaseCount('grades', 1);
        $this->assertSame('5.00', $grade->fresh()->score);
    }

    #[DataProvider('invalidSubmissionReferences')]
    public function test_returns_422_for_invalid_programming_submission(string $kind): void
    {
        [$item, $student] = $this->enrolledItem();
        $assignment = Assignment::factory()->for($item)->create();
        $submission = match ($kind) {
            'missing' => null,
            'other assignment' => Submission::factory()->for($student, 'student')->create(['status' => GradingStatus::Passed]),
            'other student' => Submission::factory()->for($assignment)->create(['status' => GradingStatus::Passed]),
            default => Submission::factory()->for($assignment)->for($student, 'student')->create(['status' => $kind]),
        };

        $this->actingAs($item->course->teacher)->postJson($this->url($item), [
            'student_id' => $student->id, 'score' => 10, 'submission_id' => $submission?->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->assertDatabaseCount('grades', 0);
    }

    /** @return array<string, array{string}> */
    public static function invalidSubmissionReferences(): array
    {
        return array_combine(['missing', 'other assignment', 'other student', 'queued', 'running'],
            array_map(fn (string $kind): array => [$kind], ['missing', 'other assignment', 'other student', 'queued', 'running']));
    }

    public function test_manual_item_rejects_submission_reference(): void
    {
        [$item, $student] = $this->enrolledItem();
        $submission = Submission::factory()->for($student, 'student')->create(['status' => GradingStatus::Passed]);

        $this->actingAs($item->course->teacher)->postJson($this->url($item), [
            'student_id' => $student->id, 'score' => 10, 'submission_id' => $submission->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('submission_id');
        $this->assertDatabaseCount('grades', 0);
    }

    public function test_failed_adjustment_rolls_back_and_student_identity_cannot_change(): void
    {
        [$item, $student] = $this->enrolledItem();
        $grade = Grade::factory()->for($item)->for($student, 'student')->create(['score' => '5.00', 'feedback' => 'Original']);
        $url = $this->url($item).'/'.$grade->id;

        $this->actingAs($item->course->teacher)->patchJson($url, ['score' => 26, 'feedback' => 'Must not persist'])
            ->assertUnprocessable()->assertJsonValidationErrors('score');
        $this->patchJson($url, ['student_id' => $student->id])->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $this->assertDatabaseHas('grades', ['id' => $grade->id, 'score' => '5.00', 'feedback' => 'Original']);
    }

    public function test_student_and_other_teacher_cannot_write_or_read_another_students_grade(): void
    {
        [$item, $student] = $this->enrolledItem();
        $grade = Grade::factory()->for($item)->for($student, 'student')->create();
        $other = User::factory()->teacher()->create();
        $url = $this->url($item);

        $this->actingAs($other)->postJson($url, ['student_id' => $student->id, 'score' => 1])->assertForbidden();
        $this->patchJson($url.'/'.$grade->id, ['score' => 1])->assertForbidden();
        $this->getJson($url.'/'.$grade->id)->assertForbidden();
        $this->actingAs($student)->postJson($url, ['student_id' => $student->id, 'score' => 1])->assertForbidden();
        $this->patchJson($url.'/'.$grade->id, ['score' => 1])->assertForbidden();
        $this->actingAs(User::factory()->student()->create())->getJson($url.'/'.$grade->id)->assertForbidden();
    }

    public function test_own_grade_history_remains_readable_after_enrollment_removal_and_archiving(): void
    {
        [$item, $student] = $this->enrolledItem();
        $grade = Grade::factory()->for($item)->for($student, 'student')->create();
        $item->course->enrollments()->delete();
        $item->update(['archived_at' => now()]);
        $item->course->update(['archived_at' => now()]);

        $this->actingAs($student)->getJson($this->url($item).'/'.$grade->id)->assertOk()->assertJsonPath('data.id', $grade->id);
        $this->actingAs($item->course->teacher)->patchJson($this->url($item).'/'.$grade->id, ['score' => 1])->assertForbidden();
        $this->postJson($this->url($item), ['student_id' => $student->id, 'score' => 1])->assertForbidden();
    }

    public function test_removed_enrollment_prevents_adjustment_but_preserves_grade(): void
    {
        [$item, $student] = $this->enrolledItem();
        $grade = Grade::factory()->for($item)->for($student, 'student')->create(['score' => '5.00']);
        $item->course->enrollments()->delete();

        $this->actingAs($item->course->teacher)->patchJson($this->url($item).'/'.$grade->id, ['score' => '10.00'])
            ->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $this->assertDatabaseHas('grades', ['id' => $grade->id, 'score' => '5.00']);
    }

    public function test_cross_course_item_and_cross_item_grade_return_404(): void
    {
        [$item, $student] = $this->enrolledItem();
        $other = GradeItem::factory()->create();
        $grade = Grade::factory()->for($other)->for($student, 'student')->create();

        $this->actingAs($item->course->teacher)->postJson("/api/v1/courses/{$item->course_id}/grade-items/{$other->id}/grades", [])
            ->assertNotFound();
        $this->getJson($this->url($item).'/'.$grade->id)->assertNotFound();
        $this->patchJson($this->url($item).'/'.$grade->id, ['score' => 1])->assertNotFound();
    }

    /** @return array{GradeItem, User} */
    private function enrolledItem(): array
    {
        $item = GradeItem::factory()->create(['max_score' => '25.50']);
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($item->course)->for($student, 'student')->create();

        return [$item, $student];
    }

    private function url(GradeItem $item): string
    {
        return "/api/v1/courses/{$item->course_id}/grade-items/{$item->id}/grades";
    }
}
