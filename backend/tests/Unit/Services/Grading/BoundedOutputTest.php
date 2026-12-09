<?php

namespace Tests\Unit\Services\Grading;

use App\Exceptions\GradingFailure;
use App\Services\Grading\BoundedOutput;
use PHPUnit\Framework\TestCase;

class BoundedOutputTest extends TestCase
{
    /**
     * A basic unit test example.
     */
    public function test_each_stream_is_bounded_and_prefix_is_retained(): void
    {
        $output = new BoundedOutput(4);
        $output->append('out', 'abcd');
        $output->append('err', '1234');

        try {
            $output->append('out', 'extra');
            $this->fail('Expected the output limit to stop processing.');
        } catch (GradingFailure $failure) {
            $this->assertSame('output_limit_exceeded', $failure->errorCode);
        }

        $this->assertSame('abcd', $output->stdout());
        $this->assertSame('1234', $output->stderr());
    }

    public function test_invalid_utf8_is_repaired_without_exceeding_database_byte_limit(): void
    {
        $output = new BoundedOutput(4);
        $output->append('out', "\xffabc");

        $this->assertTrue(mb_check_encoding($output->stdout(), 'UTF-8'));
        $this->assertLessThanOrEqual(4, strlen($output->stdout()));
    }

    public function test_nul_bytes_are_replaced_without_exceeding_postgresql_text_limits(): void
    {
        $output = new BoundedOutput(4);
        $output->append('out', "a\0bc");

        $this->assertSame("a\u{FFFD}", $output->stdout());
        $this->assertSame(4, strlen($output->stdout()));
    }

    public function test_buffered_callbacks_after_overflow_are_discarded_without_throwing_during_shutdown(): void
    {
        $output = new BoundedOutput(4);
        try {
            $output->append('out', 'abcdef');
            $this->fail('Expected the initial output overflow to stop execution.');
        } catch (GradingFailure $failure) {
            $this->assertSame('output_limit_exceeded', $failure->errorCode);
        }

        $output->append('out', 'buffered output during process shutdown');
        $output->append('err', 'buffered errors during process shutdown');

        $this->assertSame('abcd', $output->stdout());
        $this->assertSame('', $output->stderr());
    }
}
