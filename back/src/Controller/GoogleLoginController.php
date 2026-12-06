<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Auth\Browser\TrustedAppOrigin;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettings;

/** Starts only a login attempt. Auth owns completion and the browser session. */
final readonly class GoogleLoginController
{
    public function __construct(
        private TrustedAppOrigin $origin,
        private GoogleLoginSettings $settings,
        private GoogleAttemptStore $attempts,
    ) {}

    #[Route('/apiopen/google-login/status', name: 'symsvel_google_login_status', methods: ['POST'], format: 'json')]
    public function status(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::reply(['error' => ['code' => 'forbidden']], 403);
        return self::reply(['enabled' => $this->settings->current() !== null]);
    }

    #[Route('/apiopen/google-login/start', name: 'symsvel_google_login_start', methods: ['POST'], format: 'json')]
    public function start(Request $request): JsonResponse
    {
        if (!$this->origin->accepts($request)) return self::reply(['error' => ['code' => 'forbidden']], 403);
        if (!str_starts_with(strtolower($request->headers->get('Content-Type', '')), 'application/json')
            || strlen($request->getContent()) > 1024) return self::reply(['error' => ['code' => 'invalid_request']], 400);
        try { $body = json_decode($request->getContent(), true, 4, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return self::reply(['error' => ['code' => 'invalid_request']], 400); }
        if (!is_array($body) || array_keys($body) !== ['browser_proof']
            || !is_string($body['browser_proof']) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $body['browser_proof'])) {
            return self::reply(['error' => ['code' => 'invalid_request']], 400);
        }
        $config = $this->settings->current();
        if ($config === null) return self::reply(['error' => ['code' => 'unavailable']], 409);
        $attempt = $this->attempts->start($body['browser_proof'], $config->fingerprint(),
            (string) $request->getClientIp(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if ($attempt === null) return self::reply(['error' => ['code' => 'unavailable']], 429);
        return self::reply(['authorization_url' => $attempt->authorization->url($config->clientId, $config->redirectUri)]);
    }

    private static function reply(array $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
}
