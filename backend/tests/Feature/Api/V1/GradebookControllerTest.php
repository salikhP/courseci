<?php

namespace Tests\Feature\Api\V1;

use App\Enums\GradingStatus;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradeItem;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GradebookControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_without_authentication(): void
    {
        $this->getJson('/api/v1/courses/1/gradebook')->assertUnauthorized();
        $this->getJson('/api/v1/courses/1/gradebook/1')->assertUnauthorized();
        $this->getJson('/api/v1/courses/1/progress')->assertUnauthorized();
    }

    public function test_progress_combines_manual_and_programming_grades_and_excludes_archived_items(): void
    {
        $this->travelTo('2026-11-23T12:00:00Z');
        [$course, $student] = $this->enrolledCourse();
        $manual = GradeItem::factory()->for($course)->create(['max_score' => '30.00']);
        Grade::factory()->for($manual)->for($student, 'student')->create(['score' => '22.25']);
        $programming = GradeItem::factory()->for($course)->create(['max_score' => '70.00']);
        $assignment = Assignment::factory()->for($programming)->create();
        $first = Submission::factory()->for($assignment)->for($student, 'student')->create(['status' => GradingStatus::Passed]);
        Grade::factory()->forSubmission($first)->create(['score' => '52.75']);
        $second = Submission::factory()->for($assignment)->for($student, 'student')->create(['attempt_number' => 2]);
        GradeItem::factory()->for($course)->create(['max_score' => '50.00']);
        $archived = GradeItem::factory()->for($course)->create(['max_score' => '100.00', 'archived_at' => now()]);
        Grade::factory()->for($archived)->for($student, 'student')->create(['score' => '100.00']);
        Grade::factory()->for($manual)->create(['score' => '1.00']);
        GradeItem::factory()->create(['max_score' => '999.00']);

        $response = $this->actingAs($student)->getJson("/api/v1/courses/{$course->id}/progress");

        $response->assertOk()->assertJsonPath('data.student.id', $student->id)->assertJsonCount(4, 'data.items')
            ->assertJsonPath('data.progress', [
                'earned_score' => '75.00', 'graded_max_score' => '100.00', 'total_max_score' => '150.00',
                'graded_count' => 2, 'total_count' => 3, 'average_percent' => 75, 'semester_percent' => 50,
            ])->assertJsonPath('data.items.1.state', 'graded')
            ->assertJsonPath('data.items.1.grade.submission_id', $first->id)
            ->assertJsonPath('data.items.1.latest_submission_id', $second->id)
            ->assertJsonPath('data.items.1.technical_status', 'queued')
            ->assertJsonPath('data.items.3.grade.score', '100.00');
        $this->assertSame(['id', 'name', 'email'], array_keys($response->json('data.student')));
    }

    public function test_zero_final_grade_counts_as_graded_work(): void
    {
        [$course, $student] = $this->enrolledCourse();
        $item = GradeItem::factory()->for($course)->create(['max_score' => '10.00']);
        Grade::factory()->for($item)->for($student, 'student')->create(['score' => '0.00']);

        $this->actingAs($student)->getJson("/api/v1/courses/{$course->id}/progress")->assertOk()
            ->assertJsonPath('data.items.0.state', 'graded')->assertJsonPath('data.progress.graded_count', 1)
            ->assertJsonPath('data.progress.graded_max_score', '10.00')->assertJsonPath('data.progress.average_percent', 0);
    }

    public function test_empty_course_and_ungraded_course_have_defined_progress(): void
    {
        [$course, $student] = $this->enrolledCourse();
        $url = "/api/v1/courses/{$course->id}/progress";

        $this->actingAs($student)->getJson($url)->assertOk()->assertJsonPath('data.progress', [
            'earned_score' => '0.00', 'graded_max_score' => '0.00', 'total_max_score' => '0.00',
            'graded_count' => 0, 'total_count' => 0, 'average_percent' => null, 'semester_percent' => 0,
        ])->assertJsonCount(0, 'data.items');
        GradeItem::factory()->for($course)->create(['max_score' => '10.01']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.progress.average_percent', null)
            ->assertJsonPath('data.progress.total_max_score', '10.01')->assertJsonPath('data.progress.semester_percent', 0);
    }

    #[DataProvider('assignmentStates')]
    public function test_progress_distinguishes_submission_and_deadline_states(?string $status, ?string $opening, ?string $deadline, string $state): void
    {
        $this->travelTo('2026-11-23T12:00:00Z');
        [$course, $student] = $this->enrolledCourse();
        $assignment = Assignment::factory()->for(GradeItem::factory()->for($course))
            ->create(['opens_at' => $opening, 'due_at' => $deadline]);

        if ($status !== null) {
            Submission::factory()->for($assignment)->for($student, 'student')->create(['status' => $status]);
        }

        $this->actingAs($student)->getJson("/api/v1/courses/{$course->id}/progress")->assertOk()
            ->assertJsonPath('data.items.0.state', $state)->assertJsonPath('data.items.0.technical_status', $status)
            ->assertJsonPath('data.items.0.grade', null)->assertJsonPath('data.progress.earned_score', '0.00')
            ->assertJsonPath('data.progress.average_percent', null);
    }

    /** @return array<string, array{?string, ?string, ?string, string}> */
    public static function assignmentStates(): array
    {
        return [
            'upcoming' => [null, '2026-11-24', null, 'upcoming'],
            'open' => [null, null, null, 'open'],
            'due soon' => [null, null, '2026-11-25T12:00:00Z', 'due_soon'],
            'deadline boundary' => [null, null, '2026-11-23T12:00:00Z', 'due_soon'],
            'missing' => [null, null, '2026-11-22', 'missing'],
            'queued' => ['queued', null, '2026-11-22', 'grading'],
            'running' => ['running', null, null, 'grading'],
            'passed' => ['passed', null, null, 'awaiting_review'],
            'failed' => ['failed', null, null, 'awaiting_review'],
            'timeout' => ['timed_out', null, null, 'awaiting_review'],
            'system error' => ['system_error', null, null, 'awaiting_review'],
        ];
    }

    public function test_historical_late_attempt_is_flagged_without_automatic_penalty(): void
    {
        $this->travelTo('2026-11-23T12:00:00Z');
        [$course, $student] = $this->enrolledCourse();
        $assignment = Assignment::factory()->for(GradeItem::factory()->for($course))->create(['opens_at' => null, 'due_at' => now()->subDay()]);
        Submission::factory()->for($assignment)->for($student, 'student')->create(['status' => GradingStatus::Failed]);

        $this->actingAs($student)->getJson("/api/v1/courses/{$course->id}/progress")->assertOk()
            ->assertJsonPath('data.items.0.is_late', true)->assertJsonPath('data.items.0.state', 'awaiting_review')
            ->assertJsonPath('data.items.0.grade', null);
    }

    public function test_teacher_gradebook_is_paginated_and_contains_only_enrolled_students(): void
    {
        [$course, $student] = $this->enrolledCourse();
        Enrollment::factory()->count(15)->for($course)->create();
        $item = GradeItem::factory()->for($course)->create(['max_score' => '10.00']);
        Grade::factory()->for($item)->create(['score' => '9.00']);

        $this->actingAs($course->teacher)->getJson("/api/v1/courses/{$course->id}/gradebook")
            ->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 16);
        $this->getJson("/api/v1/courses/{$course->id}/gradebook/{$student->id}")->assertOk()
            ->assertJsonPath('data.student.id', $student->id)->assertJsonPath('data.progress.earned_score', '0.00');
    }

    public function test_progress_rounds_percentages_and_sums_decimal_scores_exactly(): void
    {
        [$course, $student] = $this->enrolledCourse();
        $first = GradeItem::factory()->for($course)->create(['max_score' => '0.30']);
        $second = GradeItem::factory()->for($course)->create(['max_score' => '0.30']);
        Grade::factory()->for($first)->for($student, 'student')->create(['score' => '0.10']);
        Grade::factory()->for($second)->for($student, 'student')->create(['score' => '0.20']);
        GradeItem::factory()->for($course)->create(['max_score' => '0.30']);

        $this->actingAs($student)->getJson("/api/v1/courses/{$course->id}/progress")->assertOk()
            ->assertJsonPath('data.progress.earned_score', '0.30')->assertJsonPath('data.progress.graded_max_score', '0.60')
            ->assertJsonPath('data.progress.total_max_score', '0.90')->assertJsonPath('data.progress.average_percent', 50)
            ->assertJsonPath('data.progress.semester_percent', 33.33);
    }

    public function test_gradebook_queries_do_not_grow_per_student_or_item(): void
    {
        [$course] = $this->enrolledCourse();
        Enrollment::factory()->count(5)->for($course)->create();
        GradeItem::factory()->count(5)->for($course)->has(Assignment::factory())->create();
        $this->actingAs($course->teacher);
        $this->expectsDatabaseQueryCount(7);

        $this->getJson("/api/v1/courses/{$course->id}/gradebook")->assertOk()->assertJsonCount(6, 'data');
    }

    public function test_gradebook_and_progress_enforce_roles_enrollment_and_course_scope(): void
    {
        [$course, $student] = $this->enrolledCourse();
        $other = User::factory()->student()->create();
        $url = "/api/v1/courses/{$course->id}";

        $this->actingAs($student)->getJson($url.'/gradebook')->assertForbidden();
        $this->getJson($url.'/gradebook/'.$student->id)->assertForbidden();
        $this->actingAs($other)->getJson($url.'/progress')->assertForbidden();
        $this->actingAs(User::factory()->teacher()->create())->getJson($url.'/gradebook')->assertForbidden();
        $this->actingAs($course->teacher)->getJson($url.'/progress')->assertForbidden();
        $this->getJson($url.'/gradebook/'.$other->id)->assertNotFound();
    }

    public function test_archived_course_progress_remains_readable_for_enrolled_student(): void
    {
        [$course, $student] = $this->enrolledCourse();
        $course->update(['archived_at' => now()]);

        $this->actingAs($student)->getJson("/api/v1/courses/{$course->id}/progress")->assertOk();
        $this->actingAs($course->teacher)->getJson("/api/v1/courses/{$course->id}/gradebook")->assertOk();
    }

    /** @return array{Course, User} */
    private function enrolledCourse(): array
    {
        $course = Course::factory()->create();
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($course)->for($student, 'student')->create();

        return [$course, $student];
    }
}
