<?php

declare(strict_types=1);

namespace B24Migrator\Audit;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use B24Migrator\Client\CloudRestClient;
use B24Migrator\Client\CloudRestException;
use B24Migrator\Support\CliOutput;

final class CloudAuditor
{
    private const RECOMMENDED_SCOPES = [
        'user',
        'department',
        'crm',
        'task',
        'sonet_group',
        'disk',
        'lists',
        'calendar',
        'log',
        'bizproc',
        'rpa',
        'catalog',
        'im',
        'telephony',
        'timeman',
    ];

    public function __construct(
        private readonly CloudRestClient $cloud
    ) {
    }

    public function runAudit(): array
    {
        $report = [
            'domain' => $this->cloud->getDomain(),
            'audited_at' => date('c'),
            'profile' => [],
            'scopes' => [
                'granted' => [],
                'missing_recommended' => [],
            ],
            'box_license' => $this->inspectBoxLicense(),
            'counts' => [],
            'crm_pipelines' => [],
            'smart_processes' => [],
            'disk_storages' => [
                'total' => 0,
                'by_type' => [],
                'common_drives' => [],
            ],
            'lists' => [],
            'rpa_types' => [],
            'warnings' => [],
        ];

        // 1. Profile & Scopes
        $profileResp = $this->cloud->call('profile');
        $report['profile'] = $profileResp['result'] ?? [];
        if (empty($report['profile']['ADMIN'])) {
            $report['warnings'][] = 'КРИТИЧНО: Вебхук создан НЕ от администратора портала! REST API вернёт только часть данных.';
        }

        $scopeResp = $this->cloud->call('scope');
        $grantedScopes = is_array($scopeResp['result'] ?? null) ? $scopeResp['result'] : [];
        sort($grantedScopes);
        $report['scopes']['granted'] = $grantedScopes;
        $missing = array_values(array_diff(self::RECOMMENDED_SCOPES, $grantedScopes));
        $report['scopes']['missing_recommended'] = $missing;
        if ($missing !== []) {
            $report['warnings'][] = 'На вебхуке не выданы рекомендуемые права (scopes): ' . implode(', ', $missing);
        }

        // 2. Core entity counts via batch
        $coreBatch = $this->cloud->batch([
            'users_total'      => ['method' => 'user.get', 'params' => ['start' => 0]],
            'users_active'     => ['method' => 'user.get', 'params' => ['FILTER' => ['ACTIVE' => true, 'USER_TYPE' => 'employee']]],
            'users_fired'      => ['method' => 'user.get', 'params' => ['FILTER' => ['ACTIVE' => false]]],
            'users_extranet'   => ['method' => 'user.get', 'params' => ['FILTER' => ['USER_TYPE' => 'extranet']]],
            'departments'      => ['method' => 'department.get', 'params' => ['start' => 0]],
            'crm_leads'        => ['method' => 'crm.lead.list', 'params' => ['select' => ['ID']]],
            'crm_deals'        => ['method' => 'crm.deal.list', 'params' => ['select' => ['ID']]],
            'crm_contacts'     => ['method' => 'crm.contact.list', 'params' => ['select' => ['ID']]],
            'crm_companies'    => ['method' => 'crm.company.list', 'params' => ['select' => ['ID']]],
            'crm_quotes'       => ['method' => 'crm.quote.list', 'params' => ['select' => ['ID']]],
            'crm_invoices_new' => ['method' => 'crm.item.list', 'params' => ['entityTypeId' => 31, 'select' => ['id']]],
            'crm_activities'   => ['method' => 'crm.activity.list', 'params' => ['select' => ['ID']]],
            'crm_products'     => ['method' => 'crm.product.list', 'params' => ['select' => ['ID']]],
            'crm_prod_sects'   => ['method' => 'crm.productsection.list', 'params' => ['select' => ['ID']]],
            'crm_requisites'   => ['method' => 'crm.requisite.list', 'params' => ['select' => ['ID']]],
            'crm_statuses'     => ['method' => 'crm.status.list', 'params' => []],
            'uf_lead'          => ['method' => 'crm.lead.userfield.list', 'params' => []],
            'uf_deal'          => ['method' => 'crm.deal.userfield.list', 'params' => []],
            'uf_contact'       => ['method' => 'crm.contact.userfield.list', 'params' => []],
            'uf_company'       => ['method' => 'crm.company.userfield.list', 'params' => []],
            'uf_quote'         => ['method' => 'crm.quote.userfield.list', 'params' => []],
            'deal_categories'  => ['method' => 'crm.category.list', 'params' => ['entityTypeId' => 2]],
            'smart_types'      => ['method' => 'crm.type.list', 'params' => []],
            'workgroups'       => ['method' => 'sonet_group.get', 'params' => []],
            'tasks'            => ['method' => 'tasks.task.list', 'params' => ['select' => ['ID']]],
            'blogposts'        => ['method' => 'log.blogpost.get', 'params' => []],
            'lists_std'        => ['method' => 'lists.get', 'params' => ['IBLOCK_TYPE_ID' => 'lists']],
            'lists_proc'       => ['method' => 'lists.get', 'params' => ['IBLOCK_TYPE_ID' => 'bitrix_processes']],
            'rpa_types'        => ['method' => 'rpa.type.list', 'params' => []],
            'cal_company'      => ['method' => 'calendar.section.get', 'params' => ['type' => 'company_calendar', 'ownerId' => 0]],
        ]);

        $extractCount = static function (string $key) use ($coreBatch): int|string {
            if (isset($coreBatch['errors'][$key])) {
                return 'ERR: ' . ($coreBatch['errors'][$key]['error'] ?? 'unknown');
            }
            if (isset($coreBatch['total'][$key])) {
                return (int)$coreBatch['total'][$key];
            }
            $res = $coreBatch['result'][$key] ?? null;
            if (is_array($res)) {
                foreach (['categories', 'types', 'tasks', 'items'] as $sub) {
                    if (isset($res[$sub]) && is_array($res[$sub])) {
                        return count($res[$sub]);
                    }
                }
                return count($res);
            }
            return 0;
        };

        $countKeys = [
            'users_total', 'users_active', 'users_fired', 'users_extranet', 'departments',
            'crm_leads', 'crm_deals', 'crm_contacts', 'crm_companies', 'crm_quotes',
            'crm_invoices_new', 'crm_activities', 'crm_products', 'crm_prod_sects',
            'crm_requisites', 'crm_statuses', 'uf_lead', 'uf_deal', 'uf_contact',
            'uf_company', 'uf_quote', 'workgroups', 'tasks', 'blogposts', 'cal_company',
        ];
        foreach ($countKeys as $ck) {
            $report['counts'][$ck] = $extractCount($ck);
        }

        // License warning check
        $maxBoxUsers = (int)($report['box_license']['max_users'] ?? 0);
        $cloudActiveUsers = is_int($report['counts']['users_active']) ? $report['counts']['users_active'] : 0;
        if ($maxBoxUsers > 0 && $cloudActiveUsers > $maxBoxUsers) {
            $report['warnings'][] = sprintf(
                'Активных сотрудников в облаке (%d) больше лимита лицензии коробки (%d). Лишних нужно будет импортировать деактивированными или расширить лицензию.',
                $cloudActiveUsers,
                $maxBoxUsers
            );
        }

        // 3. Deal Pipelines
        $dealCats = $coreBatch['result']['deal_categories']['categories'] ?? [];
        if (is_array($dealCats)) {
            foreach ($dealCats as $cat) {
                $report['crm_pipelines'][] = [
                    'id' => $cat['id'] ?? 0,
                    'name' => $cat['name'] ?? '',
                    'isDefault' => $cat['isDefault'] ?? 'N',
                ];
            }
        }

        // 4. Smart Processes & item counts per Smart Process
        $smartTypes = $coreBatch['result']['smart_types']['types'] ?? [];
        if (is_array($smartTypes) && $smartTypes !== []) {
            $spCountCmds = [];
            foreach ($smartTypes as $sp) {
                $etId = (int)($sp['entityTypeId'] ?? 0);
                if ($etId > 0) {
                    $spCountCmds['sp_' . $etId] = [
                        'method' => 'crm.item.list',
                        'params' => ['entityTypeId' => $etId, 'select' => ['id']],
                    ];
                }
            }
            $spBatch = $this->cloud->batch($spCountCmds);
            foreach ($smartTypes as $sp) {
                $etId = (int)($sp['entityTypeId'] ?? 0);
                $key = 'sp_' . $etId;
                $itemsCnt = $spBatch['total'][$key]
                    ?? (is_array($spBatch['result'][$key]['items'] ?? null) ? count($spBatch['result'][$key]['items']) : 0);

                $report['smart_processes'][] = [
                    'id' => $sp['id'] ?? 0,
                    'entityTypeId' => $etId,
                    'title' => $sp['title'] ?? '',
                    'items_count' => $itemsCnt,
                    'categories_enabled' => $sp['isCategoriesEnabled'] ?? 'N',
                    'stages_enabled' => $sp['isStagesEnabled'] ?? 'N',
                    'automation_enabled' => $sp['isAutomationEnabled'] ?? 'N',
                ];
            }
        }

        // 5. Disk Storages (iterate all storages to classify common / group / user)
        try {
            $byType = [];
            $commonDrives = [];
            $totalStorages = 0;
            foreach ($this->cloud->iterateByOffset('disk.storage.getlist') as $page) {
                foreach ($page['items'] as $st) {
                    $totalStorages++;
                    $type = (string)($st['ENTITY_TYPE'] ?? 'unknown');
                    $byType[$type] = ($byType[$type] ?? 0) + 1;
                    if ($type === 'common') {
                        $commonDrives[] = [
                            'id' => $st['ID'] ?? '',
                            'name' => $st['NAME'] ?? '',
                            'root_object_id' => $st['ROOT_OBJECT_ID'] ?? '',
                        ];
                    }
                }
            }
            $report['disk_storages'] = [
                'total' => $totalStorages,
                'by_type' => $byType,
                'common_drives' => $commonDrives,
            ];
        } catch (CloudRestException $e) {
            $report['warnings'][] = 'Не удалось прочитать хранилища Диска: ' . $e->getMessage();
        }

        // 6. Universal Lists & Processes element counts
        $allLists = [];
        foreach (['lists' => 'lists_std', 'bitrix_processes' => 'lists_proc'] as $iblockType => $batchKey) {
            $rawLists = $coreBatch['result'][$batchKey] ?? [];
            if (is_array($rawLists)) {
                foreach ($rawLists as $lst) {
                    if (!empty($lst['ID'])) {
                        $allLists[] = [
                            'id' => (int)$lst['ID'],
                            'type' => $iblockType,
                            'name' => (string)($lst['NAME'] ?? ''),
                        ];
                    }
                }
            }
        }
        if ($allLists !== []) {
            $listCmds = [];
            foreach ($allLists as $lst) {
                $listCmds['l_' . $lst['id']] = [
                    'method' => 'lists.element.get',
                    'params' => [
                        'IBLOCK_TYPE_ID' => $lst['type'],
                        'IBLOCK_ID' => $lst['id'],
                    ],
                ];
            }
            $listBatch = $this->cloud->batch($listCmds);
            foreach ($allLists as $lst) {
                $k = 'l_' . $lst['id'];
                $cnt = $listBatch['total'][$k]
                    ?? (is_array($listBatch['result'][$k] ?? null) ? count($listBatch['result'][$k]) : 0);
                $lst['elements_count'] = $cnt;
                $report['lists'][] = $lst;
            }
        }

        // 7. RPA types
        $rpaTypes = $coreBatch['result']['rpa_types']['types'] ?? [];
        if (is_array($rpaTypes)) {
            foreach ($rpaTypes as $rt) {
                $report['rpa_types'][] = [
                    'id' => $rt['id'] ?? 0,
                    'title' => $rt['title'] ?? '',
                ];
            }
        }

        return $report;
    }

