<?php

namespace App\Services\Grading;

use App\Enums\GradingStatus;
use App\Exceptions\GradingFailure;

class BoundedOutput
{
    private string $stdout = '';

    private string $stderr = '';

    private bool $overflowed = false;

    public function __construct(private readonly int $limit = 65535) {}

    public function append(string $type, string $chunk): void
    {
        if ($this->overflowed) {
            return;
        }

        $field = $type === 'out' ? 'stdout' : 'stderr';
        $remaining = max(0, $this->limit - strlen($this->{$field}));
        $this->{$field} .= substr($chunk, 0, $remaining);

        if (strlen($chunk) > $remaining) {
            // Symfony may drain buffered output again while stopping the process.
            $this->overflowed = true;
            throw new GradingFailure(GradingStatus::Failed, 'output_limit_exceeded');
        }
    }

    public function stdout(): string
    {
        return $this->clean($this->stdout);
    }

    public function stderr(): string
    {
        return $this->clean($this->stderr);
    }

    private function clean(string $value): string
    {
        return mb_strcut(str_replace("\0", "\u{FFFD}", mb_scrub($value, 'UTF-8')), 0, $this->limit, 'UTF-8');
    }
}
