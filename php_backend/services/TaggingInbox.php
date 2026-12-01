<?php
require_once __DIR__ . '/../TagTaxonomyPattern.php';
require_once __DIR__ . '/PhoneClassification.php';

/** Merchant groups are navigation aids. Only an inspected batch can be classified. */
class TaggingInbox {
    public function __construct(private PDO $db) {}

    private function unmatched(string $query, bool $summarise, ?string $start = null, ?string $end = null): PDOStatement {
        $direction = 'CASE WHEN amount < 0 THEN -1 WHEN amount > 0 THEN 1 ELSE 0 END';
        $fields = $summarise
            ? "description, memo, $direction AS amount, COUNT(*) AS entries, SUM(amount) AS total, MAX(date) AS date"
            : 'id, account_id, date, amount, description, memo, category_id, segment_id, group_id';
        $sql = "SELECT $fields FROM transactions WHERE tag_id IS NULL AND transfer_id IS NULL";
        $params = [];
        if ($query !== '') {
            $sql .= " AND LOWER(COALESCE(description, '') || ' ' || COALESCE(memo, '')) LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        if ($start !== null) {
            $sql .= ' AND date BETWEEN ? AND ?';
            array_push($params, $start, $end);
        }
        $stmt = $this->db->prepare($sql . ($summarise ? " GROUP BY description, memo, $direction" : ' ORDER BY id'));
        $stmt->execute($params);
        return $stmt;
    }

    private static function pattern(array $row): array {
        $phrase = TagTaxonomyPattern::reviewPhrase((string)$row['description'], $row['memo']);
        $direction = $row['amount'] < 0 ? 'outgoing' : ($row['amount'] > 0 ? 'incoming' : 'zero');
        return [$phrase, $direction, hash('sha256', $direction . '|' . $phrase)];
    }

    public function groups(string $query, int $limit, ?string $start = null, ?string $end = null): array {
        $groups = [];
        $stmt = $this->unmatched($query, true, $start, $end);
        while ($row = $stmt->fetch()) {
            [$phrase, $direction, $key] = self::pattern($row);
            $groups[$key] ??= ['key' => $key, 'phrase' => $phrase, 'direction' => $direction, 'transaction_count' => 0,
                'latest_date' => '', 'total_amount' => 0];
            $groups[$key]['transaction_count'] += (int)$row['entries'];
            $groups[$key]['latest_date'] = max($groups[$key]['latest_date'], (string)$row['date']);
            $groups[$key]['total_amount'] += (float)$row['total'];
        }
        usort($groups, fn($a, $b) => $b['transaction_count'] <=> $a['transaction_count']
            ?: strcmp($b['latest_date'], $a['latest_date']) ?: strcmp($a['key'], $b['key']));
        return array_slice($groups, 0, $limit);
    }

    public function preview(string $key, string $query): array {
        $stmt = $this->unmatched($query, false);
        $rows = [];
        while ($row = $stmt->fetch()) {
            if (self::pattern($row)[2] !== $key) continue;
            $rows[] = ['id' => (int)$row['id'], 'revision' => PhoneClassification::revision($row),
                'date' => $row['date'], 'description' => $row['description'], 'memo' => $row['memo'], 'amount' => $row['amount']];
            if (count($rows) === 250) break;
        }
        return $rows;
    }

