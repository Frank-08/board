<?php
namespace Board\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ResolutionHelpersTest extends TestCase
{
    public function testCategoryNormalisation(): void
    {
        $this->assertNull(normaliseResolutionCategory(null));
        $this->assertNull(normaliseResolutionCategory('   '));
        $this->assertSame('Property', normaliseResolutionCategory('  Property '));
        $this->assertSame(100, mb_strlen(normaliseResolutionCategory(str_repeat('é', 150))));
    }

    public function testRegisterFiltersDropUnknownKeysAndBadDates(): void
    {
        $f = readResolutionRegisterFilters([
            'meeting_type_id' => '3', 'from' => '2026-01-01', 'to' => '1 Jan', 'q' => ' x ', 'evil' => 'drop',
        ]);
        $this->assertSame(3, $f['meeting_type_id']);
        $this->assertSame('2026-01-01', $f['from']);
        $this->assertSame('', $f['to']);
        $this->assertSame('x', $f['q']);
        $this->assertArrayNotHasKey('evil', $f);
    }
}
