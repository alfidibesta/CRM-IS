<?php
/**
 * Documents behind a record: an issue, an EDLP exception or an OT finding can
 * cite the policies and SOPs it was handled under.
 *
 * A link is pinned to the revision that was in force when it was made — the
 * revision id, its number and its version text are copied onto the link — so
 * editing a document later does not rewrite what a closed record was judged
 * against. `documents` is the SOP library; the link only points at it.
 */
declare(strict_types=1);

/** Record types that can cite documents: key => label. */
function sop_link_types(): array
{
    return ['issue' => 'Issue', 'exception' => 'Exception', 'otv' => 'Vulnerability'];
}

/** The type key, or '' when it is not one of the three registers. */
function sop_link_type(string $type): string
{
    return array_key_exists($type, sop_link_types()) ? $type : '';
}

/** Editing the record is what allows linking; there is no separate permission. */
function sop_link_permission(string $type): string
{
    return ['issue' => 'issue.update', 'exception' => 'exception.manage', 'otv' => 'ot.manage'][$type] ?? '';
}

/** The table that holds the record, or '' for an unknown type. */
function sop_link_table(string $type): string
{
    return ['issue' => 'issues', 'exception' => 'exceptions', 'otv' => 'ot_vulnerabilities'][$type] ?? '';
}

/** Where a link on the SOP page sends the reader. */
function sop_link_href(string $type, int $id): string
{
    return [
        'issue'     => '?page=issue&id=' . $id,
        'exception' => '?page=exceptions#exc-' . $id,
        'otv'       => '?page=ot#otv-' . $id,
    ][$type] ?? '?page=dashboard';
}

/** "v2.1 · revision 4" as one string, for a pinned link. */
function sop_link_pin_label(array $link): string
{
    $v = trim((string) ($link['version'] ?? ''));
    $n = (int) ($link['revision_no'] ?? 0);

    return ($v !== '' ? 'v' . $v : '') . ($n > 0 ? ($v !== '' ? ' · ' : '') . 'revision ' . $n : '');
}

/** True when the document has moved on since the link was pinned. */
function sop_link_is_stale(array $link, array $heads): bool
{
    $head = (int) ($heads[(int) ($link['sop_id'] ?? 0)] ?? 0);
    $pin  = (int) ($link['revision_id'] ?? 0);

    return $head > 0 && $pin > 0 && $head !== $pin;
}

/* ------------------------------------------------------------ reading links */

/** The record itself: [id, code, title], or null. */
function sop_link_record(PDO $pdo, string $type, int $id): ?array
{
    $table = sop_link_table($type);
    if ($table === '' || $id <= 0) {
        return null;
    }
    $st = $pdo->prepare("SELECT id, code, title FROM `$table` WHERE id = ?");
    $st->execute([$id]);

    return $st->fetch() ?: null;
}

/** Documents that may be cited: Obsolete ones are left out, Active ones first. */
function sop_link_catalogue(PDO $pdo): array
{
    return $pdo->query("SELECT id, code, title, type, version, status
                          FROM sops WHERE status <> 'Obsolete'
                         ORDER BY FIELD(status,'Active','In Review','Draft'), code")->fetchAll();
}

/**
 * Links of many records of one type, keyed by record id.
 *
 * @param list<int> $recordIds
 * @return array<int, list<array<string, mixed>>>
 */
function sop_link_map(PDO $pdo, string $type, array $recordIds): array
{
    if (sop_link_type($type) === '') {
        return [];
    }
    $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
    if (!$recordIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($recordIds), '?'));

    $st = $pdo->prepare("SELECT l.*, s.code, s.title, s.type AS doc_type, s.status AS doc_status
                           FROM record_sop_links l
                           JOIN sops s ON s.id = l.sop_id
                          WHERE l.record_type = ? AND l.record_id IN ($in)
                          ORDER BY s.code");
    $st->execute(array_merge([$type], $recordIds));

    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int) $row['record_id']][] = $row;
    }

    return $out;
}