    public static function printReport(array $report): void
    {
        CliOutput::title('АУДИТ ОБЛАЧНОГО ПОРТАЛА: ' . ($report['domain'] ?? ''));

        $prof = $report['profile'] ?? [];
        CliOutput::section('Вебхук и Лицензия Коробки');
        CliOutput::info(sprintf(
            'Владелец вебхука: ID=%s (%s %s), ADMIN=%s',
            $prof['ID'] ?? '?',
            $prof['NAME'] ?? '',
            $prof['LAST_NAME'] ?? '',
            !empty($prof['ADMIN']) ? 'YES' : 'NO'
        ));
        CliOutput::info('Выданные scopes (' . count($report['scopes']['granted'] ?? []) . '): ' . implode(', ', $report['scopes']['granted'] ?? []));
        CliOutput::info(sprintf(
            'Лимит активных пользователей коробки: %s (сейчас активных в коробке: %s)',
            ($report['box_license']['max_users'] ?? 0) > 0 ? $report['box_license']['max_users'] : 'без лимита',
            $report['box_license']['current_active_users'] ?? '?'
        ));

        if (!empty($report['warnings'])) {
            CliOutput::section('Предупреждения');
            foreach ($report['warnings'] as $w) {
                CliOutput::warn($w);
            }
        }

        CliOutput::section('Сводка по сущностям');
        $c = $report['counts'] ?? [];
        $rows = [
            ['Пользователи (всего / активные / уволенные / экстранет)', sprintf('%s / %s / %s / %s', $c['users_total'] ?? 0, $c['users_active'] ?? 0, $c['users_fired'] ?? 0, $c['users_extranet'] ?? 0)],
            ['Подразделения оргструктуры', $c['departments'] ?? 0],
            ['CRM: Компании', $c['crm_companies'] ?? 0],
            ['CRM: Контакты', $c['crm_contacts'] ?? 0],
            ['CRM: Реквизиты', $c['crm_requisites'] ?? 0],
            ['CRM: Лиды', $c['crm_leads'] ?? 0],
            ['CRM: Сделки (воронок: ' . count($report['crm_pipelines'] ?? []) . ')', $c['crm_deals'] ?? 0],
            ['CRM: Предложения (Quotes)', $c['crm_quotes'] ?? 0],
            ['CRM: Счета (новые Smart Invoices)', $c['crm_invoices_new'] ?? 0],
            ['CRM: Дела / Активности (звонки, письма, встречи)', $c['crm_activities'] ?? 0],
            ['CRM: Товары / Разделы каталога', sprintf('%s / %s', $c['crm_products'] ?? 0, $c['crm_prod_sects'] ?? 0)],
            ['CRM: Статусы справочников', $c['crm_statuses'] ?? 0],
            ['CRM: Пользовательские поля (Лид/Сделка/Контакт/Компания/Предл.)', sprintf('%s / %s / %s / %s / %s', $c['uf_lead'] ?? 0, $c['uf_deal'] ?? 0, $c['uf_contact'] ?? 0, $c['uf_company'] ?? 0, $c['uf_quote'] ?? 0)],
            ['CRM: Смарт-процессы (типов)', count($report['smart_processes'] ?? [])],
            ['Рабочие группы и Проекты', $c['workgroups'] ?? 0],
            ['Задачи', $c['tasks'] ?? 0],
            ['Сообщения Живой ленты (посты)', $c['blogposts'] ?? 0],
            ['Хранилища Диска (всего)', $report['disk_storages']['total'] ?? 0],
            ['Универсальные списки и Процессы ленты', count($report['lists'] ?? [])],
            ['RPA-процессы', count($report['rpa_types'] ?? [])],
            ['Календари компании (секции)', $c['cal_company'] ?? 0],
        ];
        CliOutput::table(['Раздел / Сущность', 'Количество'], $rows);

        if (!empty($report['crm_pipelines'])) {
            CliOutput::section('Воронки сделок');
            $pRows = [];
            foreach ($report['crm_pipelines'] as $p) {
                $pRows[] = [$p['id'], $p['name'], $p['isDefault']];
            }
            CliOutput::table(['Cloud ID', 'Название воронки', 'По умолч.'], $pRows);
        }

        if (!empty($report['smart_processes'])) {
            CliOutput::section('Смарт-процессы CRM');
            $spRows = [];
            foreach ($report['smart_processes'] as $sp) {
                $spRows[] = [$sp['entityTypeId'], $sp['title'], $sp['items_count'], $sp['categories_enabled'], $sp['stages_enabled']];
            }
            CliOutput::table(['EntityTypeId', 'Название', 'Элементов', 'Воронки', 'Стадии'], $spRows);
        }

        if (!empty($report['disk_storages']['by_type'])) {
            CliOutput::section('Хранилища Битрикс24.Диск');
            $dRows = [];
            foreach ($report['disk_storages']['by_type'] as $type => $cnt) {
                $dRows[] = [$type, $cnt];
            }
            CliOutput::table(['Тип хранилища', 'Кол-во'], $dRows);
        }

        if (!empty($report['lists'])) {
            CliOutput::section('Универсальные списки и Процессы');
            $lRows = [];
            foreach ($report['lists'] as $l) {
                $lRows[] = [$l['id'], $l['type'], $l['name'], $l['elements_count']];
            }
            CliOutput::table(['Iblock ID', 'Тип', 'Название', 'Элементов'], $lRows);
        }
    }

    private function inspectBoxLicense(): array
    {
        $maxUsers = 0;
        $lic = \Bitrix\Main\Application::getInstance()->getLicense();
        if (method_exists($lic, 'getMaxUsers')) {
            $rawMax = (int)$lic->getMaxUsers();
            $maxUsers = ($rawMax > 0 && $rawMax < 999999) ? $rawMax : 0;
        }
        $activeCount = (int)\Bitrix\Main\UserTable::getCount(['=ACTIVE' => 'Y', '=EXTERNAL_AUTH_ID' => null]);
        return [
            'max_users' => $maxUsers,
            'current_active_users' => $activeCount,
        ];
    }
}
