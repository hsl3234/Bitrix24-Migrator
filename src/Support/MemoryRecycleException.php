<?php

declare(strict_types=1);

namespace B24Migrator\Support;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

/**
 * Thrown right after a checkpoint save when Bitrix static caches exceed the safe RAM watermark,
 * instructing the supervisor to respawn a fresh PHP worker from the saved checkpoint.
 */
final class MemoryRecycleException extends \RuntimeException
{
    public const EXIT_CODE = 75;
}
