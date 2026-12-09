<?php

namespace Tests\Feature\Grading;

use App\Enums\GradingStatus;
use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Submission;
use App\Models\User;
use App\Services\Grading\DockerGradingRunner;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('grading-integration')]
class DockerGradingIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('GRADING_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set GRADING_INTEGRATION=1 in the trusted Docker worker.');
        }
        config(['grading.enabled' => true]);
    }

    #[DataProvider('fixtures')]
    public function test_controlled_go_fixture_is_graded_and_resources_are_removed(string $fixture, GradingStatus $expected, ?string $error): void
    {
        if ($fixture === 'timeout') {
            config(['grading.total_seconds' => 40]);
        }
        $runner = new FixtureGradingRunner(base_path('tests/Fixtures/go/'.$fixture));
        $token = (string) Str::uuid();

        $outcome = $runner->run('https://github.com/owner/repo', $token);

        $this->assertSame($expected, $outcome->status, json_encode($outcome));
        $this->assertSame($error, $outcome->errorCode);
        if (in_array($fixture, ['test-fail', 'timeout', 'output-limit'], true)) {
            $this->assertSame('go test ./...', $outcome->checks[array_key_last($outcome->checks)]['name']);
        }
        $this->assertLessThanOrEqual(65535, strlen($outcome->stdout));
        $this->assertLessThanOrEqual(65535, strlen($outcome->stderr));
        $this->assertFalse(Process::run(['docker', 'volume', 'inspect', 'courseci-grading-'.$token])->successful());
        $this->assertFalse(Process::run(['docker', 'inspect', 'courseci-grading-'.$token.'-check'])->successful());
    }

    /** @return array<string, array{string, GradingStatus, ?string}> */
    public static function fixtures(): array
    {
        return [
            'pass and isolation checks' => ['pass', GradingStatus::Passed, null],
            'HTTP imports with a cold build cache' => ['http-pass', GradingStatus::Passed, null],
            'compile failure' => ['compile-fail', GradingStatus::Failed, 'check_failed'],
            'test failure' => ['test-fail', GradingStatus::Failed, 'check_failed'],
            'timeout' => ['timeout', GradingStatus::TimedOut, 'execution_timeout'],
            'oversized output' => ['output-limit', GradingStatus::Failed, 'output_limit_exceeded'],
        ];
    }

    public function test_serialized_database_job_completes_end_to_end_without_assigning_a_grade(): void
    {
        $assignment = Assignment::factory()->create(['opens_at' => null, 'due_at' => null]);
        $student = User::factory()->student()->create();
        Enrollment::factory()->for($assignment->gradeItem->course)->for($student, 'student')->create();
        $this->app->instance(DockerGradingRunner::class, new FixtureGradingRunner(base_path('tests/Fixtures/go/pass')));
        $url = "/api/v1/courses/{$assignment->gradeItem->course_id}/assignments/{$assignment->id}/submissions";
        $response = $this->actingAs($student)->postJson($url, ['repository_url' => 'https://github.com/owner/repo'],
            ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $submission = Submission::query()->findOrFail($response->json('data.id'));

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'grading', '--once' => true,
            '--tries' => 1, '--timeout' => 150, '--sleep' => 0])->assertSuccessful();

        $this->assertSame(GradingStatus::Passed, $submission->fresh()->status);
        $this->assertSame(GradingStatus::Passed, $submission->latestGradingRun->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('grades', 0);
        $this->getJson($url.'/'.$submission->id)->assertOk()->assertJsonPath('data.status', 'passed')
            ->assertJsonCount(3, 'data.grading_result.checks')->assertJsonPath('data.grade', null);
    }

    public function test_real_https_clone_is_size_limited_before_code_execution(): void
    {
        if (getenv('GRADING_NETWORK_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set GRADING_NETWORK_INTEGRATION=1 for the public GitHub clone check.');
        }
        config(['grading.source_bytes' => 1]);
        $token = (string) Str::uuid();

        $outcome = (new DockerGradingRunner)->run('https://github.com/golang/example', $token);

        $this->assertSame(GradingStatus::Failed, $outcome->status, json_encode($outcome));
        $this->assertSame('source_size_limit', $outcome->errorCode);
        $this->assertSame([], $outcome->checks);
        $this->assertFalse(Process::run(['docker', 'volume', 'inspect', 'courseci-grading-'.$token])->successful());
    }
}

class FixtureGradingRunner extends DockerGradingRunner
{
    public function __construct(private readonly string $fixture) {}

    protected function checkout(string $repositoryUrl, string $token, float $deadline): string
    {
        $archive = Process::path($this->fixture)->run(['tar', '-cf', '-', '.']);
        if ($archive->failed()) {
            throw new \RuntimeException('Fixture archive could not be created.');
        }
        $result = $this->command(['run', '--rm', '--interactive',
            ...$this->containerArguments($token, 'clone', 'none'), '--workdir', '/workspace',
            (string) config('grading.image'), 'sh', '-c',
            'mkdir -p /workspace/source && tar --no-same-owner --no-same-permissions -xf - -C /workspace/source'],
            $this->remaining($deadline, 15), $archive->output());
        if ($result->failed()) {
            throw new \RuntimeException('Fixture upload failed: '.$result->errorOutput());
        }

        return str_repeat('a', 40);
    }
}
