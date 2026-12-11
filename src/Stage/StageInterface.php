<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

interface StageInterface
{
    public function getName(): string;

    public function getDescription(): string;

    public function run(StageContext $context): void;
}
