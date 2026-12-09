<?php

return [
    'enabled' => (bool) env('GRADING_ENABLED', false),
    'image' => env('GRADING_IMAGE', 'courseci-go-runner:1.27.4'),
    'docker' => env('GRADING_DOCKER_BINARY', 'docker'),
    'clone_seconds' => 30,
    'total_seconds' => 120,
    'source_bytes' => 50 * 1024 * 1024,
    'output_bytes' => 65535,
    'stale_seconds' => 180,
    'max_runs' => 2,
];
