<?php

use App\Enums\GradingStatus;
use App\Jobs\GradeSubmission;
use App\Services\Grading\DockerGradingRunner;
use App\Services\Grading\GradingOutcome;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET application_name = '.DB::getPdo()->quote(getenv('CONCURRENCY_NAME')));
file_put_contents(getenv('CONCURRENCY_READY'), 'ready');
$action = json_decode(getenv('CONCURRENCY_ACTION'), true, flags: JSON_THROW_ON_ERROR);
if ($action['kind'] === 'job') {
    $runner = new class extends DockerGradingRunner
    {
        public function run(string $repositoryUrl, string $token): GradingOutcome
        {
            file_put_contents(getenv('CONCURRENCY_RUNS'), "run\n", FILE_APPEND | LOCK_EX);
            usleep(150000);

            return new GradingOutcome(GradingStatus::Passed);
        }
    };
    (new GradeSubmission($action['submission_id']))->handle($runner);
    echo json_encode(['status' => 200]);
} else {
    $request = Request::create($action['path'], $action['method'], server: [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$action['token'], 'HTTP_IDEMPOTENCY_KEY' => $action['key'] ?? '',
    ], content: json_encode($action['body'] ?? []));
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)]);
    $kernel->terminate($request, $response);
}
