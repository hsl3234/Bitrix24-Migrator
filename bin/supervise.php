#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../src/Support/Env.php';

use B24Migrator\Support\Env;

/**
 * Lightweight 5MB supervisor process (does NOT load Bitrix kernel itself).
 * Runs migrate.php as a child worker and respawns a clean PHP process whenever
 * the worker exits with code 75 (planned memory recycle) or a transient failure.
 */
Env::load();

$migrateBin = __DIR__ . '/migrate.php';
$forwardArgs = array_slice($argv, 1);
if ($forwardArgs === []) {
    $forwardArgs = [
        'run',
        '--stage=crm_clients,crm_entities,workgroups_tasks,lists_rpa,disk_files,chats_feed_calendar,crm_timeline_activities',
    ];
}

$configuredTemp = Env::get('B24_MIGRATOR_TEMP_DIR');
$tempDir = ($configuredTemp !== null && $configuredTemp !== '')
    ? rtrim($configuredTemp, '/')
    : (is_dir('/opt/.bx_temp') ? '/opt/.bx_temp/b24_migrator' : (sys_get_temp_dir() . '/b24_migrator'));

if (!is_dir($tempDir)) {
    @mkdir($tempDir, 0770, true);
}

$supPidFile = $tempDir . '/supervisor.pid';
if (is_file($supPidFile)) {
    $oldPid = (int)trim((string)@file_get_contents($supPidFile));
    if ($oldPid > 0 && $oldPid !== getmypid() && is_dir("/proc/{$oldPid}")) {
        $cmdLine = (string)@file_get_contents("/proc/{$oldPid}/cmdline");
        if (str_contains($cmdLine, 'supervise.php')) {
            fwrite(STDERR, "Supervisor is already running (PID={$oldPid}).\n");
            exit(1);
        }
    }
}
file_put_contents($supPidFile, (string)getmypid());
register_shutdown_function(static function () use ($supPidFile): void {
    if (is_file($supPidFile) && (int)trim((string)@file_get_contents($supPidFile)) === getmypid()) {
        @unlink($supPidFile);
    }
});

$escapedArgs = implode(' ', array_map('escapeshellarg', $forwardArgs));
$cmd = PHP_BINARY . ' ' . escapeshellarg($migrateBin) . ' ' . $escapedArgs;

$consecutiveCrashes = 0;
$maxConsecutiveCrashes = 6;
$cycle = 0;

while (true) {
    $cycle++;
    echo sprintf("\n[SUPERVISOR %s] Запуск воркера (цикл #%d): %s\n", date('Y-m-d H:i:s'), $cycle, $cmd);

    $exitCode = 0;
    passthru($cmd, $exitCode);

    if ($exitCode === 0) {
        echo sprintf("\n[SUPERVISOR %s] ✔ Весь конвейер миграции успешно завершён (код 0)!\n", date('Y-m-d H:i:s'));
        exit(0);
    }

    if ($exitCode === 75) {
        $consecutiveCrashes = 0;
        echo sprintf("[SUPERVISOR %s] ↻ Плановая очистка памяти воркера (код 75) — перезапуск с чекпоинта через 1 сек...\n", date('Y-m-d H:i:s'));
        sleep(1);
        continue;
    }

    $consecutiveCrashes++;
    echo sprintf(
        "[SUPERVISOR %s] ⚠ Воркер завершился с кодом %d (попытка восстановления %d/%d через 10 сек)...\n",
        date('Y-m-d H:i:s'),
        $exitCode,
        $consecutiveCrashes,
        $maxConsecutiveCrashes
    );

    if ($consecutiveCrashes >= $maxConsecutiveCrashes) {
        fwrite(STDERR, sprintf("[SUPERVISOR %s] ✖ Достигнут лимит подряд идущих сбоев (%d). Остановка.\n", date('Y-m-d H:i:s'), $maxConsecutiveCrashes));
        exit($exitCode ?: 1);
    }

    sleep(10);
}
