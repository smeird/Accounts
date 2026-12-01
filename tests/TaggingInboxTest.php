<?php
$inbox = new TaggingInbox($db);
$inboxTag = Tag::create('Inbox regression tag');
$insert = $db->prepare("INSERT INTO transactions (account_id, date, amount, description, memo) VALUES (1, CURRENT_DATE, ?, 'CARD PAYMENT', ?)");
foreach ([-10, -20, 15] as $i => $amount) $insert->execute([$amount, 'Inbox Merchant Prime Ref ' . (100 + $i)]);
$insert->execute([-10, 'Inbox Merchant Shopping']);
$groups = $inbox->groups('inbox merchant prime', 10);
assertEqual(2, count($groups), 'Inbox separates refunds from purchases');
assertEqual(2, $groups[0]['transaction_count'], 'Inbox groups varying merchant references');
$rows = $inbox->preview($groups[0]['key'], '');
assertEqual(2, count($rows), 'Inbox preview shows individual originals');
$insert->execute([-30, 'Inbox Merchant Prime Ref 555']);
$changed = $rows[1]['id'];
$db->exec("UPDATE transactions SET memo='Inbox Merchant Prime Revised' WHERE id=$changed");
try {
    $inbox->resolve($rows, $inboxTag);
    $stale = false;
} catch (InvalidArgumentException $e) { $stale = true; }
assertEqual(true, $stale, 'Inbox rejects stale evidence');
assertEqual(0, (int)$db->query("SELECT COUNT(*) FROM transactions WHERE tag_id=$inboxTag")->fetchColumn(), 'Stale later entry rolls back earlier assignments');
$inbox->resolve([$rows[0]], $inboxTag);
assertEqual(1, (int)$db->query("SELECT COUNT(*) FROM transactions WHERE tag_id=$inboxTag")->fetchColumn(), 'Inbox tags only selected entries, preserving late arrivals');
assertEqual(0, (int)$db->query("SELECT COUNT(*) FROM tag_aliases WHERE tag_id=$inboxTag")->fetchColumn(), 'Inbox classification creates no rule');
$audit = $inbox->audit();
assertEqual(true, $audit['counts']['eligible'] >= $audit['counts']['tagged'] && count($audit['sample']) <= 30, 'Audit returns coverage and bounded review sample');

assertEqual('amazon prime', TagTaxonomyPattern::reviewPhrase('Amazon', 'Prime ref 7811'), 'Inbox preserves a meaningful memo qualifier');
assertEqual('amazon shopping', TagTaxonomyPattern::reviewPhrase('Amazon', 'Shopping ref 7812'), 'Distinct memo purposes remain separate');
$manualSource = Transaction::get($rows[0]['id']);
$manualProposal = $manualRules->suggestManualRule($manualSource, $inboxTag);
$futurePreview = $manualRules->previewRule($manualProposal['token'], 'inbox merchant prime');
assertEqual(0, $futurePreview['apply_now'], 'Manual rule preview separates future use from current ledger changes');
$manualRules->approveRule($manualProposal['token'], true, $futurePreview['preview_token']);
assertEqual(1, (int)$db->query("SELECT COUNT(*) FROM transactions WHERE tag_id=$inboxTag")->fetchColumn(), 'Explicit rule approval preserves all unselected entries');
assertEqual($inboxTag, Tag::findMatch('CARD PAYMENT Inbox Merchant Prime Ref 778', -10), 'Approved merchant rule is available for a later outgoing payment');
assertEqual(null, Tag::findMatch('CARD PAYMENT Inbox Merchant Prime Ref 778', 10), 'Reviewed outgoing rule does not tag a refund');
