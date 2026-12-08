<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/webpush.php';

const PLANNER_KINDS = [
    'list' => 'To-do-Liste',
    'kanban' => 'Kanban-Board',
];
const PLANNER_DEFAULT_COLUMNS = ['Offen', 'In Arbeit', 'Erledigt'];

/** Tabs des Benutzers; beim ersten Aufruf wird eine leere To-do-Liste angelegt. */
function plannerBoards(int $userId): array {
    $stmt = db()->prepare('SELECT id, name, kind, position FROM planner_boards WHERE user_id = ? ORDER BY position, id');
    $stmt->execute([$userId]);
    $boards = $stmt->fetchAll();
    if (!$boards) {
        plannerCreateBoard($userId, 'To-dos', 'list');
        $stmt->execute([$userId]);
        $boards = $stmt->fetchAll();
    }
    return $boards;
}

function plannerCreateBoard(int $userId, string $name, string $kind): int {
    $pos = db()->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM planner_boards WHERE user_id = ?');
    $pos->execute([$userId]);
    db()->prepare('INSERT INTO planner_boards (user_id, name, kind, position) VALUES (?, ?, ?, ?)')
        ->execute([$userId, $name, $kind, (int)$pos->fetchColumn()]);
    $id = (int)db()->lastInsertId();
    if ($kind === 'kanban') {
        $ins = db()->prepare('INSERT INTO planner_columns (board_id, name, position) VALUES (?, ?, ?)');
        foreach (PLANNER_DEFAULT_COLUMNS as $i => $col) $ins->execute([$id, $col, $i]);
    }
    return $id;
}

/** Tab nur, wenn er dem Benutzer gehört. */
function plannerBoard(int $userId, int $boardId): ?array {
    $stmt = db()->prepare('SELECT id, user_id, name, kind, position FROM planner_boards WHERE id = ? AND user_id = ?');
    $stmt->execute([$boardId, $userId]);
    return $stmt->fetch() ?: null;
}

function plannerColumns(int $boardId): array {
    $stmt = db()->prepare('SELECT id, name, position FROM planner_columns WHERE board_id = ? ORDER BY position, id');
    $stmt->execute([$boardId]);
    return $stmt->fetchAll();
}

function plannerItemRow(array $r): array {
    return [
        'id' => (int)$r['id'],
        'board_id' => (int)$r['board_id'],
        'column_id' => $r['column_id'] === null ? null : (int)$r['column_id'],
        'title' => $r['title'],
        'note' => $r['note'],
        'is_done' => (int)$r['is_done'],
        'due_date' => $r['due_date'],
        'remind_at' => $r['remind_at'],
        'reminded' => $r['reminded_at'] !== null,
        'position' => (int)$r['position'],
    ];
}

function plannerItems(int $boardId): array {
    $stmt = db()->prepare('SELECT * FROM planner_items WHERE board_id = ? ORDER BY position, id');
    $stmt->execute([$boardId]);
    return array_map('plannerItemRow', $stmt->fetchAll());
}

/** Eintrag inkl. Tab, nur wenn er dem Benutzer gehört. */
function plannerItem(int $userId, int $itemId): ?array {
    $stmt = db()->prepare('SELECT i.* FROM planner_items i JOIN planner_boards b ON b.id = i.board_id WHERE i.id = ? AND b.user_id = ?');
    $stmt->execute([$itemId, $userId]);
    $r = $stmt->fetch();
    return $r ? plannerItemRow($r) : null;
}

