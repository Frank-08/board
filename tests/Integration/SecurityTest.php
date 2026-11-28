<?php
namespace Board\Tests\Integration;

/** The Nov 2026 pentest fixes (see CLAUDE.md "Security plumbing"). */
final class SecurityTest extends IntegrationTestCase
{
    public function testSecurityHeadersAreSent(): void
    {
        $h = $this->request('GET', 'login.php')['headers'];
        $this->assertArrayHasKey('content-security-policy', $h);
        $this->assertStringNotContainsString('unsafe-eval', $h['content-security-policy']);
        $this->assertArrayHasKey('x-content-type-options', $h);
    }

    public function testCrossSiteWriteWithSessionCookieIsBlocked(): void
    {
        $jar = $this->loginAs(TestServer::username('Clerk'));
        $res = $this->request('POST', 'api/meetings.php', [
            'cookies' => $jar,
            'headers' => ['Origin: https://evil.example'],
            'json' => ['meeting_type_id' => TestServer::id('meeting_type'), 'title' => 'CSRF', 'scheduled_date' => '2026-12-01 19:00:00'],
        ]);
        $this->assertSame(403, $res['status']);
        $this->assertSame('CSRF', $res['json']['code'] ?? null);
    }

    public function testSameOriginWriteWithSessionCookieWorks(): void
    {
        $jar = $this->loginAs(TestServer::username('Clerk'));
        $res = $this->request('POST', 'api/meetings.php', [
            'cookies' => $jar,
            'headers' => ['Origin: ' . TestServer::baseUrl()],
            'json' => ['meeting_type_id' => TestServer::id('meeting_type'), 'title' => 'Same origin', 'scheduled_date' => '2026-12-01 19:00:00'],
        ]);
        $this->assertLessThan(300, $res['status'], $res['body']);
    }

    public function testWrongPasswordIsRejected(): void
    {
        $jar = new CookieJar();
        $page = $this->request('GET', 'login.php', ['cookies' => $jar]);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
        $res = $this->request('POST', 'login.php', [
            'cookies' => $jar,
            'form' => ['username' => TestServer::username('Viewer'), 'password' => 'wrong-password-xyz', 'csrf_token' => html_entity_decode($m[1])],
        ]);
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('Invalid username or password', $res['body']);
    }

    public function testDefaultAdminMustChangePassword(): void
    {
        $jar = $this->loginAs('admin', 'changeme123');
        $res = $this->request('GET', 'api/meetings.php', ['cookies' => $jar]);
        $this->assertSame(403, $res['status']);
        $this->assertSame('PASSWORD_CHANGE_REQUIRED', $res['json']['code'] ?? null);

        $page = $this->request('GET', 'index.php', ['cookies' => $jar]);
        $this->assertSame(302, $page['status']);
        $this->assertStringContainsString('change_password.php', $page['headers']['location'] ?? '');
    }

    public function testInvalidApiKeyIsRejected(): void
    {
        $res = $this->request('GET', 'api/meetings.php', ['apiKey' => 'bapi_not_a_real_key']);
        $this->assertSame(401, $res['status']);
    }

    public function testDeactivatedUserKeyStopsWorkingImmediately(): void
    {
        $db = TestServer::db();
        $db->exec("INSERT INTO users (username, password_hash, email, role) VALUES ('test_leaver', 'x', 'l@test.invalid', 'Clerk')");
        $id = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO api_keys (user_id, label, key_hash) VALUES (?, ?, ?)')
           ->execute([$id, 't', hash('sha256', 'bapi_leaver')]);
        $this->assertSame(200, $this->request('GET', 'api/whoami.php', ['apiKey' => 'bapi_leaver'])['status']);

        $db->prepare('UPDATE users SET is_active = FALSE WHERE id = ?')->execute([$id]);
        $this->assertSame(401, $this->request('GET', 'api/whoami.php', ['apiKey' => 'bapi_leaver'])['status']);
    }

    public function testMemberContactsAreRedactedForViewers(): void
    {
        $db = TestServer::db();
        $db->exec("INSERT INTO board_members (first_name, last_name, email, phone) VALUES ('Pat', 'Contact', 'pat@test.invalid', '0400 000 000')");
        $members = $this->api('Viewer', 'GET', 'api/members.php')['json'];
        $pat = array_values(array_filter($members, fn ($m) => ($m['last_name'] ?? '') === 'Contact'))[0] ?? null;
        $this->assertNotNull($pat);
        $this->assertEmpty($pat['email'] ?? null);
        $this->assertEmpty($pat['phone'] ?? null);

        $members = $this->api('Clerk', 'GET', 'api/members.php')['json'];
        $pat = array_values(array_filter($members, fn ($m) => ($m['last_name'] ?? '') === 'Contact'))[0];
        $this->assertSame('pat@test.invalid', $pat['email']);
    }

    public function testTwoFactorPageWithoutPendingLoginRedirectsToLogin(): void
    {
        $res = $this->request('GET', 'verify_2fa.php');
        $this->assertSame(302, $res['status']);
        $this->assertStringContainsString('login.php', $res['headers']['location'] ?? '');
    }

    public function testSignedInUsersAreRedirectedAwayFromAuthPages(): void
    {
        $jar = $this->loginAs(TestServer::username('Viewer'));
        foreach (['login.php', 'forgot_password.php', 'reset_password.php'] as $page) {
            $res = $this->request('GET', $page, ['cookies' => $jar]);
            $this->assertSame(302, $res['status'], $page);
        }
    }

    public function testResetPasswordRejectsBogusToken(): void
    {
        $res = $this->request('GET', 'reset_password.php?token=' . str_repeat('a', 64));
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('Invalid or expired', $res['body']);
        $this->assertNoPhpErrors($res['body'], 'reset_password.php');
        $this->assertArrayHasKey('content-security-policy', $res['headers']);
    }
}
