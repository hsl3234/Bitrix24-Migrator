<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Main\GroupTable;
use Bitrix\Main\UserTable;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\TimestampPreserver;

final class OrgUsersStage implements StageInterface
{
    public function getName(): string
    {
        return 'org_users';
    }

    public function getDescription(): string
    {
        return 'Оргструктура (подразделения, руководители) и пользователи (профили, UF_USR_*, аватарки)';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['iblock', 'intranet', 'socialnetwork']);

        $onlyActive = $context->getBoolOption('only-active', false);
        CliOutput::title('Этап 1: Оргструктура и пользователи' . ($onlyActive ? ' (ТОЛЬКО АКТИВНЫЕ)' : ' (ВСЕ)'));

        $deptIblockId = (int)\COption::GetOptionInt('intranet', 'iblock_structure', 0);
        if ($deptIblockId <= 0) {
            throw new \RuntimeException('В коробке не найден инфоблок оргструктуры (intranet:iblock_structure).');
        }

        // 1. Fetch & sync departments tree
        CliOutput::section('1.1. Синхронизация дерева подразделений');
        $cloudDepts = [];
        foreach ($context->cloud->iterateByOffset('department.get') as $page) {
            foreach ($page['items'] as $d) {
                $cloudDepts[(int)$d['ID']] = $d;
            }
        }
        $orderedDepts = $this->sortDepartmentsTopologically($cloudDepts);
        $boxRootDeptId = $this->syncDepartments($context, $deptIblockId, $orderedDepts);
        CliOutput::success(sprintf('Подразделения синхронизированы: %d шт. (корневой Box ID=%d)', count($orderedDepts), $boxRootDeptId));

        // 2. Fetch users from Cloud
        CliOutput::section('1.2. Выгрузка пользователей из облака');
        $filter = [];
        if ($onlyActive) {
            $filter['ACTIVE'] = true;
        }

        $cloudUsers = [];
        foreach ($context->cloud->iterateByOffset('user.get', $filter !== [] ? ['FILTER' => $filter] : []) as $page) {
            foreach ($page['items'] as $u) {
                $cloudUsers[] = $u;
                if ($context->limit > 0 && count($cloudUsers) >= $context->limit) {
                    break 2;
                }
            }
        }
        CliOutput::info('Получено пользователей из облака: ' . count($cloudUsers));

        // 3. Ensure custom UF_USR_* fields exist on USER entity in Box
        CliOutput::section('1.3. Проверка пользовательских полей сотрудников (UF_USR_*)');
        $createdUfs = $this->ensureUserCustomFields($context, $cloudUsers);
        CliOutput::success('Кастомных полей UF_USR_* создано: ' . $createdUfs);

        // 4. Sync users
        CliOutput::section('1.4. Импорт / обновление сотрудников в коробке');
        $profile = $context->cloud->call('profile')['result'] ?? [];
        $webhookAdminCloudId = (int)($profile['ID'] ?? 0);

        $stats = $this->syncUsers($context, $cloudUsers, $boxRootDeptId, $webhookAdminCloudId);
        CliOutput::success(sprintf(
            'Пользователи обработаны: создано=%d, обновлено=%d, пропущено(уже есть)=%d, ошибок=%d',
            $stats['created'],
            $stats['updated'],
            $stats['skipped'] ?? 0,
            $stats['errors']
        ));

