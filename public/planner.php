<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/planner.php';

$user = requireLogin();
$uid = (int)$user['id'];

$boards = plannerBoards($uid);
$boardId = (int)($_GET['b'] ?? 0);
$board = $boardId ? plannerBoard($uid, $boardId) : null;
if (!$board) $board = plannerBoard($uid, (int)$boards[0]['id']);

$data = [
    'csrf' => csrfToken(),
    'board' => [
        'id' => (int)$board['id'],
        'name' => $board['name'],
        'kind' => $board['kind'],
    ],
    'boards' => array_map(fn($b) => ['id' => (int)$b['id'], 'name' => $b['name'], 'kind' => $b['kind']], $boards),
    'columns' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], plannerColumns((int)$board['id'])),
    'items' => plannerItems((int)$board['id']),
    'vapidPublic' => webPushAvailable() ? vapidKeys()['public'] : '',
    'today' => date('Y-m-d'),
];

$lastRun = setting('reminder_last_run');
$cronStale = $lastRun === '' || strtotime($lastRun) < time() - 15 * 60;

renderHeader('Planer', 'planner');
?>
<div class="planner-tabs" role="tablist">
    <?php foreach ($boards as $b): ?>
        <a role="tab" href="/planner.php?b=<?= (int)$b['id'] ?>" class="planner-tab<?= (int)$b['id'] === (int)$board['id'] ? ' active' : '' ?>"
           aria-selected="<?= (int)$b['id'] === (int)$board['id'] ? 'true' : 'false' ?>">
            <span class="tab-icon" aria-hidden="true"><?= $b['kind'] === 'kanban' ? '▦' : '☑' ?></span><?= h($b['name']) ?>
        </a>
    <?php endforeach; ?>
    <button type="button" class="planner-tab add" id="tab-add" title="Neuen Tab anlegen">+ Tab</button>
</div>

<section class="card planner-card">
    <div class="card-head">
        <h2><?= h($board['name']) ?> <span class="badge"><?= h(PLANNER_KINDS[$board['kind']] ?? '') ?></span></h2>
        <button type="button" class="btn-small" id="tab-edit">Tab bearbeiten</button>
    </div>
    <p class="error" id="planner-error" hidden></p>
    <div id="planner-root"></div>
</section>

<section class="card push-card">
    <h2>Push-Erinnerungen</h2>
    <p class="hint">Für Einträge mit Erinnerungszeit kommt zur eingestellten Zeit eine Mitteilung aufs Gerät. Jedes Gerät (iPhone, PC) wird einzeln aktiviert.</p>
    <div id="push-status" class="push-status">Wird geprüft …</div>
    <div class="form-actions">
        <button type="button" class="primary" id="push-enable" hidden>Auf diesem Gerät aktivieren</button>
        <button type="button" id="push-test" hidden>Test senden</button>
        <button type="button" id="push-disable" hidden>Auf diesem Gerät deaktivieren</button>
    </div>
    <?php if ($cronStale): ?>
        <p class="hint warn">Der Erinnerungsdienst ist auf dem Server noch nicht eingerichtet oder lief seit über 15 Minuten nicht<?= $lastRun !== '' ? ' (zuletzt ' . h(date('d.m.Y H:i', strtotime($lastRun))) . ')' : '' ?>. Test-Benachrichtigungen funktionieren trotzdem, Erinnerungen kommen aber erst, wenn der Cronjob läuft<?= isAdmin($user) ? ' (siehe <a href="/admin.php#push">Verwaltung</a>)' : '' ?>.</p>
    <?php endif; ?>
</section>

<dialog id="item-dialog" class="planner-dialog">
    <form method="dialog" id="item-form">
        <h3>Eintrag bearbeiten</h3>
        <label>Titel<input type="text" name="title" maxlength="300" required></label>
        <label>Notiz<textarea name="note" rows="4" maxlength="5000"></textarea></label>
        <div class="dialog-row">
            <label>Fällig am<input type="date" name="due_date" data-today></label>
        </div>
        <label>Erinnerung (Push)<input type="datetime-local" name="remind_at"></label>
        <div class="quick-remind" id="quick-remind">
            <button type="button" data-remind="1h">In 1 Std.</button>
            <button type="button" data-remind="tomorrow">Morgen 8:00</button>
            <button type="button" data-remind="due">Am Fälligkeitstag 8:00</button>
            <button type="button" data-remind="clear">Keine</button>
        </div>
        <p class="hint" id="remind-sent" hidden>Diese Erinnerung wurde bereits gesendet. Eine neue Zeit eintragen, um erneut erinnert zu werden.</p>
        <label class="dialog-column" hidden>Spalte<select name="column_id"></select></label>
        <p class="error" id="item-error" hidden></p>
        <div class="dialog-actions">
            <button type="button" class="danger" id="item-delete">Löschen</button>
            <span class="spacer"></span>
            <button type="button" id="item-cancel">Abbrechen</button>
            <button type="submit" class="primary">Speichern</button>
        </div>
    </form>
</dialog>

<dialog id="tab-dialog" class="planner-dialog">
    <form method="dialog" id="tab-form">
        <h3 id="tab-dialog-title">Neuer Tab</h3>
        <label>Name<input type="text" name="name" maxlength="60" required placeholder="z.B. Projekte, Einkauf"></label>
        <fieldset class="kind-choice" id="tab-kind">
            <legend>Art</legend>
            <label class="checkbox"><input type="radio" name="kind" value="list" checked> To-do-Liste</label>
            <label class="checkbox"><input type="radio" name="kind" value="kanban"> Kanban-Board (Spalten Offen / In Arbeit / Erledigt)</label>
        </fieldset>
        <div class="tab-move" id="tab-move" hidden>
            <button type="button" data-move="-1">◀ Nach links</button>
            <button type="button" data-move="1">Nach rechts ▶</button>
        </div>
        <p class="error" id="tab-error" hidden></p>
        <div class="dialog-actions">
            <button type="button" class="danger" id="tab-delete" hidden>Tab löschen</button>
            <span class="spacer"></span>
            <button type="button" id="tab-cancel">Abbrechen</button>
            <button type="submit" class="primary">Speichern</button>
        </div>
    </form>
</dialog>

<script type="application/json" id="planner-data"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php renderFooter('/assets/planner.js'); ?>
