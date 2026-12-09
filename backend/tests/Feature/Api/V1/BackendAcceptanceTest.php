<?php

namespace Tests\Feature\Api\V1;

use App\Enums\GradingStatus;
use App\Models\Submission;
use App\Models\User;
use App\Services\Grading\DockerGradingRunner;
use App\Services\Grading\GradingOutcome;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackendAcceptanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_complete_teacher_to_student_workflow_with_real_database_queue(): void
    {
        $teacher = User::factory()->teacher()->create();
        $teacherToken = $teacher->createToken('Teacher acceptance')->plainTextToken;
        $student = $this->postJson('/api/v1/auth/register', [
            'name' => 'Acceptance Student', 'email' => 'acceptance@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'teacher',
        ])->assertCreated()->assertJsonPath('data.role', 'student')->json('data');
        $studentToken = $this->postJson('/api/v1/auth/tokens', [
            'email' => 'acceptance@example.com', 'password' => 'password123', 'device_name' => 'Android acceptance',
        ])->assertCreated()->json('data.token');
        $this->withToken($teacherToken);
        $course = $this->postJson('/api/v1/courses', ['title' => 'Acceptance Go'])->assertCreated()->json('data');
        $url = '/api/v1/courses/'.$course['id'];
        $this->postJson($url.'/enrollments', ['email' => $student['email']])->assertCreated();
        $assignment = $this->postJson($url.'/assignments', [
            'title' => 'Go API', 'max_score' => '100.00', 'opens_at' => null, 'due_at' => null,
        ])->assertCreated()->json('data');
        $submissionUrl = $url.'/assignments/'.$assignment['id'].'/submissions';
        $this->app['auth']->forgetGuards();
        $this->withToken($studentToken);
        $submission = $this->postJson($submissionUrl, ['repository_url' => 'https://github.com/owner/repo'],
            ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.status', 'queued')->json('data');
        $runner = $this->mock(DockerGradingRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(new GradingOutcome(GradingStatus::Passed,
            checks: [['name' => 'go build ./...', 'status' => 'passed']], exitCode: 0, commitSha: str_repeat('a', 40)));

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'grading', '--once' => true, '--sleep' => 0])->assertSuccessful();

        $this->assertDatabaseCount('jobs', 0);
        $this->getJson($submissionUrl.'/'.$submission['id'])->assertOk()->assertJsonPath('data.status', 'passed')
            ->assertJsonPath('data.grade', null)->assertJsonMissingPath('data.grading_result.runner_metadata');
        $this->app['auth']->forgetGuards();
        $this->withToken($teacherToken);
        $gradeUrl = $url.'/grade-items/'.$assignment['grade_item_id'].'/grades';
        $grade = $this->postJson($gradeUrl, ['student_id' => $student['id'], 'submission_id' => $submission['id'],
            'score' => '85.50', 'feedback' => 'Reviewed'])->assertCreated()->json('data');
        $this->getJson($url.'/gradebook')->assertOk()->assertJsonPath('data.0.progress.earned_score', '85.50');
        $this->patchJson($gradeUrl.'/'.$grade['id'], ['score' => '90.00'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($studentToken);
        $this->getJson($url.'/progress')->assertOk()->assertJsonPath('data.progress.semester_percent', 90)
            ->assertJsonPath('data.items.0.grade.feedback', 'Reviewed');
        $this->deleteJson('/api/v1/auth/tokens/current')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->getJson($url.'/progress')->assertUnauthorized();
        $this->assertSame(GradingStatus::Passed, Submission::findOrFail($submission['id'])->status);
        $this->assertDatabaseHas('grades', ['id' => $grade['id'], 'score' => '90.00', 'grader_id' => $teacher->id]);
    }
}
