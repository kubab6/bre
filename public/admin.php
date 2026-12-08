<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/planner.php';

$me = requireManager();
$meIsAdmin = isAdmin($me);

// Rollen, die der angemeldete Benutzer vergeben darf (Manager keine Admins).
$assignableRoles = $meIsAdmin ? ROLES : array_diff_key(ROLES, ['admin' => true]);

$msg = null;
$err = null;

/** Lädt den Ziel-Benutzer einer Aktion, wenn $me ihn bearbeiten darf. */
function manageableUser(array $me, int $id): ?array {
    $stmt = db()->prepare('SELECT id, username, role FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    return ($u && canManageUser($me, $u)) ? $u : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfCheck();
    $action = postStr('action');
    $target = in_array($action, ['update_balance', 'reset_password', 'set_role', 'delete_user', 'set_name'], true)
        ? manageableUser($me, postInt('user_id'))
        : null;

    if ($action === 'create_user') {
        $u = postStr('username');
        $name = postStr('name');
        $p = (string)postParam('password', '');
        $role = postStr('role', 'user');
        $targetMin = max(0, postInt('daily_target_minutes', 480));
        $startDate = postStr('balance_start_date');
        if ($startDate === '' || !DateTime::createFromFormat('Y-m-d', $startDate)) {
            $startDate = date('Y-m-d');
        }
        if ($u === '' || strlen($p) < 8) {
            $err = 'Benutzername erforderlich; Passwort min. 8 Zeichen.';
        } elseif (mb_strlen($name) > 100) {
            $err = 'Name zu lang (max. 100 Zeichen).';
        } elseif (!isset($assignableRoles[$role])) {
            $err = 'Diese Rolle darfst du nicht vergeben.';
        } else {
            try {
                $stmt = db()->prepare('INSERT INTO users (username, name, password_hash, is_admin, role, daily_target_minutes, balance_start_date) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$u, $name, password_hash($p, PASSWORD_DEFAULT), $role === 'admin' ? 1 : 0, $role, $targetMin, $startDate]);
                $msg = 'Benutzer „' . $u . '“ angelegt.';
            } catch (PDOException $e) {
                $err = 'Benutzername bereits vergeben.';
            }
        }
    } elseif ($action === 'update_push' || $action === 'regen_cron_key') {
        if (!$meIsAdmin) {
            $err = 'Nur Admins dürfen die Push-Einstellungen ändern.';
        } elseif ($action === 'regen_cron_key') {
            setSetting('cron_key', bin2hex(random_bytes(16)));
            $msg = 'Neuer Cron-Schlüssel erzeugt. Die URL im Cronjob anpassen.';
        } else {
            $contact = postStr('push_contact');
            if ($contact !== '' && !preg_match('#^(https://\S+|mailto:\S+@\S+|[^\s@]+@[^\s@]+)$#', $contact)) {
                $err = 'Kontakt muss eine E-Mail-Adresse oder https-Adresse sein.';
            } else {
                setSetting('push_contact', $contact);
                $msg = 'Push-Einstellungen gespeichert.';
            }
        }
    } elseif ($action === 'update_footer') {
        if (!$meIsAdmin) {
            $err = 'Nur Admins dürfen den Footer ändern.';
        } else {
            $text = postStr('footer_text');
            $linksRaw = str_replace("\r\n", "\n", postStr('footer_links'));
            $bad = [];
            foreach (explode("\n", $linksRaw) as $line) {
                if (trim($line) === '') continue;
                $parts = array_map('trim', explode('|', $line, 2));
                if (count($parts) !== 2 || $parts[0] === '' || !isSafeUrl($parts[1])) $bad[] = trim($line);
            }
            if (mb_strlen($text) > 300 || mb_strlen($linksRaw) > 2000) {
                $err = 'Footer-Text oder Links zu lang.';
            } elseif ($bad) {
                $err = 'Ungültige Link-Zeile: „' . $bad[0] . '“. Format: Name | https://… oder Name | /pfad';
            } else {
                setSetting('footer_text', $text);
                setSetting('footer_links', $linksRaw);
                $msg = 'Footer gespeichert.';
            }
        }
    } elseif ($action !== '' && !$target) {
        $err = 'Diesen Benutzer darfst du nicht bearbeiten.';
    } elseif ($action === 'set_name') {
        $name = postStr('name');
        if (mb_strlen($name) > 100) {
            $err = 'Name zu lang (max. 100 Zeichen).';
        } else {
            db()->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $target['id']]);
            $msg = 'Name von „' . $target['username'] . '“ gespeichert.';
        }
    } elseif ($action === 'update_balance') {
        $targetMin = max(0, postInt('daily_target_minutes'));
        $startDate = postStr('balance_start_date');
        if ($startDate === '' || !DateTime::createFromFormat('Y-m-d', $startDate)) {
            $err = 'Ungültiges Startdatum.';
        } else {
            db()->prepare('UPDATE users SET daily_target_minutes = ?, balance_start_date = ? WHERE id = ?')
                ->execute([$targetMin, $startDate, $target['id']]);
            $msg = 'Zeitkonto-Konfiguration gespeichert.';
        }
    } elseif ($action === 'reset_password') {
        $p = (string)postParam('password', '');
        if (strlen($p) < 8) {
            $err = 'Passwort min. 8 Zeichen.';
        } else {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($p, PASSWORD_DEFAULT), $target['id']]);
            $msg = 'Passwort für „' . $target['username'] . '“ aktualisiert.';
        }
    } elseif ($action === 'set_role') {
        $role = postStr('role');
        if ((int)$target['id'] === (int)$me['id']) {
            $err = 'Die eigene Rolle kann nicht geändert werden.';
        } elseif (!isset($assignableRoles[$role])) {
            $err = 'Diese Rolle darfst du nicht vergeben.';
        } else {
            db()->prepare('UPDATE users SET role = ?, is_admin = ? WHERE id = ?')
                ->execute([$role, $role === 'admin' ? 1 : 0, $target['id']]);
            $msg = 'Rolle von „' . $target['username'] . '“ ist jetzt ' . roleLabel($role) . '.';
        }
    } elseif ($action === 'delete_user') {
        if ((int)$target['id'] === (int)$me['id']) {
            $err = 'Eigener Account kann nicht gelöscht werden.';
        } else {
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$target['id']]);
            $msg = 'Benutzer gelöscht.';
        }
    }
}

