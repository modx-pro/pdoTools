<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class FormatDateTest extends TestCase
{
    /**
     * @var int 2024-01-05 15:04:05 UTC (Friday)
     */
    protected $time = 1704467045;

    /**
     * @var string
     */
    protected $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    /**
     * @return \pdotools
     */
    protected function makeNoIntlTools()
    {
        return new FormatDateNoIntlStub();
    }

    public function testNumericFormat()
    {
        $tools = $this->makePdoTools();
        $this->assertSame('05.01.2024 15:04', $tools->formatDate('%d.%m.%Y %H:%M', $this->time));
    }

    public function testAmPmFormat()
    {
        $tools = $this->makePdoTools();
        $this->assertSame('03:04 PM', $tools->formatDate('%I:%M %p', $this->time));
    }

    public function testMonthNameFormat()
    {
        $tools = $this->makePdoTools();
        $output = $tools->formatDate('%B %e, %Y', $this->time);
        $this->assertStringContainsString('January', $output);
        $this->assertStringContainsString('5', $output);
        $this->assertStringContainsString('2024', $output);
    }

    public function testSpacePaddedDay()
    {
        $tools = $this->makePdoTools();
        // strftime %e pads single digits with a space: "Jan  5".
        $this->assertSame('Jan  5', $tools->formatDate('%b %e', $this->time));
        $this->assertSame(' 5', $tools->formatDate('%e', $this->time));
    }

    public function testWeekNumbers()
    {
        $tools = $this->makePdoTools();
        // 2024-01-05 (Fri): %U=00 (first Sunday is Jan 7), %W=01 (first Monday Jan 1).
        $this->assertSame('00', $tools->formatDate('%U', $this->time));
        $this->assertSame('01', $tools->formatDate('%W', $this->time));
        // 2023-01-01 (Sun): %U=01, %W=00.
        $this->assertSame('01', $tools->formatDate('%U', 1672531200));
        $this->assertSame('00', $tools->formatDate('%W', 1672531200));
    }

    public function testDateFormatWithoutPercentPassesThrough()
    {
        $tools = $this->makePdoTools();
        $this->assertSame('15:04', $tools->formatDate('H:i', $this->time));
    }

    public function testDoublePercentIsLiteral()
    {
        $tools = $this->makePdoTools();
        $this->assertSame('%', $tools->formatDate('%%', $this->time));
    }

    public function testDayOfYearAndUnixTimestamp()
    {
        $tools = $this->makePdoTools();
        $this->assertSame('005', $tools->formatDate('%j', $this->time));
        $this->assertSame((string)$this->time, $tools->formatDate('%s', $this->time));
    }

    public function testLiteralTextSurvivesFallback()
    {
        $tools = $this->makeNoIntlTools();
        $this->assertSame('2024 at 15H', $tools->formatDate('%Y at %HH', $this->time));
        $this->assertSame('%U', $tools->formatDate('%%U', $this->time));
    }

    public function testFallbackWithoutIntl()
    {
        $tools = $this->makeNoIntlTools();
        $this->assertSame('05.01.2024 15:04', $tools->formatDate('%d.%m.%Y %H:%M', $this->time));
        $this->assertSame('03:04 PM', $tools->formatDate('%I:%M %p', $this->time));
        $this->assertSame('005', $tools->formatDate('%j', $this->time));
        $this->assertSame('Jan  5', $tools->formatDate('%b %e', $this->time));
        $this->assertSame('00', $tools->formatDate('%U', $this->time));
    }

    public function testUnknownTokenIsLiteralInFallback()
    {
        $tools = $this->makeNoIntlTools();
        $this->assertSame('%Q', $tools->formatDate('%Q', $this->time));
    }

    public function testLiteralSegmentsAroundSpecialTokens()
    {
        // Segments without % next to a special token are literal text,
        // even when they look like date() tokens ("day", "year").
        $tools = $this->makePdoTools();
        $this->assertSame('day  5', $tools->formatDate('day %e', $this->time));
        $this->assertSame(' 5 year', $tools->formatDate('%e year', $this->time));
        $this->assertSame('00 01 005 literal text', $tools->formatDate('%U %W %j literal text', $this->time));
    }

    public function testWeekMondayInFallback()
    {
        $tools = $this->makeNoIntlTools();
        $this->assertSame('01', $tools->formatDate('%W', $this->time));
        $this->assertSame('00', $tools->formatDate('%W', 1672531200));
    }

    public function testInvalidCultureKeyFallsBackToDate()
    {
        if (!class_exists('IntlDateFormatter')) {
            $this->markTestSkipped('ext-intl is not available');
        }
        $tools = $this->makePdoTools();
        $previous = $tools->modx->getOption('cultureKey');
        if (property_exists('modX', 'options')) {
            \modX::$options['cultureKey'] = 'not a locale!!';
        } else {
            $tools->modx->setOption('cultureKey', 'not a locale!!');
        }
        try {
            $this->assertSame('05.01.2024', $tools->formatDate('%d.%m.%Y', $this->time));
        } finally {
            if (property_exists('modX', 'options')) {
                unset(\modX::$options['cultureKey']);
            } else {
                $tools->modx->setOption('cultureKey', $previous);
            }
        }
    }
}

class FormatDateNoIntlStub extends \pdotools
{
    public function __construct()
    {
    }

    protected function intlDateFormatterAvailable()
    {
        return false;
    }
}
