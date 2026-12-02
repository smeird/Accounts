<?php
// API endpoint to search transactions across all fields.
require_once __DIR__ . '/../auth.php';
require_api_auth();
require_once __DIR__ . '/../models/Log.php';
require_once __DIR__ . '/../models/Transaction.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
require_once __DIR__ . '/../services/TransactionEvidence.php';
$recent = ($_GET['recent'] ?? '') === '1';
$classificationGaps = ($_GET['gaps'] ?? '') === '1';
$evidence = null;
$page = array_key_exists('page', $_GET) ? filter_var($_GET['page'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]) : null;
if ($page === false) { http_response_code(400); echo json_encode(['error'=>'A valid transaction page is required']); exit; }

$value = $_GET['value'] ?? '';
$amount = isset($_GET['amount']) ? $_GET['amount'] : null;
$min = isset($_GET['min_amount']) ? $_GET['min_amount'] : null;
$max = isset($_GET['max_amount']) ? $_GET['max_amount'] : null;
$start = isset($_GET['start']) && $_GET['start'] !== '' ? (string)$_GET['start'] : null;
$end = isset($_GET['end']) && $_GET['end'] !== '' ? (string)$_GET['end'] : null;
$calendarMonth = ($_GET['calendar_month'] ?? '') === '1';
if ($calendarMonth) {
    // The phone's month view defaults to the current calendar month and may
    // step back to an earlier one with month=YYYY-MM, never into the future.
    $currentMonth = new DateTimeImmutable('first day of this month 00:00');
    $monthNow = $currentMonth;
    $requestedMonth = (string)($_GET['month'] ?? '');
    if ($requestedMonth !== '') {
        $parsed = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $requestedMonth) ? DateTimeImmutable::createFromFormat('!Y-m-d', $requestedMonth . '-01') : false;
        if (!$parsed || $parsed > $currentMonth) { http_response_code(400); echo json_encode(['error'=>'Choose a month up to the current month.']); exit; }
        $monthNow = $parsed;
    }
    $start=$monthNow->format('Y-m-01'); $end=$monthNow->format('Y-m-t');
}
$dimension = isset($_GET['dimension']) && $_GET['dimension'] !== '' ? (string)$_GET['dimension'] : null;
$dimensionId = isset($_GET['dimension_id']) && $_GET['dimension_id'] !== '' ? (int)$_GET['dimension_id'] : null;
$unclassified = isset($_GET['unclassified']) && $_GET['unclassified'] === '1';
$includeUnclassified = isset($_GET['include_unclassified']) && $_GET['include_unclassified'] === '1';
$spendingOnly = isset($_GET['spending_only']) && $_GET['spending_only'] === '1';
$direction = isset($_GET['direction']) && $_GET['direction'] !== '' ? (string)$_GET['direction'] : null;
$transferScope = isset($_GET['transfer_scope']) ? (string)$_GET['transfer_scope'] : 'include';
$ignoredScope = isset($_GET['ignored_scope']) ? (string)$_GET['ignored_scope'] : 'exclude';
$groupId = isset($_GET['group_id']) && $_GET['group_id'] !== '' ? filter_var($_GET['group_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
if ($groupId === false) {
    http_response_code(400); echo json_encode(['error' => 'A valid group ID is required']); exit;
}
$accountId = isset($_GET['account_id']) && $_GET['account_id'] !== '' ? (int)$_GET['account_id'] : null;
$dimensionIds = isset($_GET['dimension_ids']) && $_GET['dimension_ids'] !== '' ? explode(',', (string)$_GET['dimension_ids']) : [];
$transactionIds = isset($_GET['transaction_ids']) && $_GET['transaction_ids'] !== '' ? explode(',', (string)$_GET['transaction_ids']) : [];
$exactDescription = array_key_exists('description_exact', $_GET) ? (string)$_GET['description_exact'] : null;
$exactMemo = array_key_exists('memo_exact', $_GET) ? (string)$_GET['memo_exact'] : null;
$compareStart = isset($_GET['compare_start']) && $_GET['compare_start'] !== '' ? (string)$_GET['compare_start'] : null;
$compareEnd = isset($_GET['compare_end']) && $_GET['compare_end'] !== '' ? (string)$_GET['compare_end'] : null;
$all = isset($_GET['all']) && $_GET['all'] === '1';
if ($page !== null && ($recent || $compareStart !== null || $compareEnd !== null)) {
    http_response_code(400); echo json_encode(['error'=>'Recent-only and comparison searches use the full website. Remove those modes for paginated history.']); exit;
}

if ($amount !== null) {
    $min = $max = $amount;
}

if ($value === '' && $min === null && $max === null && $dimension === null && $accountId === null
    && $groupId === null && !$transactionIds && $exactDescription === null && $exactMemo === null && $direction === null
    && $start === null && $end === null && !$all && !$recent && !$classificationGaps && empty($_GET['evidence'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Search value or amount range is required']);
    exit;
}

if ($direction !== null && !in_array($direction, ['income', 'spending', 'all'], true)) {
    http_response_code(400); echo json_encode(['error' => 'Unsupported transaction direction']); exit;
}
if (!in_array($transferScope, ['include', 'exclude', 'only'], true)
    || !in_array($ignoredScope, ['include', 'exclude', 'only'], true)) {
    http_response_code(400); echo json_encode(['error' => 'Unsupported transaction inclusion scope']); exit;
}
if ($accountId !== null && $accountId <= 0) {
    http_response_code(400); echo json_encode(['error' => 'A valid account ID is required']); exit;
}
$normaliseIds = static function (array $values, int $limit, string $label): array {
    $ids = [];
    foreach ($values as $value) {
        if ($value === '' || !ctype_digit((string)$value) || (int)$value <= 0) {
            throw new InvalidArgumentException("Invalid $label ID");
        }
        $ids[(int)$value] = (int)$value;
    }
    if (count($ids) > $limit) throw new InvalidArgumentException("Too many $label IDs");
    return array_values($ids);
};
try {
    $dimensionIds = $normaliseIds($dimensionIds, 100, 'dimension');
    $transactionIds = $normaliseIds($transactionIds, 250, 'transaction');
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['error' => $e->getMessage()]); exit;
}

if ($dimension !== null && !in_array($dimension, ['category', 'segment', 'group', 'tag'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Unsupported search dimension']);
    exit;
}
if ($dimension !== null && !$unclassified && !$dimensionIds && ($dimensionId === null || $dimensionId <= 0)) {
    http_response_code(400);
    echo json_encode(['error' => 'A valid search dimension ID is required']);
    exit;
}

foreach (['start' => $start, 'end' => $end, 'compare_start' => $compareStart, 'compare_end' => $compareEnd] as $label => $date) {
    if ($date !== null) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            http_response_code(400);
            echo json_encode(['error' => "Invalid $label date"]);
            exit;
        }
    }
}
if ($start !== null && $end !== null && $start > $end) {
    http_response_code(400);
    echo json_encode(['error' => 'The start date must be before the end date']);
    exit;
}
if (($compareStart === null) !== ($compareEnd === null) || ($compareStart !== null && $compareStart > $compareEnd)) {
    http_response_code(400); echo json_encode(['error' => 'A valid comparison date range is required']); exit;
}

try {
    if (!empty($_GET['evidence'])) {
        $evidence = TransactionEvidence::page((string)$_GET['evidence'], (int)($_GET['evidence_page'] ?? 1));
        $transactionIds = $evidence['ids'];
    }
    $search = static function ($rangeStart, $rangeEnd) use ($value, $min, $max, $dimension, $dimensionId, $unclassified, $spendingOnly, $direction, $transferScope, $ignoredScope, $accountId, $dimensionIds, $transactionIds, $exactDescription, $exactMemo, $includeUnclassified, $groupId, $recent, $classificationGaps, $page) {
        $filters = [
            'value'=>$value,'minAmount'=>$min !== null ? (float)$min : null,
            'maxAmount'=>$max !== null ? (float)$max : null,'start'=>$rangeStart,'end'=>$rangeEnd,
            'dimension'=>$dimension,'dimensionId'=>$dimensionId,'unclassified'=>$unclassified,
            'spendingOnly'=>$spendingOnly,'direction'=>$direction,'transferScope'=>$transferScope,
            'ignoredScope'=>$ignoredScope,'accountId'=>$accountId,'dimensionIds'=>$dimensionIds,
            'transactionIds'=>$transactionIds,'exactDescription'=>$exactDescription,'exactMemo'=>$exactMemo,
            'includeUnclassified'=>$includeUnclassified,'groupId'=>$groupId,'classificationGaps'=>$classificationGaps
        ];
        if ($page !== null) return Transaction::searchPage($filters, $page, 50, ($_GET['include_categories'] ?? '') === '1');
        return Transaction::search(...array_merge($filters, ['limit'=>$recent ? 100 : null]));
    };
    $matched = $search($start, $end);
    $results = $page !== null ? $matched['rows'] : $matched;
    $total = 0.0;
    foreach ($results as $row) {
        if ($row['transfer_id'] === null) {
            $total += (float)$row['amount'];
        }
    }
    $payload = ['results' => $results, 'total' => $page !== null ? $matched['summary']['non_transfer_total'] : $total, 'recent' => $recent];
    if ($calendarMonth) {
        $firstDate = Database::getConnection()->query('SELECT MIN("date") FROM "transactions"')->fetchColumn();
        $payload['period']=['start'=>$start,'end'=>$end,'label'=>$monthNow->format('F Y'),'month'=>$monthNow->format('Y-m'),
            'current_month'=>$currentMonth->format('Y-m'),'first_month'=>$firstDate ? substr((string)$firstDate,0,7) : $currentMonth->format('Y-m'),
            'is_current'=>$monthNow == $currentMonth];
    }
    if ($page !== null) { $payload['pagination']=$matched['pagination']; $payload['summary']=$matched['summary']; }
    if (isset($matched['categories'])) $payload['categories']=$matched['categories'];
    if ($evidence) $payload['evidence'] = array_diff_key($evidence, ['ids'=>true]);
    if ($compareStart !== null) {
        $comparisonMatch = $search($compareStart, $compareEnd);
        $comparison = $page !== null ? $comparisonMatch['rows'] : $comparisonMatch;
        $comparisonTotal = 0.0;
        foreach ($comparison as $row) if ($row['transfer_id'] === null) $comparisonTotal += (float)$row['amount'];
        $payload['comparison_results'] = $comparison;
        $payload['comparison_total'] = $comparisonTotal;
        $payload['comparison'] = ['start' => $compareStart, 'end' => $compareEnd];
    }
    echo json_encode($payload);
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
?>
