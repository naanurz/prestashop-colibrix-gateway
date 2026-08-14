<?php

namespace PrestaShop\Module\ColibrixGateway\Security;

use Db;

class TokenManager
{
    /** @var \Presta_Plugin */
    private $module;

    public function __construct(\Presta_Plugin $module)
    {
        $this->module = $module;
    }

    public function buildReturnUrl($cartId, $secureKey, $method, $result)
    {
        $expires = time() + \Presta_Plugin::RETURN_TOKEN_TTL;

        return $this->module->rewriteGatewayPublicUrl($this->module->buildModuleLink('return', array(
            'cart_id' => (int) $cartId,
            'method' => (string) $method,
            'result' => (string) $result,
            'expires' => (int) $expires,
            'token' => $this->generateSignedToken('return', array(
                (int) $cartId,
                (string) $secureKey,
                (string) $method,
                (int) $expires,
            )),
        ), true));
    }

    public function isValidReturnRequest($cartId, $secureKey, $method, $expires, $token)
    {
        return $this->isValidTokenRequest('return', $cartId, $secureKey, $method, $expires, $token);
    }

    public function buildCheckoutRequestData($cartId, $secureKey, $method)
    {
        $expires = time() + \Presta_Plugin::CHECKOUT_TOKEN_TTL;
        $nonce = $this->generateNonce();
        $token = $this->generateSignedToken('checkout', array(
            (int) $cartId,
            (string) $secureKey,
            (string) $method,
            (int) $expires,
            (string) $nonce,
        ));

        if (!$this->storeSingleUseToken('checkout', $token, $expires, $cartId)) {
            return array();
        }

        return array(
            'method' => (string) $method,
            'expires' => (int) $expires,
            'nonce' => (string) $nonce,
            'token' => $token,
        );
    }

    public function isValidCheckoutRequest($cartId, $secureKey, $method, $expires, $token, $nonce)
    {
        if (!$this->isValidCheckoutTokenRequest($cartId, $secureKey, $method, $expires, $token, $nonce)) {
            return false;
        }

        return $this->consumeSingleUseToken('checkout', $token);
    }

    public function buildSignedErrorMessageParams($message)
    {
        $message = base64_encode((string) $message);
        $expires = time() + \Presta_Plugin::ERROR_MESSAGE_TOKEN_TTL;

        return array(
            'message' => $message,
            'message_expires' => (int) $expires,
            'message_token' => $this->generateSignedToken('error_message', array(
                (string) $message,
                (int) $expires,
            )),
        );
    }

    public function isValidSignedErrorMessage($message, $expires, $token)
    {
        if (empty($message) || empty($token) || (int) $expires < time()) {
            return false;
        }

        return hash_equals(
            $this->generateSignedToken('error_message', array(
                (string) $message,
                (int) $expires,
            )),
            (string) $token
        );
    }

    public function generateSignedToken($purpose, array $parts)
    {
        array_unshift($parts, (string) $purpose);

        return hash_hmac(
            'sha256',
            implode('|', array_map('strval', $parts)),
            $this->module->getSignatureKey()
        );
    }

    private function isValidTokenRequest($purpose, $cartId, $secureKey, $method, $expires, $token)
    {
        if (empty($token) || empty($secureKey) || (int) $cartId <= 0 || (int) $expires < time()) {
            return false;
        }

        return hash_equals(
            $this->generateSignedToken($purpose, array(
                (int) $cartId,
                (string) $secureKey,
                (string) $method,
                (int) $expires,
            )),
            (string) $token
        );
    }

    private function isValidCheckoutTokenRequest($cartId, $secureKey, $method, $expires, $token, $nonce)
    {
        if (empty($nonce)) {
            return false;
        }

        if (empty($token) || empty($secureKey) || (int) $cartId <= 0 || (int) $expires < time()) {
            return false;
        }

        return hash_equals(
            $this->generateSignedToken('checkout', array(
                (int) $cartId,
                (string) $secureKey,
                (string) $method,
                (int) $expires,
                (string) $nonce,
            )),
            (string) $token
        );
    }

    private function generateNonce()
    {
        return bin2hex(random_bytes(16));
    }

    private function storeSingleUseToken($purpose, $token, $expires, $cartId)
    {
        $now = date('Y-m-d H:i:s');

        return Db::getInstance()->insert(\Presta_Plugin::TABLE_TOKEN, array(
            'purpose' => pSQL((string) $purpose),
            'token_hash' => pSQL(hash('sha256', (string) $token)),
            'cart_id' => (int) $cartId,
            'expires_at' => pSQL(date('Y-m-d H:i:s', (int) $expires)),
            'created_at' => pSQL($now),
        ));
    }

    private function consumeSingleUseToken($purpose, $token)
    {
        $sql = 'UPDATE `' . _DB_PREFIX_ . bqSQL(\Presta_Plugin::TABLE_TOKEN) . '`
            SET `consumed_at` = "' . pSQL(date('Y-m-d H:i:s')) . '"
            WHERE `purpose` = "' . pSQL((string) $purpose) . '"
              AND `token_hash` = "' . pSQL(hash('sha256', (string) $token)) . '"
              AND `consumed_at` IS NULL
              AND `expires_at` >= "' . pSQL(date('Y-m-d H:i:s')) . '"';

        if (!Db::getInstance()->execute($sql)) {
            return false;
        }

        return (int) Db::getInstance()->Affected_Rows() === 1;
    }
}
