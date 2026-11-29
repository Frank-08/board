<?php
namespace Board\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Staging/dev must never be mistaken for the live site - and production must look unchanged. */
final class EnvironmentTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('BOARD_APP_ENV');
    }

    public function testProductionIsTheDefaultAndShowsNothingExtra(): void
    {
        putenv('BOARD_APP_ENV');
        $this->assertSame('production', appEnvironment());
        $this->assertSame('env-production', envBodyClass());
        $this->assertSame('', envTitlePrefix());
        $this->assertSame('', envBanner());
    }

    public function testStaging(): void
    {
        putenv('BOARD_APP_ENV=staging');
        $this->assertSame('env-staging', envBodyClass());
        $this->assertSame('[STAGING] ', envTitlePrefix());
        $this->assertStringContainsString('STAGING', envBanner());
        $this->assertStringContainsString('not the live site', envBanner());
    }

    public function testDevelopment(): void
    {
        putenv('BOARD_APP_ENV=development');
        $this->assertSame('env-development', envBodyClass());
        $this->assertStringContainsString('LOCAL DEVELOPMENT', envBanner());
    }

    public function testUnknownValueFallsBackToProduction(): void
    {
        putenv('BOARD_APP_ENV=" onload="alert(1)');
        $this->assertSame('production', appEnvironment());
        $this->assertSame('env-production', envBodyClass());
    }
}
