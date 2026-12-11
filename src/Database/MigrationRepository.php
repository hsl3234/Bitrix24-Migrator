<?php

declare(strict_types=1);

namespace B24Migrator\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;

final class MigrationRepository
{
    private Connection $conn;

    public function __construct()
    {
        $this->conn = Application::getConnection();
    }

    public function initSchema(): void
    {
        $this->conn->queryExecute("
            CREATE TABLE IF NOT EXISTS b_mig_config (
                config_key VARCHAR(100) NOT NULL PRIMARY KEY,
                config_value MEDIUMTEXT NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->conn->queryExecute("
            CREATE TABLE IF NOT EXISTS b_mig_id_map (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                entity_type VARCHAR(64) NOT NULL,
                cloud_id VARCHAR(128) NOT NULL,
                box_id VARCHAR(128) NOT NULL,
                cloud_updated_at DATETIME NULL,
                meta_json JSON NULL,
                migrated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_entity_cloud (entity_type, cloud_id),
                KEY ix_entity_box (entity_type, box_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->conn->queryExecute("
            CREATE TABLE IF NOT EXISTS b_mig_checkpoints (
                stage_name VARCHAR(64) NOT NULL PRIMARY KEY,
                last_cursor VARCHAR(128) NOT NULL DEFAULT '0',
                total_processed INT UNSIGNED NOT NULL DEFAULT 0,
                total_expected INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                meta_json JSON NULL,
                started_at DATETIME NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->conn->queryExecute("
            CREATE TABLE IF NOT EXISTS b_mig_errors (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                stage_name VARCHAR(64) NOT NULL,
                entity_type VARCHAR(64) NOT NULL,
                cloud_id VARCHAR(128) NOT NULL DEFAULT '',
                error_message TEXT NOT NULL,
                payload_json MEDIUMTEXT NULL,
                resolved TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY ix_stage_resolved (stage_name, resolved),
                KEY ix_entity_cloud (entity_type, cloud_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->conn->queryExecute("
            CREATE TABLE IF NOT EXISTS b_mig_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                portal_domain VARCHAR(255) NOT NULL,
                report_json LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public function setConfig(string $key, string $value): void
    {
        $h = $this->conn->getSqlHelper();
        $k = $h->forSql($key);
        $v = $h->forSql($value);
        $this->conn->queryExecute("
            INSERT INTO b_mig_config (config_key, config_value)
            VALUES ('{$k}', '{$v}')
            ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)
        ");
    }

    public function getConfig(string $key): ?string
    {
        $h = $this->conn->getSqlHelper();
        $k = $h->forSql($key);
        $row = $this->conn->query("SELECT config_value FROM b_mig_config WHERE config_key = '{$k}' LIMIT 1")->fetch();
        return $row ? (string)$row['config_value'] : null;
    }

    public function setMap(
        string $entityType,
        string|int $cloudId,
        string|int $boxId,
        ?string $cloudUpdatedAt = null,
        ?array $meta = null
    ): void {
        $h = $this->conn->getSqlHelper();
        $et = $h->forSql($entityType);
        $cid = $h->forSql((string)$cloudId);
        $bid = $h->forSql((string)$boxId);
        $upd = $cloudUpdatedAt !== null ? "'" . $h->forSql($cloudUpdatedAt) . "'" : 'NULL';
        $metaSql = $meta !== null
            ? "'" . $h->forSql((string)json_encode($meta, JSON_UNESCAPED_UNICODE)) . "'"
            : 'NULL';

        $this->conn->queryExecute("
            INSERT INTO b_mig_id_map (entity_type, cloud_id, box_id, cloud_updated_at, meta_json)
            VALUES ('{$et}', '{$cid}', '{$bid}', {$upd}, {$metaSql})
            ON DUPLICATE KEY UPDATE
                box_id = VALUES(box_id),
                cloud_updated_at = COALESCE(VALUES(cloud_updated_at), cloud_updated_at),
                meta_json = COALESCE(VALUES(meta_json), meta_json)
        ");
    }

    public function getBoxId(string $entityType, string|int $cloudId): ?string
    {
        $h = $this->conn->getSqlHelper();
        $et = $h->forSql($entityType);
        $cid = $h->forSql((string)$cloudId);
        $row = $this->conn->query(
            "SELECT box_id FROM b_mig_id_map WHERE entity_type = '{$et}' AND cloud_id = '{$cid}' LIMIT 1"
        )->fetch();

        return $row ? (string)$row['box_id'] : null;
    }

    public function getBoxIntId(string $entityType, string|int|null $cloudId, ?int $default = null): ?int
    {
        if ($cloudId === null || $cloudId === '' || (string)$cloudId === '0') {
            return $default;
        }
        $mapped = $this->getBoxId($entityType, $cloudId);
        return $mapped !== null ? (int)$mapped : $default;
    }

    /**
     * @param array<int, string|int> $cloudIds
     * @return array<string, string> cloud_id => box_id
     */
    public function getBoxIdBatch(string $entityType, array $cloudIds): array
    {
        if ($cloudIds === []) {
            return [];
        }
        $h = $this->conn->getSqlHelper();
        $et = $h->forSql($entityType);
        $escaped = array_map(static fn($id) => "'" . $h->forSql((string)$id) . "'", array_unique($cloudIds));
        $inList = implode(',', $escaped);

        $res = $this->conn->query(
            "SELECT cloud_id, box_id FROM b_mig_id_map WHERE entity_type = '{$et}' AND cloud_id IN ({$inList})"
        );
        $map = [];
        while ($row = $res->fetch()) {
            $map[(string)$row['cloud_id']] = (string)$row['box_id'];
        }
        return $map;
    }

    /**
     * @return array<string, int> entity_type => count
     */
    public function getMappingCounts(): array
    {
        $res = $this->conn->query(
            "SELECT entity_type, COUNT(*) AS cnt FROM b_mig_id_map GROUP BY entity_type ORDER BY entity_type"
        );
        $out = [];
        while ($row = $res->fetch()) {
            $out[(string)$row['entity_type']] = (int)$row['cnt'];
        }
        return $out;
    }

    public function saveCheckpoint(
        string $stage,
        string|int $cursor,
        int $processed,
        string $status,
        int $expected = 0,
        ?array $meta = null
    ): void {
        $h = $this->conn->getSqlHelper();
        $st = $h->forSql($stage);
        $cur = $h->forSql((string)$cursor);
        $stat = $h->forSql($status);
        $metaSql = $meta !== null
            ? "'" . $h->forSql((string)json_encode($meta, JSON_UNESCAPED_UNICODE)) . "'"
            : 'NULL';

        $this->conn->queryExecute("
            INSERT INTO b_mig_checkpoints (stage_name, last_cursor, total_processed, total_expected, status, meta_json, started_at)
            VALUES ('{$st}', '{$cur}', {$processed}, {$expected}, '{$stat}', {$metaSql}, NOW())
            ON DUPLICATE KEY UPDATE
                last_cursor = VALUES(last_cursor),
                total_processed = VALUES(total_processed),
                total_expected = IF(VALUES(total_expected) > 0, VALUES(total_expected), total_expected),
                status = VALUES(status),
                meta_json = COALESCE(VALUES(meta_json), meta_json)
        ");
    }

    public function getCheckpoint(string $stage): ?array
    {
        $h = $this->conn->getSqlHelper();
        $st = $h->forSql($stage);
        $row = $this->conn->query("SELECT * FROM b_mig_checkpoints WHERE stage_name = '{$st}' LIMIT 1")->fetch();
        return $row ?: null;
    }

    public function getAllCheckpoints(): array
    {
        return $this->conn->query("SELECT * FROM b_mig_checkpoints ORDER BY stage_name ASC")->fetchAll();
    }

    public function logError(
        string $stage,
        string $entityType,
        string|int $cloudId,
        string $message,
        mixed $payload = null
    ): void {
        $h = $this->conn->getSqlHelper();
        $st = $h->forSql($stage);
        $et = $h->forSql($entityType);
        $cid = $h->forSql((string)$cloudId);
        $msg = $h->forSql($message);
        $payloadSql = $payload !== null
            ? "'" . $h->forSql((string)json_encode($payload, JSON_UNESCAPED_UNICODE)) . "'"
            : 'NULL';

        $this->conn->queryExecute("
            INSERT INTO b_mig_errors (stage_name, entity_type, cloud_id, error_message, payload_json)
            VALUES ('{$st}', '{$et}', '{$cid}', '{$msg}', {$payloadSql})
        ");
    }

    public function getUnresolvedErrorCounts(): array
    {
        $res = $this->conn->query(
            "SELECT stage_name, COUNT(*) AS cnt FROM b_mig_errors WHERE resolved = 0 GROUP BY stage_name"
        );
        $out = [];
        while ($row = $res->fetch()) {
            $out[(string)$row['stage_name']] = (int)$row['cnt'];
        }
        return $out;
    }

    public function saveAudit(string $portalDomain, array $report): int
    {
        $h = $this->conn->getSqlHelper();
        $dom = $h->forSql($portalDomain);
        $json = $h->forSql((string)json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->conn->queryExecute("
            INSERT INTO b_mig_audit (portal_domain, report_json)
            VALUES ('{$dom}', '{$json}')
        ");
        return (int)$this->conn->getInsertedId();
    }

    public function getLatestAudit(): ?array
    {
        $row = $this->conn->query("SELECT * FROM b_mig_audit ORDER BY id DESC LIMIT 1")->fetch();
        if (!$row) {
            return null;
        }
        $row['report'] = json_decode((string)$row['report_json'], true) ?: [];
        unset($row['report_json']);
        return $row;
    }
}
