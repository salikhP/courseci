<?php

namespace App\Jobs;

use App\Enums\GradingStatus;
use App\Models\GradingRun;
use App\Models\Submission;
use App\Services\Grading\DockerGradingRunner;
use App\Services\Grading\GradingOutcome;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class GradeSubmission implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public bool $failOnTimeout = true;

    /** Default also supports jobs serialized before run numbers were included. */
    public int $runNumber = 1;

    /**
     * Create a new job instance.
     */
    public function __construct(public int $submissionId, int $runNumber = 1)
    {
        $this->runNumber = $runNumber;
        $this->onConnection('database');
        $this->onQueue('grading');
        // PostgreSQL stores the job and submission in the same transaction.
        $this->beforeCommit();
    }

    /**
     * Execute the job.
     */
    public function handle(DockerGradingRunner $runner): void
    {
        $run = DB::transaction(function (): ?GradingRun {
            $submission = Submission::query()->whereKey($this->submissionId)->lockForUpdate()->first();

            if ($submission === null || $submission->status !== GradingStatus::Queued) {
                return null;
            }

            $run = $submission->gradingRuns()->where('run_number', $this->runNumber)->first();

            if ($run === null || $run->status !== GradingStatus::Queued || $submission->latestGradingRun?->id !== $run->id) {
                return null;
            }

            $run->update(['status' => GradingStatus::Running, 'started_at' => now(),
                'runner_metadata' => ['token' => (string) Str::uuid(), 'image' => config('grading.image')]]);

            $submission->update(['status' => GradingStatus::Running]);

            return $run;
        });

        if ($run === null) {
            return;
        }

        $submission = Submission::query()->findOrFail($this->submissionId);
        $outcome = $runner->run($submission->repository_url, $run->runner_metadata['token']);
        $this->finish($run->id, $outcome);
    }

    private function finish(int $runId, GradingOutcome $outcome, bool $allowQueued = false): void
    {
        DB::transaction(function () use ($runId, $outcome, $allowQueued): void {
            $submission = Submission::query()->whereKey($this->submissionId)->lockForUpdate()->firstOrFail();
            $run = $submission->gradingRuns()->whereKey($runId)->firstOrFail();
            $allowed = $allowQueued ? [GradingStatus::Queued, GradingStatus::Running] : [GradingStatus::Running];
            if (! in_array($submission->status, $allowed, true) || $run->status !== $submission->status || $submission->latestGradingRun->id !== $runId) {
                return;
            }
            $run->update(['status' => $outcome->status, 'checks' => $outcome->checks,
                'stdout' => $outcome->stdout, 'stderr' => $outcome->stderr,
                'exit_code' => $outcome->exitCode, 'error_code' => $outcome->errorCode, 'finished_at' => now()]);
            $submission->update(['status' => $outcome->status, 'commit_sha' => $outcome->commitSha ?? $submission->commit_sha]);

            if ($outcome->status === GradingStatus::SystemError && $outcome->retryable
                && $run->run_number < (int) config('grading.max_runs')) {
                $submission->gradingRuns()->create(['run_number' => $run->run_number + 1, 'status' => GradingStatus::Queued]);
                $submission->update(['status' => GradingStatus::Queued]);
                Bus::dispatch((new self($submission->id, $run->run_number + 1))->delay(10));
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        $submission = Submission::query()->find($this->submissionId);
        $run = $submission?->gradingRuns()->where('run_number', $this->runNumber)->first();
        if ($run !== null && in_array($run->status, [GradingStatus::Queued, GradingStatus::Running], true) && $submission->latestGradingRun?->id === $run->id) {
            $token = $run->runner_metadata['token'] ?? null;
            if (config('grading.enabled') && is_string($token)) {
                app(DockerGradingRunner::class)->cleanup($token);
            }
            $this->finish($run->id, new GradingOutcome(GradingStatus::SystemError, errorCode: 'worker_failed', retryable: true), allowQueued: true);
        }
    }
}
