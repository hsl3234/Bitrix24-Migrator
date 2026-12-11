#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../src/Bootstrap.php';

use B24Migrator\Audit\CloudAuditor;
use B24Migrator\Bootstrap;
use B24Migrator\Client\CloudRestClient;
use B24Migrator\Database\MigrationRepository;
use B24Migrator\Stage\BizprocStage;
use B24Migrator\Stage\ChatsFeedCalendarStage;
use B24Migrator\Stage\CrmCatalogStage;
use B24Migrator\Stage\CrmClientsStage;
use B24Migrator\Stage\CrmEntitiesStage;
use B24Migrator\Stage\CrmMetaStage;
use B24Migrator\Stage\CrmTimelineActivitiesStage;
use B24Migrator\Stage\DiskFilesStage;
use B24Migrator\Stage\ListsRpaStage;
use B24Migrator\Stage\OrgUsersStage;
use B24Migrator\Stage\StageContext;
use B24Migrator\Stage\StageInterface;
use B24Migrator\Stage\WorkgroupsTasksStage;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\Env;
use B24Migrator\Support\MemoryRecycleException;

/**
 * @param string[] $rawArgs
 * @return array<string, string|bool>
 */
function parseCliOptions(array $rawArgs): array
{
    $opts = [];
    foreach ($rawArgs as $arg) {
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $stripped = substr($arg, 2);
        if (str_contains($stripped, '=')) {
            [$k, $v] = explode('=', $stripped, 2);
            $opts[$k] = $v;
        } else {
            $opts[$stripped] = true;
        }
    }
    return $opts;
}

/**
 * Ordered dependency pipeline of all 11 migration stages.
 *
 * @return array<string, StageInterface>
 */
function getRegisteredStages(): array
{
    $list = [
        new OrgUsersStage(),
        new CrmMetaStage(),
        new CrmCatalogStage(),
        new CrmClientsStage(),
        new CrmEntitiesStage(),
        new WorkgroupsTasksStage(),
        new ListsRpaStage(),
        new DiskFilesStage(),
        new ChatsFeedCalendarStage(),
        new CrmTimelineActivitiesStage(),
        new BizprocStage(),
    ];
    $byKey = [];
    foreach ($list as $stage) {
        $byKey[$stage->getName()] = $stage;
    }
    return $byKey;
}

function resolveWebhookUrl(MigrationRepository $repo): ?string
{
    $envUrl = Env::get('B24_CLOUD_WEBHOOK_URL');
    if ($envUrl !== null && trim($envUrl) !== '') {
        return trim($envUrl);
    }
    return $repo->getConfig('cloud_webhook_url');
}

function getPidFilePath(): string
{
    return Bootstrap::getTempDir() . '/migrator.pid';
}

function getWorkerLogPath(): string
{
    return Bootstrap::getTempDir() . '/worker.log';
}

function getRunningPid(): ?int
{
    $pidFile = getPidFilePath();
    if (!is_file($pidFile)) {
        return null;
    }
    $pid = (int)trim((string)file_get_contents($pidFile));
    if ($pid <= 0) {
        return null;
    }
    if (is_dir("/proc/{$pid}")) {
        $cmdline = (string)@file_get_contents("/proc/{$pid}/cmdline");
        if (str_contains($cmdline, 'migrate.php')) {
            return $pid;
        }
    }
    @unlink($pidFile);
    return null;
}

