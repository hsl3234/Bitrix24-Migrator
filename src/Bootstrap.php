<?php

declare(strict_types=1);

namespace B24Migrator;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/Support/Env.php';

use B24Migrator\Support\Env;
use B24Migrator\Support\MemoryRecycleException;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;

final class Bootstrap
{
    private static bool $booted = false;

    public static function boot(bool $silentMode = true): void
    {
        if (self::$booted) {
            return;
        }

        Env::load();

        $memLimit = Env::get('B24_MIGRATOR_MEMORY_LIMIT', '1536M') ?? '1536M';
        ini_set('memory_limit', $memLimit);
        ini_set('display_errors', '1');
        set_time_limit(0);
        error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);

        register_shutdown_function(static function (): void {
            $err = error_get_last();
            if ($err !== null && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
                $msg = sprintf(
                    "[PHP FATAL] %s in %s:%d (RAM=%.1f MB)",
                    $err['message'],
                    $err['file'],
                    $err['line'],
                    memory_get_usage(true) / 1048576
                );
                fwrite(STDERR, PHP_EOL . "  ✖ " . $msg . PHP_EOL);
            }
        });

        $configuredDocRoot = Env::get('B24_BOX_DOC_ROOT');
        $docRoot = ($configuredDocRoot !== null && $configuredDocRoot !== '')
            ? realpath($configuredDocRoot)
            : realpath(__DIR__ . '/../../..');

        if ($docRoot === false || !is_file($docRoot . '/bitrix/modules/main/include/prolog_before.php')) {
            throw new \RuntimeException(
                'Cannot locate Bitrix DOCUMENT_ROOT. Place migrator in <DOCUMENT_ROOT>/local/migrator or set B24_BOX_DOC_ROOT in .env.'
            );
        }

        $_SERVER['DOCUMENT_ROOT'] = $docRoot;
        $GLOBALS['DOCUMENT_ROOT'] = $docRoot;

        define('NO_KEEP_STATISTIC', true);
        define('NOT_CHECK_PERMISSIONS', true);
        define('BX_NO_ACCELERATOR_RESET', true);
        define('BX_CRONTAB', true);
        define('STOP_STATISTICS', true);

        if ($silentMode) {
            define('B24_MIGRATION_SILENT', true);
        }

        require_once $docRoot . '/bitrix/modules/main/include/prolog_before.php';

        // Clear any output buffering started by Bitrix prolog
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Register PSR-4 autoloader for B24Migrator\*
        spl_autoload_register(static function (string $class): void {
            $prefix = 'B24Migrator\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        if ($silentMode) {
            self::installSilentGuards();
        }

        self::authorizeAdminCli();

        self::$booted = true;
    }

    /**
     * Suppresses outgoing emails, push notifications, and IM spam during bulk import.
     */
    private static function installSilentGuards(): void
    {
        $em = EventManager::getInstance();

        $em->addEventHandler('main', 'OnBeforeEventAdd', static function (): bool {
            return false;
        });

        $em->addEventHandler('main', 'OnBeforeMailSend', static function (): bool {
            return false;
        });

        $em->addEventHandler('im', 'OnBeforeMessageNotifyAdd', static function (): bool {
            return false;
        });
    }

    /**
     * Ensures global $USER is initialized as admin (ID=1) for D7/legacy API calls.
     */
    private static function authorizeAdminCli(): void
    {
        global $USER;
        if (!is_object($USER)) {
            $USER = new \CUser();
        }
        if (!$USER->IsAuthorized()) {
            @$USER->Authorize(1, false, false);
        }
    }

    public static function ensureModules(array $modules): void
    {
        foreach ($modules as $module) {
            if (!Loader::includeModule($module)) {
                throw new \RuntimeException("Required Bitrix module '{$module}' is not installed or failed to load.");
            }
        }
    }

    public static function getTempDir(): string
    {
        $configured = Env::get('B24_MIGRATOR_TEMP_DIR');
        if ($configured !== null && $configured !== '') {
            $base = rtrim($configured, '/');
        } else {
            $base = is_dir('/opt/.bx_temp')
                ? '/opt/.bx_temp/b24_migrator'
                : (sys_get_temp_dir() . '/b24_migrator');
        }

        if (!is_dir($base) && !mkdir($base, 0770, true) && !is_dir($base)) {
            throw new \RuntimeException("Cannot create temp directory: {$base}");
        }
        return $base;
    }

    /**
     * Recycles the worker cleanly once PHP real memory usage crosses the configured watermark
     * (prevents Bitrix ORM/CRM static caches from ever hitting memory_limit on 100k+ loops).
     */
    public static function checkMemoryWatermark(?int $maxMegabytes = null): void
    {
        $limitMb = $maxMegabytes ?? Env::getInt('B24_MIGRATOR_MEMORY_WATERMARK_MB', 650);
        gc_collect_cycles();
        $usedMb = (int)(memory_get_usage(true) / 1048576);
        if ($usedMb >= $limitMb) {
            throw new MemoryRecycleException(
                "Достигнут порог памяти воркера ({$usedMb} МБ >= {$limitMb} МБ) — плановый перезапуск процесса с чекпоинта."
            );
        }
    }
}
