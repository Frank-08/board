<?php
/**
 * Minutes Agenda Comments API Endpoint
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
// Assistant role) may only change comments on minutes that are still Draft.
if (in_array($method, ['POST', 'PUT', 'DELETE'])) {
    if (!hasPermission('manage_minutes')) {
        requirePermission('draft_minutes');
        // Find the minutes the request touches, the same way each handler below does
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $status = false;
        if ($method === 'POST') {
            if (!empty($body['minutes_id'])) {
                $stmt = $db->prepare("SELECT status FROM minutes WHERE id = ?");
                $stmt->execute([(int)$body['minutes_id']]);
            } else {
                $stmt = $db->prepare("SELECT status FROM minutes WHERE meeting_id = ?");
                $stmt->execute([(int)($body['meeting_id'] ?? 0)]);
            }
            $status = $stmt->fetchColumn();
            if ($status === false && empty($body['minutes_id'])) {
                // No minutes yet: the handler creates them as Draft
                $status = 'Draft';
            }
        } elseif ($method === 'DELETE' && !empty($body['minutes_id']) && !empty($body['agenda_item_id'])) {
            $stmt = $db->prepare("SELECT status FROM minutes WHERE id = ?");
            $stmt->execute([(int)$body['minutes_id']]);
            $status = $stmt->fetchColumn();
        } else {
            $stmt = $db->prepare("SELECT m.status FROM minutes_agenda_comments c JOIN minutes m ON c.minutes_id = m.id WHERE c.id = ?");
            $stmt->execute([(int)($body['id'] ?? 0)]);
            $status = $stmt->fetchColumn();
        }
        if ($status !== 'Draft') {
            http_response_code(403);
            echo json_encode(['error' => 'Only comments on Draft minutes can be changed with draft access', 'code' => 'FORBIDDEN']);
            exit;
        }
    }
}

// Meeting type access: every record the request names must belong to one
// of the user's meeting types
$scopeIds = $method === 'GET' ? $_GET : (json_decode(file_get_contents('php://input'), true) ?: []);
if (!empty($scopeIds['id'])) {
    requireRecordAccess('minutes_agenda_comments', (int)$scopeIds['id']);
}
if (!empty($scopeIds['minutes_id'])) {
    requireRecordAccess('minutes', (int)$scopeIds['minutes_id']);
}
if (!empty($scopeIds['meeting_id'])) {
    requireMeetingAccess((int)$scopeIds['meeting_id']);
}
if (!empty($scopeIds['agenda_item_id'])) {
    requireRecordAccess('agenda_items', (int)$scopeIds['agenda_item_id']);
}

switch ($method) {
    case 'GET':
        if (isset($_GET['minutes_id'])) {
            $minutesId = (int)$_GET['minutes_id'];
            $stmt = $db->prepare("
                SELECT mac.*, ai.title as agenda_item_title, ai.position
                FROM minutes_agenda_comments mac
                JOIN agenda_items ai ON mac.agenda_item_id = ai.id
                WHERE mac.minutes_id = ?
                ORDER BY ai.position ASC
            ");
            $stmt->execute([$minutesId]);
            echo json_encode($stmt->fetchAll());
        } elseif (isset($_GET['id'])) {
            $id = (int)$_GET['id'];
            $stmt = $db->prepare("
                SELECT mac.*, ai.title as agenda_item_title
                FROM minutes_agenda_comments mac
                JOIN agenda_items ai ON mac.agenda_item_id = ai.id
                WHERE mac.id = ?
            ");
            $stmt->execute([$id]);
            $comment = $stmt->fetch();
            
            if (!$comment) {
                http_response_code(404);
                echo json_encode(['error' => 'Comment not found']);
                exit;
            }
            
            echo json_encode($comment);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'minutes_id or id is required']);
        }
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        $minutesId = (int)($data['minutes_id'] ?? 0);
        $agendaItemId = (int)($data['agenda_item_id'] ?? 0);
        $comment = $data['comment'] ?? '';

        // Allow meeting_id as a convenience in place of minutes_id (e.g. the
        // Word minutes macros only know the meeting_id) - find or create the
        // meeting's minutes row rather than requiring the client to know its id.
        if (!$minutesId && !empty($data['meeting_id'])) {
            $meetingId = (int)$data['meeting_id'];
            $stmt = $db->prepare("SELECT id FROM minutes WHERE meeting_id = ?");
            $stmt->execute([$meetingId]);
            $existing = $stmt->fetch();
            if ($existing) {
                $minutesId = (int)$existing['id'];
            } else {
                $stmt = $db->prepare("INSERT INTO minutes (meeting_id, content, status) VALUES (?, '', 'Draft')");
                $stmt->execute([$meetingId]);
                $minutesId = (int)$db->lastInsertId();
            }
        }

        if (!$minutesId || !$agendaItemId || empty($comment)) {
            http_response_code(400);
            echo json_encode(['error' => 'minutes_id (or meeting_id), agenda_item_id, and comment are required']);
            exit;
        }

        // The agenda item must be on the same meeting as the minutes
        $stmt = $db->prepare("SELECT 1 FROM minutes mi JOIN agenda_items ai ON ai.meeting_id = mi.meeting_id WHERE mi.id = ? AND ai.id = ?");
        $stmt->execute([$minutesId, $agendaItemId]);
        if (!$stmt->fetchColumn()) {
            http_response_code(400);
            echo json_encode(['error' => 'agenda_item_id does not belong to this meeting']);
            exit;
        }
        
        // Use INSERT ... ON DUPLICATE KEY UPDATE to handle upsert
        $stmt = $db->prepare("
            INSERT INTO minutes_agenda_comments (minutes_id, agenda_item_id, comment)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE comment = VALUES(comment), updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([$minutesId, $agendaItemId, $comment]);
        
        $commentId = $db->lastInsertId();
        if ($commentId == 0) {
            // If it was an update, get the existing ID
            $stmt = $db->prepare("SELECT id FROM minutes_agenda_comments WHERE minutes_id = ? AND agenda_item_id = ?");
            $stmt->execute([$minutesId, $agendaItemId]);
            $result = $stmt->fetch();
            $commentId = $result['id'];
        }
        
        $stmt = $db->prepare("
            SELECT mac.*, ai.title as agenda_item_title, ai.position
            FROM minutes_agenda_comments mac
            JOIN agenda_items ai ON mac.agenda_item_id = ai.id
            WHERE mac.id = ?
        ");
        $stmt->execute([$commentId]);
        echo json_encode($stmt->fetch());
        break;
        
    case 'PUT':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        $comment = $data['comment'] ?? '';
        
        if (!$id || empty($comment)) {
            http_response_code(400);
            echo json_encode(['error' => 'id and comment are required']);
            exit;
        }
        
        $stmt = $db->prepare("UPDATE minutes_agenda_comments SET comment = ? WHERE id = ?");
        $stmt->execute([$comment, $id]);
        
        $stmt = $db->prepare("
            SELECT mac.*, ai.title as agenda_item_title, ai.position
            FROM minutes_agenda_comments mac
            JOIN agenda_items ai ON mac.agenda_item_id = ai.id
            WHERE mac.id = ?
        ");
        $stmt->execute([$id]);
        echo json_encode($stmt->fetch());
        break;
        
    case 'DELETE':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        $minutesId = (int)($data['minutes_id'] ?? 0);
        $agendaItemId = (int)($data['agenda_item_id'] ?? 0);
        
        // Delete by comment id, or by (minutes_id, agenda_item_id) when the client
        // only knows which agenda item the comment belongs to
        if ($minutesId && $agendaItemId) {
            $stmt = $db->prepare("DELETE FROM minutes_agenda_comments WHERE minutes_id = ? AND agenda_item_id = ?");
            $stmt->execute([$minutesId, $agendaItemId]);
        } elseif ($id) {
            $stmt = $db->prepare("DELETE FROM minutes_agenda_comments WHERE id = ?");
            $stmt->execute([$id]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'id, or minutes_id and agenda_item_id, is required']);
            exit;
        }
        echo json_encode(['success' => true]);
        break;
        
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
}


