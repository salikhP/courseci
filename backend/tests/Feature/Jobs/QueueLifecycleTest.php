<?php

namespace Tests\Feature\Jobs;

use App\Enums\GradingStatus;
use App\Jobs\GradeSubmission;
use App\Models\GradingRun;
use App\Models\Submission;
use App\Services\Grading\DockerGradingRunner;
use App\Services\Grading\GradingOutcome;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueueLifecycleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_failed_reservation_before_claim_retries_once_instead_of_leaving_queued_submission(): void
    {
        $this->freezeTime();
        $submission = Submission::factory()->create();
        $run = GradingRun::factory()->for($submission)->create();
        Bus::dispatch(new GradeSubmission($submission->id));
        DB::table('jobs')->update(['attempts' => 1, 'reserved_at' => now()->subSeconds(181)->timestamp]);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'grading', '--once' => true, '--tries' => 1, '--sleep' => 0])
            ->assertSuccessful();

        $this->assertDatabaseHas('grading_runs', ['id' => $run->id, 'status' => 'system_error', 'error_code' => 'worker_failed']);
        $this->assertSame(GradingStatus::Queued, $submission->fresh()->status);
        $this->assertSame(2, $submission->fresh()->latestGradingRun->run_number);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(11)->seconds();
        $runner = $this->mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(new GradingOutcome(GradingStatus::Passed));
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'grading', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertSame(GradingStatus::Passed, $submission->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_retry_dispatch_failure_rolls_back_result_and_retry_state(): void
    {
        $submission = Submission::factory()->create();
        GradingRun::factory()->for($submission)->create();
        $runner = $this->mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(new GradingOutcome(GradingStatus::SystemError, retryable: true));
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue write failed'));

        try {
            (new GradeSubmission($submission->id))->handle($runner);
            $this->fail('Expected a queue write failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Queue write failed', $exception->getMessage());
        }

        $this->assertSame(GradingStatus::Running, $submission->fresh()->status);
        $this->assertSame(GradingStatus::Running, $submission->fresh()->latestGradingRun->status);
        $this->assertDatabaseCount('grading_runs', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_graceful_queue_restart_finishes_current_job_and_leaves_next_job_for_new_worker(): void
    {
        $first = Submission::factory()->create();
        $second = Submission::factory()->create();
        GradingRun::factory()->for($first)->create();
        GradingRun::factory()->for($second)->create();
        Bus::dispatch(new GradeSubmission($first->id));
        Bus::dispatch(new GradeSubmission($second->id));
        $calls = 0;
        $runner = $this->mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->twice()->andReturnUsing(function () use (&$calls): GradingOutcome {
            if (++$calls === 1) {
                $this->artisan('queue:restart')->assertSuccessful();
            }

            return new GradingOutcome(GradingStatus::Passed);
        });

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'grading', '--max-jobs' => 2,
            '--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();

        $this->assertSame(GradingStatus::Passed, $first->fresh()->status);
        $this->assertSame(GradingStatus::Queued, $second->fresh()->status);
        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'grading', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertSame(GradingStatus::Passed, $second->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_repeated_failure_callbacks_do_not_create_extra_retries(): void
    {
        $submission = Submission::factory()->create();
        GradingRun::factory()->for($submission)->create();
        Queue::fake([GradeSubmission::class]);

        (new GradeSubmission($submission->id))->failed(new \RuntimeException('Before claim'));
        (new GradeSubmission($submission->id))->failed(new \RuntimeException('Duplicate notification'));
        (new GradeSubmission($submission->id, 2))->failed(new \RuntimeException('Retry failed before claim'));

        $this->assertSame(GradingStatus::SystemError, $submission->fresh()->status);
        $this->assertDatabaseCount('grading_runs', 2);
        Queue::assertPushed(GradeSubmission::class, 1);
    }
}
