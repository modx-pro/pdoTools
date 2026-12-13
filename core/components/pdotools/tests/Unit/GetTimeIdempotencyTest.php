<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class GetTimeIdempotencyTest extends TestCase
{
    public function testGetTimeStringIsIdempotent()
    {
        $tools = $this->makePdoTools();
        $tools->addTime('first');
        $tools->addTime('second');

        $first = $tools->getTime();
        $second = $tools->getTime();

        $this->assertSame(1, substr_count($first, '<b>Total time</b>'));
        $this->assertSame(1, substr_count($second, '<b>Total time</b>'));
        $this->assertSame(1, substr_count($second, '<b>Memory usage</b>'));
        $this->assertStringContainsString('first', $second);
    }

    public function testGetTimeArrayDoesNotMutateTimings()
    {
        $tools = $this->makePdoTools();
        $tools->addTime('only');

        $first = $tools->getTime(false);
        $second = $tools->getTime(false);

        $this->assertIsArray($first);
        $this->assertSame(count($first), count($second));
        $this->assertSame('<b>Total time</b>', $first[count($first) - 2]['message']);
        $this->assertSame('<b>Total time</b>', $second[count($second) - 2]['message']);

        // Real growth between reads is still appended after the summary
        // of the previous read is gone (summary lives only in copies).
        $tools->addTime('later');
        $third = $tools->getTime(false);
        $this->assertSame(count($first) + 1, count($third));
        $messages = array_column($third, 'message');
        $this->assertSame('later', $messages[count($messages) - 3]);
    }
}
