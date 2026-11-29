<?php
/**
 * Meeting Minutes API Endpoint
 */
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';

// Require authentication for all requests
requireAuth();

$method = $_SERVER['REQUEST_METHOD'];
$db = getDBConnection();

// Check permissions for write operations. draft_minutes (e.g. the
// Assistant role) may create minutes and edit them while they're Draft,
// but can't change their status, approve them, or delete them.
$draftOnly = false;
if (in_array($method, ['POST', 'PUT', 'DELETE'])) {
    if (!hasPermission('manage_minutes')) {
        if ($method === 'DELETE') {
            requirePermission('manage_minutes');
        }
        requirePermission('draft_minutes');
        $draftOnly = true;
    }
}

function rejectDraftOnly(string $message): void {
    http_response_code(403);
    echo json_encode(['error' => $message, 'code' => 'FORBIDDEN']);
    exit;
}

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = (int)$_GET['id'];
            requireRecordAccess('minutes', $id);
            $stmt = $db->prepare("
                SELECT m.*, 
                    pb.first_name as prepared_first_name, pb.last_name as prepared_last_name,
                    ab.first_name as approved_first_name, ab.last_name as approved_last_name
                FROM minutes m
                LEFT JOIN board_members pb ON m.prepared_by = pb.id
                LEFT JOIN board_members ab ON m.approved_by = ab.id
                WHERE m.id = ?
            ");
            $stmt->execute([$id]);
            $minutes = $stmt->fetch();
            
            if (!$minutes) {
                http_response_code(404);
                echo json_encode(['error' => 'Minutes not found']);
                exit;
            }
            
            echo json_encode($minutes);
        } elseif (isset($_GET['meeting_id'])) {
            $meetingId = (int)$_GET['meeting_id'];
            requireMeetingAccess($meetingId);
            $stmt = $db->prepare("
                SELECT m.*, 
                    pb.first_name as prepared_first_name, pb.last_name as prepared_last_name,
                    ab.first_name as approved_first_name, ab.last_name as approved_last_name
                FROM minutes m
                LEFT JOIN board_members pb ON m.prepared_by = pb.id
                LEFT JOIN board_members ab ON m.approved_by = ab.id
                WHERE m.meeting_id = ?
            ");
            $stmt->execute([$meetingId]);
            $minutes = $stmt->fetch();
            
            if ($minutes) {
                // Get agenda item comments
                $stmt = $db->prepare("
                    SELECT mac.*, ai.title as agenda_item_title, ai.position
                    FROM minutes_agenda_comments mac
                    JOIN agenda_items ai ON mac.agenda_item_id = ai.id
                    WHERE mac.minutes_id = ?
                    ORDER BY ai.position ASC
                ");
                $stmt->execute([$minutes['id']]);
                $minutes['agenda_comments'] = $stmt->fetchAll();
            }
            
            echo json_encode($minutes ?: null);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'id or meeting_id is required']);
        }
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        $meetingId = (int)($data['meeting_id'] ?? 0);
        $content = $data['content'] ?? '';
        
        if (!$meetingId) {
            http_response_code(400);
            echo json_encode(['error' => 'meeting_id is required']);
            exit;
        }
        requireMeetingAccess($meetingId);
        if ($draftOnly && ($data['status'] ?? 'Draft') !== 'Draft') {
            rejectDraftOnly('You can only create minutes as Draft');
        }
        
        // Check if minutes already exist
        $stmt = $db->prepare("SELECT id FROM minutes WHERE meeting_id = ?");
        $stmt->execute([$meetingId]);
        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'Minutes already exist for this meeting']);
            exit;
        }
        
        $stmt = $db->prepare("INSERT INTO minutes (meeting_id, prepared_by, content, action_items, next_meeting_date, status) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $meetingId,
            !empty($data['prepared_by']) ? (int)$data['prepared_by'] : null,
            $content,
            $data['action_items'] ?? null,
            $data['next_meeting_date'] ?? null,
            $data['status'] ?? 'Draft'
        ]);
        
        $minutesId = $db->lastInsertId();
        $stmt = $db->prepare("
            SELECT m.*, 
                pb.first_name as prepared_first_name, pb.last_name as prepared_last_name,
                ab.first_name as approved_first_name, ab.last_name as approved_last_name
            FROM minutes m
            LEFT JOIN board_members pb ON m.prepared_by = pb.id
            LEFT JOIN board_members ab ON m.approved_by = ab.id
            WHERE m.id = ?
        ");
        $stmt->execute([$minutesId]);
        echo json_encode($stmt->fetch());
        break;
        
    case 'PUT':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'ID is required']);
            exit;
        }
        requireRecordAccess('minutes', $id);
        
        if ($draftOnly) {
            $stmt = $db->prepare("SELECT status FROM minutes WHERE id = ?");
            $stmt->execute([$id]);
            $currentStatus = $stmt->fetchColumn();
            if ($currentStatus !== 'Draft') {
                rejectDraftOnly('Only Draft minutes can be edited with draft access');
            }
            if (!empty($data['approve']) || (isset($data['status']) && $data['status'] !== 'Draft')) {
                rejectDraftOnly('You can not change the status of minutes or approve them');
            }
        }

        // Re-opening approved minutes unlocks the meeting's resolutions,
        // agenda and attendance for editing, so restrict that transition to
        // Admins and record it for audit. (approve=true never un-approves.)
        if (!$draftOnly) {
            $stmt = $db->prepare("SELECT status FROM minutes WHERE id = ?");
            $stmt->execute([$id]);
            $currentStatus = $stmt->fetchColumn();
            if ($currentStatus === false) {
                http_response_code(404);
                echo json_encode(['error' => 'Minutes not found']);
                exit;
            }
            if ($currentStatus === 'Approved'
                && empty($data['approve'])
                && isset($data['status'])
                && $data['status'] !== 'Approved') {
                if (!hasRole('Admin')) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Only an administrator can re-open approved minutes', 'code' => 'FORBIDDEN']);
                    exit;
                }
                error_log(sprintf(
                    'AUDIT: minutes %d re-opened from Approved to %s by user %s',
                    $id,
                    (string)$data['status'],
                    getCurrentUser()['username'] ?? '?'
                ));
            }
        }

        $updates = [];
        $params = [];
        
        $fields = ['content', 'action_items', 'next_meeting_date', 'status', 'prepared_by'];
        
        // Special handling for approval
        if (isset($data['approve']) && $data['approve']) {
            $updates[] = "approved_by = ?";
            $params[] = $data['approved_by'] ?? null;
            $updates[] = "approved_at = NOW()";
            if (isset($data['status'])) {
                $updates[] = "status = ?";
                $params[] = $data['status'];
            } else {
                $updates[] = "status = ?";
                $params[] = 'Approved';
            }
        } else {
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updates[] = "$field = ?";
                    $params[] = $data[$field];
                }
            }
        }
        
        if (empty($updates)) {
            http_response_code(400);
            echo json_encode(['error' => 'No fields to update']);
            exit;
        }
        
        $params[] = $id;
        $sql = "UPDATE minutes SET " . implode(', ', $updates) . " WHERE id = ?";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        
        $stmt = $db->prepare("
            SELECT m.*, 
                pb.first_name as prepared_first_name, pb.last_name as prepared_last_name,
                ab.first_name as approved_first_name, ab.last_name as approved_last_name
            FROM minutes m
            LEFT JOIN board_members pb ON m.prepared_by = pb.id
            LEFT JOIN board_members ab ON m.approved_by = ab.id
            WHERE m.id = ?
        ");
        $stmt->execute([$id]);
        $minutes = $stmt->fetch();
        
        // Get agenda item comments
        $stmt = $db->prepare("
            SELECT mac.*, ai.title as agenda_item_title, ai.position
            FROM minutes_agenda_comments mac
            JOIN agenda_items ai ON mac.agenda_item_id = ai.id
            WHERE mac.minutes_id = ?
            ORDER BY ai.position ASC
        ");
        $stmt->execute([$id]);
        $minutes['agenda_comments'] = $stmt->fetchAll();
        
        echo json_encode($minutes);
        break;
        
    case 'DELETE':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'ID is required']);
            exit;
        }
        requireRecordAccess('minutes', $id);
        
        $stmt = $db->prepare("DELETE FROM minutes WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true]);
        break;
        
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
}

