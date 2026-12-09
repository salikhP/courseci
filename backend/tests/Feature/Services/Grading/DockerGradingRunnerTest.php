<?php

namespace Tests\Feature\Services\Grading;

use App\Enums\GradingStatus;
use App\Exceptions\GradingFailure;
use App\Services\Grading\DockerGradingRunner;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DockerGradingRunnerTest extends TestCase
{
    public function test_checks_run_in_fixed_order_inside_hardened_container_and_cleanup_runs(): void
    {
        config(['grading.enabled' => true]);
        Process::fake();

        $result = $this->runner()->run('https://github.com/owner/repo', 'controlled-run');

        $this->assertSame(GradingStatus::Passed, $result->status);
        $this->assertSame(['go build ./...', 'go vet ./...', 'go test ./...'], array_column($result->checks, 'name'));
        Process::assertRan(function (PendingProcess $process): bool {
            $args = $process->command;

            return is_array($args) && ($args[1] ?? null) === 'create'
                && in_array('--read-only', $args, true) && in_array('--cap-drop=ALL', $args, true)
                && in_array('--security-opt=no-new-privileges', $args, true)
                && in_array('--memory=512m', $args, true) && in_array('--cpus=1', $args, true)
                && in_array('--pids-limit=128', $args, true) && in_array('65532:65532', $args, true)
                && $args[array_search('--network', $args, true) + 1] === 'none'
                && ! in_array('--privileged', $args, true)
                && ! str_contains(implode(' ', $args), 'docker.sock');
        });
        Process::assertRan(fn (PendingProcess $p): bool => $p->command === ['docker', 'volume', 'rm', '--force', 'courseci-grading-controlled-run']);
    }

    public function test_first_failed_check_stops_pipeline_and_is_not_an_infrastructure_error(): void
    {
        config(['grading.enabled' => true]);
        Process::fake(function (PendingProcess $process) {
            return in_array('build', (array) $process->command, true)
                ? Process::result(errorOutput: 'compile failure', exitCode: 1)
                : Process::result();
        });

        $result = $this->runner()->run('https://github.com/owner/repo', 'compile-run');

        $this->assertSame(GradingStatus::Failed, $result->status);
        $this->assertSame('check_failed', $result->errorCode);
        $this->assertFalse($result->retryable);
        $this->assertCount(1, $result->checks);
        Process::assertDidntRun(fn (PendingProcess $p): bool => in_array('test', (array) $p->command, true));
        Process::assertRan(fn (PendingProcess $p): bool => $p->command === ['docker', 'rm', '--force', 'courseci-grading-compile-run-check']);
    }

    public function test_docker_failure_is_retryable_and_cleanup_is_still_attempted(): void
    {
        config(['grading.enabled' => true]);
        Process::fake(fn (PendingProcess $p) => in_array('create', (array) $p->command, true)
            ? Process::result(errorOutput: 'daemon unavailable', exitCode: 125) : Process::result());

        $result = $this->runner()->run('https://github.com/owner/repo', 'infra-run');

        $this->assertSame(GradingStatus::SystemError, $result->status);
        $this->assertSame('docker_unavailable', $result->errorCode);
        $this->assertTrue($result->retryable);
        Process::assertRan(fn (PendingProcess $p): bool => $p->command === ['docker', 'volume', 'rm', '--force', 'courseci-grading-infra-run']);
    }

    public function test_unsafe_repository_is_rejected_before_any_docker_commands(): void
    {
        config(['grading.enabled' => true]);
        Process::fake();

        $result = $this->runner()->run('file:///etc/passwd', 'invalid-run');

        $this->assertSame('invalid_runner_input', $result->errorCode);
        Process::assertNothingRan();
    }

    public function test_docker_diagnostics_are_not_exposed_as_student_output(): void
    {
        config(['grading.enabled' => true]);
        Process::fake(fn (PendingProcess $p) => in_array('exec', (array) $p->command, true)
            ? Process::result(errorOutput: 'Error response from daemon: private host path /var/lib/docker', exitCode: 1)
            : Process::result());

        $result = $this->runner()->run('https://github.com/owner/repo', 'docker-error');

        $this->assertSame(GradingStatus::SystemError, $result->status);
        $this->assertSame('docker_execution_error', $result->errorCode);
        $this->assertSame('', $result->stdout);
        $this->assertSame('', $result->stderr);
    }

    public function test_unavailable_repository_is_not_a_student_code_failure_and_is_not_retried(): void
    {
        config(['grading.enabled' => true]);
        Process::fake(fn (PendingProcess $p) => in_array('/usr/local/bin/courseci-clone', (array) $p->command, true)
            ? Process::result(errorOutput: 'Repository not found', exitCode: 128) : Process::result());
        $runner = new class extends DockerGradingRunner
        {
            protected function hostAddress(string $host): string
            {
                return '1.1.1.1';
            }
        };

        $result = $runner->run('https://github.com/owner/repo', 'missing-repo');

        $this->assertSame(GradingStatus::SystemError, $result->status);
        $this->assertSame('repository_unavailable', $result->errorCode);
        $this->assertFalse($result->retryable);
        $this->assertSame([], $result->checks);
        Process::assertRan(fn (PendingProcess $p): bool => in_array('github.com:1.1.1.1', (array) $p->command, true));
    }

    public function test_sweep_removes_only_expired_runner_volumes(): void
    {
        Process::fake(function (PendingProcess $p) {
            $args = (array) $p->command;
            if (in_array('ls', $args, true)) {
                return Process::result(output: "courseci-grading-old\ncourseci-grading-active\nunrelated-volume\n");
            }
            if (in_array('inspect', $args, true)) {
                $token = in_array('courseci-grading-old', $args, true) ? 'old' : 'active';

                return Process::result(output: json_encode(['courseci.run' => $token,
                    'courseci.created-at' => $token === 'old' ? time() - 200 : time()]));
            }

            return Process::result();
        });

        $this->assertTrue((new DockerGradingRunner)->sweepExpiredResources());

        Process::assertRan(fn (PendingProcess $p): bool => $p->command === ['docker', 'volume', 'rm', '--force', 'courseci-grading-old']);
        Process::assertDidntRun(fn (PendingProcess $p): bool => $p->command === ['docker', 'volume', 'rm', '--force', 'courseci-grading-active']);
    }

    #[DataProvider('dnsAddresses')]
    public function test_repository_dns_pins_only_a_globally_routable_ipv4_address(array $addresses, ?string $expected): void
    {
        $runner = new class($addresses) extends DockerGradingRunner
        {
            public function __construct(private array $addresses) {}

            protected function resolveAddresses(string $host): array
            {
                return $this->addresses;
            }

            public function address(): string
            {
                return $this->hostAddress('github.com');
            }
        };
        if ($expected === null) {
            $this->expectException(GradingFailure::class);
            $this->expectExceptionMessage('repository_dns_error');
        }

        $address = $runner->address();

        $this->assertSame($expected, $address);
    }

    /** @return array<string, array{list<string>, string|null}> */
    public static function dnsAddresses(): array
    {
        return [
            'public address' => [['8.8.8.8'], '8.8.8.8'],
            'shared carrier NAT' => [['100.64.0.1'], null],
            'private address' => [['10.0.0.1'], null],
            'loopback' => [['127.0.0.1'], null],
            'link local' => [['169.254.169.254'], null],
            'documentation address' => [['192.0.2.1'], null],
            'IPv6 loopback' => [['::1'], null],
            'mixed addresses' => [['10.0.0.1', '8.8.8.8'], '8.8.8.8'],
            'failed lookup' => [[], null],
        ];
    }

    private function runner(): DockerGradingRunner
    {
        return new class extends DockerGradingRunner
        {
            protected function checkout(string $repositoryUrl, string $token, float $deadline): string
            {
                return str_repeat('a', 40);
            }
        };
    }
}
