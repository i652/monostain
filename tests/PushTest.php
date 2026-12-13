<?php
declare(strict_types=1);

use Stain\Push\WebPush;
use Stain\Services\PushService;

/** Web Push: допустимые адреса служб и формат зашифрованного тела. */
final class PushTest
{
    public static function run(): void
    {
        $ok = PushService::allowedEndpoint('https://fcm.googleapis.com/fcm/send/abc')
            && PushService::allowedEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x')
            && PushService::allowedEndpoint('https://web.push.apple.com/abc')
            && !PushService::allowedEndpoint('http://fcm.googleapis.com/x')
            && !PushService::allowedEndpoint('https://fcm.googleapis.com:8443/x')
            && !PushService::allowedEndpoint('https://169.254.169.254/latest')
            && !PushService::allowedEndpoint('https://push.apple.com.evil.test/x');
        if (!$ok) {
            throw new \RuntimeException('PushTest: проверка адресов служб');
        }
        // Тело aes128gcm: соль 16 + rs 4 + idlen 1 + ключ 65 + шифротекст (данные + 1 байт разделителя + 16 тег).
        $recv = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($recv);
        $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $body = WebPush::encrypt('hello', $pub, random_bytes(16));
        if (strlen($body) !== 16 + 4 + 1 + 65 + 5 + 1 + 16 || unpack('N', substr($body, 16, 4))[1] !== 4096 || ord($body[20]) !== 65) {
            throw new \RuntimeException('PushTest: формат тела aes128gcm');
        }
    }
}
