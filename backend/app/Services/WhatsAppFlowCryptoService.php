<?php

namespace App\Services;

use RuntimeException;

/**
 * Servicio criptográfico oficial para Meta WhatsApp Flows (Data API v3.0).
 *
 * Implementa:
 * - Generación de par de llaves RSA-2048.
 * - Descifrado híbrido RSA-OAEP-SHA256 (RFC 8017) + AES-128-GCM.
 * - Cifrado de respuesta AES-128-GCM con IV invertido bit a bit (~IV).
 * - Firma HMAC-SHA256 de flow_token para enrutamiento seguro multi-tenant.
 */
class WhatsAppFlowCryptoService
{
    private const TAG_LENGTH = 16;

    /**
     * Genera un par de llaves RSA de 2048 bits en formato PEM.
     *
     * @return array{private_key: string, public_key: string}
     */
    public function generateKeyPair(): array
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if (! $resource) {
            throw new RuntimeException('No se pudo generar el par de llaves RSA-2048 con OpenSSL.');
        }

        $privateKeyPem = '';
        if (! openssl_pkey_export($resource, $privateKeyPem)) {
            throw new RuntimeException('No se pudo exportar la llave privada RSA.');
        }

        $details = openssl_pkey_get_details($resource);
        $publicKeyPem = $details['key'] ?? '';

        if (empty($publicKeyPem)) {
            throw new RuntimeException('No se pudo extraer la llave pública RSA.');
        }

