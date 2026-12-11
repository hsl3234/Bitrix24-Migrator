<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Storage;
use Bitrix\Main\Application;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\CrmFieldMapper;
use B24Migrator\Support\Env;
use B24Migrator\Support\TimestampPreserver;

final class DiskFilesStage implements StageInterface
{
    private const DEFAULT_TELEPHONY_FOLDER = 'Телефония - записи звонков';

    public function getName(): string
    {
        return 'disk_files';
    }

    public function getDescription(): string
    {
        return 'Битрикс24.Диск: Общий диск, диски групп и активных сотрудников (+ гибкий фильтр записей звонков)';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['disk', 'socialnetwork']);
        $allCallRecordings = $context->getBoolOption('all-call-recordings', false);
        $defaultMonths = Env::get('B24_MIGRATOR_CALL_MONTHS') ?? date('Y-m');
        $allowedMonthsOpt = $context->getStringOption('call-months', $defaultMonths);
        $allowedCallMonths = array_fill_keys(array_filter(array_map('trim', explode(',', $allowedMonthsOpt))), true);
        $telephonyFolderName = Env::get('B24_MIGRATOR_TELEPHONY_FOLDER', self::DEFAULT_TELEPHONY_FOLDER) ?? self::DEFAULT_TELEPHONY_FOLDER;

