<?php
namespace Board\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every page and API endpoint, hit the way a stranger and a signed-in user
 * would. Catches fatal errors, missing includes, typo'd filenames and
 * endpoints that forget requireAuth() - the things that have broken the
 * live site before.
 */
final class SmokeTest extends IntegrationTestCase
{
    /** Endpoints that are reachable without signing in, on purpose. */
    private const PUBLIC_API = ['index.php', 'password_reset.php'];
    /** Pages that are reachable without signing in, on purpose. */
    /** Redirect to SharePoint / plain-text errors rather than JSON. */
    private const NON_JSON_API = ['download.php', 'view_pdf.php'];
    private const PUBLIC_PAGES = ['login.php', 'forgot_password.php', 'reset_password.php', 'logout.php', 'verify_2fa.php'];

    public static function apiEndpoints(): array
    {
        $out = [];
        foreach (glob(__DIR__ . '/../../api/*.php') as $file) {
            $name = basename($file);
            if (!in_array($name, self::PUBLIC_API, true)) {
                $out[$name] = [$name];
            }
        }
        return $out;
    }

    public static function pages(): array
    {
        $out = [];
        foreach (glob(__DIR__ . '/../../*.php') as $file) {
            $name = basename($file);
            if (!in_array($name, self::PUBLIC_PAGES, true)) {
                $out[$name] = [$name];
            }
        }
        return $out;
    }

    #[DataProvider('apiEndpoints')]
    public function testApiRequiresAuth(string $endpoint): void
    {
        $res = $this->request('GET', "api/$endpoint");
        $this->assertSame(401, $res['status'], "api/$endpoint answered a stranger: " . substr($res['body'], 0, 300));
        $this->assertSame('AUTH_REQUIRED', $res['json']['code'] ?? null);
    }

    #[DataProvider('apiEndpoints')]
    public function testApiGetDoesNotCrashForAdmin(string $endpoint): void
    {
        $res = $this->api('Admin', 'GET', "api/$endpoint");
        $this->assertLessThan(500, $res['status'], "api/$endpoint: " . substr($res['body'], 0, 500));
        if (!in_array($endpoint, self::NON_JSON_API, true)) {
            $this->assertNotNull($res['json'], "api/$endpoint did not return JSON: " . substr($res['body'], 0, 300));
        }
        $this->assertNoPhpErrors($res['body'], "api/$endpoint");
    }

    #[DataProvider('pages')]
    public function testPagesRedirectStrangersToLogin(string $page): void
    {
        $res = $this->request('GET', $page);
        $this->assertSame(302, $res['status'], "$page did not redirect a stranger");
        $this->assertStringContainsString('login.php', $res['headers']['location'] ?? '');
    }

    #[DataProvider('pages')]
    public function testPagesRenderForSignedInAdmin(string $page): void
    {
        static $jar = null;
        $jar ??= $this->loginAs(TestServer::username('Admin'));
        $res = $this->request('GET', $page, ['cookies' => $jar]);
        $this->assertSame(200, $res['status'], "$page: " . substr(strip_tags($res['body']), 0, 500));
        $this->assertNoPhpErrors($res['body'], $page);
        $this->assertStringContainsString('</html>', $res['body'], "$page output stopped early");
    }

    public function testPublicPagesRender(): void
    {
        foreach (['login.php', 'forgot_password.php'] as $page) {
            $res = $this->request('GET', $page);
            $this->assertSame(200, $res['status'], $page);
            $this->assertNoPhpErrors($res['body'], $page);
        }
    }

    public function testApiDirectoryIsNotBrowsable(): void
    {
        $this->assertSame(403, $this->request('GET', 'api/index.php')['status']);
    }

    public function testProductionLooksLikeProduction(): void
    {
        $res = $this->request('GET', 'login.php');
        $this->assertStringContainsString('<body class="env-production">', $res['body']);
        $this->assertStringNotContainsString('env-banner', $res['body']);
        $this->assertStringContainsString('<title>Login - Together in Council</title>', $res['body']);
        $this->assertMatchesRegularExpression('/href="assets\/css\/style\.css\?v=\d+"/', $res['body']);
    }
}
