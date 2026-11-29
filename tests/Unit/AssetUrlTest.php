<?php
namespace Board\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Stylesheets/scripts get a version in their URL so caches can't serve a stale copy. */
final class AssetUrlTest extends TestCase
{
    public function testAddsModificationTimeAsVersion(): void
    {
        $mtime = filemtime(__DIR__ . '/../../assets/css/style.css');
        $this->assertSame("assets/css/style.css?v=$mtime", assetUrl('assets/css/style.css'));
    }

    public function testMissingFileGetsNoVersion(): void
    {
        $this->assertSame('assets/css/nope.css', assetUrl('assets/css/nope.css'));
    }

    public function testNoPageLinksAnUnversionedAsset(): void
    {
        $root = __DIR__ . '/../..';
        foreach (array_merge(glob("$root/*.php"), glob("$root/includes/*.php")) as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/(href|src)="assets\/(css|js)\//',
                file_get_contents($file),
                basename($file) . ' links an asset without assetUrl() - caches would serve the old copy after a change'
            );
        }
    }
}
