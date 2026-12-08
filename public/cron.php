<?php
declare(strict_types=1);

// Erinnerungsdienst per URL für Hoster ohne Kommandozeilen-Cronjob:
// jede Minute https://…/cron.php?key=<Schlüssel aus der Verwaltung> aufrufen.
require_once __DIR__ . '/../includes/planner.php';

header('Content-Type: text/plain; charset=utf-8');
$key = $_GET['key'] ?? '';
if (!is_string($key) || setting('cron_key') === '' || !hash_equals(setting('cron_key'), $key)) {
    http_response_code(403);
    exit('Ungültiger Schlüssel');
}
$stats = sendDueReminders();
echo 'OK fällig: ', $stats['due'], ', gesendet: ', $stats['sent'];
if ($stats['errors']) echo "\nFehler: ", implode('; ', $stats['errors']);
