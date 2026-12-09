<?php

namespace Tests\Feature\Api\V1;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\GradeItem;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiHardeningTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_debug_errors_do_not_expose_paths_traces_or_internal_exception_messages(): void
    {
        config(['app.debug' => true]);
        Exceptions::fake();
        Route::get('/api/v1/acceptance-error', fn () => throw new \RuntimeException('Sensitive SQL and host credentials'));

        $this->getJson('/api/v1/acceptance-error')->assertInternalServerError()->assertExactJson(['message' => 'Server Error']);
        Exceptions::assertReported(\RuntimeException::class);
    }

    public function test_not_found_and_forbidden_errors_have_only_public_messages_in_debug_mode(): void
    {
        config(['app.debug' => true]);
        $course = Course::factory()->create();
        $this->actingAs(User::factory()->student()->create())->getJson('/api/v1/courses/999999')
            ->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->getJson('/api/v1/courses/'.$course->id)->assertForbidden()
            ->assertExactJson(['message' => 'This action is unauthorized.']);
    }

    public function test_submission_rate_limit_is_per_student_and_does_not_insert_extra_jobs(): void
    {
        $assignment = Assignment::factory()->create(['opens_at' => null, 'due_at' => null]);
        $course = $assignment->gradeItem->course;
        $student = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        Enrollment::factory()->for($course)->for($student, 'student')->create();
        Enrollment::factory()->for($course)->for($other, 'student')->create();
        $url = "/api/v1/courses/{$course->id}/assignments/{$assignment->id}/submissions";
        $key = (string) Str::uuid();
        $body = ['repository_url' => 'https://github.com/owner/repo'];
        $this->actingAs($student)->postJson($url, $body, ['Idempotency-Key' => $key])->assertCreated();
        for ($i = 0; $i < 9; $i++) {
            $this->postJson($url, $body, ['Idempotency-Key' => $key])->assertOk();
        }

        $this->postJson($url, $body, ['Idempotency-Key' => (string) Str::uuid()])->assertTooManyRequests()->assertHeader('Retry-After');

        $this->assertDatabaseCount('submissions', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->actingAs($other)->postJson($url, $body, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    }

    #[DataProvider('listEndpoints')]
    public function test_list_query_counts_remain_bounded_with_a_full_page(string $kind): void
    {
        $teacher = User::factory()->teacher()->create();
        $course = Course::factory()->for($teacher, 'teacher')->create();
        $assignment = Assignment::factory()->for(GradeItem::factory()->for($course))->create();
        $url = match ($kind) {
            'courses' => '/api/v1/courses',
            'assignments' => "/api/v1/courses/{$course->id}/assignments",
            'submissions' => "/api/v1/courses/{$course->id}/assignments/{$assignment->id}/submissions",
        };
        match ($kind) {
            'courses' => Course::factory()->count(15)->for($teacher, 'teacher')->create(),
            'assignments' => GradeItem::factory()->count(15)->for($course)->has(Assignment::factory())->create(),
            'submissions' => Submission::factory()->count(15)->for($assignment)->create(),
        };
        $this->actingAs($teacher);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->getJson($url)->assertOk()->assertJsonCount(15, 'data');

            $this->assertLessThanOrEqual(10, count(DB::getQueryLog()), 'List endpoints must eager load a page without per-row queries.');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /** @return array<string, array{string}> */
    public static function listEndpoints(): array
    {
        return ['courses' => ['courses'], 'assignments' => ['assignments'], 'submissions' => ['submissions']];
    }

    public function test_allowed_spa_origin_can_read_retry_headers_without_allowing_other_origins(): void
    {
        $user = User::factory()->student()->create();
        $this->actingAs($user)->getJson('/api/v1/user', ['Origin' => 'http://localhost:5173'])
            ->assertOk()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
            ->assertHeader('Access-Control-Expose-Headers', 'Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining');
        $this->getJson('/api/v1/user', ['Origin' => 'https://untrusted.example'])->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_hourly_submission_limit_cannot_be_bypassed_by_waiting_for_minute_window(): void
    {
        $this->freezeTime();
        $assignment = Assignment::factory()->create(['opens_at' => null, 'due_at' => null]);
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($assignment->gradeItem->course)->for($student, 'student')->create();
        $url = "/api/v1/courses/{$assignment->gradeItem->course_id}/assignments/{$assignment->id}/submissions";
        $this->actingAs($student);
        for ($minute = 0; $minute < 6; $minute++) {
            for ($request = 0; $request < 10; $request++) {
                $this->postJson($url, ['repository_url' => 'unsafe'])->assertUnprocessable();
            }
            $this->travel(61)->seconds();
        }

        $this->postJson($url, ['repository_url' => 'unsafe'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertDatabaseCount('jobs', 0);
    }
}
