<?php

namespace App\Services\Grading;

use App\Enums\GradingStatus;
use App\Exceptions\GradingFailure;
use App\Rules\PublicRepositoryUrl;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use Throwable;

class DockerGradingRunner
{
    public function run(string $repositoryUrl, string $token): GradingOutcome
    {
        if (! config('grading.enabled')) {
            return new GradingOutcome(GradingStatus::SystemError, errorCode: 'runner_unavailable');
        }

        if (! preg_match('/\A[a-z0-9-]{1,100}\z/', $token)
            || Validator::make(['url' => $repositoryUrl], ['url' => [new PublicRepositoryUrl]])->fails()) {
            return new GradingOutcome(GradingStatus::SystemError, errorCode: 'invalid_runner_input');
        }

        $deadline = microtime(true) + (int) config('grading.total_seconds');
        $output = new BoundedOutput((int) config('grading.output_bytes'));
        $checks = [];
        $sha = null;
        $exitCode = null;
        $currentCheck = null;
        $volume = $this->name($token);

        try {
            $this->control(['volume', 'create', '--driver', 'local',
                '--opt', 'type=tmpfs', '--opt', 'device=tmpfs',
                '--opt', 'o=size=128m,uid=65532,gid=65532,mode=0700',
                ...$this->labels($token), $volume], $this->remaining($deadline, 10));
            $this->control(['create', '--rm', ...$this->containerArguments($token, 'check', 'none'),
                (string) config('grading.image'), 'sleep', (string) ($this->remaining($deadline) + 3)], $this->remaining($deadline, 10));
            $this->control(['start', $volume.'-check'], $this->remaining($deadline, 10));
            // Keep the tmpfs volume mounted until the entire attempt finishes.
            $sha = $this->checkout($repositoryUrl, $token, $deadline);

            foreach (['build', 'vet', 'test'] as $check) {
                $currentCheck = 'go '.$check.' ./...';
                $exitCode = null;
                $command = [$this->docker(), 'exec', '--workdir', '/workspace/source', $volume.'-check', 'go', $check, './...'];
                $streamed = false;
                try {
                    $result = Process::timeout($this->remaining($deadline))->run($command,
                        function (string $type, string $chunk) use ($output, &$streamed): void {
                            $streamed = true;
                            $output->append($type, $chunk);
                        });
                } catch (ProcessTimedOutException) {
                    throw new GradingFailure(GradingStatus::TimedOut, 'execution_timeout');
                }

                if (! $streamed) {
                    $output->append('out', $result->output());
                    $output->append('err', $result->errorOutput());
                }
                $exitCode = $result->exitCode();
                if ($result->failed()) {
                    if (preg_match('/\A(?:Error response from daemon:|OCI runtime exec failed|error during connect:|Cannot connect to the Docker daemon)/i', $result->errorOutput())) {
                        throw new GradingFailure(GradingStatus::SystemError, 'docker_execution_error', true);
                    }
                    $oom = $this->control(['inspect', '--format', '{{.State.OOMKilled}}', $volume.'-check'], 5)->output();
                    if (trim($oom) === 'true' || $exitCode === 137) {
                        throw new GradingFailure(GradingStatus::Failed, 'memory_limit_exceeded');
                    }
                    if (in_array($exitCode, [125, 126, 127], true)) {
                        throw new GradingFailure(GradingStatus::SystemError, 'docker_execution_error', true);
                    }
                    throw new GradingFailure(GradingStatus::Failed, 'check_failed');
                }
                $checks[] = ['name' => $currentCheck, 'status' => 'passed', 'exit_code' => $exitCode];
                $currentCheck = null;
            }
            $outcome = new GradingOutcome(GradingStatus::Passed);
        } catch (GradingFailure $failure) {
            if ($currentCheck !== null) {
                $checks[] = ['name' => $currentCheck, 'status' => $failure->status->value,
                    'exit_code' => $exitCode, 'error_code' => $failure->errorCode];
            }
            $outcome = $failure->status === GradingStatus::TimedOut && $currentCheck === null
                ? new GradingOutcome(GradingStatus::SystemError, errorCode: 'clone_timeout', retryable: true)
                : new GradingOutcome($failure->status, errorCode: $failure->errorCode, retryable: $failure->retryable);
        } catch (Throwable $exception) {
            report($exception);
            $outcome = new GradingOutcome(GradingStatus::SystemError, errorCode: 'runner_error', retryable: true);
        } finally {
            $cleaned = $this->cleanup($token);
        }

        $outcome->checks = $checks;
        $outcome->stdout = $output->stdout();
        $outcome->stderr = $output->stderr();
        $outcome->exitCode = $exitCode;
        $outcome->commitSha = $sha;
        if (! $cleaned) {
            $outcome->status = GradingStatus::SystemError;
            $outcome->errorCode = 'cleanup_failed';
            $outcome->retryable = true;
        }
        if ($outcome->status === GradingStatus::SystemError) {
            $outcome->stdout = '';
            $outcome->stderr = '';
        }

        return $outcome;
    }

