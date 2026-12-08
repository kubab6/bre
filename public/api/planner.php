<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/planner.php';

$user = requireLogin();
csrfCheck();
$uid = (int)$user['id'];
$action = postStr('action');

function plannerName(string $key, int $max = 200): string {
    $v = postStr($key);
    if ($v === '') jsonError('Name/Titel erforderlich.');
    if (mb_strlen($v) > $max) jsonError("Zu lang (max. $max Zeichen).");
    return $v;
}

function requireBoard(int $uid, int $id): array {
    $b = plannerBoard($uid, $id);
    if (!$b) jsonError('Tab nicht gefunden.', 404);
    return $b;
}

function requireColumn(int $boardId, int $columnId): void {
    $stmt = db()->prepare('SELECT 1 FROM planner_columns WHERE id = ? AND board_id = ?');
    $stmt->execute([$columnId, $boardId]);
    if (!$stmt->fetch()) jsonError('Spalte nicht gefunden.', 404);
}

/** Kommagetrennte IDs aus dem Request. */
function postIds(string $key): array {
    return array_values(array_filter(array_map('intval', explode(',', postStr($key))), fn($i) => $i > 0));
}

/** Letzte Spalte eines Kanban-Boards gilt als „erledigt“ (keine Erinnerungen mehr). */
function lastColumnId(int $boardId): ?int {
    $stmt = db()->prepare('SELECT id FROM planner_columns WHERE board_id = ? ORDER BY position DESC, id DESC LIMIT 1');
    $stmt->execute([$boardId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

function syncKanbanDone(int $boardId): void {
    $last = lastColumnId($boardId);
    if ($last === null) return;
    $now = date('Y-m-d H:i:s');
    db()->prepare('UPDATE planner_items SET is_done = 1, done_at = COALESCE(done_at, ?) WHERE board_id = ? AND column_id = ? AND is_done = 0')
        ->execute([$now, $boardId, $last]);
    db()->prepare('UPDATE planner_items SET is_done = 0, done_at = NULL WHERE board_id = ? AND column_id != ? AND is_done = 1')
        ->execute([$boardId, $last]);
}

function boardPayload(int $boardId): array {
    return ['columns' => plannerColumns($boardId), 'items' => plannerItems($boardId)];
}

$db = db();
$db->beginTransaction();
try {
    switch ($action) {
        // ---- Tabs ----
        case 'board_create': {
            $kind = postStr('kind');
            if (!isset(PLANNER_KINDS[$kind])) jsonError('Ungültige Art.');
            $id = plannerCreateBoard($uid, plannerName('name', 60), $kind);
            $db->commit();
            jsonResponse(['ok' => true, 'id' => $id]);
        }
        case 'board_rename': {
            $b = requireBoard($uid, postInt('id'));
            $db->prepare('UPDATE planner_boards SET name = ? WHERE id = ?')->execute([plannerName('name', 60), $b['id']]);
            break;
        }
        case 'board_delete': {
            $b = requireBoard($uid, postInt('id'));
            $db->prepare('DELETE FROM planner_boards WHERE id = ?')->execute([$b['id']]);
            break;
        }
        case 'board_order': {
            $stmt = $db->prepare('UPDATE planner_boards SET position = ? WHERE id = ? AND user_id = ?');
            foreach (postIds('ids') as $pos => $id) $stmt->execute([$pos, $id, $uid]);
            break;
        }

        // ---- Spalten ----
        case 'column_create': {
            $b = requireBoard($uid, postInt('board_id'));
            if ($b['kind'] !== 'kanban') jsonError('Nur bei Kanban-Boards.');
            $pos = $db->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM planner_columns WHERE board_id = ?');
            $pos->execute([$b['id']]);
            $db->prepare('INSERT INTO planner_columns (board_id, name, position) VALUES (?, ?, ?)')
                ->execute([$b['id'], plannerName('name', 60), (int)$pos->fetchColumn()]);
            syncKanbanDone((int)$b['id']);
            $db->commit();
            jsonResponse(['ok' => true] + boardPayload((int)$b['id']));
        }
        case 'column_rename': {
            $b = requireBoard($uid, postInt('board_id'));
            requireColumn((int)$b['id'], postInt('id'));
            $db->prepare('UPDATE planner_columns SET name = ? WHERE id = ?')->execute([plannerName('name', 60), postInt('id')]);
            break;
        }
        case 'column_delete': {
            $b = requireBoard($uid, postInt('board_id'));
            requireColumn((int)$b['id'], postInt('id'));
            $db->prepare('DELETE FROM planner_items WHERE column_id = ?')->execute([postInt('id')]);
            $db->prepare('DELETE FROM planner_columns WHERE id = ?')->execute([postInt('id')]);
            syncKanbanDone((int)$b['id']);
            $db->commit();
            jsonResponse(['ok' => true] + boardPayload((int)$b['id']));
        }
        case 'column_order': {
            $b = requireBoard($uid, postInt('board_id'));
            $stmt = $db->prepare('UPDATE planner_columns SET position = ? WHERE id = ? AND board_id = ?');
            foreach (postIds('ids') as $pos => $id) $stmt->execute([$pos, $id, $b['id']]);
            syncKanbanDone((int)$b['id']);
            $db->commit();
            jsonResponse(['ok' => true] + boardPayload((int)$b['id']));
        }

        // ---- Einträge / Karten ----
        case 'item_create': {
            $b = requireBoard($uid, postInt('board_id'));
            $columnId = null;
            if ($b['kind'] === 'kanban') {
                $columnId = postInt('column_id');
                requireColumn((int)$b['id'], $columnId);
            }
            $pos = $db->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM planner_items WHERE board_id = ? AND column_id IS ?');
            $pos->execute([$b['id'], $columnId]);
            $db->prepare('INSERT INTO planner_items (board_id, column_id, title, position) VALUES (?, ?, ?, ?)')
                ->execute([$b['id'], $columnId, plannerName('title', 300), (int)$pos->fetchColumn()]);
            $id = (int)$db->lastInsertId();
            if ($b['kind'] === 'kanban') syncKanbanDone((int)$b['id']);
            $db->commit();
            jsonResponse(['ok' => true, 'item' => plannerItem($uid, $id)]);
        }
        case 'item_update': {
            $item = plannerItem($uid, postInt('id'));
            if (!$item) jsonError('Eintrag nicht gefunden.', 404);
            $note = postStr('note');
            if (mb_strlen($note) > 5000) jsonError('Notiz zu lang.');
            $due = postStr('due_date');
            if ($due !== '') {
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $due);
                if (!$d || $d->format('Y-m-d') !== $due) jsonError('Ungültiges Fälligkeitsdatum.');
            }
            $remindRaw = postStr('remind_at');
            $remind = $remindRaw === '' ? null : parseDateTimeLocal($remindRaw);
            if ($remindRaw !== '' && !$remind) jsonError('Ungültige Erinnerungszeit.');
            // Neue Erinnerungszeit: wieder senden.
            $resetReminded = $remind !== $item['remind_at'];
            $db->prepare('UPDATE planner_items SET title = ?, note = ?, due_date = ?, remind_at = ?'
                . ($resetReminded ? ', reminded_at = NULL' : '') . ' WHERE id = ?')
                ->execute([plannerName('title', 300), $note, $due === '' ? null : $due, $remind, $item['id']]);
            $db->commit();
            jsonResponse(['ok' => true, 'item' => plannerItem($uid, $item['id'])]);
        }
        case 'item_toggle': {
            $item = plannerItem($uid, postInt('id'));
            if (!$item) jsonError('Eintrag nicht gefunden.', 404);
            $done = postInt('done') === 1 ? 1 : 0;
            $db->prepare('UPDATE planner_items SET is_done = ?, done_at = ? WHERE id = ?')
                ->execute([$done, $done ? date('Y-m-d H:i:s') : null, $item['id']]);
            $db->commit();
            jsonResponse(['ok' => true, 'item' => plannerItem($uid, $item['id'])]);
        }
        case 'item_move': {
            // Eintrag in Spalte (Kanban) bzw. Liste verschieben; ids = neue Reihenfolge des Ziels.
            $item = plannerItem($uid, postInt('id'));
            if (!$item) jsonError('Eintrag nicht gefunden.', 404);
            $b = requireBoard($uid, $item['board_id']);
            $columnId = null;
            if ($b['kind'] === 'kanban') {
                $columnId = postInt('column_id');
                requireColumn((int)$b['id'], $columnId);
                $db->prepare('UPDATE planner_items SET column_id = ? WHERE id = ?')->execute([$columnId, $item['id']]);
            }
            $stmt = $db->prepare('UPDATE planner_items SET position = ? WHERE id = ? AND board_id = ? AND column_id IS ?');
            foreach (postIds('ids') as $pos => $id) $stmt->execute([$pos, $id, $b['id'], $columnId]);
            if ($b['kind'] === 'kanban') syncKanbanDone((int)$b['id']);
            $db->commit();
            jsonResponse(['ok' => true, 'item' => plannerItem($uid, $item['id'])]);
        }
        case 'item_delete': {
            $item = plannerItem($uid, postInt('id'));
            if (!$item) jsonError('Eintrag nicht gefunden.', 404);
            $db->prepare('DELETE FROM planner_items WHERE id = ?')->execute([$item['id']]);
            break;
        }
        case 'clear_done': {
            $b = requireBoard($uid, postInt('board_id'));
            $db->prepare('DELETE FROM planner_items WHERE board_id = ? AND is_done = 1')->execute([$b['id']]);
            break;
        }

        // ---- Push ----
        case 'push_subscribe': {
            $endpoint = postStr('endpoint');
            $p256dh = postStr('p256dh');
            $auth = postStr('auth');
            if (!preg_match('#^https://#', $endpoint) || strlen($endpoint) > 1000) jsonError('Ungültiges Abo.');
            $raw = b64uDecode($p256dh);
            if ($raw === false || strlen($raw) !== 65 || b64uDecode($auth) === false) jsonError('Ungültiges Abo.');
            plannerSaveSubscription($uid, $endpoint, $p256dh, $auth, (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
            // Adresse der App als VAPID-Kontakt merken.
            if (!empty($_SERVER['HTTP_HOST'])) {
                $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
                setSetting('app_url', ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']);
            }
            break;
        }
        case 'push_unsubscribe': {
            $db->prepare('DELETE FROM push_subscriptions WHERE endpoint = ? AND user_id = ?')->execute([postStr('endpoint'), $uid]);
            break;
        }
        case 'push_test': {
            $db->commit();
            if (!webPushAvailable()) jsonError('Auf dem Server fehlt die PHP-Erweiterung openssl oder curl.', 500);
            $res = pushToUser($uid, [
                'title' => 'Test-Benachrichtigung',
                'body' => 'Push-Erinnerungen funktionieren auf diesem Gerät.',
                'url' => '/planner.php',
                'tag' => 'test',
            ]);
            if ($res['sent'] === 0) jsonError('Nicht zugestellt' . ($res['errors'] ? ': ' . implode('; ', $res['errors']) : ' (kein aktives Gerät).'), 502);
            jsonResponse(['ok' => true, 'sent' => $res['sent']]);
        }
        default:
            jsonError('Unbekannte Aktion.');
    }
    $db->commit();
    jsonResponse(['ok' => true]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