$users = db()->query('SELECT id, username, name, role, created_at, daily_target_minutes, balance_start_date FROM users ORDER BY username')->fetchAll();

renderHeader('Verwaltung', 'admin');
?>
<?php if ($msg): ?><p class="flash success"><?= h($msg) ?></p><?php endif; ?>
<?php if ($err): ?><p class="flash error"><?= h($err) ?></p><?php endif; ?>

<section class="card">
    <h2>Neuen Benutzer anlegen</h2>
    <form method="post" class="inline-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_user">
        <label>Benutzername<input type="text" name="username" required maxlength="100"></label>
        <label>Name<input type="text" name="name" maxlength="100" placeholder="z.B. Max Mustermann"></label>
        <label>Passwort<input type="password" name="password" required minlength="8"></label>
        <label>Soll/Tag (Min)<input type="number" name="daily_target_minutes" value="480" min="0" max="1440" style="width:90px"></label>
        <label>Konto-Start<input type="date" name="balance_start_date" value="<?= h(date('Y-m-d')) ?>"></label>
        <label>Rolle
            <select name="role">
                <?php foreach ($assignableRoles as $k => $label): ?>
                    <option value="<?= h($k) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="primary">Anlegen</button>
    </form>
</section>

<section class="card">
    <h2>Benutzer</h2>
    <div class="table-wrap">
    <table class="users">
        <thead><tr><th>Benutzer</th><th>Rolle</th><th>Zeitkonto</th><th>Erstellt</th><th>Aktionen</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u):
            $isMe = (int)$u['id'] === (int)$me['id'];
            $canEdit = canManageUser($me, $u);
        ?>
            <tr>
                <td data-label="Benutzer">
                    <?= h($u['username']) ?><?= $isMe ? ' <span class="muted">(du)</span>' : '' ?>
                    <?php if ($canEdit): ?>
                    <form method="post" class="inline name-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_name">
                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                        <input type="text" name="name" maxlength="100" value="<?= h($u['name']) ?>" placeholder="Name" title="Name, z.B. für PDF-Exporte">
                        <button type="submit">OK</button>
                    </form>
                    <?php elseif ($u['name'] !== ''): ?>
                        <br><span class="muted"><?= h($u['name']) ?></span>
                    <?php endif; ?>
                </td>
                <td data-label="Rolle">
                    <?php if ($canEdit && !$isMe): ?>
                        <form method="post" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="set_role">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <select name="role" onchange="if (confirm('Rolle ändern?')) this.form.submit(); else this.form.reset();">
                                <?php foreach ($assignableRoles as $k => $label): ?>
                                    <option value="<?= h($k) ?>" <?= $u['role'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <noscript><button type="submit">Setzen</button></noscript>
                        </form>
                    <?php else: ?>
                        <?= h(roleLabel($u['role'])) ?>
                    <?php endif; ?>
                </td>
                <td data-label="Zeitkonto">
                    <?php if ($canEdit): ?>
                    <form method="post" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_balance">
                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                        <input type="number" name="daily_target_minutes" value="<?= (int)$u['daily_target_minutes'] ?>" min="0" max="1440" style="width:70px" title="Soll/Tag (Min)">
                        <input type="date" name="balance_start_date" value="<?= h($u['balance_start_date']) ?>" title="Startdatum">
                        <button type="submit">Speichern</button>
                    </form>
                    <?php else: ?>
                        <span class="muted"><?= sprintf('%dh %02dm', intdiv((int)$u['daily_target_minutes'], 60), (int)$u['daily_target_minutes'] % 60) ?> / Tag</span>
                    <?php endif; ?>
                </td>
                <td data-label="Erstellt"><?= h($u['created_at']) ?></td>
                <td data-label="Aktionen" class="row-actions">
                    <?php if ($canEdit): ?>
                        <form method="post" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="reset_password">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <input type="password" name="password" placeholder="Neues Passwort" minlength="8" required>
                            <button type="submit">PW setzen</button>
                        </form>
                        <?php if (!$isMe): ?>
                            <form method="post" class="inline" onsubmit="return confirm('Benutzer und alle Zeiten löschen?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_user">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="danger">Löschen</button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="muted">Nur durch Admins änderbar</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</section>

<?php if ($meIsAdmin): ?>
<section class="card">
    <h2>Footer</h2>
    <form method="post" class="footer-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_footer">
        <label>Text (optional)<input type="text" name="footer_text" maxlength="300" value="<?= h(setting('footer_text')) ?>" placeholder="z.B. © Firma GmbH"></label>
        <label>Links, einer pro Zeile im Format „Name | URL“
            <textarea name="footer_links" rows="4" placeholder="Datenschutz | https://example.de/datenschutz&#10;Impressum | https://example.de/impressum"><?= h(setting('footer_links')) ?></textarea>
        </label>
        <p class="hint">Der Footer erscheint auf allen Seiten, auch auf der Login-Seite.</p>
        <button type="submit" class="primary">Speichern</button>
    </form>
</section>

<section class="card" id="push">
    <h2>Push-Erinnerungen (Planer)</h2>
    <?php
    $lastRun = setting('reminder_last_run');
    $lastErr = setting('reminder_last_error');
    $subCount = (int)db()->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn();
    $cronUrl = (setting('app_url') ?: ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'example.de'))) . '/cron.php?key=' . cronKey();
    ?>
    <?php if (!webPushAvailable()): ?>
        <p class="error">Auf dem Server fehlt die PHP-Erweiterung <code>openssl</code> oder <code>curl</code>. Ohne sie können keine Push-Mitteilungen gesendet werden.</p>
    <?php endif; ?>
    <p>Damit Erinnerungen pünktlich kommen, muss auf dem Server jede Minute der Erinnerungsdienst laufen. Eine der beiden Varianten als Cronjob einrichten (beim Hoster meist unter „Cronjobs“ oder „Geplante Aufgaben“):</p>
    <p class="hint">Kommandozeile (bevorzugt):</p>
    <pre class="code">* * * * * php <?= h(realpath(__DIR__ . '/../includes/cron_reminders.php') ?: 'includes/cron_reminders.php') ?></pre>
    <p class="hint">Oder per URL-Aufruf (wenn der Hoster nur URLs aufrufen kann):</p>
    <pre class="code"><?= h($cronUrl) ?></pre>
    <p class="hint">Letzter Lauf: <?= $lastRun !== '' ? h(date('d.m.Y H:i:s', strtotime($lastRun))) : 'noch nie' ?> · Registrierte Geräte: <?= $subCount ?><?= $lastErr !== '' ? ' · Letzter Fehler: ' . h($lastErr) : '' ?></p>
    <form method="post" class="inline-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_push">
        <label>Kontakt für Push-Dienste (E-Mail, optional)<input type="text" name="push_contact" maxlength="200" value="<?= h(setting('push_contact')) ?>" placeholder="<?= h(setting('app_url') ?: 'name@firma.de') ?>"></label>
        <button type="submit" class="primary">Speichern</button>
    </form>
    <form method="post" class="inline-form" style="margin-top:8px" onsubmit="return confirm('Neuen Schlüssel erzeugen? Die bisherige Cron-URL funktioniert dann nicht mehr.')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="regen_cron_key">
        <button type="submit">Neuen Cron-Schlüssel erzeugen</button>
    </form>
</section>
<?php endif; ?>

<section class="card">
    <h2>CSV-Export</h2>
    <form method="get" action="/admin_export.php" class="inline-form">
        <label>Typ
            <select name="type">
                <option value="work">Arbeitszeit</option>
                <option value="jobs">Aufträge</option>
            </select>
        </label>
        <label>Benutzer
            <select name="user_id">
                <option value="">Alle</option>
                <?php foreach ($users as $u): ?>
                    <option value="<?= (int)$u['id'] ?>"><?= h($u['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Von<input type="date" name="from"></label>
        <label>Bis<input type="date" name="to"></label>
        <label>Abgerechnet
            <select name="recorded">
                <option value="all">Alle (nur Aufträge)</option>
                <option value="open">Nur offen</option>
                <option value="done">Nur abgerechnet</option>
            </select>
        </label>
        <button type="submit" class="primary">Exportieren</button>
    </form>
    <p class="hint">Den monatlichen PDF-Export je Kunde findest du unter <a href="/customers.php">Kunden</a>.</p>
</section>
<?php
renderFooter();
