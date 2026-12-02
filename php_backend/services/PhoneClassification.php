<?php
require_once __DIR__ . '/../models/Transaction.php';

/** Narrow phone edit: one ledger classification, no rule learning or taxonomy edits. */
class PhoneClassification {
    public static function revision(array $row): string {
        $values = [];
        foreach (['id','account_id','date','amount','description','memo','tag_id','category_id','segment_id','group_id','transfer_id'] as $key) {
            $values[$key] = isset($row[$key]) ? (string)$row[$key] : null;
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public static function get(int $id): array {
        $row = Transaction::get($id);
        if (!$row) throw new InvalidArgumentException('Transaction no longer exists.');
        $row['revision'] = self::revision($row);
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT origin FROM tags WHERE id = :id');
        $stmt->execute(['id' => $row['tag_id']]);
        $row['can_classify'] = $row['transfer_id'] === null
            && strtolower((string)$row['tag_name']) !== 'ignore' && $stmt->fetchColumn() !== 'system';
        $row['suggestions'] = $row['can_classify'] ? self::suggestions($row) : [];
        // Phone details have no need for bank identifiers.
        unset($row['sort_code'], $row['account_number'], $row['ofx_id'], $row['bank_ofx_id']);
        return $row;
    }

    /**
     * Up to four selectable tags for one-tap classification: tags already used
     * for the same merchant wording first, then recently used tags. Only active,
     * non-system, non-IGNORE tags qualify; nothing is created or learned. The
     * category and segment mirror Tag::searchOptions so a save's preview check
     * matches.
     */
    public static function suggestions(array $row, int $limit = 4): array {
        $db = Database::getConnection();
        $classification = 'SELECT t."id", t."name", ct."category_id", c."name" AS "category_name", c."segment_id", s."name" AS "segment_name" '
            . 'FROM "tags" t '
            . 'LEFT JOIN (SELECT "tag_id", MIN("category_id") AS "category_id" FROM "category_tags" GROUP BY "tag_id") ct ON ct."tag_id" = t."id" '
            . 'LEFT JOIN "categories" c ON c."id" = ct."category_id" '
            . 'LEFT JOIN "segments" s ON s."id" = c."segment_id" '
            . "WHERE t.\"status\" = 'active' AND t.\"origin\" <> 'system' AND LOWER(t.\"name\") <> 'ignore' AND t.\"id\" = :tag";
        $describe = $db->prepare($classification);
        $chosen = [];
        $add = static function (int $tagId, string $reason) use (&$chosen, $describe, $row): void {
            if (isset($chosen[$tagId]) || $tagId === (int)($row['tag_id'] ?? 0)) return;
            $describe->execute(['tag' => $tagId]);
            $tag = $describe->fetch(PDO::FETCH_ASSOC);
            if (!$tag) return;
            $tag['id'] = (int)$tag['id'];
            $tag['category_id'] = $tag['category_id'] === null ? null : (int)$tag['category_id'];
            $tag['segment_id'] = $tag['segment_id'] === null ? null : (int)$tag['segment_id'];
            $tag['reason'] = $reason;
            $chosen[$tagId] = $tag;
        };

        $description = trim((string)($row['description'] ?? ''));
        if ($description !== '') {
            $stmt = $db->prepare('SELECT "tag_id", COUNT(*) AS "uses", MAX("date") AS "latest" FROM "transactions" '
                . 'WHERE "tag_id" IS NOT NULL AND "transfer_id" IS NULL AND "id" <> :id AND LOWER(TRIM("description")) = LOWER(:description) '
                . 'GROUP BY "tag_id" ORDER BY COUNT(*) DESC, MAX("date") DESC LIMIT 10');
            $stmt->execute(['id' => (int)$row['id'], 'description' => $description]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $match) {
                if (count($chosen) >= min(3, $limit)) break;
                $uses = (int)$match['uses'];
                $add((int)$match['tag_id'], 'Used for this merchant ' . $uses . ($uses === 1 ? ' time' : ' times'));
            }
        }
        if (count($chosen) < $limit) {
            $stmt = $db->query('SELECT "tag_id", MAX("date") AS "latest" FROM "transactions" '
                . 'WHERE "tag_id" IS NOT NULL AND "transfer_id" IS NULL GROUP BY "tag_id" ORDER BY MAX("date") DESC, "tag_id" DESC LIMIT 20');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $recent) {
                if (count($chosen) >= $limit) break;
                $add((int)$recent['tag_id'], 'Recently used');
            }
        }
        return array_values($chosen);
    }

    /**
     * Untagged, non-transfer entries for the phone review flow, newest first.
     * The count matches the Overview's untagged figure; the ID list is bounded.
     */
    public static function reviewQueue(int $limit = 250): array {
        $db = Database::getConnection();
        $limit = max(1, min(250, $limit));
        $count = (int)$db->query('SELECT COUNT(*) FROM "transactions" WHERE "tag_id" IS NULL AND "transfer_id" IS NULL')->fetchColumn();
        $stmt = $db->prepare('SELECT "id" FROM "transactions" WHERE "tag_id" IS NULL AND "transfer_id" IS NULL ORDER BY "date" DESC, "id" DESC LIMIT :limit');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return ['total' => $count, 'ids' => array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))];
    }

    public static function save(int $id, int $tagId, string $revision, ?int $previewCategory, ?int $previewSegment): array {
        if ($id <= 0 || $tagId <= 0 || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            throw new InvalidArgumentException('Choose an existing tag and reopen the transaction if needed.');
        }
        $db = Database::getConnection();
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT id FROM transactions WHERE id = :id' . $lock);
            $stmt->execute(['id' => $id]);
            $source = self::get($id);
            if (!hash_equals($source['revision'], $revision)) throw new DomainException('This transaction changed. Reopen it before saving; your selection has been kept.');
            if (!$source['can_classify']) throw new InvalidArgumentException('Transfers, ignored entries and system classifications are protected.');
            $stmt = $db->prepare('SELECT id, status, origin, name FROM tags WHERE id = :id' . $lock);
            $stmt->execute(['id' => $tagId]);
            $tag = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$tag || $tag['status'] !== 'active' || $tag['origin'] === 'system' || strtolower($tag['name']) === 'ignore') {
                throw new InvalidArgumentException('Choose an active existing tag.');
            }
            $stmt = $db->prepare('SELECT category_id FROM category_tags WHERE tag_id = :id ORDER BY category_id' . $lock);
            $stmt->execute(['id' => $tagId]);
            $categoryValue = $stmt->fetchColumn();
            $category = $categoryValue === false ? null : (int)$categoryValue;
            $segment = null;
            if ($category !== null) {
                $stmt = $db->prepare('SELECT segment_id FROM categories WHERE id = :id' . $lock);
                $stmt->execute(['id' => $category]);
                $value = $stmt->fetchColumn();
                $segment = $value === false || $value === null ? null : (int)$value;
            }
            if ($category !== $previewCategory || $segment !== $previewSegment) {
                throw new DomainException('That tag’s category changed. Search and select the tag again before saving.');
            }
            $stmt = $db->prepare('UPDATE transactions SET tag_id = :tag, category_id = :category, segment_id = :segment WHERE id = :id');
            $stmt->execute(['tag' => $tagId, 'category' => $category, 'segment' => $segment, 'id' => $id]);
            $result = self::get($id);
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
}
