<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

if ($method === 'GET' && !empty($_GET['project_id'])) {
    requireAuth();
    $projectId = (int)$_GET['project_id'];
    if (!userHasProjectAccess($db, (int)$_SESSION['user_id'], $projectId)) {
        error('Access denied', 403);
    }
    $stmt = $db->prepare("SELECT ps.*, st.name, st.status_id, st.sort_order, s.name AS status_name
            FROM project_stages ps
            JOIN stage_templates st ON st.id = ps.stage_template_id
            JOIN statuses s ON s.id = st.status_id
            WHERE ps.project_id = ?
            ORDER BY st.sort_order ASC");
    $stmt->execute([$projectId]);
    respond($stmt->fetchAll());
}

if ($method === 'PATCH' && $id) {
    requireEditor();
    $data = getJSON();
    if (!isset($data['is_completed'])) error('is_completed required');

    $stmt = $db->prepare("SELECT ps.project_id FROM project_stages ps WHERE ps.id = ?");
    $stmt->execute([$id]);
    $stageProjectId = $stmt->fetchColumn();
    if ($stageProjectId && !userHasProjectAccess($db, (int)$_SESSION['user_id'], (int)$stageProjectId)) {
        error('Access denied', 403);
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("UPDATE project_stages SET is_completed = ?, completed_at = ?, completed_by = ? WHERE id = ?");
        $stmt->execute([
            $data['is_completed'] ? 1 : 0,
            $data['is_completed'] ? date('Y-m-d H:i:s') : null,
            $data['is_completed'] ? $_SESSION['user_id'] : null,
            $id,
        ]);

        // Get stage info
        $stmt = $db->prepare("SELECT ps.project_id, st.status_id, st.name AS stage_name FROM project_stages ps
                JOIN stage_templates st ON st.id = ps.stage_template_id WHERE ps.id = ?");
        $stmt->execute([$id]);
        $stageInfo = $stmt->fetch();

        $projectId = $stageInfo['project_id'];
        $currentStatusId = (int)$stageInfo['status_id'];

        // Log stage completion
        if ($data['is_completed']) {
            $projStmt = $db->prepare("SELECT p.title AS project_name, p.company_id FROM projects p WHERE p.id = ?");
            $projStmt->execute([$projectId]);
            $projInfo = $projStmt->fetch();
            logActivity($db, [
                'company_id' => $projInfo ? (int)$projInfo['company_id'] : null,
                'entity_type' => 'stage',
                'entity_id' => $id,
                'entity_name' => $stageInfo['stage_name'],
                'action' => 'completed',
                'changes' => ['project' => $projInfo ? $projInfo['project_name'] : ''],
            ]);
        }

        // Check if all stages for the current status are completed
        $stmt = $db->prepare("SELECT COUNT(*) FROM project_stages ps
                JOIN stage_templates st ON st.id = ps.stage_template_id
                WHERE ps.project_id = ? AND st.status_id = ?");
        $stmt->execute([$projectId, $currentStatusId]);
        $totalInStatus = (int)$stmt->fetchColumn();

        $stmt = $db->prepare("SELECT COUNT(*) FROM project_stages ps
                JOIN stage_templates st ON st.id = ps.stage_template_id
                WHERE ps.project_id = ? AND st.status_id = ? AND ps.is_completed = 1");
        $stmt->execute([$projectId, $currentStatusId]);
        $completedInStatus = (int)$stmt->fetchColumn();

        $newStatusId = null;

        if ($data['is_completed'] && $totalInStatus > 0 && $completedInStatus >= $totalInStatus) {
            // Auto-advance to next status
            $newStatusId = getNextStatusId($db, $currentStatusId);
            if ($newStatusId) {
                $stmt = $db->prepare("UPDATE projects SET status_id = ? WHERE id = ?");
                $stmt->execute([$newStatusId, $projectId]);
            }
        }

        $db->commit();

        respond([
            'stage_id' => $id,
            'is_completed' => $data['is_completed'],
            'new_status_id' => $newStatusId,
            'project_id' => $projectId,
        ]);
    } catch (Exception $e) {
        $db->rollBack();
        error('Failed to update stage: ' . $e->getMessage(), 500);
    }
}

error('Method not allowed', 405);
