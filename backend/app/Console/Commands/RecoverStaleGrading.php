<?php

namespace App\Console\Commands;

use App\Enums\GradingStatus;
use App\Jobs\GradeSubmission;
use App\Models\Submission;
use App\Services\Grading\DockerGradingRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

#[Signature('grading:recover')]
#[Description('Recover abandoned grading runs and remove expired CourseCI runner resources')]
class RecoverStaleGrading extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DockerGradingRunner $runner): int
    {
        if (! config('grading.enabled')) {
            $this->error('Grading is disabled in this process. Run recovery in the trusted worker.');

            return self::FAILURE;
        }
        Submission::query()->where('status', GradingStatus::Running)->orderBy('id')->chunkById(100,
            function ($submissions) use ($runner): void {
                foreach ($submissions as $submission) {
                    DB::transaction(function () use ($submission, $runner): void {
                        $submission = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
                        $run = $submission->latestGradingRun;
                        if ($submission->status !== GradingStatus::Running || $run?->started_at === null
                            || $run->started_at->greaterThan(now()->subSeconds((int) config('grading.stale_seconds')))) {
                            return;
                        }
                        $token = $run->runner_metadata['token'] ?? null;
                        if (is_string($token)) {
                            $runner->cleanup($token);
                        }
                        $run->update(['status' => GradingStatus::SystemError, 'error_code' => 'grading_abandoned', 'finished_at' => now()]);
                        $submission->update(['status' => GradingStatus::SystemError]);
                        if ($run->run_number < (int) config('grading.max_runs')) {
                            $submission->gradingRuns()->create(['run_number' => $run->run_number + 1, 'status' => GradingStatus::Queued]);
                            $submission->update(['status' => GradingStatus::Queued]);
                            Bus::dispatch((new GradeSubmission($submission->id, $run->run_number + 1))->delay(10));
                        }
                    });
                }
            });

        if (! $runner->sweepExpiredResources()) {
            $this->error('Docker cleanup is unavailable; recovery will retry on the next scheduled run.');

            return self::FAILURE;
        }

        $this->info('Stale grading recovery completed.');

        return self::SUCCESS;
    }
}
