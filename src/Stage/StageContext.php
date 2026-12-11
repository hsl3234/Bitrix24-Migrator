<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use B24Migrator\Client\CloudRestClient;
use B24Migrator\Database\MigrationRepository;

final class StageContext
{
    /**
     * @param array<string, string|bool|int> $options
     */
    public function __construct(
        public readonly CloudRestClient $cloud,
        public readonly MigrationRepository $repo,
        public readonly bool $delta = false,
        public readonly bool $dryRun = false,
        public readonly int $limit = 0,
        public readonly bool $resetCheckpoint = false,
        public readonly array $options = [],
    ) {
    }

    public function getBoolOption(string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $this->options)) {
            return $default;
        }
        $val = $this->options[$key];
        if (is_bool($val)) {
            return $val;
        }
        return in_array(strtolower((string)$val), ['1', 'true', 'yes', 'y', ''], true);
    }

    public function getStringOption(string $key, string $default = ''): string
    {
        return isset($this->options[$key]) ? (string)$this->options[$key] : $default;
    }
}
