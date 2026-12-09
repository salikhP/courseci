<?php

namespace Tests\Feature\Console;

use App\Enums\GradingStatus;
use App\Jobs\GradeSubmission;
use App\Models\GradingRun;
use App\Models\Submission;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RecoverStaleGradingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_abandoned_run_is_closed_and_only_one_retry_is_queued(): void
    {
        config(['grading.enabled' => true]);
        $submission = Submission::factory()->create(['status' => GradingStatus::Running]);
        $run = GradingRun::factory()->for($submission)->create(['status' => GradingStatus::Running,
            'started_at' => now()->subMinutes(5), 'runner_metadata' => ['token' => 'stale-run']]);
        Process::fake();
        Queue::fake([GradeSubmission::class]);

        $this->artisan('grading:recover')->assertSuccessful();
        $this->artisan('grading:recover')->assertSuccessful();

        $this->assertSame(GradingStatus::Queued, $submission->fresh()->status);
        $this->assertSame('grading_abandoned', $run->fresh()->error_code);
        $this->assertDatabaseHas('grading_runs', ['submission_id' => $submission->id, 'run_number' => 2, 'status' => 'queued']);
        Queue::assertPushed(GradeSubmission::class, 1);
    }

    public function test_recent_run_is_not_recovered_and_last_abandoned_run_is_terminal(): void
    {
        config(['grading.enabled' => true]);
        $recent = Submission::factory()->create(['status' => GradingStatus::Running]);
        GradingRun::factory()->for($recent)->create(['status' => GradingStatus::Running, 'started_at' => now()]);
        $exhausted = Submission::factory()->create(['status' => GradingStatus::Running]);
        GradingRun::factory()->for($exhausted)->create(['run_number' => 2, 'status' => GradingStatus::Running, 'started_at' => now()->subMinutes(5)]);
        Process::fake();
        Queue::fake([GradeSubmission::class]);

        $this->artisan('grading:recover')->assertSuccessful();

        $this->assertSame(GradingStatus::Running, $recent->fresh()->status);
        $this->assertSame(GradingStatus::SystemError, $exhausted->fresh()->status);
        Queue::assertNothingPushed();
    }
}