/** Links of one record, in document code order. */
function sop_link_for(PDO $pdo, string $type, int $recordId): array
{
    return sop_link_map($pdo, $type, [$recordId])[$recordId] ?? [];
}

/**
 * Which records cite each document, resolved to code, title and a link.
 *
 * @param list<int> $sopIds
 * @return array<int, list<array<string, mixed>>>
 */
function sop_link_by_document(PDO $pdo, array $sopIds): array
{
    $sopIds = array_values(array_unique(array_filter(array_map('intval', $sopIds))));
    if (!$sopIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($sopIds), '?'));
    $st = $pdo->prepare("SELECT * FROM record_sop_links WHERE sop_id IN ($in) ORDER BY record_type, record_id");
    $st->execute($sopIds);
    $links = $st->fetchAll();
    if (!$links) {
        return [];
    }

    // One lookup per type, never one per link.
    $ids = ['issue' => [], 'exception' => [], 'otv' => []];
    foreach ($links as $l) {
        $ids[(string) $l['record_type']][] = (int) $l['record_id'];
    }
    $records = [];
    foreach ($ids as $type => $typeIds) {
        $table = sop_link_table((string) $type);
        if ($table === '' || !$typeIds) {
            continue;
        }
        $typeIds = array_values(array_unique($typeIds));
        $q = $pdo->prepare('SELECT id, code, title FROM `' . $table . '` WHERE id IN ('
            . implode(',', array_fill(0, count($typeIds), '?')) . ')');
        $q->execute($typeIds);
        foreach ($q->fetchAll() as $r) {
            $records[$type][(int) $r['id']] = $r;
        }
    }

    $out = [];
    foreach ($links as $l) {
        $type = (string) $l['record_type'];
        $rec  = $records[$type][(int) $l['record_id']] ?? null;
        if ($rec === null) {
            continue; // the record is gone; the link waits for the cleanup below
        }
        $out[(int) $l['sop_id']][] = $l + [
            'record_code'  => (string) $rec['code'],
            'record_title' => (string) $rec['title'],
            'href'         => sop_link_href($type, (int) $rec['id']),
            'type_label'   => sop_link_types()[$type] ?? $type,
        ];
    }

    return $out;
}

/**
 * Links whose document, revision or record no longer exists.
 *
 * The foreign keys cannot go stale while the app is running: ON DELETE
 * RESTRICT stops a cited document being deleted and the delete paths clear a
 * record's links. A dump restored over a live database is the exception —
 * mysqldump imports with FOREIGN_KEY_CHECKS=0, so the older copy can drop
documents and records the surviving links still point at.
 *
 * @return array{documents: int, revisions: int, records: int}
 */
