<?php
declare(strict_types=1);

namespace Stain\Push;

/**
 * Web Push без библиотек: шифрование RFC 8291 (aes128gcm) и подпись VAPID RFC 8292 (ES256).
 * Ключи VAPID: bin/vapid.php → VAPID_PUBLIC_KEY (base64url, 65 байт), VAPID_PRIVATE_PEM (base64 от PEM).
 */
final class WebPush
{
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public function __construct(
        private readonly string $publicKey,
        private readonly string $privatePem,
        private readonly string $subject
    ) {}

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        return (string) base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    /** Новая пара ключей VAPID: [public base64url, private PEM]. */
    public static function generateKeys(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);
        return [self::b64u(self::rawPublic($key)), $pem];
    }

    /** Несжатая точка 0x04||X||Y (65 байт). */
    private static function rawPublic(\OpenSSLAsymmetricKey $key): string
    {
        $d = openssl_pkey_get_details($key);
        return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function publicFromRaw(string $raw): \OpenSSLAsymmetricKey
    {
        if (strlen($raw) !== 65 || $raw[0] !== "\x04") {
            throw new \InvalidArgumentException('Некорректный ключ подписки');
        }
        $der = hex2bin(self::P256_SPKI_PREFIX) . $raw;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $k = openssl_pkey_get_public($pem);
        if ($k === false) {
            throw new \InvalidArgumentException('Некорректный ключ подписки');
        }
        return $k;
    }

    /**
     * Тело запроса aes128gcm для получателя.
     * @param string $uaPublic 65 байт p256dh, @param string $authSecret 16 байт auth
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?\OpenSSLAsymmetricKey $ephemeral = null, ?string $salt = null): string
    {
        $ephemeral ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $salt ??= random_bytes(16);
        $asPublic = self::rawPublic($ephemeral);
        $ecdh = openssl_pkey_derive(self::publicFromRaw($uaPublic), $ephemeral, 32);
        if ($ecdh === false) {
            throw new \RuntimeException('ECDH не удался');
        }
        $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
    }

    /** JWT VAPID (ES256): подпись DER переводится в r||s по 32 байта. */
    public function vapidHeader(string $endpoint, ?int $now = null): string
    {
        $aud = (string) preg_replace('~^(https://[^/]+).*$~', '$1', $endpoint);
        $head = self::b64u('{"typ":"JWT","alg":"ES256"}');
        $body = self::b64u((string) json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => $this->subject], JSON_UNESCAPED_SLASHES));
        $key = openssl_pkey_get_private($this->privatePem);
        if ($key === false || !openssl_sign($head . '.' . $body, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Подпись VAPID не удалась');
        }
        return 'vapid t=' . $head . '.' . $body . '.' . self::b64u(self::derToRaw($der)) . ', k=' . $this->publicKey;
    }

    private static function derToRaw(string $der): string
    {
        $off = 2;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$off + 1]);
            $int = substr($der, $off + 2, $len);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $off += 2 + $len;
        }
        return $out;
    }

    /** Отправить; возвращает HTTP-код службы (201 — принято, 404/410 — подписки больше нет). */
    public function send(array $sub, array $message, int $ttl = 600): int
    {
        $body = self::encrypt((string) json_encode($message, JSON_UNESCAPED_UNICODE), self::unb64u($sub['p256dh']), self::unb64u($sub['auth']));
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $this->vapidHeader($sub['endpoint']),
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: ' . $ttl,
                'Urgency: high',
            ],
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }
}
