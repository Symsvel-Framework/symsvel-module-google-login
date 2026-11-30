<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Settings;

final readonly class GoogleLoginConfiguration
{
    private function __construct(
        public string $clientId,
        #[\SensitiveParameter] private string $clientSecret,
        public string $redirectUri,
        public bool $registrationEnabled,
        private string $revision,
    ) {}

    public static function fromSettings(array $values, string $appOrigin, string $environment, string $revision): ?self
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $revision) || ($values['google-login.enabled'] ?? null) !== '1') return null;
        $id = $values['google-login.client_id'] ?? null;
        $secret = $values['google-login.client_secret'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9._-]{1,255}\.apps\.googleusercontent\.com$/D', $id)
            || !is_string($secret) || trim($secret) !== $secret || $secret === '' || strlen($secret) > 1024
            || preg_match('/[\x00-\x20\x7f]/', $secret)) return null;
        if (!preg_match('~^https?://(?:[a-z0-9.-]+|\[::1\])(?::[0-9]{1,5})?$~D', $appOrigin)) return null;
        $parts = parse_url($appOrigin);
        if ($parts === false || !isset($parts['host'], $parts['scheme']) || (isset($parts['port']) && $parts['port'] < 1)) return null;
        if ($parts['scheme'] !== 'https' && ($environment !== 'dev' || !in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true))) return null;
        return new self($id, $secret, $appOrigin.'/google-login/callback', ($values['google-login.registration_enabled'] ?? null) === '1', $revision);
    }

    public function secret(): string { return $this->clientSecret; }

    /** Changing any relevant persisted setting invalidates pending authorizations. */
    public function fingerprint(): string
    {
        return hash_hmac('sha256', json_encode([$this->clientId, $this->redirectUri, $this->registrationEnabled, $this->revision], JSON_THROW_ON_ERROR), $this->clientSecret);
    }

    public function __debugInfo(): array
    {
        return ['clientId' => $this->clientId, 'redirectUri' => $this->redirectUri, 'registrationEnabled' => $this->registrationEnabled];
    }
}
