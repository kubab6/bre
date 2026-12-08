<?php
declare(strict_types=1);

/**
 * Web Push ohne externe Bibliothek: VAPID (RFC 8292) und Verschlüsselung
 * der Nachricht nach RFC 8291 (aes128gcm). Benötigt nur die PHP-Erweiterungen
 * openssl und curl.
 */

require_once __DIR__ . '/db.php';

function b64uEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64uDecode(string $data): string|false {
    $data = strtr(trim($data), '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    return base64_decode($data, true);
}

function webPushAvailable(): bool {
    return function_exists('openssl_pkey_derive') && function_exists('curl_init')
        && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
}

/** Neues P-256-Schlüsselpaar. */
function ecNewKey(): OpenSSLAsymmetricKey {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false) throw new RuntimeException('EC-Schlüssel konnte nicht erzeugt werden (openssl).');
    return $key;
}

/** Öffentlicher Schlüssel als unkomprimierter Punkt (65 Byte, 0x04 || X || Y). */
function ecPublicRaw(OpenSSLAsymmetricKey $key): string {
    $d = openssl_pkey_get_details($key);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

/** PEM-Hülle für einen rohen P-256-Punkt, damit openssl ihn lesen kann. */
function ecPublicPem(string $raw): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * VAPID-Schlüssel der App. Werden beim ersten Bedarf erzeugt und in der
 * Datenbank (settings) gespeichert. Ändern sie sich, sind alle bisherigen
 * Abos ungültig.
 */
function vapidKeys(): array {
    $pem = setting('vapid_private_pem');
    $pub = setting('vapid_public');
    if ($pem === '' || $pub === '') {
        $key = ecNewKey();
        openssl_pkey_export($key, $pem);
        $pub = b64uEncode(ecPublicRaw($key));
        setSetting('vapid_private_pem', $pem);
        setSetting('vapid_public', $pub);
    }
    return ['private_pem' => $pem, 'public' => $pub];
}

/** ECDSA-Signatur von DER (SEQUENCE{r,s}) in das JWT-Format r||s (64 Byte). */
function ecdsaDerToRaw(string $der): string {
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        if (ord($der[$pos]) !== 0x02) throw new RuntimeException('Ungültige Signatur.');
        $len = ord($der[$pos + 1]);
        $int = substr($der, $pos + 2, $len);
        $pos += 2 + $len;
        $int = ltrim($int, "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
    }
    return $out;
}

/** Absender-Kontakt für VAPID ("sub"); Apple verlangt eine gültige URL oder mailto:. */
function vapidSubject(): string {
    $c = trim(setting('push_contact'));
    if ($c !== '') {
        if (str_contains($c, '@') && !str_starts_with($c, 'mailto:')) $c = 'mailto:' . $c;
        return $c;
    }
    $url = setting('app_url');
    return $url !== '' ? $url : 'mailto:admin@localhost.localdomain';
}

function vapidAuthHeader(string $endpoint): string {
    $keys = vapidKeys();
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $header = b64uEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = b64uEncode(json_encode([
        'aud' => $aud,
        'exp' => time() + 12 * 3600,
        'sub' => vapidSubject(),
    ], JSON_UNESCAPED_SLASHES));
    $input = $header . '.' . $claims;
    $priv = openssl_pkey_get_private($keys['private_pem']);
    if (!$priv || !openssl_sign($input, $der, $priv, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('VAPID-Signatur fehlgeschlagen.');
    }
    $jwt = $input . '.' . b64uEncode(ecdsaDerToRaw($der));
    return 'vapid t=' . $jwt . ', k=' . $keys['public'];
}

/**
 * Nachricht für ein Abo verschlüsseln (RFC 8291, Content-Encoding aes128gcm).
 * $uaPublic: 65 Byte p256dh des Browsers, $authSecret: 16 Byte auth.
 */
function webPushEncrypt(string $payload, string $uaPublic, string $authSecret): string {
    $local = ecNewKey();
    $localPublic = ecPublicRaw($local);
    $peer = openssl_pkey_get_public(ecPublicPem($uaPublic));
    if ($peer === false) throw new RuntimeException('Ungültiger Schlüssel im Abo.');
    $shared = openssl_pkey_derive($peer, $local, 32);
    if ($shared === false) throw new RuntimeException('ECDH fehlgeschlagen.');

    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $localPublic, $authSecret);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

    // Ein einziger Datensatz: Nachricht + Trennzeichen 0x02 (letzter Datensatz).
    $tag = '';
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) throw new RuntimeException('Verschlüsselung fehlgeschlagen.');

    return $salt . pack('N', 4096) . chr(strlen($localPublic)) . $localPublic . $cipher . $tag;
}

/**
 * Eine Push-Nachricht senden. $sub: endpoint, p256dh, auth (base64url).
 * Gibt den HTTP-Status zurück (201 = angenommen, 404/410 = Abo abgelaufen).
 */
function webPushSend(array $sub, array $message, int $ttl = 86400): array {
    $uaPublic = b64uDecode($sub['p256dh']);
    $auth = b64uDecode($sub['auth']);
    if ($uaPublic === false || strlen($uaPublic) !== 65 || $auth === false || strlen($auth) < 16) {
        return ['status' => 410, 'error' => 'Ungültiges Abo'];
    }
    $body = webPushEncrypt(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $uaPublic, $auth);
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . vapidAuthHeader($sub['endpoint']),
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: ' . $ttl,
            'Urgency: high',
        ],
    ]);
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $resp === false ? curl_error($ch) : (string)$resp;
    return ['status' => $status, 'error' => $status >= 200 && $status < 300 ? '' : mb_substr($err, 0, 300)];
}
