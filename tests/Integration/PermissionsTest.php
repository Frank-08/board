<?php
namespace Board\Tests\Integration;

/** Role checks enforced by the API, end to end (API-key auth). */
final class PermissionsTest extends IntegrationTestCase
{
    private function newMeeting(string $role = 'Clerk'): array
    {
        return $this->api($role, 'POST', 'api/meetings.php', [
            'meeting_type_id' => TestServer::id('meeting_type'),
            'title' => 'Perm test ' . uniqid(),
            'scheduled_date' => '2026-12-10 19:00:00',
        ]);
    }

    public function testEveryRoleCanListMeetings(): void
    {
        foreach (['Viewer', 'Member', 'Clerk', 'Admin', 'Assistant'] as $role) {
            $res = $this->api($role, 'GET', 'api/meetings.php?meeting_type_id=' . TestServer::id('meeting_type'));
            $this->assertSame(200, $res['status'], $role);
        }
    }

    public function testOnlyClerksAndAdminsCreateMeetings(): void
    {
        foreach (['Viewer', 'Member', 'Assistant'] as $role) {
            $this->assertSame(403, $this->newMeeting($role)['status'], $role);
        }
        $res = $this->newMeeting('Clerk');
        $this->assertLessThan(300, $res['status'], $res['body']);
    }

    public function testOnlyAdminsDeleteMeetings(): void
    {
        $this->newMeeting('Clerk');
        $id = (int)TestServer::db()->query('SELECT MAX(id) FROM meetings')->fetchColumn();
        $this->assertSame(403, $this->api('Clerk', 'DELETE', 'api/meetings.php', ['id' => $id])['status']);
        $this->assertSame(200, $this->api('Admin', 'DELETE', 'api/meetings.php', ['id' => $id])['status']);
        $this->assertFalse(TestServer::db()->query("SELECT id FROM meetings WHERE id = $id")->fetchColumn());
    }

    public function testOnlyAdminsManageUsers(): void
    {
        foreach (['Viewer', 'Member', 'Clerk', 'Assistant'] as $role) {
            $this->assertSame(403, $this->api($role, 'GET', 'api/users.php')['status'], $role);
        }
        $this->assertSame(200, $this->api('Admin', 'GET', 'api/users.php')['status']);
    }

    public function testDocumentsMustBeSharePointLinks(): void
    {
        $this->newMeeting('Clerk');
        $meetingId = (int)TestServer::db()->query('SELECT MAX(id) FROM meetings')->fetchColumn();
        $bad = $this->api('Clerk', 'POST', 'api/documents.php', [
            'meeting_id' => $meetingId, 'title' => 'Bad', 'sharepoint_url' => 'https://evil.example/x.pdf',
        ]);
        $this->assertSame(400, $bad['status'], $bad['body']);

        $this->assertSame(403, $this->api('Viewer', 'POST', 'api/documents.php', [
            'meeting_id' => $meetingId, 'title' => 'Viewer', 'sharepoint_url' => 'https://contoso.sharepoint.com/a.pdf',
        ])['status']);
    }
}