function sop_links_dangling(PDO $pdo): array
{
    $row = $pdo->query("SELECT
            (SELECT COUNT(*) FROM record_sop_links l
               LEFT JOIN sops s ON s.id = l.sop_id
              WHERE s.id IS NULL) AS documents,
            (SELECT COUNT(*) FROM record_sop_links l
               LEFT JOIN sop_revisions r ON r.id = l.revision_id
              WHERE l.revision_id IS NOT NULL AND r.id IS NULL) AS revisions,
            (SELECT COUNT(*) FROM record_sop_links l
               LEFT JOIN issues i ON l.record_type = 'issue' AND i.id = l.record_id
               LEFT JOIN exceptions x ON l.record_type = 'exception' AND x.id = l.record_id
               LEFT JOIN ot_vulnerabilities o ON l.record_type = 'otv' AND o.id = l.record_id
              WHERE (l.record_type = 'issue' AND i.id IS NULL)
                 OR (l.record_type = 'exception' AND x.id IS NULL)
                 OR (l.record_type = 'otv' AND o.id IS NULL)) AS records")->fetch() ?: [];

    return [
        'documents' => (int) ($row['documents'] ?? 0),
        'revisions' => (int) ($row['revisions'] ?? 0),
        'records'   => (int) ($row['records'] ?? 0),
    ];
}

/**
 * Remove links a restore left pointing at nothing, and unpin a revision that
 * is gone (the version text copied onto the row stays: it still says which
 * document version the record was judged against).
 *
 * Called on every boot; a clean database costs one SELECT and no writes.
 *
 * @return array{documents: int, revisions: int, records: int} what was repaired
 */
function sop_links_reconcile(PDO $pdo): array
{
    $dangling = sop_links_dangling($pdo);
    if ($dangling['documents'] + $dangling['revisions'] + $dangling['records'] === 0) {
        return $dangling;
    }

    $pdo->exec('DELETE l FROM record_sop_links l
                  LEFT JOIN sops s ON s.id = l.sop_id
                 WHERE s.id IS NULL');

    $pdo->exec("DELETE l FROM record_sop_links l
                  LEFT JOIN issues i ON l.record_type = 'issue' AND i.id = l.record_id
                  LEFT JOIN exceptions x ON l.record_type = 'exception' AND x.id = l.record_id
                  LEFT JOIN ot_vulnerabilities o ON l.record_type = 'otv' AND o.id = l.record_id
                 WHERE (l.record_type = 'issue' AND i.id IS NULL)
                    OR (l.record_type = 'exception' AND x.id IS NULL)
                    OR (l.record_type = 'otv' AND o.id IS NULL)");

    $pdo->exec('UPDATE record_sop_links l
                  LEFT JOIN sop_revisions r ON r.id = l.revision_id
                   SET l.revision_id = NULL
                 WHERE l.revision_id IS NOT NULL AND r.id IS NULL');

    return $dangling;
}

/** How many records cite this document. */
function sop_link_count(PDO $pdo, int $sopId): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM record_sop_links WHERE sop_id = ?');
    $st->execute([$sopId]);

    return (int) $st->fetchColumn();
}

/* ------------------------------------------------------------ writing links */

/**
 * Link a document to a record, pinned at the document's current revision.
 * Repeating an existing link changes nothing and keeps the original pin.
 *
 * @return string '' on success, otherwise the sentence to show the user
 */
function sop_link_add(PDO $pdo, string $type, int $recordId, int $sopId, string $by): string
{
    if (sop_link_type($type) === '') {
        return 'That kind of record cannot cite a document.';
    }
    if (sop_link_record($pdo, $type, $recordId) === null) {
        return 'That record no longer exists.';
    }

    // The picker leaves Obsolete documents out, so a crafted post must be
    // refused here too: a record should not be able to cite a withdrawn
    // procedure as the one it was handled under.
    $doc = $pdo->prepare('SELECT status FROM sops WHERE id = ?');
    $doc->execute([$sopId]);
    $status = $doc->fetchColumn();
    if ($status === false) {
        return 'That document no longer exists.';
    }
    if ((string) $status === 'Obsolete') {
        return 'That document is obsolete, so it cannot be cited on a record.';
    }

    $headId = (int) (sop_revision_head_ids($pdo)[$sopId] ?? 0);
    if ($headId <= 0) {
        return 'That document has no recorded revision, so the link cannot be pinned.';
    }
    $rev = sop_revision_fetch($pdo, $headId);
    if ($rev === null) {
        return 'That document has no recorded revision, so the link cannot be pinned.';
    }

    $pdo->prepare('INSERT INTO record_sop_links
                (record_type, record_id, sop_id, revision_id, revision_no, version, linked_by)
                VALUES (?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE id = id')
        ->execute([
            $type,
            $recordId,
            $sopId,
            $headId,
            (int) $rev['revision_no'],
            clamp((string) $rev['version'], 10),
            clamp($by, 100),
        ]);

    return '';
}

/** One link row with its document code, or null. */
function sop_link_fetch(PDO $pdo, int $linkId): ?array
{
    $st = $pdo->prepare('SELECT l.*, s.code, s.title FROM record_sop_links l
                           JOIN sops s ON s.id = l.sop_id WHERE l.id = ?');
    $st->execute([$linkId]);

    return $st->fetch() ?: null;
}

/** Drop one link. Returns the row it removed, or null. */
function sop_link_remove(PDO $pdo, int $linkId): ?array
{
    $link = sop_link_fetch($pdo, $linkId);
    if ($link === null) {
        return null;
    }
    $pdo->prepare('DELETE FROM record_sop_links WHERE id = ?')->execute([$linkId]);

    return $link;
}

/**
 * Move one link to the document's current revision, for a record that is still
 * open. The old pin is not kept: the audit trail records the move.
 *
 * @return array{0: string, 1: array<string, mixed>} error, then the link
 */
function sop_link_repin(PDO $pdo, int $linkId): array
{
    $link = sop_link_fetch($pdo, $linkId);
    if ($link === null) {
        return ['That link no longer exists.', []];
    }
    $headId = (int) (sop_revision_head_ids($pdo)[(int) $link['sop_id']] ?? 0);
    $rev    = $headId > 0 ? sop_revision_fetch($pdo, $headId) : null;
    if ($rev === null) {
        return ['That document has no recorded revision to pin to.', $link];
    }
    $pdo->prepare('UPDATE record_sop_links SET revision_id = ?, revision_no = ?, version = ? WHERE id = ?')
        ->execute([$headId, (int) $rev['revision_no'], clamp((string) $rev['version'], 10), $linkId]);

    return ['', $link];
}

/* ------------------------------------------------------------------- markup */

/**
 * Read-only list of the documents pinned to one record.
 *
 * @param list<array<string, mixed>> $links
 * @param array<int, int>            $heads sop id => current revision id
 */
function sop_link_chips(array $links, array $heads): string
{
    if (!$links) {
        return '';
    }
    $items = [];
    foreach ($links as $l) {
        $pin = sop_link_pin_label($l);
        $items[] = '<li class="reflink">'
            . '<a class="link" href="?page=sop&amp;rev=' . (int) ($l['revision_id'] ?? 0) . '">'
            . e((string) $l['code']) . ' · ' . e((string) $l['title']) . '</a>'
            . ' <span class="muted">' . e((string) $l['doc_type']) . ($pin !== '' ? ' · ' . e($pin) : '') . '</span>'
            . (sop_link_is_stale($l, $heads) ? ' <span class="badge badge--orange">newer version in force</span>' : '')
            . '</li>';
    }

    return '<ul class="reflinks__list">' . implode('', $items) . '</ul>';
}

/**
 * The "related policies & SOPs" block: what is linked, and — for a role that
 * may edit the record — the add, re-pin and remove controls.
 */
function sop_link_editor(PDO $pdo, string $type, int $recordId, string $back, int $backId = 0): string
{
    if (sop_link_type($type) === '') {
        return '';
    }
    $links = sop_link_for($pdo, $type, $recordId);
    $heads = sop_revision_head_ids($pdo);
    $canEdit = can(sop_link_permission($type));

    $html = '<div class="reflinks">'
        . '<p class="reflinks__head"><strong>Related policies &amp; SOPs</strong>'
        . ' <span class="muted">pinned to the revision in force when linked</span></p>';

    if ($links) {
        $items = [];
        foreach ($links as $l) {
            $pin   = sop_link_pin_label($l);
            $stale = sop_link_is_stale($l, $heads);
            $row = '<li class="reflink">'
                . '<a class="link" href="?page=sop&amp;rev=' . (int) ($l['revision_id'] ?? 0) . '">'
                . e((string) $l['code']) . ' · ' . e((string) $l['title']) . '</a>'
                . ' <span class="muted">' . e((string) $l['doc_type']) . ($pin !== '' ? ' · ' . e($pin) : '')
                . ' · linked by ' . e((string) $l['linked_by']) . ' ' . e(fmt_date(substr((string) $l['linked_at'], 0, 10)))
                . '</span>';
            if ($stale) {
                $row .= ' <span class="badge badge--orange">the document has moved on</span>';
            }
            if ($canEdit) {
                $fields = csrf_field()
                    . '<input type="hidden" name="link_id" value="' . (int) $l['id'] . '">'
                    . '<input type="hidden" name="back" value="' . e($back) . '">'
                    . '<input type="hidden" name="back_id" value="' . (int) $backId . '">';
                if ($stale) {
                    $row .= '<form class="inline-form" method="post" action="index.php">' . $fields
                        . '<input type="hidden" name="action" value="sop_link_pin">'
                        . '<button type="submit" class="btn btn--ghost btn--xs">Pin to the current version</button></form>';
                }
                $row .= '<form class="inline-form" method="post" action="index.php">' . $fields
                    . '<input type="hidden" name="action" value="sop_link_remove">'
                    . '<button type="submit" class="btn btn--ghost btn--xs">Unlink</button></form>';
            }
            $items[] = $row . '</li>';
        }
        $html .= '<ul class="reflinks__list">' . implode('', $items) . '</ul>';
    } else {
        $html .= '<p class="footnote">No document is linked yet'
            . ($canEdit ? '.' : ' — the record is not covered by a controlled procedure on file.')
            . '</p>';
    }

    if ($canEdit) {
        $linked = array_map(static fn(array $l): int => (int) $l['sop_id'], $links);
        $opts   = [];
        foreach (sop_link_catalogue($pdo) as $doc) {
            if (in_array((int) $doc['id'], $linked, true)) {
                continue;
            }
            $opts[] = '<option value="' . (int) $doc['id'] . '">'
                . e((string) $doc['code']) . ' · ' . e((string) $doc['title'])
                . ' (' . e((string) $doc['type']) . ' v' . e((string) $doc['version']) . ')</option>';
        }
        if ($opts) {
            $html .= '<form class="reflinks__add inline-form" method="post" action="index.php">'
                . csrf_field()
                . '<input type="hidden" name="action" value="sop_link_add">'
                . '<input type="hidden" name="record_type" value="' . e($type) . '">'
                . '<input type="hidden" name="record_id" value="' . (int) $recordId . '">'
                . '<input type="hidden" name="back" value="' . e($back) . '">'
                . '<input type="hidden" name="back_id" value="' . (int) $backId . '">'
                . '<select name="sop_id" required><option value="">Link a policy or SOP…</option>'
                . implode('', $opts) . '</select>'
                . '<button type="submit" class="btn btn--ghost btn--sm">Link</button>'
                . '</form>';
        } else {
            $html .= '<p class="footnote">Every document in force is already linked.</p>';
        }
    }

    return $html . '</div>';
}

/** The "cited by" block on the SOP page. */
function sop_link_refs_html(array $refs, array $heads): string
{
    if (!$refs) {
        return '';
    }
    $items = [];
    foreach ($refs as $r) {
        $pin = sop_link_pin_label($r);
        $items[] = '<li class="reflink">'
            . '<a class="link" href="' . e((string) $r['href']) . '">'
            . e((string) $r['record_code']) . '</a> <span class="muted">'
            . e((string) $r['record_title']) . '</span>'
            . ' <span class="tag tag--neutral">' . e((string) $r['type_label']) . '</span>'
            . ($pin !== '' ? ' <span class="muted">as of ' . e($pin) . '</span>' : '')
            . (sop_link_is_stale($r, $heads) ? ' <span class="badge badge--orange">pinned to an older version</span>' : '')
            . '</li>';
    }
    $types = [];
    foreach ($refs as $r) {
        $label = (string) $r['type_label'];
        $types[$label] = ($types[$label] ?? 0) + 1;
    }
    $summary = implode(' · ', array_map(static fn(string $k, int $v): string => $v . ' ' . strtolower($k) . ($v === 1 ? '' : 's'), array_keys($types), array_values($types)));

    return '<div class="reflinks reflinks--refs">'
        . '<p class="reflinks__head"><strong>Cited by</strong> <span class="muted">' . e($summary) . '</span></p>'
        . '<ul class="reflinks__list">' . implode('', $items) . '</ul>'
        . '</div>';
}
