<?php

namespace PcmConnector;

final class Credentials
{
    public function __construct($shopKey)
    {
        $this->key = hash_hmac('sha256', 'pcmconnector-token-v1', $shopKey, true);
    }

    private $key;

    public function seal($token, $scope)
    {
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($token, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $scope);
        if ($encrypted === false) {
            throw new \RuntimeException('Could not protect the local credential.');
        }

        return base64_encode($nonce.$tag.$encrypted);
    }

    public function open($value, $scope)
    {
        $protected = base64_decode($value, true);
        if ($protected === false || strlen($protected) !== 92) {
            throw new \RuntimeException('Invalid stored connector credential.');
        }
        $token = openssl_decrypt(substr($protected, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($protected, 0, 12), substr($protected, 12, 16), $scope);
        if ($token === false) {
            throw new \RuntimeException('Could not unlock the local credential.');
        }

        return $token;
    }
}
