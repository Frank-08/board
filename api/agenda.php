<?php
/**
 * Agenda Items API Endpoint
 */
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/agenda_helpers.php';
require_once __DIR__ . '/../includes/minutes_lock.php';

// Require authentication for all requests
requireAuth();

$method = $_SERVER['REQUEST_METHOD'];
$db = getDBConnection();

// Check permissions for write operations
if (in_array($method, ['POST', 'PUT', 'DELETE'])) {
    requirePermission('manage_agenda');
}

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $id = (int)$_GET['id'];
            requireRecordAccess('agenda_items', $id);
            $stmt = $db->prepare("SELECT ai.* FROM agenda_items ai WHERE ai.id = ?");
            $stmt->execute([$id]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$item) {
                http_response_code(404);
                echo json_encode(['error' => 'Agenda item not found']);
                exit;
            }

            $meetingId = (int)$item['meeting_id'];
            $items = attachResolutionsToAgendaItems($db, $meetingId, [$item]);
            $items = attachPresentersToAgendaItems($db, $meetingId, $items);
            $items = attachDeparturesToAgendaItems($db, $meetingId, $items);
            echo json_encode($items[0]);
        } elseif (isset($_GET['meeting_id'])) {
            $meetingId = (int)$_GET['meeting_id'];
            requireMeetingAccess($meetingId);
            $stmt = $db->prepare("
                SELECT ai.*
                FROM agenda_items ai
                WHERE ai.meeting_id = ?
                ORDER BY ai.position ASC, CASE WHEN ai.parent_id IS NULL THEN 0 ELSE 1 END ASC, ai.sub_position ASC
            ");
            $stmt->execute([$meetingId]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $items = attachResolutionsToAgendaItems($db, $meetingId, $items);
            $items = attachPresentersToAgendaItems($db, $meetingId, $items);
            $items = attachDeparturesToAgendaItems($db, $meetingId, $items);
            echo json_encode($items);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'id or meeting_id is required']);
        }
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        
        // Handle reorder action
        if (isset($data['action']) && $data['action'] === 'reorder') {
            $meetingId = (int)($data['meeting_id'] ?? 0);
            $order = $data['order'] ?? [];
            
            if (!$meetingId || empty($order)) {
                http_response_code(400);
                echo json_encode(['error' => 'meeting_id and order are required']);
                exit;
            }
            requireMeetingAccess($meetingId);
            
            // Get meeting date and shortcode for item number format
            $stmt = $db->prepare("
                SELECT m.scheduled_date, mt.shortcode 
                FROM meetings m
                JOIN meeting_types mt ON m.meeting_type_id = mt.id
                WHERE m.id = ?
            ");
            $stmt->execute([$meetingId]);
            $meeting = $stmt->fetch();
            
            if (!$meeting) {
                http_response_code(404);
                echo json_encode(['error' => 'Meeting not found']);
                exit;
            }

            // Once the minutes are approved the agenda is part of the record
            rejectIfMinutesApproved($db, $meetingId, 'The agenda');

            // Verify all items belong to this meeting
            $placeholders = implode(',', array_fill(0, count($order), '?'));
            $stmt = $db->prepare("
                SELECT id FROM agenda_items 
                WHERE meeting_id = ? AND id IN ($placeholders)
            ");
            $stmt->execute(array_merge([$meetingId], $order));
            $validItems = $stmt->fetchAll(PDO::FETCH_COLUMN);
            
            if (count($validItems) !== count($order)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid item IDs or items do not belong to this meeting']);
                exit;
            }
            
            // Start transaction
            $db->beginTransaction();
            
            try {
                $meetingDate = new DateTime($meeting['scheduled_date']);
                $year = $meetingDate->format('y');
                $month = $meetingDate->format('m');
                $shortcode = $meeting['shortcode'] ?? '';
                
                // Pre-fetch all parent-child relationships
                $placeholders = implode(',', array_fill(0, count($order), '?'));
                $stmt = $db->prepare("
                    SELECT id, parent_id 
                    FROM agenda_items 
                    WHERE meeting_id = ? AND id IN ($placeholders)
                ");
                $stmt->execute(array_merge([$meetingId], $order));
                $parentRelations = [];
                while ($row = $stmt->fetch()) {
                    $parentRelations[(int)$row['id']] = $row['parent_id'] ? (int)$row['parent_id'] : null;
                }
                
                // Update positions and item numbers, keeping children with their parent
                $updateTopStmt = $db->prepare("UPDATE agenda_items SET position = ?, sub_position = 0, item_number = ?, parent_id = NULL WHERE id = ?");
                $updateChildStmt = $db->prepare("UPDATE agenda_items SET position = ?, sub_position = ?, item_number = ?, parent_id = ? WHERE id = ?");

                $topPos = -1;
                $parentPositions = [];
                $parentItemNumbers = [];
                $parentChildCounters = [];
                $processed = [];

                foreach ($order as $index => $itemId) {
                    $itemId = (int)$itemId;
                    if (isset($processed[$itemId])) {
                        continue; // Already processed
                    }
                    
                    $parentId = isset($parentRelations[$itemId]) ? $parentRelations[$itemId] : null;

                    // If this is a child and parent hasn't been processed yet, process parent first
                    if ($parentId && !isset($processed[$parentId])) {
                        // Find parent in order array and process it first
                        $parentIndex = array_search($parentId, $order);
                        if ($parentIndex !== false) {
                            // Parent is later in array, but we need it now - process it
                            $parentIdToProcess = (int)$order[$parentIndex];
                            $parentParentId = isset($parentRelations[$parentIdToProcess]) ? $parentRelations[$parentIdToProcess] : null;
                            
                            if (empty($parentParentId)) {
                                // Parent is top-level
                                $topPos++;
                                $position = $topPos;
                                $sequence = $position + 1;
                                if (!empty($shortcode)) {
                                    $topItemNumber = sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $sequence);
                                } else {
                                    $topItemNumber = sprintf('%s.%s.%02d', $year, $month, $sequence);
                                }

                                $parentPositions[$parentIdToProcess] = $position;
                                $parentItemNumbers[$parentIdToProcess] = $topItemNumber;
                                $parentChildCounters[$parentIdToProcess] = 0;

                                $updateTopStmt->execute([$position, $topItemNumber, $parentIdToProcess]);
                                $processed[$parentIdToProcess] = true;
                            } else {
                                // Parent is also a child - recursively process its parent first
                                // For now, treat it as top-level to avoid infinite recursion
                                $topPos++;
                                $position = $topPos;
                                $sequence = $position + 1;
                                if (!empty($shortcode)) {
                                    $topItemNumber = sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $sequence);
                                } else {
                                    $topItemNumber = sprintf('%s.%s.%02d', $year, $month, $sequence);
                                }

                                $parentPositions[$parentIdToProcess] = $position;
                                $parentItemNumbers[$parentIdToProcess] = $topItemNumber;
                                $parentChildCounters[$parentIdToProcess] = 0;

                                $updateTopStmt->execute([$position, $topItemNumber, $parentIdToProcess]);
                                $processed[$parentIdToProcess] = true;
                            }
                        } else if ($parentIndex === false) {
                            // Parent not in order array - this shouldn't happen, but handle gracefully
                            // Treat child as top-level for now
                            $parentId = null;
                        }
                    }

                    if (empty($parentId)) {
                        // top-level item
                        $topPos++;
                        $position = $topPos;
                        $sequence = $position + 1;
                        if (!empty($shortcode)) {
                            $topItemNumber = sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $sequence);
                        } else {
                            $topItemNumber = sprintf('%s.%s.%02d', $year, $month, $sequence);
                        }

                        $parentPositions[$itemId] = $position;
                        $parentItemNumbers[$itemId] = $topItemNumber;
                        $parentChildCounters[$itemId] = 0;

                        $updateTopStmt->execute([$position, $topItemNumber, $itemId]);
                        $processed[$itemId] = true;
                    } else {
                        // child item: parent should now be processed
                        if (!isset($parentItemNumbers[$parentId])) {
                            // Parent not processed yet - this is an error condition
                            // This shouldn't happen, but if it does, treat as top-level to avoid breaking
                            $topPos++;
                            $position = $topPos;
                            $sequence = $position + 1;
                            if (!empty($shortcode)) {
                                $topItemNumber = sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $sequence);
                            } else {
                                $topItemNumber = sprintf('%s.%s.%02d', $year, $month, $sequence);
                            }

                            $parentPositions[$itemId] = $position;
                            $parentItemNumbers[$itemId] = $topItemNumber;
                            $parentChildCounters[$itemId] = 0;

                            $updateTopStmt->execute([$position, $topItemNumber, $itemId]);
                            $processed[$itemId] = true;
                            continue;
                        }

                        $subPos = $parentChildCounters[$parentId];
                        $letter = numberToLetterSuffix($subPos);
                        $itemNumber = $parentItemNumbers[$parentId] . $letter;
                        $position = $parentPositions[$parentId];

                        $parentChildCounters[$parentId] = $subPos + 1;

                        $updateChildStmt->execute([$position, $subPos, $itemNumber, $parentId, $itemId]);
                        $processed[$itemId] = true;
                    }
                }
                
                $db->commit();
                echo json_encode(['success' => true, 'message' => 'Agenda items reordered successfully']);
            } catch (Exception $e) {
                $db->rollBack();
                http_response_code(500);
                echo json_encode(['error' => publicErrorMessage($e, 'Failed to reorder agenda items')]);
            }
            break;
        }
        
        // Normal item creation
        $meetingId = (int)($data['meeting_id'] ?? 0);
        $title = $data['title'] ?? '';
        
        if (!$meetingId || empty($title)) {
            http_response_code(400);
            echo json_encode(['error' => 'meeting_id and title are required']);
            exit;
        }
        requireMeetingAccess($meetingId);
        
        // Get meeting date and shortcode for item number format
        $stmt = $db->prepare("
            SELECT m.scheduled_date, mt.shortcode 
            FROM meetings m
            JOIN meeting_types mt ON m.meeting_type_id = mt.id
            WHERE m.id = ?
        ");
        $stmt->execute([$meetingId]);
        $meeting = $stmt->fetch();
        
        if (!$meeting) {
            http_response_code(404);
            echo json_encode(['error' => 'Meeting not found']);
            exit;
        }

        // Once the minutes are approved the agenda is part of the record
        rejectIfMinutesApproved($db, $meetingId, 'The agenda');

        // Support optional hierarchical parent_id for sub-items
        $parentId = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;

        if ($parentId) {
            // Verify parent exists and belongs to this meeting
            $pstmt = $db->prepare("SELECT * FROM agenda_items WHERE id = ?");
            $pstmt->execute([$parentId]);
            $parent = $pstmt->fetch();
            if (!$parent || (int)$parent['meeting_id'] !== $meetingId) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid parent_id or parent does not belong to meeting']);
                exit;
            }

            // Compute next sub_position for this parent
            $spStmt = $db->prepare("SELECT COALESCE(MAX(sub_position), -1) + 1 as new_sub_position FROM agenda_items WHERE parent_id = ?");
            $spStmt->execute([$parentId]);
            $spResult = $spStmt->fetch();
            $subPosition = (int)$spResult['new_sub_position'];

            // Ensure parent has an item_number
            $parentItemNumber = $parent['item_number'] ?? null;
            if (empty($parentItemNumber)) {
                // Fallback: compute parent item number based on meeting date and parent position
                $meetingDate = new DateTime($meeting['scheduled_date']);
                $year = $meetingDate->format('y');
                $month = $meetingDate->format('m');
                $shortcode = $meeting['shortcode'] ?? '';
                $parentSeq = $parent['position'] + 1;
                if (!empty($shortcode)) {
                    $parentItemNumber = sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $parentSeq);
                } else {
                    $parentItemNumber = sprintf('%s.%s.%02d', $year, $month, $parentSeq);
                }
            }

            $letter = numberToLetterSuffix($subPosition);
            $itemNumber = $parentItemNumber . $letter;

            // Use parent's position so children are grouped with parent
            $position = (int)$parent['position'];

            $stmt = $db->prepare("INSERT INTO agenda_items (meeting_id, title, description, item_type, decision_method, report_type, duration_minutes, position, sub_position, parent_id, item_number, is_starred) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $meetingId,
                $title,
                $data['description'] ?? null,
                $data['item_type'] ?? 'Discussion',
                $data['decision_method'] ?? 'None',
                in_array($data['report_type'] ?? null, ['Written', 'Verbal'], true) ? $data['report_type'] : null,
                !empty($data['duration_minutes']) ? (int)$data['duration_minutes'] : null,
                $position,
                $subPosition,
                $parentId,
                $itemNumber,
                !empty($data['is_starred']) ? 1 : 0
            ]);
        } else {
            // Get max position and ensure sequential numbering (0-based, so max + 1)
            $stmt = $db->prepare("SELECT COALESCE(MAX(position), -1) + 1 as new_position FROM agenda_items WHERE meeting_id = ? AND parent_id IS NULL");
            $stmt->execute([$meetingId]);
            $result = $stmt->fetch();
            $position = (int)$result['new_position'];

            // Generate item number in format: SHORTCODE.YY.MM.SEQ (or YY.MM.SEQ if no shortcode)
            $meetingDate = new DateTime($meeting['scheduled_date']);
            $year = $meetingDate->format('y'); // Last 2 digits of year
            $month = $meetingDate->format('m'); // Month without leading zero (1-12)
            $sequence = $position + 1; // Position is 0-based, sequence is 1-based
            $shortcode = $meeting['shortcode'] ?? ''; // Get shortcode from meeting_type
            if (!empty($shortcode)) {
                $itemNumber = sprintf('%s.%s.%s.%02d', $shortcode, $year, $month, $sequence);
            } else {
                $itemNumber = sprintf('%s.%s.%02d', $year, $month, $sequence);
            }

            $stmt = $db->prepare("INSERT INTO agenda_items (meeting_id, title, description, item_type, decision_method, report_type, duration_minutes, position, item_number, is_starred) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $meetingId,
                $title,
                $data['description'] ?? null,
                $data['item_type'] ?? 'Discussion',
                $data['decision_method'] ?? 'None',
                in_array($data['report_type'] ?? null, ['Written', 'Verbal'], true) ? $data['report_type'] : null,
                !empty($data['duration_minutes']) ? (int)$data['duration_minutes'] : null,
                $position,
                $itemNumber,
                !empty($data['is_starred']) ? 1 : 0
            ]);
        }

        $itemId = (int)$db->lastInsertId();

        if (isset($data['presenter_ids']) && is_array($data['presenter_ids'])) {
            syncAgendaItemPresenters($db, $itemId, $data['presenter_ids']);
        }

        $stmt = $db->prepare("SELECT ai.* FROM agenda_items ai WHERE ai.id = ?");
        $stmt->execute([$itemId]);
        $createdItem = $stmt->fetch(PDO::FETCH_ASSOC);
        $createdItems = attachPresentersToAgendaItems($db, $meetingId, [$createdItem]);
        echo json_encode($createdItems[0]);
        break;
        
    case 'PUT':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'ID is required']);
            exit;
        }
        requireRecordAccess('agenda_items', $id);

        // Block edits once the meeting's minutes are approved
        $lockStmt = $db->prepare("SELECT meeting_id FROM agenda_items WHERE id = ?");
        $lockStmt->execute([$id]);
        $lockMeetingId = $lockStmt->fetchColumn();
        if ($lockMeetingId === false) {
            http_response_code(404);
            echo json_encode(['error' => 'Agenda item not found']);
            exit;
        }
        rejectIfMinutesApproved($db, (int)$lockMeetingId, 'The agenda');

        if (array_key_exists('report_type', $data) && !in_array($data['report_type'], ['Written', 'Verbal', null], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'report_type must be Written, Verbal, or null']);
            exit;
        }

        // Optional parent change: null/empty moves the item to top level
        $parentChange = false;
        if (array_key_exists('parent_id', $data)) {
            $stmt = $db->prepare("SELECT id, meeting_id, parent_id, position FROM agenda_items WHERE id = ?");
            $stmt->execute([$id]);
            $current = $stmt->fetch();
            if (!$current) {
                http_response_code(404);
                echo json_encode(['error' => 'Agenda item not found']);
                exit;
            }

            $newParentId = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
            $oldParentId = $current['parent_id'] ? (int)$current['parent_id'] : null;

            if ($newParentId !== $oldParentId) {
                $newParent = null;
                if ($newParentId) {
                    $stmt = $db->prepare("SELECT id, meeting_id, parent_id, position FROM agenda_items WHERE id = ?");
                    $stmt->execute([$newParentId]);
                    $newParent = $stmt->fetch();
                    if (!$newParent || (int)$newParent['meeting_id'] !== (int)$current['meeting_id'] || $newParentId === $id) {
                        http_response_code(400);
                        echo json_encode(['error' => 'Invalid parent_id or parent does not belong to meeting']);
                        exit;
                    }
                    if (!empty($newParent['parent_id'])) {
                        http_response_code(400);
                        echo json_encode(['error' => 'Sub-items cannot have their own sub-items']);
                        exit;
                    }
                    $stmt = $db->prepare("SELECT COUNT(*) FROM agenda_items WHERE parent_id = ?");
                    $stmt->execute([$id]);
                    if ((int)$stmt->fetchColumn() > 0) {
                        http_response_code(400);
                        echo json_encode(['error' => 'This item has its own sub-items, so it cannot become a sub-item']);
                        exit;
                    }
                }
                $parentChange = true;
            }
        }

        $updates = [];
        $params = [];

        $fields = ['title', 'description', 'item_type', 'decision_method', 'duration_minutes', 'position', 'outcome'];
        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $updates[] = "$field = ?";
                $params[] = $data[$field];
            }
        }
        if (array_key_exists('report_type', $data)) {
            $updates[] = "report_type = ?";
            $params[] = $data['report_type'];
        }
        if (array_key_exists('is_starred', $data)) {
            $updates[] = "is_starred = ?";
            $params[] = !empty($data['is_starred']) ? 1 : 0;
        }

        if (empty($updates) && !isset($data['presenter_ids']) && !$parentChange) {
            http_response_code(400);
            echo json_encode(['error' => 'No fields to update']);
            exit;
        }

        if (!empty($updates)) {
            $params[] = $id;
            $sql = "UPDATE agenda_items SET " . implode(', ', $updates) . " WHERE id = ?";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
        }

        if (isset($data['presenter_ids']) && is_array($data['presenter_ids'])) {
            syncAgendaItemPresenters($db, $id, $data['presenter_ids']);
        }

        if ($parentChange) {
            $meetingId = (int)$current['meeting_id'];
            $db->beginTransaction();
            try {
                if ($newParentId) {
                    // Becomes the last sub-item of the new parent
                    $stmt = $db->prepare("SELECT COALESCE(MAX(sub_position), -1) + 1 FROM agenda_items WHERE parent_id = ?");
                    $stmt->execute([$newParentId]);
                    $subPosition = (int)$stmt->fetchColumn();
                    $stmt = $db->prepare("UPDATE agenda_items SET parent_id = ?, position = ?, sub_position = ? WHERE id = ?");
                    $stmt->execute([$newParentId, (int)$newParent['position'], $subPosition, $id]);
                } else {
                    // Becomes a top-level item directly after its former parent
                    $newPosition = (int)$current['position'] + 1;
                    $stmt = $db->prepare("UPDATE agenda_items SET position = position + 1 WHERE meeting_id = ? AND position >= ?");
                    $stmt->execute([$meetingId, $newPosition]);
                    $stmt = $db->prepare("UPDATE agenda_items SET parent_id = NULL, position = ?, sub_position = 0 WHERE id = ?");
                    $stmt->execute([$newPosition, $id]);
                }
                renumberAgenda($db, $meetingId);
                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                http_response_code(500);
                echo json_encode(['error' => publicErrorMessage($e, 'Failed to change parent')]);
                exit;
            }
        }

        $stmt = $db->prepare("SELECT ai.* FROM agenda_items ai WHERE ai.id = ?");
        $stmt->execute([$id]);
        $updatedItem = $stmt->fetch(PDO::FETCH_ASSOC);
        $updatedItems = attachPresentersToAgendaItems($db, (int)$updatedItem['meeting_id'], [$updatedItem]);
        echo json_encode($updatedItems[0]);
        break;
        
    case 'DELETE':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (int)($data['id'] ?? 0);
        
        if (!$id) {
            http_response_code(400);
            echo json_encode(['error' => 'ID is required']);
            exit;
        }
        requireRecordAccess('agenda_items', $id);
        
        $stmt = $db->prepare("SELECT meeting_id FROM agenda_items WHERE id = ?");
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        
        if (!$item) {
            http_response_code(404);
            echo json_encode(['error' => 'Agenda item not found']);
            exit;
        }
        
        // Once the minutes are approved the agenda is part of the record
        rejectIfMinutesApproved($db, (int)$item['meeting_id'], 'The agenda');

        $db->beginTransaction();
        try {
            // Delete the item (sub-items cascade), then renumber the whole agenda
            $stmt = $db->prepare("DELETE FROM agenda_items WHERE id = ?");
            $stmt->execute([$id]);
            renumberAgenda($db, (int)$item['meeting_id']);
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            http_response_code(500);
            echo json_encode(['error' => publicErrorMessage($e, 'Failed to delete agenda item')]);
            exit;
        }
        
        echo json_encode(['success' => true]);
        break;
        
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
}

