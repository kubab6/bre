<?php
declare(strict_types=1);

/**
 * Erinnerungsdienst für den Planer: sendet fällige Push-Erinnerungen.
 * Per Cronjob jede Minute aufrufen, z.B.:
 *   * * * * * php /pfad/zur/app/includes/cron_reminders.php
 * Alternativ (Hoster ohne Kommandozeile) per URL: /cron.php?key=… (siehe Verwaltung).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Nur über die Kommandozeile.');
}

require_once __DIR__ . '/planner.php';

$stats = sendDueReminders();
$line = sprintf('[%s] fällig: %d, gesendet: %d%s', date('Y-m-d H:i:s'), $stats['due'], $stats['sent'],
    $stats['errors'] ? ', Fehler: ' . implode('; ', $stats['errors']) : '');
if ($stats['due'] > 0 || $stats['errors'] || in_array('-v', $argv, true)) {
    echo $line, PHP_EOL;
}
exit($stats['errors'] ? 1 : 0);