/** Offene Einträge mit Fälligkeit bis heute über alle Tabs (für Hinweis im Kopf). */
function plannerDueCount(int $userId): int {
    $stmt = db()->prepare('SELECT COUNT(*) FROM planner_items i JOIN planner_boards b ON b.id = i.board_id
        WHERE b.user_id = ? AND i.is_done = 0 AND i.due_date IS NOT NULL AND i.due_date <= ?');
    $stmt->execute([$userId, date('Y-m-d')]);
    return (int)$stmt->fetchColumn();
}

function plannerSaveSubscription(int $userId, string $endpoint, string $p256dh, string $auth, string $ua): void {
    db()->prepare('INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth, user_agent) VALUES (?, ?, ?, ?, ?)
        ON CONFLICT(endpoint) DO UPDATE SET user_id = excluded.user_id, p256dh = excluded.p256dh, auth = excluded.auth, user_agent = excluded.user_agent')
        ->execute([$userId, $endpoint, $p256dh, $auth, mb_substr($ua, 0, 300)]);
}

/**
 * Nachricht an alle Geräte eines Benutzers. Abgelaufene Abos (404/410)
 * werden gelöscht. Rückgabe: Anzahl erfolgreich zugestellter Nachrichten
 * und Fehlermeldungen.
 */
function pushToUser(int $userId, array $message): array {
    $stmt = db()->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
    $stmt->execute([$userId]);
    $sent = 0;
    $errors = [];
    foreach ($stmt->fetchAll() as $sub) {
        try {
            $res = webPushSend($sub, $message);
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
            continue;
        }
        if ($res['status'] >= 200 && $res['status'] < 300) {
            $sent++;
            db()->prepare('UPDATE push_subscriptions SET last_success_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $sub['id']]);
        } elseif (in_array($res['status'], [404, 410], true)) {
            db()->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$sub['id']]);
        } else {
            $errors[] = 'HTTP ' . $res['status'] . ($res['error'] !== '' ? ': ' . $res['error'] : '');
        }
    }
    return ['sent' => $sent, 'errors' => $errors];
}

function fmtPlannerDate(?string $date): string {
    if (!$date) return '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
    return $d ? $d->format('d.m.Y') : $date;
}

/**
 * Fällige Erinnerungen versenden. Wird per Cron aufgerufen (CLI oder URL).
 * Jede Erinnerung wird vor dem Senden als erledigt markiert, damit sie bei
 * überlappenden Läufen nicht doppelt kommt.
 */
function sendDueReminders(): array {
    setSetting('reminder_last_run', date('Y-m-d H:i:s'));
    $stats = ['due' => 0, 'sent' => 0, 'errors' => []];
    if (!webPushAvailable()) {
        $stats['errors'][] = 'PHP-Erweiterung openssl oder curl fehlt.';
        return $stats;
    }
    $now = date('Y-m-d H:i:s');
    $stmt = db()->prepare('SELECT i.id, i.title, i.note, i.due_date, i.remind_at, b.id AS board_id, b.name AS board_name, b.user_id
        FROM planner_items i JOIN planner_boards b ON b.id = i.board_id
        WHERE i.remind_at IS NOT NULL AND i.reminded_at IS NULL AND i.is_done = 0 AND i.remind_at <= ?
        ORDER BY i.remind_at LIMIT 200');
    $stmt->execute([$now]);
    $claim = db()->prepare('UPDATE planner_items SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL');
    foreach ($stmt->fetchAll() as $r) {
        $claim->execute([$now, $r['id']]);
        if ($claim->rowCount() !== 1) continue;
        $stats['due']++;
        $body = [];
        if ($r['due_date']) $body[] = 'Fällig: ' . fmtPlannerDate($r['due_date']);
        $body[] = $r['board_name'];
        if ($r['note'] !== '') $body[] = mb_strimwidth(preg_replace('/\s+/', ' ', $r['note']), 0, 120, '…');
        $res = pushToUser((int)$r['user_id'], [
            'title' => $r['title'],
            'body' => implode(' · ', $body),
            'url' => '/planner.php?b=' . (int)$r['board_id'] . '#item-' . (int)$r['id'],
            'tag' => 'item-' . (int)$r['id'],
        ]);
        $stats['sent'] += $res['sent'];
        array_push($stats['errors'], ...$res['errors']);
    }
    if ($stats['errors']) setSetting('reminder_last_error', date('Y-m-d H:i') . ' ' . implode('; ', array_slice($stats['errors'], 0, 3)));
    return $stats;
}

/** Schlüssel für den Aufruf des Erinnerungsdienstes per URL (cron.php?key=…). */
function cronKey(): string {
    $key = setting('cron_key');
    if ($key === '') {
        $key = bin2hex(random_bytes(16));
        setSetting('cron_key', $key);
    }
    return $key;
}