        // 5. Assign department heads (UF_HEAD) now that users exist
        CliOutput::section('1.5. Назначение руководителей подразделений (UF_HEAD)');
        $headsAssigned = $this->syncDepartmentHeads($context, $orderedDepts);
        CliOutput::success('Руководителей подразделений назначено: ' . $headsAssigned);

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $stats['created'] + $stats['updated'],
            status: $stats['errors'] > 0 ? 'completed_with_errors' : 'completed',
            expected: count($cloudUsers),
            meta: [
                'only_active' => $onlyActive,
                'departments' => count($orderedDepts),
                'created' => $stats['created'],
                'updated' => $stats['updated'],
                'errors' => $stats['errors'],
            ]
        );
    }

    /**
     * @param array<int, array> $deptsById
     * @return array<int, array>
     */
    private function sortDepartmentsTopologically(array $deptsById): array
    {
        $childrenMap = [];
        $roots = [];

        foreach ($deptsById as $id => $d) {
            $parent = isset($d['PARENT']) && (int)$d['PARENT'] > 0 ? (int)$d['PARENT'] : 0;
            if ($parent === 0 || !isset($deptsById[$parent])) {
                $roots[] = $d;
            } else {
                $childrenMap[$parent][] = $d;
            }
        }

        $ordered = [];
        $queue = $roots;
        while ($queue !== []) {
            $curr = array_shift($queue);
            $ordered[] = $curr;
            $cid = (int)$curr['ID'];
            foreach ($childrenMap[$cid] ?? [] as $child) {
                $queue[] = $child;
            }
        }

        return $ordered;
    }

    /**
     * @param array<int, array> $orderedDepts
     */
    private function syncDepartments(StageContext $context, int $deptIblockId, array $orderedDepts): int
    {
        // Locate existing root department in Box (DEPTH_LEVEL = 1)
        $existingRootId = 0;
        $rootRes = \CIBlockSection::GetList(
            ['LEFT_MARGIN' => 'ASC'],
            ['IBLOCK_ID' => $deptIblockId, 'DEPTH_LEVEL' => 1],
            false,
            ['ID', 'NAME']
        );
        if ($rootRow = $rootRes->Fetch()) {
            $existingRootId = (int)$rootRow['ID'];
        }

        $secApi = new \CIBlockSection();
        $boxRootId = $existingRootId;

        foreach ($orderedDepts as $d) {
            $cloudId = (int)$d['ID'];
            $name = trim((string)($d['NAME'] ?? 'Подразделение ' . $cloudId));
            $sort = (int)($d['SORT'] ?? 500);
            $parentCloudId = isset($d['PARENT']) && (int)$d['PARENT'] > 0 ? (int)$d['PARENT'] : 0;
            $xmlId = 'CLOUD_DEPT_' . $cloudId;

            $mappedBoxId = $context->repo->getBoxIntId('department', $cloudId);

            // Check by XML_ID if not mapped yet
            if ($mappedBoxId === null) {
                $byXml = \CIBlockSection::GetList([], ['IBLOCK_ID' => $deptIblockId, '=XML_ID' => $xmlId], false, ['ID'])->Fetch();
                if ($byXml) {
                    $mappedBoxId = (int)$byXml['ID'];
                }
            }

            // Root department matches existing Box root section
            if ($parentCloudId === 0 && $mappedBoxId === null && $existingRootId > 0) {
                $mappedBoxId = $existingRootId;
            }

            if ($context->dryRun) {
                CliOutput::info("[DRY-RUN] Dept #{$cloudId} '{$name}' -> " . ($mappedBoxId ?? 'NEW'));
                continue;
            }

            $parentBoxId = $parentCloudId > 0
                ? ($context->repo->getBoxIntId('department', $parentCloudId) ?? $boxRootId)
                : 0;

            $fields = [
                'IBLOCK_ID' => $deptIblockId,
                'NAME' => $name,
                'SORT' => $sort,
                'ACTIVE' => 'Y',
                'XML_ID' => $xmlId,
            ];
            if ($parentBoxId > 0) {
                $fields['IBLOCK_SECTION_ID'] = $parentBoxId;
            }

            if ($mappedBoxId !== null && $mappedBoxId > 0) {
                $secApi->Update($mappedBoxId, $fields);
                $boxId = $mappedBoxId;
            } else {
                $newId = (int)$secApi->Add($fields);
                if ($newId <= 0) {
                    $err = $secApi->LAST_ERROR ?: 'Unknown CIBlockSection error';
                    $context->repo->logError($this->getName(), 'department', $cloudId, $err, $d);
                    CliOutput::error("Ошибка создания отдела #{$cloudId} ({$name}): {$err}");
                    continue;
                }
                $boxId = $newId;
            }

            if ($parentCloudId === 0 && $boxRootId <= 0) {
                $boxRootId = $boxId;
            }

            $context->repo->setMap('department', $cloudId, $boxId, null, ['name' => $name]);
        }

        return $boxRootId > 0 ? $boxRootId : 1;
    }

    /**
     * @param array<int, array> $cloudUsers
     */
    private function ensureUserCustomFields(StageContext $context, array $cloudUsers): int
    {
        $discovered = [];
        foreach ($cloudUsers as $u) {
            foreach ($u as $k => $v) {
                if (str_starts_with((string)$k, 'UF_USR_')) {
                    if (!isset($discovered[$k])) {
                        $discovered[$k] = ['multiple' => false];
                    }
                    if (is_array($v)) {
                        $discovered[$k]['multiple'] = true;
                    }
                }
            }
        }

        if ($discovered === []) {
            return 0;
        }

        $existing = [];
        $res = \CUserTypeEntity::GetList([], ['ENTITY_ID' => 'USER']);
        while ($row = $res->Fetch()) {
            $existing[(string)$row['FIELD_NAME']] = true;
        }

        $ute = new \CUserTypeEntity();
        $created = 0;

        foreach ($discovered as $fieldName => $meta) {
            if (isset($existing[$fieldName])) {
                continue;
            }
            if ($context->dryRun) {
                CliOutput::info("[DRY-RUN] Create USER field {$fieldName}");
                continue;
            }

            $id = (int)$ute->Add([
                'ENTITY_ID' => 'USER',
                'FIELD_NAME' => $fieldName,
                'USER_TYPE_ID' => 'string',
                'XML_ID' => $fieldName,
                'SORT' => 500,
                'MULTIPLE' => $meta['multiple'] ? 'Y' : 'N',
                'MANDATORY' => 'N',
                'SHOW_FILTER' => 'I',
                'SHOW_IN_LIST' => 'Y',
                'EDIT_IN_LIST' => 'Y',
                'IS_SEARCHABLE' => 'Y',
                'EDIT_FORM_LABEL' => ['ru' => $fieldName, 'en' => $fieldName],
                'LIST_COLUMN_LABEL' => ['ru' => $fieldName, 'en' => $fieldName],
                'LIST_FILTER_LABEL' => ['ru' => $fieldName, 'en' => $fieldName],
            ]);

            if ($id > 0) {
                $created++;
                $context->repo->setMap('user_uf', $fieldName, $fieldName);
            }
        }

        return $created;
    }

    /**
     * @param array<int, array> $cloudUsers
     * @return array{created: int, updated: int, errors: int}
     */
    private function syncUsers(
        StageContext $context,
        array $cloudUsers,
        int $boxRootDeptId,
        int $webhookAdminCloudId
    ): array {
        $employeeGroupIds = $this->resolveEmployeeGroupIds();
        $boxAdminRow = UserTable::getById(1)->fetch() ?: null;

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];
        $cUser = new \CUser();
        $avatarTempDir = Bootstrap::getTempDir() . '/avatars';
        $allAvatars = $context->getBoolOption('all-avatars', false);

        foreach ($cloudUsers as $idx => $u) {
            $cloudId = (int)($u['ID'] ?? 0);
            if ($cloudId <= 0) {
                continue;
            }

            $xmlId = 'CLOUD_USER_' . $cloudId;
            $isActive = !empty($u['ACTIVE']);
            $userType = (string)($u['USER_TYPE'] ?? 'employee');

            // 1. Determine existing Box user mapping
            $boxUserId = $context->repo->getBoxIntId('user', $cloudId);
            if ($boxUserId !== null && $boxUserId > 0 && !$context->delta) {
                $stats['skipped']++;
                continue;
            }

            // Match webhook admin to Box Admin ID=1 if same person
            if ($boxUserId === null && $cloudId === $webhookAdminCloudId && $boxAdminRow !== null) {
                $boxAdminAlreadyMapped = false;
                $checkMap = $context->repo->getBoxId('user_box_1_bound', 1);
                if (
                    $checkMap === null
                    && mb_strtolower(trim((string)$boxAdminRow['NAME'])) === mb_strtolower(trim((string)($u['NAME'] ?? '')))
                    && mb_strtolower(trim((string)$boxAdminRow['LAST_NAME'])) === mb_strtolower(trim((string)($u['LAST_NAME'] ?? '')))
                ) {
                    $boxUserId = 1;
                    $context->repo->setMap('user_box_1_bound', 1, $cloudId);
                }
            }

            // Fallback lookup by XML_ID or exact EMAIL
            if ($boxUserId === null) {
                $byXml = UserTable::getList([
                    'select' => ['ID'],
                    'filter' => ['=XML_ID' => $xmlId],
                    'limit' => 1,
                ])->fetch();
                if ($byXml) {
                    $boxUserId = (int)$byXml['ID'];
                }
            }

            $rawEmail = trim((string)($u['EMAIL'] ?? ''));
            if ($boxUserId === null && $rawEmail !== '') {
                $byEmail = UserTable::getList([
                    'select' => ['ID', 'XML_ID'],
                    'filter' => ['=EMAIL' => $rawEmail],
                    'limit' => 1,
                ])->fetch();
                if ($byEmail && empty($byEmail['XML_ID'])) {
                    $boxUserId = (int)$byEmail['ID'];
                }
            }

            // Map departments
            $cloudDeptIds = is_array($u['UF_DEPARTMENT'] ?? null) ? $u['UF_DEPARTMENT'] : [];
            $boxDeptIds = [];
            foreach ($cloudDeptIds as $cdId) {
                if ((int)$cdId > 0) {
                    $mappedDept = $context->repo->getBoxIntId('department', (int)$cdId);
                    if ($mappedDept !== null && $mappedDept > 0) {
                        $boxDeptIds[] = $mappedDept;
                    }
                }
            }
            $boxDeptIds = array_values(array_unique($boxDeptIds));
            if ($boxDeptIds === [] && $userType !== 'extranet') {
                $boxDeptIds = [$boxRootDeptId];
            }

            $fields = [
                'NAME' => trim((string)($u['NAME'] ?? '')),
                'LAST_NAME' => trim((string)($u['LAST_NAME'] ?? '')),
                'SECOND_NAME' => trim((string)($u['SECOND_NAME'] ?? '')),
                'XML_ID' => $xmlId,
                'WORK_POSITION' => trim((string)($u['WORK_POSITION'] ?? '')),
                'WORK_PHONE' => trim((string)($u['WORK_PHONE'] ?? '')),
                'PERSONAL_MOBILE' => trim((string)($u['PERSONAL_MOBILE'] ?? '')),
                'PERSONAL_CITY' => trim((string)($u['PERSONAL_CITY'] ?? '')),
                'PERSONAL_WWW' => trim((string)($u['PERSONAL_WWW'] ?? '')),
                'PERSONAL_GENDER' => in_array($u['PERSONAL_GENDER'] ?? '', ['M', 'F'], true) ? $u['PERSONAL_GENDER'] : '',
                'UF_PHONE_INNER' => trim((string)($u['UF_PHONE_INNER'] ?? '')),
                'UF_DEPARTMENT' => $boxDeptIds,
                'LID' => 's1',
            ];

            if (!empty($u['TIME_ZONE'])) {
                $fields['TIME_ZONE'] = (string)$u['TIME_ZONE'];
                $fields['AUTO_TIME_ZONE'] = 'N';
            }

            $bday = $this->toBitrixShortDate((string)($u['PERSONAL_BIRTHDAY'] ?? ''));
            if ($bday !== null) {
                $fields['PERSONAL_BIRTHDAY'] = $bday;
            }
            $empDate = $this->toBitrixShortDate((string)($u['UF_EMPLOYMENT_DATE'] ?? ''));
            if ($empDate !== null) {
                $fields['UF_EMPLOYMENT_DATE'] = $empDate;
            }

            foreach ($u as $k => $v) {
                if (str_starts_with((string)$k, 'UF_USR_') && $v !== '' && $v !== null && $v !== []) {
                    $fields[$k] = $v;
                }
            }

            if ($context->dryRun) {
                CliOutput::info(sprintf(
                    '[DRY-RUN] User #%d %s %s (%s) -> %s',
                    $cloudId,
                    $fields['NAME'],
                    $fields['LAST_NAME'],
                    $rawEmail,
                    $boxUserId !== null ? "UPDATE #{$boxUserId}" : 'CREATE'
                ));
                continue;
            }

            // Download avatar photo for active users (or all users if --all-avatars)
            $tmpPhotoPath = null;
            $photoUrl = trim((string)($u['PERSONAL_PHOTO'] ?? ''));
            if (($isActive || $allAvatars) && $photoUrl !== '' && str_starts_with($photoUrl, 'http')) {
                $needPhoto = true;
                if ($boxUserId !== null) {
                    $curr = UserTable::getList([
                        'select' => ['PERSONAL_PHOTO'],
                        'filter' => ['=ID' => $boxUserId],
                    ])->fetch();
                    if (!empty($curr['PERSONAL_PHOTO'])) {
                        $needPhoto = false;
                    }
                }
                if ($needPhoto) {
                    $tmpPhotoPath = $this->downloadAvatar($context, $photoUrl, $cloudId, $avatarTempDir);
                    if ($tmpPhotoPath !== null) {
                        $fileArr = \CFile::MakeFileArray($tmpPhotoPath);
                        if (is_array($fileArr)) {
                            $fileArr['MODULE_ID'] = 'main';
                            $fields['PERSONAL_PHOTO'] = $fileArr;
                        }
                    }
                }
            }

            if ($boxUserId !== null && $boxUserId > 0) {
                // Protect Box Admin ID=1 login, email, active state, and admin group
                if ($boxUserId !== 1) {
                    $fields['ACTIVE'] = $isActive ? 'Y' : 'N';
                    if ($rawEmail !== '') {
                        $fields['EMAIL'] = $rawEmail;
                    }
                }

                $ok = $cUser->Update($boxUserId, $fields);
                if ($tmpPhotoPath !== null && is_file($tmpPhotoPath)) {
                    @unlink($tmpPhotoPath);
                }

                if (!$ok) {
                    $err = $cUser->LAST_ERROR ?: 'Unknown CUser::Update error';
                    $context->repo->logError($this->getName(), 'user', $cloudId, $err, ['email' => $rawEmail]);
                    CliOutput::error("Ошибка обновления пользователя #{$cloudId} ({$fields['NAME']} {$fields['LAST_NAME']}): {$err}");
                    $stats['errors']++;
                    continue;
                }

                // Ensure employee groups (keeping group 1 for Box Admin ID=1)
                $existingGroups = \CUser::GetUserGroup($boxUserId);
                $mergedGroups = array_values(array_unique(array_merge($existingGroups, $employeeGroupIds)));
                \CUser::SetUserGroup($boxUserId, $mergedGroups);

                $stats['updated']++;
            } else {
                $email = $rawEmail !== '' ? $this->buildSafeEmail($rawEmail, $cloudId) : "user_{$cloudId}@migrated.local";
                $login = $this->buildUniqueLogin($email, $cloudId);
                $password = bin2hex(random_bytes(8)) . 'Aa1!';

                $fields['ACTIVE'] = $isActive ? 'Y' : 'N';
                $fields['EMAIL'] = $email;
                $fields['LOGIN'] = $login;
                $fields['PASSWORD'] = $password;
                $fields['CONFIRM_PASSWORD'] = $password;
                $fields['GROUP_ID'] = $employeeGroupIds;

                $newId = (int)$cUser->Add($fields);
                if ($tmpPhotoPath !== null && is_file($tmpPhotoPath)) {
                    @unlink($tmpPhotoPath);
                }

                if ($newId <= 0) {
                    $err = $cUser->LAST_ERROR ?: 'Unknown CUser::Add error';
                    $context->repo->logError($this->getName(), 'user', $cloudId, $err, ['email' => $email, 'login' => $login]);
                    CliOutput::error("Ошибка создания пользователя #{$cloudId} ({$fields['NAME']} {$fields['LAST_NAME']} <{$email}>): {$err}");
                    $stats['errors']++;
                    continue;
                }

                $boxUserId = $newId;
                $stats['created']++;
            }

            // Preserve original DATE_REGISTER & LAST_LOGIN in b_user
            $tsCols = [];
            $regDt = TimestampPreserver::toMysqlDateTime((string)($u['DATE_REGISTER'] ?? ''));
            if ($regDt !== null) {
                $tsCols['DATE_REGISTER'] = $regDt;
            }
            $lastLoginDt = TimestampPreserver::toMysqlDateTime((string)($u['LAST_LOGIN'] ?? ''));
            if ($lastLoginDt !== null && $boxUserId !== 1) {
                $tsCols['LAST_LOGIN'] = $lastLoginDt;
            }
            TimestampPreserver::updateRow('b_user', 'ID', $boxUserId, $tsCols);

            $context->repo->setMap('user', $cloudId, $boxUserId, null, [
                'name' => trim($fields['NAME'] . ' ' . $fields['LAST_NAME']),
                'email' => $rawEmail,
                'active' => $isActive ? 'Y' : 'N',
            ]);

            $doneSoFar = $stats['created'] + $stats['updated'] + $stats['skipped'];
            if ($doneSoFar > 0 && $doneSoFar % 50 === 0) {
                CliOutput::info(sprintf(
                    'Прогресс пользователей: %d / %d (создано=%d, пропущено=%d, ошибок=%d)',
                    $doneSoFar,
                    count($cloudUsers),
                    $stats['created'],
                    $stats['skipped'],
                    $stats['errors']
                ));
                $context->repo->saveCheckpoint(
                    $this->getName(),
                    (string)$cloudId,
                    $doneSoFar,
                    'running',
                    count($cloudUsers)
                );
            }
        }

        return $stats;
    }

    /**
     * @param array<int, array> $orderedDepts
     */
    private function syncDepartmentHeads(StageContext $context, array $orderedDepts): int
    {
        $secApi = new \CIBlockSection();
        $assigned = 0;

        foreach ($orderedDepts as $d) {
            $cloudDeptId = (int)$d['ID'];
            $cloudHeadUserId = (int)($d['UF_HEAD'] ?? 0);
            if ($cloudHeadUserId <= 0) {
                continue;
            }

            $boxDeptId = $context->repo->getBoxIntId('department', $cloudDeptId);
            $boxHeadUserId = $context->repo->getBoxIntId('user', $cloudHeadUserId);

            if ($boxDeptId === null || $boxHeadUserId === null) {
                continue;
            }

            if ($context->dryRun) {
                CliOutput::info("[DRY-RUN] Dept #{$boxDeptId} UF_HEAD -> User #{$boxHeadUserId}");
                continue;
            }

            if ($secApi->Update($boxDeptId, ['UF_HEAD' => $boxHeadUserId])) {
                $assigned++;
            }
        }

        return $assigned;
    }

    /**
     * @return int[]
     */
    private function resolveEmployeeGroupIds(): array
    {
        $wantedCodes = [
            'RATING_VOTE',
            'RATING_VOTE_AUTHORITY',
            'CREATE_GROUPS',
            'EMPLOYEES_s1',
        ];

        $ids = [2];
        $res = GroupTable::getList([
            'select' => ['ID', 'STRING_ID'],
            'filter' => ['@STRING_ID' => $wantedCodes],
        ]);
        while ($row = $res->fetch()) {
            $ids[] = (int)$row['ID'];
        }

        return array_values(array_unique($ids));
    }

    private function buildSafeEmail(string $email, int $cloudId): string
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return "user_{$cloudId}@migrated.local";
        }
        $uniqCheck = \COption::GetOptionString('main', 'new_user_email_uniq_check', 'N') === 'Y';
        if (!$uniqCheck) {
            return $email;
        }
        $exists = UserTable::getList([
            'select' => ['ID'],
            'filter' => ['=EMAIL' => $email],
            'limit' => 1,
        ])->fetch();
        if (!$exists) {
            return $email;
        }
        [$local, $domain] = explode('@', $email, 2);
        return "{$local}+c{$cloudId}@{$domain}";
    }

    private function buildUniqueLogin(string $email, int $cloudId): string
    {
        $candidate = mb_strlen($email) >= 3 ? $email : ('user_' . $cloudId);
        $exists = UserTable::getList([
            'select' => ['ID'],
            'filter' => ['=LOGIN' => $candidate],
            'limit' => 1,
        ])->fetch();

        if (!$exists) {
            return $candidate;
        }

        return 'cloud_user_' . $cloudId;
    }

    private function toBitrixShortDate(string $iso): ?string
    {
        $iso = trim($iso);
        if ($iso === '') {
            return null;
        }
        $ts = strtotime($iso);
        if ($ts === false) {
            return null;
        }
        return ConvertTimeStamp($ts, 'SHORT');
    }

    private function downloadAvatar(StageContext $context, string $url, int $cloudId, string $tempDir): ?string
    {
        $pathPart = (string)(parse_url($url, PHP_URL_PATH) ?? '');
        $ext = strtolower(pathinfo($pathPart, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            $ext = 'jpg';
        }
        $dest = $tempDir . '/avatar_' . $cloudId . '_' . uniqid('', true) . '.' . $ext;
        if ($context->cloud->downloadFile($url, $dest)) {
            return $dest;
        }
        return null;
    }
}