try {
    Bootstrap::boot(silentMode: true);

    $repo = new MigrationRepository();
    $repo->initSchema();

    $args = array_slice($argv, 1);
    $command = $args[0] ?? 'help';
    $restArgs = array_slice($args, 1);
    $opts = parseCliOptions($restArgs);

    switch ($command) {
        case 'init':
            CliOutput::title('Инициализация мигратора');
            CliOutput::success('Таблицы миграции (b_mig_config, b_mig_id_map, b_mig_checkpoints, b_mig_errors, b_mig_audit) готовы.');
            CliOutput::info('Временная директория для загрузок: ' . Bootstrap::getTempDir());
            break;

        case 'set-webhook':
            $url = trim((string)($restArgs[0] ?? ''));
            if ($url === '' || str_starts_with($url, '--')) {
                CliOutput::error('Укажите URL входящего вебхука: php local/migrator/bin/migrate.php set-webhook "https://<portal>.bitrix24.ru/rest/<id>/<token>/"');
                exit(1);
            }
            $client = new CloudRestClient($url);
            $profile = $client->call('profile')['result'] ?? [];
            $repo->setConfig('cloud_webhook_url', $url);
            $repo->setConfig('cloud_domain', $client->getDomain());

            CliOutput::success('Вебхук проверен и сохранён в b_mig_config (домен: ' . $client->getDomain() . ').');
            CliOutput::info(sprintf(
                'Пользователь вебхука: ID=%s (%s %s), ADMIN=%s',
                $profile['ID'] ?? '?',
                $profile['NAME'] ?? '',
                $profile['LAST_NAME'] ?? '',
                !empty($profile['ADMIN']) ? 'YES' : 'NO'
            ));
            break;

        case 'audit':
            $url = resolveWebhookUrl($repo);
            if (!$url) {
                CliOutput::error('Сначала задайте вебхук облака через B24_CLOUD_WEBHOOK_URL в .env или командой: set-webhook');
                exit(1);
            }
            $client = new CloudRestClient($url);
            $auditor = new CloudAuditor($client);
            CliOutput::info('Сканирую облачный портал ' . $client->getDomain() . ' через batch REST API...');
            $report = $auditor->runAudit();
            $auditId = $repo->saveAudit($client->getDomain(), $report);
            CloudAuditor::printReport($report);
            CliOutput::success("Полный JSON-отчёт сохранён в БД коробки (b_mig_audit.id = {$auditId}).");
            break;

        case 'audit:show':
            $latest = $repo->getLatestAudit();
            if (!$latest) {
                CliOutput::warn('Сохранённых отчётов аудита пока нет. Запустите: audit');
                exit(0);
            }
            CloudAuditor::printReport($latest['report']);
            CliOutput::info('Дата аудита: ' . $latest['created_at']);
            break;

        case 'stages':
            CliOutput::title('Конвейер этапов миграции (в порядке зависимостей)');
            $rows = [];
            $i = 1;
            foreach (getRegisteredStages() as $name => $st) {
                $rows[] = [$i++, $name, $st->getDescription()];
            }
            CliOutput::table(['#', 'Код этапа (--stage=...)', 'Описание'], $rows);
            break;

        case 'run':
            $activePid = getRunningPid();
            if ($activePid !== null && $activePid !== getmypid()) {
                CliOutput::error("Мигратор уже запущен в фоне (PID={$activePid}). Проверьте прогресс командой: status");
                exit(1);
            }

            $url = resolveWebhookUrl($repo);
            if (!$url) {
                CliOutput::error('Сначала задайте вебхук облака через B24_CLOUD_WEBHOOK_URL в .env или командой: set-webhook');
                exit(1);
            }

            $stageName = (string)($opts['stage'] ?? '');
            $stages = getRegisteredStages();
            $stagesList = array_values(array_filter(array_map('trim', explode(',', $stageName))));
            if ($stageName === '' || ($stageName !== 'all' && array_diff($stagesList, array_keys($stages)) !== [])) {
                CliOutput::error('Укажите корректный этап (--stage=name, --stage=s1,s2 или --stage=all). Список: stages');
                exit(1);
            }

            file_put_contents(getPidFilePath(), (string)getmypid());
            register_shutdown_function(static function (): void {
                $pf = getPidFilePath();
                if (is_file($pf) && (int)trim((string)file_get_contents($pf)) === getmypid()) {
                    @unlink($pf);
                }
            });

            $explicitThrottle = isset($opts['throttle']);
            $defaultThrottle = Env::getInt('B24_MIGRATOR_THROTTLE_MS', 520);
            $throttleMs = $explicitThrottle ? max(200, (int)$opts['throttle']) : $defaultThrottle;
            $adaptiveHours = !$explicitThrottle && Env::getBool('B24_MIGRATOR_ADAPTIVE_WORK_HOURS', true);
            $client = new CloudRestClient($url, minIntervalMs: $throttleMs, adaptiveWorkHours: $adaptiveHours);

            $context = new StageContext(
                cloud: $client,
                repo: $repo,
                delta: !empty($opts['delta']),
                dryRun: !empty($opts['dry-run']),
                limit: isset($opts['limit']) ? max(0, (int)$opts['limit']) : 0,
                resetCheckpoint: !empty($opts['reset']),
                options: $opts,
            );

            $toRun = $stageName === 'all'
                ? array_values($stages)
                : array_map(static fn(string $k) => $stages[$k], $stagesList);

            foreach ($toRun as $stageObj) {
                $stName = $stageObj->getName();
                $existingCp = $repo->getCheckpoint($stName);
                if (!$context->delta && !$context->resetCheckpoint && ($existingCp['status'] ?? '') === 'completed') {
                    CliOutput::success("Этап [{$stName}] уже полностью завершён — быстрый пропуск.");
                    continue;
                }

                $t0 = microtime(true);
                try {
                    $stageObj->run($context);
                    $elapsed = round(microtime(true) - $t0, 1);
                    CliOutput::success(sprintf('Этап [%s] завершён за %.1f сек.', $stName, $elapsed));
                } catch (MemoryRecycleException $recycle) {
                    CliOutput::warn('[MEMORY-RECYCLE] ' . $recycle->getMessage());
                    exit(MemoryRecycleException::EXIT_CODE);
                } catch (\Throwable $stageErr) {
                    $repo->logError($stName, 'stage_fatal', 0, $stageErr->getMessage());
                    CliOutput::error(sprintf('Ошибка этапа [%s]: %s', $stName, $stageErr->getMessage()));
                    throw $stageErr;
                }
            }
            break;

        case 'status':
            CliOutput::title('Статус мигратора Битрикс24 (Cloud -> Box)');
            $url = resolveWebhookUrl($repo);
            $domain = $repo->getConfig('cloud_domain') ?? ($url ? (parse_url($url, PHP_URL_HOST) ?: null) : null);
            CliOutput::info('Облачный портал: ' . ($url ? (($domain ?? 'configured') . ' (вебхук настроен)') : 'не настроен'));

            $supPidFile = Bootstrap::getTempDir() . '/supervisor.pid';
            $supPid = null;
            if (is_file($supPidFile)) {
                $cand = (int)trim((string)@file_get_contents($supPidFile));
                if ($cand > 0 && is_dir("/proc/{$cand}")) {
                    $supPid = $cand;
                }
            }
            $runningPid = getRunningPid();
            if ($runningPid !== null || $supPid !== null) {
                CliOutput::success(sprintf(
                    'Фоновый процесс миграции: АКТИВЕН (Supervisor PID=%s, Worker PID=%s)',
                    $supPid ?? '-',
                    $runningPid ?? '-'
                ));
            } else {
                CliOutput::info('Фоновый процесс миграции: сейчас не запущен');
            }

            $checkpoints = $repo->getAllCheckpoints();
            $errCounts = $repo->getUnresolvedErrorCounts();
            if ($checkpoints !== []) {
                CliOutput::section('Чекпоинты этапов (b_mig_checkpoints)');
                $cpRows = [];
                foreach ($checkpoints as $cp) {
                    $st = (string)$cp['stage_name'];
                    $cpRows[] = [
                        $st,
                        $cp['status'],
                        $cp['total_processed'] . ($cp['total_expected'] > 0 ? ' / ' . $cp['total_expected'] : ''),
                        $cp['last_cursor'],
                        $errCounts[$st] ?? 0,
                        $cp['updated_at'],
                    ];
                }
                CliOutput::table(['Чекпоинт / Этап', 'Статус', 'Обработано', 'Курсор', 'Ошибок', 'Обновлён'], $cpRows);
            }

            $mapCounts = $repo->getMappingCounts();
            if ($mapCounts !== []) {
                CliOutput::section('Перенесённые и смаппленные записи (b_mig_id_map)');
                $mRows = [];
                foreach ($mapCounts as $et => $cnt) {
                    $mRows[] = [$et, $cnt];
                }
                CliOutput::table(['Тип сущности', 'Кол-во в коробке'], $mRows);
            }

            $logPath = getWorkerLogPath();
            if (is_file($logPath)) {
                CliOutput::section('Последние строки лога (' . $logPath . ')');
                $lines = array_slice(file($logPath, FILE_IGNORE_NEW_LINES) ?: [], -12);
                foreach ($lines as $ln) {
                    echo '  ' . $ln . PHP_EOL;
                }
            }
            break;

        case 'help':
        default:
            CliOutput::title('Bitrix24 Cloud -> Box CLI Migrator');
            echo <<<'HELP'
  Доступные команды (запускать в CLI PHP на сервере/контейнере коробки):

    php local/migrator/bin/migrate.php init
        Создать/проверить служебные таблицы миграции в MySQL коробки.

    php local/migrator/bin/migrate.php set-webhook "https://<portal>.bitrix24.ru/rest/<id>/<token>/"
        Проверить и сохранить входящий вебхук облачного Битрикс24 в БД коробки (либо задать B24_CLOUD_WEBHOOK_URL в .env).

    php local/migrator/bin/migrate.php audit
        Выполнить полную read-only разведку облачного портала (объёмы, воронки, смарт-процессы, поля, Диск, списки).

    php local/migrator/bin/migrate.php stages
        Список всех 11 этапов конвейера миграции.

    php local/migrator/bin/supervise.php run --stage=all
        Запустить полный конвейер миграции под управлением супервизора (авто-ресайкл памяти и резюм с чекпоинтов).

    php local/migrator/bin/migrate.php run --stage=crm_clients,crm_entities [--limit=N] [--delta] [--dry-run]
        Запустить выбранные этапы напрямую.

    php local/migrator/bin/migrate.php run --stage=disk_files --all-call-recordings
        Докачать весь многолетний архив аудиозаписей звонков с Общего диска.

    php local/migrator/bin/migrate.php run --stage=crm_timeline_activities --only=relink
        Привязать докачанные аудиофайлы звонков к карточкам звонков в таймлайне CRM.

    php local/migrator/bin/migrate.php status
        Проверить живой статус фоновой миграции, прогресс по таблицам и последние строки лога.

HELP;
            break;
    }
} catch (\Throwable $e) {
    CliOutput::error(get_class($e) . ': ' . $e->getMessage());
    fwrite(STDERR, $e->getTraceAsString() . PHP_EOL);
    exit(1);
}