        CliOutput::title(
            'Этап 8: Битрикс24.Диск (' . ($allCallRecordings ? 'ВСЕ АУДИОЗАПИСИ ЗВОНКОВ' : 'Документы + аудио за ' . $allowedMonthsOpt) . ')'
        );

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);
        $stats = ['folders' => 0, 'files' => 0, 'skipped' => 0, 'deferred_audio' => 0, 'errors' => 0];

        // Load active Cloud user IDs so we only scan real employee personal disks (skipping 16.5k virtual imconnector guests)
        $activeCloudUserIds = [];
        $conn = Application::getConnection();
        $uRes = $conn->query("SELECT cloud_id, box_id, meta_json FROM b_mig_id_map WHERE entity_type = 'user'");
        while ($ur = $uRes->fetch()) {
            $meta = json_decode((string)($ur['meta_json'] ?? '{}'), true) ?: [];
            if (($meta['active'] ?? 'N') === 'Y') {
                $activeCloudUserIds[(int)$ur['cloud_id']] = (int)$ur['box_id'];
            }
        }

        // Enumerate Cloud Disk storages
        foreach ($context->cloud->iterateByOffset('disk.storage.getlist') as $page) {
            foreach ($page['items'] as $st) {
                $stCloudId = (int)($st['ID'] ?? 0);
                $entityType = (string)($st['ENTITY_TYPE'] ?? '');
                $entityId = (string)($st['ENTITY_ID'] ?? '');

                $boxStorage = $this->resolveBoxStorage($context, $entityType, $entityId, (string)($st['NAME'] ?? ''), $activeCloudUserIds);
                if ($boxStorage === null) {
                    continue;
                }

                $rootFolder = $boxStorage->getRootObject();
                if (!$rootFolder) {
                    continue;
                }

                $context->repo->setMap('disk_storage', $stCloudId, $boxStorage->getId());
                if (!empty($st['ROOT_OBJECT_ID'])) {
                    $context->repo->setMap('disk_folder', (int)$st['ROOT_OBJECT_ID'], $rootFolder->getId());
                }

                CliOutput::section(sprintf(
                    'Хранилище [%s] "%s" (Cloud #%d -> Box #%d)',
                    $entityType,
                    $st['NAME'] ?? '',
                    $stCloudId,
                    $boxStorage->getId()
                ));

                $children = [];
                foreach ($context->cloud->iterateByOffset('disk.storage.getchildren', ['id' => $stCloudId]) as $chPage) {
                    foreach ($chPage['items'] as $ch) {
                        $children[] = $ch;
                    }
                }

                $this->syncChildrenRecursive(
                    context: $context,
                    mapper: $mapper,
                    parentBoxFolder: $rootFolder,
                    items: $children,
                    inTelephonyRoot: false,
                    telephonyFolderName: $telephonyFolderName,
                    allCallRecordings: $allCallRecordings,
                    allowedCallMonths: $allowedCallMonths,
                    stats: $stats
                );
            }
        }

        CliOutput::success(sprintf(
            'Диск синхронизирован: папок=%d, файлов=%d, пропущено=%d, отложено старых аудио(для сервера)=%d, ошибок=%d',
            $stats['folders'],
            $stats['files'],
            $stats['skipped'],
            $stats['deferred_audio'],
            $stats['errors']
        ));

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $stats['files'] + $stats['skipped'],
            status: $stats['errors'] > 0 ? 'completed_with_errors' : 'completed',
            meta: $stats
        );
    }

    /**
     * @param array<int, int> $activeCloudUserIds
     */
    private function resolveBoxStorage(
        StageContext $context,
        string $entityType,
        string $entityId,
        string $name,
        array $activeCloudUserIds
    ): ?Storage {
        $driver = Driver::getInstance();

        if ($entityType === 'common') {
            return $driver->getStorageByCommonId('shared_files_s1')
                ?? Storage::load(['=ENTITY_TYPE' => \Bitrix\Disk\ProxyType\Common::class]);
        }

        if ($entityType === 'group') {
            $boxGroupId = $context->repo->getBoxIntId('sonet_group', (int)$entityId);
            if ($boxGroupId === null || $boxGroupId <= 0) {
                return null;
            }
            return $driver->getStorageByGroupId($boxGroupId) ?? $driver->addGroupStorage($boxGroupId);
        }

        if ($entityType === 'user') {
            $cloudUid = (int)$entityId;
            if (!isset($activeCloudUserIds[$cloudUid])) {
                return null;
            }
            $boxUid = $activeCloudUserIds[$cloudUid];
            return $driver->getStorageByUserId($boxUid) ?? $driver->addUserStorage($boxUid);
        }

        return null;
    }

    /**
     * @param array<int, array> $items
     * @param array<string, bool> $allowedCallMonths
     * @param array{folders: int, files: int, skipped: int, deferred_audio: int, errors: int} $stats
     */
    private function syncChildrenRecursive(
        StageContext $context,
        CrmFieldMapper $mapper,
        Folder $parentBoxFolder,
        array $items,
        bool $inTelephonyRoot,
        string $telephonyFolderName,
        bool $allCallRecordings,
        array $allowedCallMonths,
        array &$stats
    ): void {
        $tempDir = Bootstrap::getTempDir() . '/disk_dl';

        foreach ($items as $item) {
            $cloudObjId = (int)($item['ID'] ?? 0);
            $type = (string)($item['TYPE'] ?? '');
            $name = trim((string)($item['NAME'] ?? ''));
            if ($cloudObjId <= 0 || $name === '') {
                continue;
            }

            if ($type === 'folder') {
                $isTelRoot = ($name === $telephonyFolderName);

                // If inside "Телефония - записи звонков", filter monthly subfolders unless --all-call-recordings
                if ($inTelephonyRoot && !$allCallRecordings && !isset($allowedCallMonths[$name])) {
                    $stats['deferred_audio']++;
                    continue;
                }

                $boxFolder = null;
                $mappedFolderId = $context->repo->getBoxIntId('disk_folder', $cloudObjId);
                if ($mappedFolderId !== null) {
                    $boxFolder = Folder::loadById($mappedFolderId);
                }
                if ($boxFolder === null && !$context->dryRun) {
                    $boxFolder = $parentBoxFolder->getChild([
                        '=NAME' => $name,
                        '=TYPE' => \Bitrix\Disk\Internals\ObjectTable::TYPE_FOLDER,
                    ]);
                    if ($boxFolder === null) {
                        $createdBy = $mapper->mapUserId($item['CREATED_BY'] ?? null, 1);
                        $boxFolder = $parentBoxFolder->addSubFolder([
                            'NAME' => $name,
                            'CREATED_BY' => $createdBy,
                        ]);
                    }
                }

                if ($boxFolder !== null) {
                    $context->repo->setMap('disk_folder', $cloudObjId, $boxFolder->getId());
                    $stats['folders']++;

                    $subItems = [];
                    foreach ($context->cloud->iterateByOffset('disk.folder.getchildren', ['id' => $cloudObjId]) as $subPage) {
                        foreach ($subPage['items'] as $si) {
                            $subItems[] = $si;
                        }
                    }

                    $this->syncChildrenRecursive(
                        context: $context,
                        mapper: $mapper,
                        parentBoxFolder: $boxFolder,
                        items: $subItems,
                        inTelephonyRoot: $isTelRoot || $inTelephonyRoot,
                        telephonyFolderName: $telephonyFolderName,
                        allCallRecordings: $allCallRecordings,
                        allowedCallMonths: $allowedCallMonths,
                        stats: $stats
                    );
                }
            } elseif ($type === 'file') {
                if ($context->repo->getBoxIntId('disk_file', $cloudObjId) !== null && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }
                if ($context->dryRun) {
                    $stats['files']++;
                    continue;
                }

                $dlUrl = (string)($item['DOWNLOAD_URL'] ?? '');
                if ($dlUrl === '') {
                    try {
                        $fileInfo = $context->cloud->call('disk.file.get', ['id' => $cloudObjId])['result'] ?? [];
                        $dlUrl = (string)($fileInfo['DOWNLOAD_URL'] ?? '');
                    } catch (\Throwable) {
                    }
                }
                if ($dlUrl === '') {
                    $stats['errors']++;
                    continue;
                }

                $tmpFile = $tempDir . '/df_' . $cloudObjId . '_' . uniqid('', true);
                if (!$context->cloud->downloadFile($dlUrl, $tmpFile)) {
                    @unlink($tmpFile);
                    $stats['errors']++;
                    continue;
                }

                $fileArray = \CFile::MakeFileArray($tmpFile);
                if (!is_array($fileArray)) {
                    @unlink($tmpFile);
                    $stats['errors']++;
                    continue;
                }
                $fileArray['name'] = $name;
                $createdBy = $mapper->mapUserId($item['CREATED_BY'] ?? null, 1);

                $diskFile = $parentBoxFolder->uploadFile(
                    $fileArray,
                    ['NAME' => $name, 'CREATED_BY' => $createdBy],
                    [],
                    true
                );
                @unlink($tmpFile);

                if ($diskFile === null) {
                    $err = implode('; ', array_map(static fn($e) => $e->getMessage(), $parentBoxFolder->getErrors()));
                    $context->repo->logError($this->getName(), 'disk_file', $cloudObjId, $err ?: 'uploadFile failed', ['name' => $name]);
                    $stats['errors']++;
                    continue;
                }

                $createTime = TimestampPreserver::toMysqlDateTime((string)($item['CREATE_TIME'] ?? ''));
                $updateTime = TimestampPreserver::toMysqlDateTime((string)($item['UPDATE_TIME'] ?? ''));
                TimestampPreserver::updateRow('b_disk_object', 'ID', (int)$diskFile->getId(), [
                    'CREATE_TIME' => $createTime,
                    'UPDATE_TIME' => $updateTime ?? $createTime,
                    'CREATED_BY' => $createdBy,
                ]);

                $context->repo->setMap('disk_file', $cloudObjId, (int)$diskFile->getId(), $updateTime, [
                    'b_file_id' => (int)$diskFile->getFileId(),
                    'name' => $name,
                ]);
                $stats['files']++;

                if ($stats['files'] % 100 === 0) {
                    CliOutput::info(sprintf(
                        '  Диск: загружено файлов=%d (папок=%d, ошибок=%d, RAM=%dMB)',
                        $stats['files'],
                        $stats['folders'],
                        $stats['errors'],
                        (int)(memory_get_usage(true) / 1048576)
                    ));
                    Bootstrap::checkMemoryWatermark();
                }
            }
        }
    }
}
