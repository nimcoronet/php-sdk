<?php

declare(strict_types=1);

namespace Coronet\Batch;

/**
 * A queued batch sub-request.
 *
 * @internal
 */
final class BatchRequest
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     * @param list<array{field: string, value: mixed}> $files
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public array $body,
        public array $files,
    ) {
    }
}