    public function resolve(array $evidence, int $tagId): array {
        if (!$evidence || count($evidence) > 250) throw new InvalidArgumentException('Review up to 250 transactions first.');
        $this->db->beginTransaction();
        try {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $this->db->exec('LOCK TABLE tags, categories, category_tags, transactions IN SHARE ROW EXCLUSIVE MODE');
            }
            $target = $this->db->prepare("SELECT t.id, ct.category_id, c.segment_id FROM tags t LEFT JOIN category_tags ct ON ct.tag_id=t.id
                LEFT JOIN categories c ON c.id=ct.category_id WHERE t.id=? AND t.status='active' AND t.origin <> 'system' AND LOWER(TRIM(t.name)) <> 'ignore'");
            $target->execute([$tagId]);
            $tag = $target->fetch();
            if (!$tag) throw new InvalidArgumentException('Choose an active reporting tag.');
            $read = $this->db->prepare('SELECT * FROM transactions WHERE id=? AND tag_id IS NULL AND transfer_id IS NULL');
            $write = $this->db->prepare('UPDATE transactions SET tag_id=?, category_id=?, segment_id=? WHERE id=? AND tag_id IS NULL AND transfer_id IS NULL');
            foreach ($evidence as $item) {
                $read->execute([(int)($item['id'] ?? 0)]);
                $row = $read->fetch();
                if (!$row || !hash_equals(PhoneClassification::revision($row), (string)($item['revision'] ?? ''))) {
                    throw new InvalidArgumentException('These transactions changed. Reopen the group to review the current entries.');
                }
                $write->execute([$tagId, $tag['category_id'], $tag['segment_id'], $row['id']]);
            }
            $this->db->commit();
            return ['tagged' => count($evidence)];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function audit(): array {
        $today = new DateTimeImmutable('today');
        $start = $today->modify('-89 days')->format('Y-m-d');
        $end = $today->format('Y-m-d');
        $scope = " FROM transactions tx LEFT JOIN tags t ON t.id=tx.tag_id WHERE tx.transfer_id IS NULL
            AND LOWER(TRIM(COALESCE(t.name,''))) <> 'ignore' AND tx.date BETWEEN ? AND ?";
        $counts = $this->db->prepare('SELECT COUNT(*) AS eligible, COUNT(tx.tag_id) AS tagged' . $scope);
        $counts->execute([$start, $end]);
        $sample = $this->db->prepare('SELECT tx.id, tx.date, tx.amount, tx.description, tx.memo, t.name AS tag' . $scope . ' AND tx.tag_id IS NOT NULL ORDER BY RANDOM() LIMIT 30');
        $sample->execute([$start, $end]);
        $rules = $this->db->query("SELECT a.alias, a.direction, a.support_count, t.name FROM tag_aliases a JOIN tags t ON t.id=a.tag_id
            WHERE a.active=1 AND t.status='active' AND a.match_type='contains' AND (a.alias_normalized NOT LIKE '% %' OR LOWER(a.alias) IN ('card payment','direct debit','faster payment','debit card','standing order'))
            ORDER BY a.support_count DESC, a.id LIMIT 15")->fetchAll();
        $keywords = $this->db->query("SELECT keyword, name FROM tags WHERE status='active' AND TRIM(COALESCE(keyword,'')) <> '' ORDER BY name")->fetchAll();
        $keywordCounts = [];
        if ($keywords) {
            $ledger = $this->db->prepare('SELECT tx.description, tx.memo, tx.amount' . $scope);
            $ledger->execute([$start, $end]);
            while ($row = $ledger->fetch()) {
                $text = Tag::buildMatchText((string)$row['description'], $row['memo']);
                $matching = array_filter($keywords, fn($k) => stripos($text, $k['keyword']) !== false);
                if (!$matching) continue;
                $decision = null;
                Tag::findMatch($text, (float)$row['amount'], $decision);
                if (($decision['source'] ?? '') === 'alias') continue;
                foreach ($matching as $keyword) {
                    $name = $keyword['name'];
                    $keywordCounts[$name] ??= ['name' => $name, 'keyword' => $keyword['keyword'], 'count' => 0, 'examples' => []];
                    $keywordCounts[$name]['count']++;
                    if (count($keywordCounts[$name]['examples']) < 3) $keywordCounts[$name]['examples'][] = $text;
                }
            }
        }
        return ['start' => $start, 'end' => $end, 'counts' => $counts->fetch(), 'sample' => $sample->fetchAll(),
            'keywords' => array_values($keywordCounts), 'patterns' => $this->groups('', 10, $start, $end), 'rules' => $rules];
    }
}
