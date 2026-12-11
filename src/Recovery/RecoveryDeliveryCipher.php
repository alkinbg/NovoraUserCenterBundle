<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

/** @internal Authenticated encryption with an explicitly provisioned, dedicated key. */
final readonly class RecoveryDeliveryCipher
{
    private string $key;

    public function __construct(#[\SensitiveParameter] string $key, private string $source)
    {
        if (!extension_loaded('sodium')) {
            throw new \LogicException('The recovery outbox requires ext-sodium.');
        }
        $decoded = base64_decode($key, true);
        if (false === $decoded || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== strlen($decoded)
            || !preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $source)) {
            throw new \InvalidArgumentException('Recovery outbox requires a dedicated base64-encoded 32-byte key and a valid source.');
        }
        $this->key = $decoded;
    }

    public function seal(string $requestId, #[\SensitiveParameter] RecoveryDelivery $delivery): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = json_encode([
            'version' => 1,
            'source' => $this->source,
            'request' => $requestId,
            'email' => $delivery->recipient->email,
            'token' => $delivery->token->getToken(),
            'expires' => $delivery->token->getExpiresAt()->getTimestamp(),
        ], JSON_THROW_ON_ERROR);

        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function open(string $requestId, #[\SensitiveParameter] string $sealed): ?RecoveryDeliveryPayload
    {
        if (strlen($sealed) > 8192) {
            return null;
        }
        $encoded = base64_decode($sealed, true);
        if (false === $encoded || strlen($encoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $nonce = substr($encoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($encoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $this->key);
        if (false === $plain) {
            return null;
        }
        try {
            $data = json_decode($plain, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($data) || 1 !== ($data['version'] ?? null) || $this->source !== ($data['source'] ?? null)
                || $requestId !== ($data['request'] ?? null) || !is_string($data['email'] ?? null)
                || !is_string($data['token'] ?? null) || !is_int($data['expires'] ?? null)) {
                return null;
            }

            return new RecoveryDeliveryPayload($data['email'], $data['token'], $data['expires']);
        } catch (\JsonException|\InvalidArgumentException) {
            return null;
        }
    }
}