    protected function checkout(string $repositoryUrl, string $token, float $deadline): string
    {
        $host = (string) parse_url($repositoryUrl, PHP_URL_HOST);
        $address = $this->hostAddress($host);
        $seconds = $this->remaining($deadline, (int) config('grading.clone_seconds'));
        try {
            $result = $this->command(['run', '--rm', ...$this->containerArguments($token, 'clone', 'bridge'),
                '--add-host', $host.':'.$address, '--workdir', '/workspace',
                (string) config('grading.image'), 'timeout', '--signal=KILL', (string) $seconds,
                '/usr/local/bin/courseci-clone', $repositoryUrl, (string) config('grading.source_bytes')], $seconds + 1);
        } catch (ProcessTimedOutException) {
            throw new GradingFailure(GradingStatus::SystemError, 'clone_timeout', true);
        }
        if ($result->failed()) {
            $code = match (true) {
                str_contains($result->errorOutput(), 'SOURCE_SIZE_LIMIT'), str_contains($result->errorOutput(), 'No space left') => 'source_size_limit',
                in_array($result->exitCode(), [124, 137], true) => 'clone_timeout',
                in_array($result->exitCode(), [125, 126, 127], true) => 'docker_unavailable',
                default => 'repository_unavailable',
            };
            throw new GradingFailure($code === 'source_size_limit' ? GradingStatus::Failed : GradingStatus::SystemError,
                $code, in_array($code, ['clone_timeout', 'docker_unavailable'], true));
        }
        $sha = trim($result->output());
        if (! preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $sha)) {
            throw new GradingFailure(GradingStatus::SystemError, 'invalid_checkout_result');
        }

        return $sha;
    }

    protected function hostAddress(string $host): string
    {
        $addresses = $this->resolveAddresses($host);
        $addresses = array_values(array_filter($addresses, fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false));
        if ($addresses === []) {
            throw new GradingFailure(GradingStatus::SystemError, 'repository_dns_error', true);
        }

        return $addresses[0];
    }

    /** @return list<string> */
    protected function resolveAddresses(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }

    /** @return list<string> */
    protected function containerArguments(string $token, string $kind, string $network): array
    {
        return ['--name', $this->name($token).'-'.$kind, ...$this->labels($token),
            '--network', $network, '--user', '65532:65532', '--read-only', '--cap-drop=ALL',
            '--security-opt=no-new-privileges', '--pids-limit=128', '--cpus=1',
            '--memory=512m', '--memory-swap=512m', '--log-driver=none', '--init', '--stop-timeout=1',
            '--ulimit=nofile=256:256', '--ulimit=core=0:0',
            '--tmpfs', '/tmp:rw,exec,nosuid,nodev,size=256m,mode=1777',
            '--tmpfs', '/cache:rw,nosuid,nodev,size=256m,uid=65532,gid=65532,mode=0700',
            '--mount', 'type=volume,src='.$this->name($token).',dst=/workspace',
            '--workdir', '/workspace'];
    }

    /** @return list<string> */
    private function labels(string $token): array
    {
        return ['--label', 'courseci.grading=true', '--label', 'courseci.run='.$token,
            '--label', 'courseci.created-at='.time()];
    }

    protected function name(string $token): string
    {
        return 'courseci-grading-'.$token;
    }

    protected function remaining(float $deadline, int $cap = 120): int
    {
        $seconds = (int) floor($deadline - microtime(true));
        if ($seconds < 1) {
            throw new GradingFailure(GradingStatus::TimedOut, 'execution_timeout');
        }

        return min($cap, $seconds);
    }

    protected function docker(): string
    {
        return (string) config('grading.docker');
    }

    /** @param list<string> $arguments */
    protected function command(array $arguments, int $seconds = 10, ?string $input = null): ProcessResult
    {
        $buffer = new BoundedOutput;

        return Process::timeout($seconds)->input($input)->run([$this->docker(), ...$arguments], $buffer->append(...));
    }

    /** @param list<string> $arguments */
    protected function control(array $arguments, int $seconds = 10): ProcessResult
    {
        try {
            $result = $this->command($arguments, $seconds);
        } catch (Throwable) {
            throw new GradingFailure(GradingStatus::SystemError, 'docker_unavailable', true);
        }
        if ($result->failed()) {
            throw new GradingFailure(GradingStatus::SystemError, 'docker_unavailable', true);
        }

        return $result;
    }

    public function cleanup(string $token): bool
    {
        if (! preg_match('/\A[a-z0-9-]{1,100}\z/', $token)) {
            return false;
        }
        $clean = true;
        foreach ([['rm', '--force', $this->name($token).'-clone'], ['rm', '--force', $this->name($token).'-check'],
            ['volume', 'rm', '--force', $this->name($token)]] as $arguments) {
            try {
                $result = $this->command($arguments, 5);
                if ($result->failed() && ! str_contains(strtolower($result->errorOutput()), 'no such')) {
                    $clean = false;
                }
            } catch (Throwable) {
                $clean = false;
            }
        }

        return $clean;
    }

    public function sweepExpiredResources(): bool
    {
        try {
            $volumes = $this->control(['volume', 'ls', '--filter', 'label=courseci.grading=true', '--format', '{{.Name}}']);
            foreach (array_slice(array_filter(explode("\n", trim($volumes->output()))), 0, 50) as $volume) {
                if (! preg_match('/\Acourseci-grading-([a-z0-9-]{1,100})\z/', $volume, $matches)) {
                    continue;
                }
                $labels = json_decode($this->control(['volume', 'inspect', '--format', '{{json .Labels}}', $volume])->output(), true);
                if (($labels['courseci.run'] ?? null) !== $matches[1]
                    || (int) ($labels['courseci.created-at'] ?? PHP_INT_MAX) > time() - (int) config('grading.stale_seconds')) {
                    continue;
                }
                if (! $this->cleanup($matches[1])) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
