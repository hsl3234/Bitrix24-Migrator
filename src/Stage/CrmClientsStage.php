<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Crm\EntityAddress;
use Bitrix\Crm\EntityBankDetail;
use Bitrix\Crm\EntityPreset;
use Bitrix\Crm\EntityRequisite;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\CrmFieldMapper;
use B24Migrator\Support\TimestampPreserver;

final class CrmClientsStage implements StageInterface
{
    public function getName(): string
    {
        return 'crm_clients';
    }

    public function getDescription(): string
    {
        return 'База клиентов CRM: Компании, Контакты (с телефонами/email/мессенджерами), Реквизиты и Адреса';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['crm']);
        CliOutput::title('Этап 4: Компании, Контакты и Реквизиты CRM');

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);

        // 4.1 Companies
        CliOutput::section('4.1. Импорт Компаний (crm.company.list)');
        $compStats = $this->syncCompanies($context, $mapper);
        CliOutput::success(sprintf(
            'Компании готовы: создано=%d, пропущено=%d, ошибок=%d',
            $compStats['created'],
            $compStats['skipped'],
            $compStats['errors']
        ));

        // 4.2 Contacts
        CliOutput::section('4.2. Импорт Контактов (crm.contact.list)');
        $contStats = $this->syncContacts($context, $mapper);
        CliOutput::success(sprintf(
            'Контакты готовы: создано=%d, пропущено=%d, ошибок=%d',
            $contStats['created'],
            $contStats['skipped'],
            $contStats['errors']
        ));

        // 4.3 Requisites, Bank Details, Addresses
        CliOutput::section('4.3. Импорт Реквизитов, Банковских реквизитов и Адресов');
        $reqStats = $this->syncRequisites($context, $mapper);
        CliOutput::success(sprintf(
            'Реквизиты готовы: реквизитов=%d, банк.деталей=%d, адресов=%d',
            $reqStats['requisites'],
            $reqStats['bank_details'],
            $reqStats['addresses']
        ));

        $total = $compStats['created'] + $compStats['skipped'] + $contStats['created'] + $contStats['skipped'];
        $totalErr = $compStats['errors'] + $contStats['errors'] + $reqStats['errors'];
        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $total,
            status: $totalErr > 0 ? 'completed_with_errors' : 'completed',
            meta: [
                'companies' => $compStats,
                'contacts' => $contStats,
                'requisites' => $reqStats,
            ]
        );
    }

    /**
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncCompanies(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'crm_clients_companies';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return ['created' => 0, 'skipped' => (int)($cp['total_processed'] ?? 0), 'errors' => 0];
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;

        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $api = new \CCrmCompany(false);

        $params = [
            'select' => ['*', 'UF_*', 'PHONE', 'EMAIL', 'WEB', 'IM'],
        ];

        foreach ($context->cloud->iterateByIdCursor('crm.company.list', $params, $afterId) as $batch) {
            $cloudIds = array_map(static fn($r) => (int)$r['ID'], $batch['items']);
            $existingMap = $context->repo->getBoxIdBatch('crm_company', $cloudIds);

            foreach ($batch['items'] as $row) {
                $cloudId = (int)$row['ID'];
                if (isset($existingMap[(string)$cloudId]) && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $assignedBy = $mapper->mapUserId($row['ASSIGNED_BY_ID'] ?? null, 1);
                $createdBy = $mapper->mapUserId($row['CREATED_BY_ID'] ?? null, $assignedBy);
                $modifyBy = $mapper->mapUserId($row['MODIFY_BY_ID'] ?? null, $createdBy);

                $fields = [
                    'TITLE' => trim((string)($row['TITLE'] ?? 'Компания #' . $cloudId)),
                    'COMPANY_TYPE' => (string)($row['COMPANY_TYPE'] ?? ''),
                    'INDUSTRY' => (string)($row['INDUSTRY'] ?? ''),
                    'EMPLOYEES' => (string)($row['EMPLOYEES'] ?? ''),
                    'REVENUE' => (float)($row['REVENUE'] ?? 0.0),
                    'CURRENCY_ID' => (string)($row['CURRENCY_ID'] ?? 'RUB'),
                    'COMMENTS' => (string)($row['COMMENTS'] ?? ''),
                    'OPENED' => ($row['OPENED'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'IS_MY_COMPANY' => ($row['IS_MY_COMPANY'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'ASSIGNED_BY_ID' => $assignedBy,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                    'ORIGINATOR_ID' => 'CLOUD_B24',
                    'ORIGIN_ID' => (string)$cloudId,
                ];

                $fm = self::extractMultiFields($row);
                if ($fm !== []) {
                    $fields['FM'] = $fm;
                }

                $ufs = $mapper->translateUserFields('CRM_COMPANY', $row);
                foreach ($ufs as $ufKey => $ufVal) {
                    $fields[$ufKey] = $ufVal;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                $opts = [
                    'DISABLE_USER_FIELD_CHECK' => true,
                    'DISABLE_REQUIRED_USER_FIELD_CHECK' => true,
                    'REGISTER_SONET_EVENT' => false,
                    'CURRENT_USER' => $createdBy,
                ];

                if (isset($existingMap[(string)$cloudId])) {
                    $boxId = (int)$existingMap[(string)$cloudId];
                    $api->Update($boxId, $fields, false, false, $opts);
                } else {
                    $boxId = (int)$api->Add($fields, false, $opts);
                    if ($boxId <= 0) {
                        $err = $api->LAST_ERROR ?: 'CCrmCompany::Add error';
                        $context->repo->logError($this->getName(), 'crm_company', $cloudId, $err, ['title' => $fields['TITLE']]);
                        $stats['errors']++;
                        continue;
                    }
                }

                $dateCreate = TimestampPreserver::toMysqlDateTime((string)($row['DATE_CREATE'] ?? ''));
                $dateModify = TimestampPreserver::toMysqlDateTime((string)($row['DATE_MODIFY'] ?? ''));
                TimestampPreserver::updateRow('b_crm_company', 'ID', $boxId, [
                    'DATE_CREATE' => $dateCreate,
                    'DATE_MODIFY' => $dateModify ?? $dateCreate,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                ]);

                $context->repo->setMap('crm_company', $cloudId, $boxId, $dateModify);
                $stats['created']++;

                if ($context->limit > 0 && $stats['created'] >= $context->limit) {
                    break 2;
                }
            }

            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $stats['created'] + $stats['skipped'], 'running');
        }

        if ($context->limit <= 0) {
            $context->repo->saveCheckpoint($cpKey, 'done', $stats['created'] + $stats['skipped'], 'completed');
        }
        return $stats;
    }

    /**
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncContacts(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'crm_clients_contacts';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return ['created' => 0, 'skipped' => (int)($cp['total_processed'] ?? 0), 'errors' => 0];
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
        $baseDone = ($afterId > 0 && $cp) ? (int)$cp['total_processed'] : 0;

        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $api = new \CCrmContact(false);

        $params = [
            'select' => ['*', 'UF_*', 'PHONE', 'EMAIL', 'WEB', 'IM'],
        ];

        $batchCounter = 0;
        foreach ($context->cloud->iterateByIdCursor('crm.contact.list', $params, $afterId) as $batch) {
            $batchCounter++;
            $cloudIds = array_map(static fn($r) => (int)$r['ID'], $batch['items']);
            $existingMap = $context->repo->getBoxIdBatch('crm_contact', $cloudIds);

            // Batch lookup company IDs
            $cloudCompanyIds = [];
            foreach ($batch['items'] as $r) {
                if (!empty($r['COMPANY_ID']) && (int)$r['COMPANY_ID'] > 0) {
                    $cloudCompanyIds[] = (int)$r['COMPANY_ID'];
                }
            }
            $companyMap = $context->repo->getBoxIdBatch('crm_company', $cloudCompanyIds);

            foreach ($batch['items'] as $row) {
                $cloudId = (int)$row['ID'];
                if (isset($existingMap[(string)$cloudId]) && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $assignedBy = $mapper->mapUserId($row['ASSIGNED_BY_ID'] ?? null, 1);
                $createdBy = $mapper->mapUserId($row['CREATED_BY_ID'] ?? null, $assignedBy);
                $modifyBy = $mapper->mapUserId($row['MODIFY_BY_ID'] ?? null, $createdBy);

                $name = trim((string)($row['NAME'] ?? ''));
                $lastName = trim((string)($row['LAST_NAME'] ?? ''));
                $secondName = trim((string)($row['SECOND_NAME'] ?? ''));
                if ($name === '' && $lastName === '') {
                    $name = 'Контакт #' . $cloudId;
                }

                $fields = [
                    'NAME' => $name,
                    'LAST_NAME' => $lastName,
                    'SECOND_NAME' => $secondName,
                    'HONORIFIC' => (string)($row['HONORIFIC'] ?? ''),
                    'POST' => (string)($row['POST'] ?? ''),
                    'TYPE_ID' => (string)($row['TYPE_ID'] ?? ''),
                    'SOURCE_ID' => (string)($row['SOURCE_ID'] ?? ''),
                    'SOURCE_DESCRIPTION' => (string)($row['SOURCE_DESCRIPTION'] ?? ''),
                    'COMMENTS' => (string)($row['COMMENTS'] ?? ''),
                    'OPENED' => ($row['OPENED'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'EXPORT' => ($row['EXPORT'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'ASSIGNED_BY_ID' => $assignedBy,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                    'ORIGINATOR_ID' => 'CLOUD_B24',
                    'ORIGIN_ID' => (string)$cloudId,
                ];

                if (!empty($row['BIRTHDATE'])) {
                    $bts = strtotime((string)$row['BIRTHDATE']);
                    if ($bts !== false) {
                        $fields['BIRTHDATE'] = ConvertTimeStamp($bts, 'SHORT');
                    }
                }

                $cCompId = (string)($row['COMPANY_ID'] ?? '');
                if ($cCompId !== '' && isset($companyMap[$cCompId])) {
                    $fields['COMPANY_ID'] = (int)$companyMap[$cCompId];
                }

                $fm = self::extractMultiFields($row);
                if ($fm !== []) {
                    $fields['FM'] = $fm;
                }

                $ufs = $mapper->translateUserFields('CRM_CONTACT', $row);
                foreach ($ufs as $ufKey => $ufVal) {
                    $fields[$ufKey] = $ufVal;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                $opts = [
                    'DISABLE_USER_FIELD_CHECK' => true,
                    'DISABLE_REQUIRED_USER_FIELD_CHECK' => true,
                    'REGISTER_SONET_EVENT' => false,
                    'CURRENT_USER' => $createdBy,
                ];

                if (isset($existingMap[(string)$cloudId])) {
                    $boxId = (int)$existingMap[(string)$cloudId];
                    $api->Update($boxId, $fields, false, false, $opts);
                } else {
                    $boxId = (int)$api->Add($fields, false, $opts);
                    if ($boxId <= 0) {
                        $err = $api->LAST_ERROR ?: 'CCrmContact::Add error';
                        $context->repo->logError($this->getName(), 'crm_contact', $cloudId, $err);
                        $stats['errors']++;
                        continue;
                    }
                }

                $dateCreate = TimestampPreserver::toMysqlDateTime((string)($row['DATE_CREATE'] ?? ''));
                $dateModify = TimestampPreserver::toMysqlDateTime((string)($row['DATE_MODIFY'] ?? ''));
                TimestampPreserver::updateRow('b_crm_contact', 'ID', $boxId, [
                    'DATE_CREATE' => $dateCreate,
                    'DATE_MODIFY' => $dateModify ?? $dateCreate,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                ]);

                $context->repo->setMap('crm_contact', $cloudId, $boxId, $dateModify);
                $stats['created']++;

                if ($context->limit > 0 && $stats['created'] >= $context->limit) {
                    break 2;
                }
            }

            $processedTotal = $baseDone + $stats['created'] + $stats['skipped'];
            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $processedTotal, 'running');

            if ($batchCounter % 20 === 0) {
                CliOutput::info(sprintf(
                    '  Контакты: обработано=%d (lastCloudId=%d, создано=%d, ошибок=%d, RAM=%dMB)',
                    $processedTotal,
                    $batch['lastId'],
                    $stats['created'],
                    $stats['errors'],
                    (int)(memory_get_usage(true) / 1048576)
                ));
                Bootstrap::checkMemoryWatermark();
            }
        }

        if ($context->limit <= 0) {
            $context->repo->saveCheckpoint($cpKey, 'done', $baseDone + $stats['created'] + $stats['skipped'], 'completed');
        }
        return $stats;
    }

    /**
     * @return array{requisites: int, bank_details: int, addresses: int, errors: int}
     */
    private function syncRequisites(StageContext $context, CrmFieldMapper $mapper): array
    {
        $stats = ['requisites' => 0, 'bank_details' => 0, 'addresses' => 0, 'errors' => 0];

        // 1. Map Requisite Presets (Org, IP, Fizlitso)
        $cloudPresets = $context->cloud->call('crm.requisite.preset.list')['result'] ?? [];
        $presetApi = EntityPreset::getSingleInstance();
        $boxPresets = $presetApi->getList(['select' => ['ID', 'NAME', 'XML_ID', 'COUNTRY_ID']])->fetchAll();

        $boxPresetByXml = [];
        $boxPresetByName = [];
        $defaultBoxPresetId = (int)($boxPresets[0]['ID'] ?? 1);
        foreach ($boxPresets as $bp) {
            if (!empty($bp['XML_ID'])) {
                $boxPresetByXml[(string)$bp['XML_ID']] = (int)$bp['ID'];
            }
            $boxPresetByName[mb_strtolower(trim((string)$bp['NAME']))] = (int)$bp['ID'];
        }

        $presetMap = [];
        foreach ($cloudPresets as $cp) {
            $cid = (int)($cp['ID'] ?? 0);
            $xml = (string)($cp['XML_ID'] ?? '');
            $nm = mb_strtolower(trim((string)($cp['NAME'] ?? '')));
            $presetMap[$cid] = $boxPresetByXml[$xml] ?? $boxPresetByName[$nm] ?? $defaultBoxPresetId;
        }

        // 2. Requisites
        $reqApi = EntityRequisite::getSingleInstance();
        $allowedReqFields = array_fill_keys($reqApi->getRqFields(), true);

        foreach ($context->cloud->iterateByIdCursor('crm.requisite.list', ['select' => ['*']]) as $batch) {
            foreach ($batch['items'] as $r) {
                $cloudReqId = (int)$r['ID'];
                if ($context->repo->getBoxIntId('crm_requisite', $cloudReqId) !== null && !$context->delta) {
                    $stats['requisites']++;
                    continue;
                }

                $etId = (int)($r['ENTITY_TYPE_ID'] ?? 0);
                $cloudOwnerId = (int)($r['ENTITY_ID'] ?? 0);
                $boxOwnerId = match ($etId) {
                    \CCrmOwnerType::Contact => $context->repo->getBoxIntId('crm_contact', $cloudOwnerId),
                    \CCrmOwnerType::Company => $context->repo->getBoxIntId('crm_company', $cloudOwnerId),
                    default => null,
                };
                if ($boxOwnerId === null || $boxOwnerId <= 0) {
                    continue;
                }

                $presetId = $presetMap[(int)($r['PRESET_ID'] ?? 0)] ?? $defaultBoxPresetId;
                $fields = [
                    'ENTITY_TYPE_ID' => $etId,
                    'ENTITY_ID' => $boxOwnerId,
                    'PRESET_ID' => $presetId,
                    'NAME' => trim((string)($r['NAME'] ?? 'Реквизит')),
                    'ACTIVE' => ($r['ACTIVE'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'SORT' => (int)($r['SORT'] ?? 500),
                    'CREATED_BY_ID' => $mapper->mapUserId($r['CREATED_BY_ID'] ?? null, 1),
                    'MODIFY_BY_ID' => $mapper->mapUserId($r['MODIFY_BY_ID'] ?? null, 1),
                ];

                foreach ($r as $k => $v) {
                    if (isset($allowedReqFields[$k]) && $v !== null && $v !== '') {
                        $fields[$k] = $v;
                    }
                }

                if ($context->dryRun) {
                    $stats['requisites']++;
                    continue;
                }

                $res = $reqApi->add($fields);
                if ($res->isSuccess()) {
                    $context->repo->setMap('crm_requisite', $cloudReqId, (int)$res->getId());
                    $stats['requisites']++;
                } else {
                    $stats['errors']++;
                }
            }
        }

        // 3. Bank Details
        $bdApi = EntityBankDetail::getSingleInstance();
        $allowedBdFields = array_fill_keys($bdApi->getRqFields(), true);

        foreach ($context->cloud->iterateByIdCursor('crm.requisite.bankdetail.list', ['select' => ['*']]) as $batch) {
            foreach ($batch['items'] as $bd) {
                $cloudBdId = (int)$bd['ID'];
                if ($context->repo->getBoxIntId('crm_bank_detail', $cloudBdId) !== null) {
                    $stats['bank_details']++;
                    continue;
                }
                $boxReqId = $context->repo->getBoxIntId('crm_requisite', (int)($bd['ENTITY_ID'] ?? 0));
                if ($boxReqId === null || $boxReqId <= 0) {
                    continue;
                }
                if ($context->dryRun) {
                    $stats['bank_details']++;
                    continue;
                }

                $fields = [
                    'ENTITY_TYPE_ID' => \CCrmOwnerType::Requisite,
                    'ENTITY_ID' => $boxReqId,
                    'COUNTRY_ID' => (int)($bd['COUNTRY_ID'] ?? 1),
                    'NAME' => trim((string)($bd['NAME'] ?? 'Банковские реквизиты')),
                    'ACTIVE' => ($bd['ACTIVE'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'SORT' => (int)($bd['SORT'] ?? 500),
                ];
                foreach ($bd as $k => $v) {
                    if (isset($allowedBdFields[$k]) && $v !== null && $v !== '') {
                        $fields[$k] = $v;
                    }
                }
                $res = $bdApi->add($fields);
                if ($res->isSuccess()) {
                    $context->repo->setMap('crm_bank_detail', $cloudBdId, (int)$res->getId());
                    $stats['bank_details']++;
                }
            }
        }

        // 4. Addresses
        foreach ($context->cloud->iterateByOffset('crm.address.list', ['select' => ['*']]) as $page) {
            foreach ($page['items'] as $addr) {
                $typeId = (int)($addr['TYPE_ID'] ?? 0);
                $etId = (int)($addr['ENTITY_TYPE_ID'] ?? 0);
                $cloudEntityId = (int)($addr['ENTITY_ID'] ?? 0);
                if ($typeId <= 0 || $cloudEntityId <= 0) {
                    continue;
                }

                $boxEntityId = match ($etId) {
                    \CCrmOwnerType::Requisite => $context->repo->getBoxIntId('crm_requisite', $cloudEntityId),
                    \CCrmOwnerType::Lead => $context->repo->getBoxIntId('crm_lead', $cloudEntityId),
                    \CCrmOwnerType::Contact => $context->repo->getBoxIntId('crm_contact', $cloudEntityId),
                    \CCrmOwnerType::Company => $context->repo->getBoxIntId('crm_company', $cloudEntityId),
                    default => null,
                };
                if ($boxEntityId === null || $boxEntityId <= 0 || $context->dryRun) {
                    continue;
                }

                EntityAddress::register($etId, $boxEntityId, $typeId, [
                    'ADDRESS_1' => (string)($addr['ADDRESS_1'] ?? ''),
                    'ADDRESS_2' => (string)($addr['ADDRESS_2'] ?? ''),
                    'CITY' => (string)($addr['CITY'] ?? ''),
                    'POSTAL_CODE' => (string)($addr['POSTAL_CODE'] ?? ''),
                    'REGION' => (string)($addr['REGION'] ?? ''),
                    'PROVINCE' => (string)($addr['PROVINCE'] ?? ''),
                    'COUNTRY' => (string)($addr['COUNTRY'] ?? ''),
                    'COUNTRY_CODE' => (string)($addr['COUNTRY_CODE'] ?? ''),
                ]);
                $stats['addresses']++;
            }
        }

        return $stats;
    }

    /**
     * Converts Bitrix REST multi-fields (PHONE, EMAIL, WEB, IM) into CCrmFieldMulti 'FM' structure.
     */
    public static function extractMultiFields(array $row): array
    {
        $fm = [];
        foreach (['PHONE', 'EMAIL', 'WEB', 'IM'] as $fmType) {
            if (empty($row[$fmType]) || !is_array($row[$fmType])) {
                continue;
            }
            $n = 0;
            foreach ($row[$fmType] as $item) {
                $val = trim((string)($item['VALUE'] ?? ''));
                if ($val === '') {
                    continue;
                }
                $fm[$fmType]['n' . $n] = [
                    'VALUE' => $val,
                    'VALUE_TYPE' => (string)($item['VALUE_TYPE'] ?? 'WORK'),
                ];
                $n++;
            }
        }
        return $fm;
    }
}
