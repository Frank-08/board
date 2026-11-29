<?php
namespace Board\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AgendaHelpersTest extends TestCase
{
    public function testLetterSuffixes(): void
    {
        $this->assertSame('a', numberToLetterSuffix(0));
        $this->assertSame('b', numberToLetterSuffix(1));
        $this->assertSame('z', numberToLetterSuffix(25));
        $this->assertSame('aa', numberToLetterSuffix(26));
        $this->assertSame('ab', numberToLetterSuffix(27));
        $this->assertSame('az', numberToLetterSuffix(51));
        $this->assertSame('ba', numberToLetterSuffix(52));
    }

    public function testItemNumberFormat(): void
    {
        $this->assertSame('26.11.01', formatAgendaItemNumber('', '26', '11', 1));
        $this->assertSame('SC.26.11.12', formatAgendaItemNumber('SC', '26', '11', 12));
    }
}