        return [
            'private_key' => $privateKeyPem,
            'public_key' => $publicKeyPem,
        ];
    }

    /**
     * Descifra una petición entrante de Meta WhatsApp Flows.
     *
     * @param array{encrypted_flow_data: string, encrypted_aes_key: string, initial_vector: string} $payload
     * @return array{decryptedBody: array, aesKey: string, initialVector: string}
     */
    public function decryptRequest(array $payload, string $privateKeyPem, ?string $passphrase = null): array
    {
        $encryptedFlowData = base64_decode((string) ($payload['encrypted_flow_data'] ?? ''), true);
        $encryptedAesKey = base64_decode((string) ($payload['encrypted_aes_key'] ?? ''), true);
        $initialVector = base64_decode((string) ($payload['initial_vector'] ?? ''), true);

        if ($encryptedFlowData === false || $encryptedAesKey === false || $initialVector === false) {
            throw new RuntimeException('Payload cifrado de WhatsApp Flow con base64 inválido.');
        }

        if (strlen($encryptedFlowData) <= self::TAG_LENGTH) {
            throw new RuntimeException('encrypted_flow_data demasiado corto para contener tag GCM.');
        }

        $aesKey = $this->rsaOaepSha256Decrypt($encryptedAesKey, $privateKeyPem, $passphrase);

        $cipherText = substr($encryptedFlowData, 0, -self::TAG_LENGTH);
        $tag = substr($encryptedFlowData, -self::TAG_LENGTH);

        $cipherAlgo = strlen($aesKey) === 32 ? 'aes-256-gcm' : 'aes-128-gcm';
        $decryptedJson = openssl_decrypt(
            $cipherText,
            $cipherAlgo,
            $aesKey,
            OPENSSL_RAW_DATA,
            $initialVector,
            $tag
        );

        if ($decryptedJson === false) {
            throw new RuntimeException('Falló el descifrado AES-GCM del payload de WhatsApp Flow.');
        }

        $decoded = json_decode($decryptedJson, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('El contenido descifrado del WhatsApp Flow no es JSON válido.');
        }

        return [
            'decryptedBody' => $decoded,
            'aesKey' => $aesKey,
            'initialVector' => $initialVector,
        ];
    }

    /**
     * Cifra la respuesta del endpoint de WhatsApp Flows (AES-GCM con IV invertido).
     */
    public function encryptResponse(array $response, string $aesKey, string $initialVector): string
    {
        $flippedIv = ~$initialVector;
        $plaintext = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($plaintext === false) {
            throw new RuntimeException('No se pudo serializar la respuesta JSON del Flow.');
        }

        $cipherAlgo = strlen($aesKey) === 32 ? 'aes-256-gcm' : 'aes-128-gcm';
        $tag = '';
        $cipherText = openssl_encrypt(
            $plaintext,
            $cipherAlgo,
            $aesKey,
            OPENSSL_RAW_DATA,
            $flippedIv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($cipherText === false) {
            throw new RuntimeException('Falló el cifrado AES-GCM de la respuesta de WhatsApp Flow.');
        }

        return base64_encode($cipherText . $tag);
    }

    /**
     * Construye un payload cifrado idéntico al que envía Meta (útil para tests automatizados).
     *
     * @return array{encrypted_flow_data: string, encrypted_aes_key: string, initial_vector: string, aes_key: string, iv: string}
     */
    public function encryptRequestForTest(array $body, string $publicKeyPem): array
    {
        $aesKey = random_bytes(16);
        $iv = random_bytes(16);
        $plaintext = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $tag = '';
        $cipherText = openssl_encrypt(
            $plaintext,
            'aes-128-gcm',
            $aesKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        $encryptedAesKey = $this->rsaOaepSha256Encrypt($aesKey, $publicKeyPem);

        return [
            'encrypted_flow_data' => base64_encode($cipherText . $tag),
            'encrypted_aes_key' => base64_encode($encryptedAesKey),
            'initial_vector' => base64_encode($iv),
            'aes_key' => $aesKey,
            'iv' => $iv,
        ];
    }

    /**
     * Descifra una respuesta del endpoint de WhatsApp Flows (útil para tests automatizados).
     */
    public function decryptResponseForTest(string $base64Response, string $aesKey, string $initialVector): array
    {
        $raw = base64_decode($base64Response, true);
        if ($raw === false || strlen($raw) <= self::TAG_LENGTH) {
            throw new RuntimeException('Respuesta cifrada de Flow inválida.');
        }

        $cipherText = substr($raw, 0, -self::TAG_LENGTH);
        $tag = substr($raw, -self::TAG_LENGTH);
        $flippedIv = ~$initialVector;

        $cipherAlgo = strlen($aesKey) === 32 ? 'aes-256-gcm' : 'aes-128-gcm';
        $json = openssl_decrypt($cipherText, $cipherAlgo, $aesKey, OPENSSL_RAW_DATA, $flippedIv, $tag);

        if ($json === false) {
            throw new RuntimeException('No se pudo descifrar la respuesta del Flow.');
        }

        return json_decode($json, true) ?? [];
    }

    /**
     * Genera un flow_token firmado con HMAC-SHA256 que identifica al Tenant y al teléfono de la clienta.
     */
    public function buildFlowToken(int $tenantId, string $clientPhone, array $extra = []): string
    {
        $data = array_merge([
            't' => $tenantId,
            'p' => preg_replace('/\D/', '', $clientPhone),
            'ts' => time(),
        ], $extra);

        $encoded = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $secret = (string) config('app.key', 'citaclave_flow_secret_2026');
        $sig = substr(hash_hmac('sha256', $encoded, $secret), 0, 24);

        return "{$encoded}.{$sig}";
    }

    /**
     * Valida y decodifica un flow_token firmado.
     *
     * @return array{tenant_id: int, client_phone: string, timestamp: int, raw: array}|null
     */
    public function parseFlowToken(?string $token): ?array
    {
        if (empty($token) || ! str_contains($token, '.')) {
            return null;
        }

        [$encoded, $sig] = explode('.', $token, 2);
        $secret = (string) config('app.key', 'citaclave_flow_secret_2026');
        $expected = substr(hash_hmac('sha256', $encoded, $secret), 0, 24);

        if (! hash_equals($expected, $sig)) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/') . str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = json_decode((string) base64_decode($padded, true), true);

        if (! is_array($decoded) || empty($decoded['t'])) {
            return null;
        }

        return [
            'tenant_id' => (int) $decoded['t'],
            'client_phone' => (string) ($decoded['p'] ?? ''),
            'timestamp' => (int) ($decoded['ts'] ?? 0),
            'raw' => $decoded,
        ];
    }

    /**
     * Descifrado RSAES-OAEP con SHA-256 y MGF1-SHA256 (RFC 8017).
     */
    protected function rsaOaepSha256Decrypt(string $cipherText, string $privateKeyPem, ?string $passphrase = null): string
    {
        $privateKey = openssl_pkey_get_private($privateKeyPem, (string) ($passphrase ?? ''));
        if (! $privateKey) {
            throw new RuntimeException('Llave privada RSA inválida para WhatsApp Flow.');
        }

        $em = '';
        if (! openssl_private_decrypt($cipherText, $em, $privateKey, OPENSSL_NO_PADDING)) {
            throw new RuntimeException('Falló el descifrado RSA raw del encrypted_aes_key.');
        }

        $hLen = 32; // SHA-256
        $k = strlen($em);
        if ($k < 2 * $hLen + 2) {
            throw new RuntimeException('Bloque RSA demasiado corto para OAEP-SHA256.');
        }

        $y = ord($em[0]);
        $maskedSeed = substr($em, 1, $hLen);
        $maskedDB = substr($em, 1 + $hLen);

        $seedMask = $this->mgf1Sha256($maskedDB, $hLen);
        $seed = $maskedSeed ^ $seedMask;

        $dbMask = $this->mgf1Sha256($seed, $k - $hLen - 1);
        $db = $maskedDB ^ $dbMask;

        $lHash = hash('sha256', '', true);
        $lHashPrime = substr($db, 0, $hLen);

        if ($y !== 0 || ! hash_equals($lHash, $lHashPrime)) {
            throw new RuntimeException('Verificación OAEP-SHA256 fallida al descifrar AES key.');
        }

        $pos = $hLen;
        $dbLen = strlen($db);
        while ($pos < $dbLen && ord($db[$pos]) === 0) {
            $pos++;
        }

        if ($pos >= $dbLen || ord($db[$pos]) !== 1) {
            throw new RuntimeException('Separador OAEP 0x01 no encontrado.');
        }

        return substr($db, $pos + 1);
    }

    /**
     * Cifrado RSAES-OAEP con SHA-256 y MGF1-SHA256 (RFC 8017).
     */
    protected function rsaOaepSha256Encrypt(string $message, string $publicKeyPem): string
    {
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if (! $publicKey) {
            throw new RuntimeException('Llave pública RSA inválida.');
        }

        $details = openssl_pkey_get_details($publicKey);
        $k = (int) (($details['bits'] ?? 2048) / 8);
        $hLen = 32;
        $mLen = strlen($message);

        if ($mLen > $k - 2 * $hLen - 2) {
            throw new RuntimeException('Mensaje demasiado largo para RSA-OAEP-SHA256.');
        }

        $lHash = hash('sha256', '', true);
        $ps = str_repeat("\x00", $k - $mLen - 2 * $hLen - 2);
        $db = $lHash . $ps . "\x01" . $message;

        $seed = random_bytes($hLen);
        $dbMask = $this->mgf1Sha256($seed, $k - $hLen - 1);
        $maskedDB = $db ^ $dbMask;

        $seedMask = $this->mgf1Sha256($maskedDB, $hLen);
        $maskedSeed = $seed ^ $seedMask;

        $em = "\x00" . $maskedSeed . $maskedDB;

        $encrypted = '';
        if (! openssl_public_encrypt($em, $encrypted, $publicKey, OPENSSL_NO_PADDING)) {
            throw new RuntimeException('Falló el cifrado RSA raw.');
        }

        return $encrypted;
    }

    /**
     * Mask Generation Function MGF1 usando SHA-256 (RFC 8017).
     */
    protected function mgf1Sha256(string $seed, int $length): string
    {
        $mask = '';
        $counter = 0;

        while (strlen($mask) < $length) {
            $mask .= hash('sha256', $seed . pack('N', $counter), true);
            $counter++;
        }

        return substr($mask, 0, $length);
    }
}
