<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Authorization;

use SymSvel\Module\GoogleLogin\Oidc\GoogleAuthorization;

final readonly class GoogleAttempt
{
    public function __construct(public GoogleAuthorization $authorization, public string $mode, public ?int $userId)
    {
        if (!in_array($mode, ['login', 'link'], true) || ($mode === 'login' ? $userId !== null : ($userId === null || $userId < 1))) {
            throw new \InvalidArgumentException('Invalid Google authorization context.');
        }
    }
}
