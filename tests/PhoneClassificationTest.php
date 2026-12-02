<?php
require_once __DIR__ . '/../php_backend/services/PhoneClassification.php';
$phoneTag = Tag::create('Phone classification test');
$phoneCategory = Category::create('Phone category');
$db->prepare('UPDATE categories SET segment_id = 1 WHERE id = ?')->execute([$phoneCategory]);
CategoryTag::add($phoneCategory, $phoneTag);
$db->exec("INSERT INTO transactions (account_id,date,amount,description,memo) VALUES (1,'2026-10-01',-9.45,'PHONE TEST MERCHANT','Preserved memo')");
$phoneId = (int)$db->lastInsertId();
$db->exec("INSERT INTO transactions (account_id,date,amount,description) VALUES (1,'2026-10-01',-9.45,'PHONE TEST MERCHANT')");
$phoneOtherId = (int)$db->lastInsertId();
$phoneBefore = PhoneClassification::get($phoneId);
$phoneRulesBefore = (int)$db->query('SELECT COUNT(*) FROM tag_aliases')->fetchColumn();
$phoneSaved = PhoneClassification::save($phoneId, $phoneTag, $phoneBefore['revision'], $phoneCategory, 1);
assertEqual($phoneTag, (int)$phoneSaved['tag_id'], 'Phone classification saves the chosen existing tag');
assertEqual($phoneCategory, (int)$phoneSaved['category_id'], 'Phone classification derives the canonical category');
assertEqual(1, (int)$phoneSaved['segment_id'], 'Phone classification derives the category segment');
foreach (['account_id','date','amount','description','memo','group_id','transfer_id'] as $key) {
    assertEqual($phoneBefore[$key], $phoneSaved[$key], 'Phone classification preserves ' . $key);
}
assertEqual(null, Transaction::get($phoneOtherId)['tag_id'], 'Phone save does not classify other matching merchants');
assertEqual($phoneRulesBefore, (int)$db->query('SELECT COUNT(*) FROM tag_aliases')->fetchColumn(), 'Phone save does not create a merchant rule');
try { PhoneClassification::save($phoneId, $phoneTag, $phoneBefore['revision'], $phoneCategory, 1); $phoneRejected=false; }
catch (DomainException $e) { $phoneRejected=true; }
assertEqual(true, $phoneRejected, 'Phone rejects stale transaction evidence');
try { PhoneClassification::save($phoneId, $phoneTag, $phoneSaved['revision'], null, null); $phoneRejected=false; }
catch (DomainException $e) { $phoneRejected=true; }
assertEqual(true, $phoneRejected, 'Phone rejects a stale or forged classification preview');
assertEqual($phoneSaved['revision'], PhoneClassification::get($phoneId)['revision'], 'Rejected phone save rolls back without mutation');
foreach (['transfer_id = 999', 'tag_id = ' . Tag::getIgnoreId()] as $protection) {
    $db->exec('UPDATE transactions SET transfer_id = NULL, tag_id = NULL WHERE id = ' . $phoneOtherId);
    $db->exec('UPDATE transactions SET ' . $protection . ' WHERE id = ' . $phoneOtherId);
    $protected = PhoneClassification::get($phoneOtherId);
    assertEqual(false, $protected['can_classify'], 'Phone marks protected transactions as read only');
    try { PhoneClassification::save($phoneOtherId, $phoneTag, $protected['revision'], $phoneCategory, 1); $phoneRejected=false; }
    catch (InvalidArgumentException $e) { $phoneRejected=true; }
    assertEqual(true, $phoneRejected, 'Phone refuses protected classification writes');
}
$ordinaryOptions = Tag::searchOptions('ignore',20,true,true);
assertEqual([], $ordinaryOptions, 'Phone picker excludes protected IGNORE tags');
$db->prepare("UPDATE tags SET status = 'deprecated' WHERE id = ?")->execute([$phoneTag]);
try { PhoneClassification::save($phoneId, $phoneTag, $phoneSaved['revision'], $phoneCategory, 1); $phoneRejected=false; }
catch (InvalidArgumentException $e) { $phoneRejected=true; }
assertEqual(true, $phoneRejected, 'Phone rejects a tag retired after selection');

// Suggested tags: same-merchant history first, then recent tags; protected and
// retired tags never appear, and suggestions match what a save will accept.
$db->prepare("UPDATE tags SET status = 'active' WHERE id = ?")->execute([$phoneTag]);
$db->exec('UPDATE transactions SET transfer_id = NULL, tag_id = NULL, category_id = NULL, segment_id = NULL WHERE id = ' . $phoneOtherId);
$db->exec("INSERT INTO transactions (account_id,date,amount,description,tag_id) VALUES (1,'2026-10-02',-4.20,'phone test merchant'," . $phoneTag . ")");
$suggestTarget = PhoneClassification::get($phoneOtherId);
$suggested = $suggestTarget['suggestions'];
assertEqual(true, count($suggested) >= 1 && count($suggested) <= 4, 'Phone offers between one and four suggested tags');
assertEqual($phoneTag, $suggested[0]['id'] ?? null, 'Phone suggests the tag already used for the same merchant first');
assertEqual(true, str_starts_with((string)($suggested[0]['reason'] ?? ''), 'Used for this merchant'), 'Phone explains a same-merchant suggestion');
assertEqual($phoneCategory, $suggested[0]['category_id'] ?? null, 'Phone suggestion carries the category a save will check');
assertEqual(false, in_array(Tag::getIgnoreId(), array_column($suggested, 'id'), true), 'Phone never suggests the IGNORE tag');
$suggestedSave = PhoneClassification::save($phoneOtherId, $suggested[0]['id'], $suggestTarget['revision'], $suggested[0]['category_id'], $suggested[0]['segment_id']);
assertEqual($phoneTag, (int)$suggestedSave['tag_id'], 'Phone saves a suggested tag through the normal checks');
$db->prepare("UPDATE tags SET status = 'deprecated' WHERE id = ?")->execute([$phoneTag]);
$db->exec('UPDATE transactions SET tag_id = NULL, category_id = NULL, segment_id = NULL WHERE id = ' . $phoneOtherId);
assertEqual(false, in_array($phoneTag, array_column(PhoneClassification::get($phoneOtherId)['suggestions'], 'id'), true), 'Phone does not suggest a retired tag');

// Review queue: untagged non-transfer entries, newest first, matching the Overview count.
$queue = PhoneClassification::reviewQueue();
$expectedUntagged = (int)$db->query('SELECT COUNT(*) FROM transactions WHERE tag_id IS NULL AND transfer_id IS NULL')->fetchColumn();
assertEqual($expectedUntagged, $queue['total'], 'Phone review count matches untagged non-transfer entries');
assertEqual(true, in_array($phoneOtherId, $queue['ids'], true), 'Phone review queue includes an untagged entry');
assertEqual(false, in_array($phoneId, $queue['ids'], true), 'Phone review queue omits tagged entries');
$db->exec("INSERT INTO transactions (account_id,date,amount,description,transfer_id) VALUES (1,'2026-10-03',-1.00,'PHONE TRANSFER',998)");
$transferId = (int)$db->lastInsertId();
assertEqual(false, in_array($transferId, PhoneClassification::reviewQueue()['ids'], true), 'Phone review queue omits transfers');
assertEqual([], PhoneClassification::get($transferId)['suggestions'], 'Protected entries carry no suggested tags');
assertEqual(true, count(PhoneClassification::reviewQueue(5)['ids']) <= 5, 'Phone review queue respects its bound');
