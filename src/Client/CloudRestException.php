<?php

declare(strict_types=1);

namespace B24Migrator\Client;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

final class CloudRestException extends \RuntimeException
{
    public function __construct(
        public readonly string $restMethod,
        public readonly string $restErrorCode,
        string $description,
        public readonly int $httpCode = 0
    ) {
        parent::__construct("[{$restMethod}] {$restErrorCode}: {$description} (HTTP {$httpCode})");
    }
}
