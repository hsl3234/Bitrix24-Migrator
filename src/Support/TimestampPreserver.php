<?php

declare(strict_types=1);

namespace B24Migrator\Support;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Main\Application;

/**
 * Restores authentic historical timestamps and author IDs directly in MySQL
 * after Bitrix D7 / legacy API creates the entity.
 */
final class TimestampPreserver
{
    /**
     * Converts ISO-8601 date from Bitrix24 Cloud REST (e.g. "2024-05-12T14:23:10+03:00")
     * into local server MySQL DATETIME string ("YYYY-MM-DD HH:MM:SS").
     */
    public static function toMysqlDateTime(?string $isoDate): ?string
    {
        if ($isoDate === null || trim($isoDate) === '') {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable($isoDate);
            $localTz = new \DateTimeZone(date_default_timezone_get());
            return $dt->setTimezone($localTz)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Safely updates allowed timestamp/author columns on a known Bitrix table.
     *
     * @param array<string, int|string|null> $columns Column => MySQL-formatted string or int ID
     */
    public static function updateRow(string $table, string $pkColumn, int $id, array $columns): void
    {
        if ($id <= 0 || $columns === []) {
            return;
        }

        $conn = Application::getConnection();
        $helper = $conn->getSqlHelper();

        $sets = [];
        foreach ($columns as $col => $val) {
            if ($val === null) {
                continue;
            }
            $quotedCol = $helper->quote($col);
            if (is_int($val)) {
                $sets[] = "{$quotedCol} = {$val}";
            } else {
                $escaped = $helper->forSql((string)$val);
                $sets[] = "{$quotedCol} = '{$escaped}'";
            }
        }

        if ($sets === []) {
            return;
        }

        $quotedTable = $helper->quote($table);
        $quotedPk = $helper->quote($pkColumn);
        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = %d',
            $quotedTable,
            implode(', ', $sets),
            $quotedPk,
            $id
        );

        $conn->queryExecute($sql);
    }
}
