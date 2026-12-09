<?php

namespace Tests\Feature\Jobs;

use App\Enums\GradingStatus;
use App\Jobs\GradeSubmission;
use App\Models\GradingRun;
use App\Models\Submission;
use App\Services\Grading\DockerGradingRunner;
use App\Services\Grading\GradingOutcome;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class GradeSubmissionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_processing_without_runner_reports_system_error_and_never_executes_code(): void
    {
        $this->freezeTime();
        $submission = Submission::factory()->create();
        $run = GradingRun::factory()->for($submission)->create(['status' => GradingStatus::Queued, 'finished_at' => null]);
        Process::fake();

        (new GradeSubmission($submission->id))->handle(app(DockerGradingRunner::class));

        $this->assertSame(GradingStatus::SystemError, $submission->fresh()->status);
        $this->assertDatabaseHas('grading_runs', ['id' => $run->id, 'status' => 'system_error', 'error_code' => 'runner_unavailable']);
        $this->assertSame(now()->startOfSecond()->toISOString(), $run->fresh()->finished_at->toISOString());
        Process::assertNothingRan();
    }

    public function test_duplicate_delivery_does_not_overwrite_completed_results(): void
    {
        $submission = Submission::factory()->create(['status' => GradingStatus::Passed]);
        $run = GradingRun::factory()->for($submission)->create(['status' => GradingStatus::Passed]);
        Process::fake();

        (new GradeSubmission($submission->id))->handle(app(DockerGradingRunner::class));
        (new GradeSubmission($submission->id))->handle(app(DockerGradingRunner::class));

        $this->assertSame(GradingStatus::Passed, $submission->fresh()->status);
        $this->assertSame(GradingStatus::Passed, $run->fresh()->status);
        $this->assertDatabaseCount('grading_runs', 1);
        Process::assertNothingRan();
    }

    public function test_successful_runner_result_is_persisted_without_automatic_grade(): void
    {
        $submission = Submission::factory()->create();
        $run = GradingRun::factory()->for($submission)->create();
        $runner = Mockery::mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->once()->andReturnUsing(function () use ($submission): GradingOutcome {
            $this->assertSame(GradingStatus::Running, $submission->fresh()->status);

            return new GradingOutcome(GradingStatus::Passed, checks: [['name' => 'go test ./...', 'status' => 'passed']],
                stdout: 'ok', exitCode: 0, commitSha: str_repeat('a', 40));
        });

        (new GradeSubmission($submission->id))->handle($runner);

        $this->assertSame(GradingStatus::Passed, $submission->fresh()->status);
        $this->assertSame(str_repeat('a', 40), $submission->fresh()->commit_sha);
        $this->assertSame('ok', $run->fresh()->stdout);
        $this->assertNotNull($run->fresh()->finished_at);
        $this->assertDatabaseCount('grades', 0);
    }

    public function test_infrastructure_failure_retries_once_and_then_becomes_terminal(): void
    {
        $submission = Submission::factory()->create();
        GradingRun::factory()->for($submission)->create();
        Queue::fake([GradeSubmission::class]);
        $runner = Mockery::mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->twice()->andReturn(new GradingOutcome(GradingStatus::SystemError,
            errorCode: 'docker_unavailable', retryable: true));

        (new GradeSubmission($submission->id))->handle($runner);
        $this->assertSame(GradingStatus::Queued, $submission->fresh()->status);
        (new GradeSubmission($submission->id, 2))->handle($runner);

        $this->assertSame(GradingStatus::SystemError, $submission->fresh()->status);
        $this->assertDatabaseCount('grading_runs', 2);
        Queue::assertPushed(GradeSubmission::class, 1);
        Queue::assertPushed(GradeSubmission::class, fn (GradeSubmission $job): bool => $job->runNumber === 2);
    }

    public function test_student_failure_does_not_retry(): void
    {
        $submission = Submission::factory()->create();
        GradingRun::factory()->for($submission)->create();
        Queue::fake([GradeSubmission::class]);
        $runner = Mockery::mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(new GradingOutcome(GradingStatus::Failed, errorCode: 'check_failed'));

        (new GradeSubmission($submission->id))->handle($runner);

        $this->assertSame(GradingStatus::Failed, $submission->fresh()->status);
        $this->assertDatabaseCount('grading_runs', 1);
        Queue::assertNothingPushed();
    }

    public function test_late_result_does_not_overwrite_a_recovered_attempt(): void
    {
        $submission = Submission::factory()->create();
        $run = GradingRun::factory()->for($submission)->create();
        $runner = Mockery::mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->once()->andReturnUsing(function () use ($submission, $run): GradingOutcome {
            $run->update(['status' => GradingStatus::SystemError]);
            GradingRun::factory()->for($submission)->create(['run_number' => 2, 'status' => GradingStatus::Queued]);
            $submission->refresh()->update(['status' => GradingStatus::Queued]);

            return new GradingOutcome(GradingStatus::Passed);
        });

        (new GradeSubmission($submission->id))->handle($runner);

        $this->assertSame(GradingStatus::Queued, $submission->fresh()->status);
        $this->assertSame(2, $submission->fresh()->latestGradingRun->run_number);
    }

    public function test_old_failed_job_cannot_fail_a_newer_running_retry(): void
    {
        $submission = Submission::factory()->create(['status' => GradingStatus::Running]);
        GradingRun::factory()->for($submission)->create(['status' => GradingStatus::SystemError]);
        $retry = GradingRun::factory()->for($submission)->create(['run_number' => 2, 'status' => GradingStatus::Running]);
        Queue::fake([GradeSubmission::class]);

        (new GradeSubmission($submission->id, 1))->failed(new \RuntimeException('Old worker timeout'));

        $this->assertSame(GradingStatus::Running, $submission->fresh()->status);
        $this->assertSame(GradingStatus::Running, $retry->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_worker_failure_cleans_resources_and_queues_one_retry(): void
    {
        config(['grading.enabled' => true]);
        $submission = Submission::factory()->create(['status' => GradingStatus::Running]);
        $run = GradingRun::factory()->for($submission)->create(['status' => GradingStatus::Running,
            'runner_metadata' => ['token' => 'worker-failed-run']]);
        Process::fake();
        Queue::fake([GradeSubmission::class]);

        (new GradeSubmission($submission->id))->failed(new \RuntimeException('Worker timeout'));

        $this->assertSame('worker_failed', $run->fresh()->error_code);
        $this->assertSame(GradingStatus::Queued, $submission->fresh()->status);
        Queue::assertPushed(GradeSubmission::class, 1);
        Process::assertRan(fn ($process): bool => $process->command === ['docker', 'volume', 'rm', '--force', 'courseci-grading-worker-failed-run']);
    }
}
