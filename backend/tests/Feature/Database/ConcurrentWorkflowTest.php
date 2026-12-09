<?php

namespace Tests\Feature\Database;

use App\Enums\GradingStatus;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\GradeItem;
use App\Models\GradingRun;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentWorkflowTest extends TestCase
{
    // Committed fixtures are required for independent database connections.
    use DatabaseMigrations;

    protected function beforeRefreshingDatabase(): void
    {
        if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
            throw new \LogicException('Concurrency tests require a dedicated database ending in _test.');
        }
    }

    #[DataProvider('submissionKeys')]
    public function test_simultaneous_submissions_preserve_attempt_numbers_and_idempotency(bool $sameKey): void
    {
        $assignment = Assignment::factory()->create(['opens_at' => null, 'due_at' => null]);
        $course = $assignment->gradeItem->course;
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($course)->for($student, 'student')->create();
        $action = ['kind' => 'http', 'method' => 'POST', 'path' => "/api/v1/courses/{$course->id}/assignments/{$assignment->id}/submissions",
            'token' => $student->createToken('Concurrency')->plainTextToken,
            'body' => ['repository_url' => 'https://github.com/owner/repo'], 'key' => (string) Str::uuid()];
        $second = [...$action, 'key' => $sameKey ? $action['key'] : (string) Str::uuid()];

        $results = $this->contend($course, [$action, $second]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame($sameKey ? [200, 201] : [201, 201], $statuses);
        $this->assertSame($sameKey ? [1] : [1, 2], Submission::query()->orderBy('attempt_number')->pluck('attempt_number')->all());
        $this->assertDatabaseCount('grading_runs', $sameKey ? 1 : 2);
        $this->assertDatabaseCount('jobs', $sameKey ? 1 : 2);
    }

    /** @return array<string, array{bool}> */
    public static function submissionKeys(): array
    {
        return ['same intended attempt' => [true], 'separate intended attempts' => [false]];
    }

    public function test_simultaneous_final_grade_creation_keeps_one_consistent_grade(): void
    {
        $item = GradeItem::factory()->create(['max_score' => '30.00']);
        $course = $item->course;
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($course)->for($student, 'student')->create();
        $action = ['kind' => 'http', 'method' => 'POST', 'path' => "/api/v1/courses/{$course->id}/grade-items/{$item->id}/grades",
            'token' => $course->teacher->createToken('Concurrency')->plainTextToken,
            'body' => ['student_id' => $student->id, 'score' => '10.00']];
        $second = [...$action, 'body' => ['student_id' => $student->id, 'score' => '20.00']];

        $results = $this->contend($course, [$action, $second]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 422], $statuses);
        $this->assertDatabaseCount('grades', 1);
        $created = collect($results)->firstWhere('status', 201)['body']['data'];
        $this->assertDatabaseHas('grades', ['id' => $created['id'], 'score' => $created['score'], 'grader_id' => $course->teacher_id]);
    }

    public function test_simultaneous_job_delivery_executes_runner_once(): void
    {
        $submission = Submission::factory()->create();
        GradingRun::factory()->for($submission)->create();
        $action = ['kind' => 'job', 'submission_id' => $submission->id];

        $results = $this->contend($submission, [$action, $action]);

        $this->assertSame([200, 200], array_column($results, 'status'));
        $this->assertSame(GradingStatus::Passed, $submission->fresh()->status);
        $this->assertDatabaseCount('grading_runs', 1);
        $this->assertDatabaseCount('grades', 0);
    }

    #[DataProvider('courseWrites')]
    public function test_course_archive_during_request_validation_prevents_late_writes(string $write): void
    {
        $course = Course::factory()->create(['title' => 'Original']);
        $student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($course)->for($student, 'student')->create();
        [$method, $path, $body] = match ($write) {
            'edit' => ['PATCH', "/api/v1/courses/{$course->id}", ['title' => 'Must not persist']],
            'enroll' => ['POST', "/api/v1/courses/{$course->id}/enrollments", ['email' => User::factory()->student()->create()->email]],
            'remove enrollment' => ['DELETE', "/api/v1/courses/{$course->id}/enrollments/{$enrollment->id}", []],
        };
        $action = ['kind' => 'http', 'method' => $method, 'path' => $path, 'body' => $body,
            'token' => $course->teacher->createToken('Concurrency')->plainTextToken];

        $results = $this->contend($course, [$action], fn () => $course->update(['archived_at' => now()]));

        $this->assertSame([403], array_column($results, 'status'));
        $this->assertSame('Original', $course->fresh()->title);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertModelExists($enrollment);
    }

    /** @return array<string, array{string}> */
    public static function courseWrites(): array
    {
        return ['edit' => ['edit'], 'enroll' => ['enroll'], 'remove enrollment' => ['remove enrollment']];
    }

    /**
     * Wait until every child is blocked on the parent's actual row lock, then release together.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return list<array<string, mixed>>
     */
    private function contend(Course|Submission $model, array $actions, ?\Closure $beforeRelease = null): array
    {
        $directory = sys_get_temp_dir().'/courseci-concurrency-'.Str::uuid();
        File::makeDirectory($directory, 0700);
        $name = 'courseci-'.Str::uuid();
        $database = config('database.connections.'.config('database.default'));
        $processes = [];
        DB::beginTransaction();
        try {
            $model->newQuery()->whereKey($model->id)->lockForUpdate()->firstOrFail();
            if ($beforeRelease !== null) {
                $beforeRelease();
            }
            foreach ($actions as $index => $action) {
                $process = new Process([PHP_BINARY, base_path('tests/Fixtures/concurrent-request.php')], base_path(), [
                    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
                    'DB_CONNECTION' => 'pgsql', 'DB_HOST' => $database['host'], 'DB_PORT' => (string) $database['port'],
                    'DB_DATABASE' => $database['database'], 'DB_USERNAME' => $database['username'], 'DB_PASSWORD' => $database['password'],
                    'DB_URL' => '', 'GRADING_ENABLED' => 'false', 'CONCURRENCY_ACTION' => json_encode($action),
                    'CONCURRENCY_NAME' => $name, 'CONCURRENCY_READY' => $directory.'/'.$index.'.ready',
                    'CONCURRENCY_RUNS' => $directory.'/runs',
                ], timeout: 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            do {
                DB::select('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) DB::selectOne("SELECT count(*) AS waiting FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'", [$name])->waiting;
                if ($waiting === count($actions)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertSame(count($actions), $waiting, 'Every child must reach the real PostgreSQL lock before releasing it.');
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            if (is_file($directory.'/runs')) {
                $this->assertSame("run\n", file_get_contents($directory.'/runs'));
            }

            return $results;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            File::deleteDirectory($directory);
        }
    }
}
