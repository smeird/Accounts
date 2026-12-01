<?php
// API endpoint to update tag, category, and group of a transaction.
require_once __DIR__ . '/../auth.php';
require_api_auth();
require_once __DIR__ . '/../models/Transaction.php';
require_once __DIR__ . '/../models/Tag.php';
require_once __DIR__ . '/../models/CategoryTag.php';
require_once __DIR__ . '/../models/Segment.php';
require_once __DIR__ . '/../models/TransactionGroup.php';
require_once __DIR__ . '/../models/Log.php';

require_once __DIR__ . '/../services/AiTransactionTagger.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
Log::write('update_transaction payload: ' . json_encode($data));
$transactionId = $data['transaction_id'] ?? null;
$accountId = $data['account_id'] ?? null;
$description = $data['description'] ?? null;
$tagId = $data['tag_id'] ?? null;
$tagName = $data['tag_name'] ?? null;
$categoryId = $data['category_id'] ?? null;
$groupId = $data['group_id'] ?? null;

if (!$transactionId || !$accountId || !$description) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid parameters']);
    exit;
}

$db = Database::getConnection();
try {
    $db->beginTransaction();
    $sourceTransaction = Transaction::get((int)$transactionId);
    if (!$sourceTransaction || (int)$sourceTransaction['account_id'] !== (int)$accountId) {
        throw new InvalidArgumentException('Transaction does not belong to the supplied account');
    }
    if (isset($data['review_token'])) {
        require_once __DIR__ . '/../services/TransactionEvidence.php';
        $evidence = TransactionEvidence::page((string)$data['review_token'], 1, 'review');
        $position = filter_var($data['review_position'] ?? null, FILTER_VALIDATE_INT);
        if ($position === false || !isset($evidence['ids'][$position]) || $evidence['ids'][$position] !== (int)$transactionId
            || $sourceTransaction['transfer_id'] !== null || (int)$sourceTransaction['tag_id'] === Tag::getIgnoreId()) {
            throw new InvalidArgumentException('This review has changed. Return to results to start a fresh review; your edits remain here.');
        }
    }
    $tagChanged = false;
    $categoryChanged = false;
    $mappingChanged = false;

    if ($groupId !== null) {

        $newGroup = $groupId === '' ? null : (int)$groupId;
        Log::write('Attempting group update for transaction ' . $transactionId . ' to ' . ($newGroup === null ? 'NULL' : $newGroup));
        $saved = Transaction::setGroup((int)$transactionId, $newGroup);
        Log::write('setGroup result for transaction ' . $transactionId . ': ' . ($saved ? 'success' : 'failure'));
        if (!$saved) {
            Log::write('Failed to update group for transaction ' . $transactionId, 'ERROR');
            throw new Exception('Failed to update group');
        }

        $groupName = 'NULL';
        if ($newGroup !== null) {
            $group = TransactionGroup::find($newGroup);
            $groupName = $group ? $group['name'] : $newGroup;
        }
        Log::write('Updated group for transaction ' . $transactionId . ' to ' . $groupName);

    }
    if ($tagId !== null || $tagName) {
        if (!$tagId && $tagName) {
            $existing = Tag::getActiveIdByName($tagName);
            if ($existing === null) {
                $tagId = Tag::create($tagName);
                Log::write("Created tag $tagName");
            } else {
                $tagId = $existing;
                Log::write("Reused existing tag $tagName via normalized lookup");
            }
        }
        if (!Tag::isActiveId((int)$tagId)) {
            throw new InvalidArgumentException('Choose an active canonical tag.');
        }
        Transaction::setTag((int)$transactionId, (int)$tagId);

        $tagChanged = true;
    }

    if ($categoryId !== null) {
        $newCategory = $categoryId === '' ? null : (int)$categoryId;
        if ($tagId) {
            $current = CategoryTag::getCategoryId((int)$tagId);
            if ($current !== $newCategory) {
                CategoryTag::assign($newCategory, (int)$tagId);
                $mappingChanged = true;
            }
        }
        Transaction::setCategory((int)$transactionId, $newCategory);
        $categoryChanged = true;
    }

    $categorised = ($tagChanged || $categoryChanged) ? CategoryTag::applyToAccountTransactions((int)$accountId, (int)$transactionId) : 0;
    $segmented = ($tagChanged || $categoryChanged) ? Segment::applyToTransactions($mappingChanged ? null : (int)$transactionId, $mappingChanged ? (int)$tagId : null) : 0;

    $db->commit();
    echo json_encode([
        'status' => 'ok',
        'tag_id' => $tagId ? (int)$tagId : null,
        'group_id' => $groupId === '' ? null : ($groupId !== null ? (int)$groupId : null),
        'rule_suggestion' => $tagId && (int)$sourceTransaction['tag_id'] !== (int)$tagId
            ? AiTransactionTagger::forSession()->suggestManualRule($sourceTransaction, (int)$tagId) : null,
        'auto_tagged' => 0,
        'auto_categorised' => $categorised,
        'auto_segmented' => $segmented
    ]);
} catch (InvalidArgumentException $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(400); echo json_encode(['error'=>$e->getMessage()]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(500);
    Log::write('Update transaction error: ' . $e->getMessage(), 'ERROR');
    echo json_encode(['error' => 'Server error']);
}
?>
