<?php

namespace Tests\Feature\Api\V1;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradeItem;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GradeItemControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_without_authentication(): void
    {
        $url = '/api/v1/courses/1/grade-items';
        $this->getJson($url)->assertUnauthorized();
        $this->getJson($url.'/1')->assertUnauthorized();
        $this->postJson($url, [])->assertUnauthorized();
        $this->patchJson($url.'/1', [])->assertUnauthorized();
        $this->deleteJson($url.'/1')->assertUnauthorized();
    }

    public function test_owner_creates_updates_and_archives_manual_journal_item(): void
    {
        $this->freezeTime();
        $course = Course::factory()->create();
        $url = "/api/v1/courses/{$course->id}/grade-items";

        $response = $this->actingAs($course->teacher)->postJson($url, [
            'title' => '  Midterm exam  ', 'description' => '  Written exam  ', 'max_score' => '30.50',
            'course_id' => 99999, 'archived_at' => now()->toISOString(),
        ])->assertCreated()->assertJsonPath('data.title', 'Midterm exam')->assertJsonPath('data.assignment_id', null)
            ->assertJsonPath('data.max_score', '30.50')->assertJsonPath('data.archived_at', null);
        $id = $response->json('data.id');
        $this->assertDatabaseHas('grade_items', ['id' => $id, 'course_id' => $course->id, 'description' => 'Written exam']);
        $this->assertDatabaseCount('assignments', 0);
        $this->patchJson($url.'/'.$id, ['description' => null, 'max_score' => '40.00'])->assertOk()
            ->assertJsonPath('data.description', null)->assertJsonPath('data.max_score', '40.00');
        $this->assertDatabaseHas('grade_items', ['id' => $id, 'max_score' => '40.00', 'description' => null]);
        $grade = Grade::factory()->for(GradeItem::findOrFail($id))->create();
        $this->deleteJson($url.'/'.$id)->assertNoContent();
        $archivedAt = GradeItem::findOrFail($id)->archived_at->toISOString();
        $this->travel(1)->hour();
        $this->deleteJson($url.'/'.$id)->assertNoContent();
        $this->assertSame($archivedAt, GradeItem::findOrFail($id)->archived_at->toISOString());
        $this->assertModelExists($grade);
        $this->getJson($url.'/'.$id)->assertOk();
        $this->patchJson($url.'/'.$id, ['title' => 'Changed'])->assertForbidden();
    }

    public function test_listing_combines_manual_and_programming_items_with_archive_filter(): void
    {
        $course = Course::factory()->create();
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($course)->for($student, 'student')->create();
        GradeItem::factory()->for($course)->create();
        Assignment::factory()->for(GradeItem::factory()->for($course))->create();
        GradeItem::factory()->for($course)->create(['archived_at' => now()]);
        GradeItem::factory()->create();
        $url = "/api/v1/courses/{$course->id}/grade-items";

        $this->actingAs($student)->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($url.'?status=archived')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.'?status=all')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson($url.'?status=invalid')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_journal_endpoint_cannot_bypass_assignment_edit_or_archive_rules(): void
    {
        $assignment = Assignment::factory()->create();
        $item = $assignment->gradeItem;
        $url = "/api/v1/courses/{$item->course_id}/grade-items/{$item->id}";

        $this->actingAs($item->course->teacher)->patchJson($url, ['max_score' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('grade_item');
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('grade_item');
        $this->assertSame($item->max_score, $item->fresh()->max_score);
        $this->assertNull($item->fresh()->archived_at);
    }

    public function test_manual_maximum_is_locked_after_a_grade_but_text_remains_editable(): void
    {
        $item = GradeItem::factory()->create(['max_score' => '30.00']);
        Grade::factory()->for($item)->create();
        $url = "/api/v1/courses/{$item->course_id}/grade-items/{$item->id}";

        $this->actingAs($item->course->teacher)->patchJson($url, ['max_score' => 40])
            ->assertUnprocessable()->assertJsonValidationErrors('max_score');
        $this->patchJson($url, ['title' => 'Revised', 'max_score' => 30])->assertOk()->assertJsonPath('data.title', 'Revised');
        $this->assertDatabaseHas('grade_items', ['id' => $item->id, 'max_score' => '30.00', 'title' => 'Revised']);
    }

    #[DataProvider('invalidItems')]
    public function test_returns_422_for_invalid_item_without_creating_records(array $invalid, string $field): void
    {
        $course = Course::factory()->create();

        $this->actingAs($course->teacher)->postJson("/api/v1/courses/{$course->id}/grade-items", [
            'title' => 'Exam', 'max_score' => 30, ...$invalid,
        ])->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('grade_items', 0);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidItems(): array
    {
        return [
            'title' => [['title' => '  '], 'title'],
            'long title' => [['title' => str_repeat('a', 256)], 'title'],
            'description' => [['description' => str_repeat('a', 10001)], 'description'],
            'zero maximum' => [['max_score' => 0], 'max_score'],
            'precision' => [['max_score' => '1.001'], 'max_score'],
            'maximum overflow' => [['max_score' => '1000000.00'], 'max_score'],
            'assignment reference' => [['assignment_id' => 1], 'assignment_id'],
        ];
    }

    public function test_student_outsider_and_archived_course_cannot_write_items(): void
    {
        $item = GradeItem::factory()->create();
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($item->course)->for($student, 'student')->create();
        $url = "/api/v1/courses/{$item->course_id}/grade-items";

        $this->actingAs($student)->postJson($url, ['title' => 'Exam', 'max_score' => 1])->assertForbidden();
        $this->patchJson($url.'/'.$item->id, ['title' => 'Changed'])->assertForbidden();
        $this->deleteJson($url.'/'.$item->id)->assertForbidden();
        $this->actingAs(User::factory()->teacher()->create())->getJson($url)->assertForbidden();
        $this->getJson($url.'/'.$item->id)->assertForbidden();
        $item->course->update(['archived_at' => now()]);
        $this->actingAs($item->course->teacher)->postJson($url, ['title' => 'Exam', 'max_score' => 1])->assertForbidden();
        $this->patchJson($url.'/'.$item->id, ['title' => 'Changed'])->assertForbidden();
        $this->deleteJson($url.'/'.$item->id)->assertForbidden();
        $this->getJson($url.'/'.$item->id)->assertOk();
    }

    public function test_cross_course_item_returns_404(): void
    {
        $course = Course::factory()->create();
        $item = GradeItem::factory()->create();
        $url = "/api/v1/courses/{$course->id}/grade-items/{$item->id}";

        $this->actingAs($course->teacher)->getJson($url)->assertNotFound();
        $this->patchJson($url, ['title' => 'Changed'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
    }
}
