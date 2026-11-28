<?php
namespace Board\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the role/permission table and the password policy in
 * config/auth.php - the parts the pentest fixes rely on.
 */
final class AuthPolicyTest extends TestCase
{
    /** What the Assistant role may do. Adding to this must be deliberate (see CLAUDE.md). */
    private const ASSISTANT_ALLOWED = [
        'view_dashboard', 'view_meetings', 'view_members', 'view_documents', 'view_resolutions',
        'categorise_resolutions', 'manage_action_items', 'draft_minutes', 'submit_agenda_item',
    ];

    public function testEveryPermissionRoleExists(): void
    {
        foreach (PERMISSIONS as $action => $roles) {
            foreach ($roles as $role) {
                $this->assertArrayHasKey($role, ROLE_HIERARCHY, "$action lists unknown role $role");
            }
        }
    }

    public function testAssistantOnlyHasItsListedPermissions(): void
    {
        $granted = array_keys(array_filter(PERMISSIONS, fn ($roles) => in_array('Assistant', $roles, true)));
        sort($granted);
        $expected = self::ASSISTANT_ALLOWED;
        sort($expected);
        $this->assertSame($expected, $granted, 'Assistant permissions changed - update this test only if that was deliberate');
    }

    public function testAssistantIsRankedLowest(): void
    {
        $this->assertSame(ROLE_HIERARCHY['Viewer'], ROLE_HIERARCHY['Assistant']);
    }

    public function testAdminOnlyActions(): void
    {
        foreach (['manage_users', 'delete_meeting', 'delete_resolution', 'delete_document', 'manage_members'] as $action) {
            $this->assertSame(['Admin'], PERMISSIONS[$action], $action);
        }
    }

    public function testViewersCannotWriteAnything(): void
    {
        foreach (PERMISSIONS as $action => $roles) {
            if (!str_starts_with($action, 'view_') || $action === 'view_member_contacts') {
                $this->assertNotContains('Viewer', $roles, $action);
            }
        }
    }

    public static function weakPasswords(): array
    {
        return [
            'too short' => ['Short1!', ''],
            'default password' => ['changeme123', ''],
            'common' => ['password1234', ''],
            'contains username' => ['xx-alice-1234567', 'alice'],
            'too long' => [str_repeat('a', 1001), ''],
        ];
    }

    #[DataProvider('weakPasswords')]
    public function testRejectsWeakPasswords(string $password, string $username): void
    {
        $this->assertNotNull(validatePasswordStrength($password, $username));
    }

    public function testAcceptsStrongPassword(): void
    {
        $this->assertFalse(PASSWORD_BREACH_CHECK, 'tests must run with BOARD_PASSWORD_BREACH_CHECK=0');
        $this->assertNull(validatePasswordStrength('correct horse battery staple', 'alice'));
    }

    public static function redirects(): array
    {
        return [
            ['/export/agenda.php?meeting_id=1', '/export/agenda.php?meeting_id=1'],
            ['meetings.php', 'meetings.php'],
            ['https://evil.com/', 'index.php'],
            ['//evil.com', 'index.php'],
            ['/\\evil.com', 'index.php'],
            ['javascript:alert(1)', 'index.php'],
            ["/x\r\nSet-Cookie: a=b", 'index.php'],
            ['', 'index.php'],
        ];
    }

    #[DataProvider('redirects')]
    public function testSafeRedirectTarget(string $in, string $expected): void
    {
        $this->assertSame($expected, safeRedirectTarget($in));
    }
}
