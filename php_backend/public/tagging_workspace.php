<?php
require_once __DIR__ . '/../auth.php';
require_api_auth();
require_once __DIR__ . '/../services/TaggingWorkspaceService.php';
require_once __DIR__ . '/../models/Log.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
$service = new TaggingWorkspaceService();
$inbox = new TaggingInbox(Database::getConnection());

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['audit'])) { echo json_encode($inbox->audit()); exit; }
        $query = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 150);
        if (isset($_GET['pattern'])) { echo json_encode(['rows' => $inbox->preview((string)$_GET['pattern'], $query)]); exit; }
        if (isset($_GET['inbox'])) { echo json_encode(['inbox' => $inbox->groups($query, 100)]); exit; }
        if (isset($_GET['similar'])) {
            echo json_encode(['tags' => $service->similarTags(mb_substr((string)($_GET['q'] ?? ''), 0, 100))]);
            exit;
        }
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
        echo json_encode($service->snapshot($limit));
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }

    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = (string)($data['action'] ?? '');
    if ($action === 'create_tag') {
        $result = $service->createTag(
            (string)($data['name'] ?? ''),
            isset($data['description']) ? (string)$data['description'] : null,
            isset($data['category_id']) && $data['category_id'] !== '' ? (int)$data['category_id'] : null,
            (string)($data['reporting_reason'] ?? ''),
            !empty($data['confirm_similar'])
        );
    } elseif ($action === 'update_tag') {
        $result = $service->updateTag(
            (int)($data['id'] ?? 0),
            (string)($data['name'] ?? ''),
            isset($data['description']) ? (string)$data['description'] : null,
            isset($data['category_id']) && $data['category_id'] !== '' ? (int)$data['category_id'] : null
        );
    } elseif ($action === 'approve_for_ai') {
        $result = $service->approveForAi((int)($data['id'] ?? 0));
    } elseif ($action === 'retire_tag') {
        $result = $service->retireTag((int)($data['id'] ?? 0));
    } elseif ($action === 'merge_tag') {
        $result = $service->mergeTag((int)($data['source_id'] ?? 0), (int)($data['target_id'] ?? 0));
    } elseif ($action === 'resolve_inbox') {
        $result = $inbox->resolve($data['rows'] ?? [], (int)($data['tag_id'] ?? 0));
        if (!empty($data['suggest_rule'])) {
            require_once __DIR__ . '/../services/AiTransactionTagger.php';
            $row = Transaction::get((int)$data['rows'][0]['id']);
            $result['suggestion'] = $row && (int)$row['tag_id'] === (int)$data['tag_id']
                ? AiTransactionTagger::forSession()->suggestManualRule($row, (int)$data['tag_id']) : null;
        }
    } elseif ($action === 'start_fresh') {
        $result = $service->startFresh(
            (string)($data['confirmation'] ?? ''),
            isset($_SESSION['username']) ? (string)$_SESSION['username'] : null
        );
    } else {
        throw new InvalidArgumentException('Unknown tagging action.');
    }

    Log::write('Tagging workspace action ' . $action . ': ' . json_encode($result));
    echo json_encode(['status' => 'ok', 'result' => $result]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    Log::write('Tagging workspace error: ' . $e->getMessage(), 'ERROR');
    echo json_encode(['error' => 'The tagging change could not be completed safely.']);
}
?>
