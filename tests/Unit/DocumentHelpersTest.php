<?php
namespace Board\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentHelpersTest extends TestCase
{
    public static function acceptedUrls(): array
    {
        return [
            'plain' => ['https://contoso.sharepoint.com/sites/x/doc.docx', 'https://contoso.sharepoint.com/sites/x/doc.docx'],
            'upper-case host' => ['https://Contoso.SharePoint.com/a', 'https://contoso.sharepoint.com/a'],
            'port 443' => ['https://contoso.sharepoint.com:443/a', 'https://contoso.sharepoint.com/a'],
            'query + fragment' => ['https://contoso-my.sharepoint.com/a?b=1#c', 'https://contoso-my.sharepoint.com/a?b=1#c'],
            'no path' => ['https://contoso.sharepoint.com', 'https://contoso.sharepoint.com/'],
            'trimmed' => ["  https://contoso.sharepoint.com/a  ", 'https://contoso.sharepoint.com/a'],
        ];
    }

    #[DataProvider('acceptedUrls')]
    public function testAcceptsSharePointUrls(string $in, string $expected): void
    {
        $this->assertSame($expected, normaliseSharePointUrl($in));
    }

    public static function rejectedUrls(): array
    {
        return [
            'http' => ['http://contoso.sharepoint.com/a'],
            'other host' => ['https://evil.example.com/a'],
            'look-alike suffix' => ['https://contoso.sharepoint.com.evil.net/a'],
            'backslash trick' => ['https://evil.com\\@contoso.sharepoint.com/a'],
            'userinfo' => ['https://user@contoso.sharepoint.com/a'],
            'other port' => ['https://contoso.sharepoint.com:8443/a'],
            'whitespace inside' => ['https://contoso.sharepoint.com/a b'],
            'javascript' => ['javascript:alert(1)'],
            'quote' => ['https://contoso.sharepoint.com/a"onmouseover=x'],
            'empty' => [''],
            'too long' => ['https://contoso.sharepoint.com/' . str_repeat('a', 2100)],
        ];
    }

    #[DataProvider('rejectedUrls')]
    public function testRejectsBadUrls(string $in): void
    {
        $this->assertNull(normaliseSharePointUrl($in));
    }

    public function testRejectsNonStrings(): void
    {
        $this->assertNull(normaliseSharePointUrl(null));
        $this->assertNull(normaliseSharePointUrl(['https://contoso.sharepoint.com/']));
    }
}
