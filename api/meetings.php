<?php
/**
 * Meetings API Endpoint
 */
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/agenda_helpers.php';

// Require authentication for all requests
requireAuth();

$method = $_SERVER['REQUEST_METHOD'];
$db = getDBConnection();

// Check permissions for write operations
if (in_array($method, ['POST', 'PUT'])) {
    requirePermission('create_meeting');
}
if ($method === 'DELETE') {
    requirePermission('delete_meeting');
}

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = (int)$_GET['id'];
            $stmt = $db->prepare("SELECT * FROM meetings WHERE id = ?");
            $stmt->execute([$id]);
            $meeting = $stmt->fetch();
            
            if (!$meeting || !canAccessMeetingType($meeting['meeting_type_id'])) {
                http_response_code(404);
                echo json_encode(['error' => 'Meeting not found']);
                exit;
            }
            
            // Get attendees
            $stmt = $db->prepare("
                SELECT ma.*, bm.first_name, bm.last_name, bm.email 
                FROM meeting_attendees ma 
                JOIN board_members bm ON ma.member_id = bm.id 
                WHERE ma.meeting_id = ?
            ");
            $stmt->execute([$id]);
            $meeting['attendees'] = redactMemberContacts($stmt->fetchAll());
            
            // Get agenda items
            $stmt = $db->prepare("
                SELECT ai.*
                FROM agenda_items ai
                WHERE ai.meeting_id = ?
                ORDER BY ai.position ASC, CASE WHEN ai.parent_id IS NULL THEN 0 ELSE 1 END ASC, ai.sub_position ASC
            ");
            $stmt->execute([$id]);
            $agendaItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $meeting['agenda_items'] = attachPresentersToAgendaItems($db, $id, $agendaItems);
            
            echo json_encode($meeting);
        } elseif (isset($_GET['meeting_type_id'])) {
            $meetingTypeId = (int)$_GET['meeting_type_id'];
            if (!canAccessMeetingType($meetingTypeId)) {
                echo json_encode([]);
                break;
            }
            $status = $_GET['status'] ?? null;
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : null;
            
            $sql = "SELECT * FROM meetings WHERE meeting_type_id = ?";
            $params = [$meetingTypeId];
            
            if ($status) {
                $sql .= " AND status = ?";
                $params[] = $status;
            }
            
            $sql .= " ORDER BY scheduled_date DESC";
            
            if ($limit) {
                $sql .= " LIMIT ?";
                $params[] = $limit;
            }
            
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            echo json_encode($stmt->fetchAll());
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'id or meeting_type_id is required']);
        }
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        $meetingTypeId = (int)($data['meeting_type_id'] ?? 0);
        $title = $data['title'] ?? '';
        $scheduledDate = $data['scheduled_date'] ?? '';
        
        if (!$meetingTypeId || empty($title) || empty($scheduledDate)) {
            http_response_code(400);
            echo json_encode(['error' => 'meeting_type_id, title, and scheduled_date are required']);
            exit;
        }
        requireMeetingTypeAccess($meetingTypeId);
        
        $stmt = $db->prepare("INSERT INTO meetings (meeting_type_id, title, scheduled_date, end_time, location, virtual_link, quorum_required, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $meetingTypeId,
            $title,
            $scheduledDate,
            $data['end_time'] ?? null,
            $data['location'] ?? null,
            $data['virtual_link'] ?? null,
            $data['quorum_required'] ?? 0,
            $data['status'] ?? 'Scheduled',
            $data['notes'] ?? null
        ]);

        $meetingId = $db->lastInsertId();

        // Apply agenda template if requested
        if (!empty($data['apply_template'])) {
            // Get templates for this meeting type, top-level items first, then their children
            $stmt = $db->prepare("
                SELECT * FROM agenda_templates
                WHERE meeting_type_id = ?
                ORDER BY position ASC, CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END ASC, sub_position ASC
            ");
            $stmt->execute([$meetingTypeId]);
            $templates = $stmt->fetchAll();

            if (!empty($templates)) {
                $typeStmt = $db->prepare("SELECT shortcode FROM meeting_types WHERE id = ?");
                $typeStmt->execute([$meetingTypeId]);
                $shortcode = $typeStmt->fetchColumn() ?: '';

                $meetingDate = new DateTime($scheduledDate);
                $year = $meetingDate->format('y');
                $month = $meetingDate->format('m');

                $topLevelInsert = $db->prepare("INSERT INTO agenda_items (meeting_id, title, description, item_type, decision_method, duration_minutes, position, item_number, is_starred) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $childInsert = $db->prepare("INSERT INTO agenda_items (meeting_id, title, description, item_type, decision_method, duration_minutes, position, sub_position, parent_id, item_number, is_starred) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

                $newItemIdByTemplateId = [];
                $itemNumberByTemplateId = [];
                $positionByTemplateId = [];
                $sequence = 0;
                $childCounters = [];

                foreach ($templates as $template) {
                    if (empty($template['parent_id'])) {
                        $sequence++;
                        $position = $sequence - 1;
                        $itemNumber = !empty($shortcode)
                            ? sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $sequence)
                            : sprintf('%s.%s.%02d', $year, $month, $sequence);

                        $topLevelInsert->execute([
                            $meetingId,
                            $template['title'],
                            $template['description'],
                            $template['item_type'],
                            $template['decision_method'] ?? 'None',
                            $template['duration_minutes'],
                            $position,
                            $itemNumber,
                            !empty($template['is_starred']) ? 1 : 0
                        ]);

                        $newItemIdByTemplateId[$template['id']] = (int)$db->lastInsertId();
                        $itemNumberByTemplateId[$template['id']] = $itemNumber;
                        $positionByTemplateId[$template['id']] = $position;
                        $childCounters[$template['id']] = 0;
                    } else {
                        $parentTemplateId = $template['parent_id'];
                        if (!isset($newItemIdByTemplateId[$parentTemplateId])) {
                            // Parent template wasn't top-level (shouldn't happen given ordering) - skip
                            continue;
                        }

                        $subPos = $childCounters[$parentTemplateId];
                        $letter = numberToLetterSuffix($subPos);
                        $itemNumber = $itemNumberByTemplateId[$parentTemplateId] . $letter;

                        $childInsert->execute([
                            $meetingId,
                            $template['title'],
                            $template['description'],
                            $template['item_type'],
                            $template['decision_method'] ?? 'None',
                            $template['duration_minutes'],
                            $positionByTemplateId[$parentTemplateId],
                            $subPos,
                            $newItemIdByTemplateId[$parentTemplateId],
                            $itemNumber,
                            !empty($template['is_starred']) ? 1 : 0
                        ]);

                        $childCounters[$parentTemplateId] = $subPos + 1;
                    }
                }
            }
        }

        $stmt = $db->prepare("SELECT * FROM meetings WHERE id = ?");
        $stmt->execute([$meetingId]);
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
        requireMeetingAccess($id);
        if (isset($data['meeting_type_id'])) {
            requireMeetingTypeAccess((int)$data['meeting_type_id']);
        }
        
        $updates = [];
        $params = [];
        
        $fields = ['title', 'meeting_type_id', 'scheduled_date', 'end_time', 'location', 'virtual_link', 'quorum_required', 'quorum_met', 'status', 'notes'];
        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $updates[] = "$field = ?";
                if ($field === 'quorum_met') {
                    $params[] = (int)$data[$field];
                } else {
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
        $sql = "UPDATE meetings SET " . implode(', ', $updates) . " WHERE id = ?";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        
        // Item numbers embed the meeting type shortcode and date
        if (isset($data['scheduled_date']) || isset($data['meeting_type_id'])) {
            renumberAgenda($db, $id);
        }
        
        $stmt = $db->prepare("SELECT * FROM meetings WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode($stmt->fetch());
        break;
        
    case 'DELETE':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'ID is required']);
            exit;
        }
        requireMeetingAccess($id);
        
        $stmt = $db->prepare("DELETE FROM meetings WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(['success' => true]);
        break;
        
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
}

