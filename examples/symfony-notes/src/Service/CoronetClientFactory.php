<?php

declare(strict_types=1);

namespace App\Service;

use Coronet\CallbackAuthStore;
use Coronet\Client;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds a Coronet\Client whose auth state is stored in the Symfony session
 * under the "coronet_auth" attribute (JSON {token, record}).
 */
final class CoronetClientFactory
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly string $coronetUrl,
    ) {
    }

    public function create(): Client
    {
        $requestStack = $this->requestStack;

        $store = new CallbackAuthStore(
            static function () use ($requestStack): ?string {
                $request = $requestStack->getCurrentRequest();
                if ($request === null || !$request->hasSession()) {
                    return null;
                }
                $value = $request->getSession()->get('coronet_auth');

                return is_string($value) ? $value : null;
            },
            static function (string $json) use ($requestStack): void {
                $request = $requestStack->getCurrentRequest();
                if ($request === null) {
                    return;
                }
                $request->getSession()->set('coronet_auth', $json);
            },
        );

        return new Client($this->coronetUrl, $store);
    }
}
