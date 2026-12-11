<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;

final class CrmCatalogStage implements StageInterface
{
    public function getName(): string
    {
        return 'crm_catalog';
    }

    public function getDescription(): string
    {
        return 'Товарный каталог CRM: разделы каталога и товары';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['crm', 'iblock', 'catalog']);
        CliOutput::title('Этап 3: Товарный каталог CRM');

        $catalogIblockId = (int)\CCrmCatalog::EnsureDefaultExists();
        if ($catalogIblockId <= 0) {
            throw new \RuntimeException('Не удалось получить/создать торговый каталог CRM в коробке.');
        }

        // 1. Sections
        $sections = [];
        foreach ($context->cloud->iterateByOffset('crm.productsection.list') as $page) {
            foreach ($page['items'] as $s) {
                $sections[(int)$s['ID']] = $s;
            }
        }

        $secApi = new \CIBlockSection();
        $secSynced = 0;
        // Topological pass (parents before children)
        $remaining = $sections;
        $guard = 0;
        while ($remaining !== [] && $guard < 15) {
            $guard++;
            foreach ($remaining as $cid => $s) {
                $parentCid = (int)($s['SECTION_ID'] ?? 0);
                if ($parentCid > 0 && isset($remaining[$parentCid])) {
                    continue;
                }
                unset($remaining[$cid]);

                $boxSecId = $context->repo->getBoxIntId('crm_product_section', $cid);
                if (!$context->dryRun && $boxSecId === null) {
                    $parentBoxId = $parentCid > 0 ? ($context->repo->getBoxIntId('crm_product_section', $parentCid) ?? 0) : 0;
                    $fields = [
                        'IBLOCK_ID' => $catalogIblockId,
                        'NAME' => trim((string)($s['NAME'] ?? 'Раздел ' . $cid)),
                        'XML_ID' => 'CLOUD_PSEC_' . $cid,
                        'ACTIVE' => 'Y',
                    ];
                    if ($parentBoxId > 0) {
                        $fields['IBLOCK_SECTION_ID'] = $parentBoxId;
                    }
                    $newId = (int)$secApi->Add($fields);
                    if ($newId > 0) {
                        $context->repo->setMap('crm_product_section', $cid, $newId);
                        $secSynced++;
                    }
                } else {
                    $secSynced++;
                }
            }
        }
        CliOutput::success("Разделов каталога синхронизировано: {$secSynced}");

        // 2. Products
        $prodSynced = 0;
        foreach ($context->cloud->iterateByOffset('crm.product.list', ['select' => ['*', 'PROPERTY_*']]) as $page) {
            foreach ($page['items'] as $p) {
                $cid = (int)($p['ID'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }
                $boxProdId = $context->repo->getBoxIntId('crm_product', $cid);
                if ($boxProdId !== null && !$context->delta) {
                    $prodSynced++;
                    continue;
                }
                if ($context->dryRun) {
                    $prodSynced++;
                    continue;
                }

                $secCid = (int)($p['SECTION_ID'] ?? 0);
                $boxSecId = $secCid > 0 ? ($context->repo->getBoxIntId('crm_product_section', $secCid) ?? 0) : 0;

                $fields = [
                    'CATALOG_ID' => $catalogIblockId,
                    'NAME' => trim((string)($p['NAME'] ?? 'Товар ' . $cid)),
                    'ACTIVE' => ($p['ACTIVE'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'SORT' => (int)($p['SORT'] ?? 500),
                    'PRICE' => (float)($p['PRICE'] ?? 0.0),
                    'CURRENCY_ID' => (string)($p['CURRENCY_ID'] ?? 'RUB'),
                    'DESCRIPTION' => (string)($p['DESCRIPTION'] ?? ''),
                    'DESCRIPTION_TYPE' => (string)($p['DESCRIPTION_TYPE'] ?? 'text'),
                    'XML_ID' => 'CLOUD_PROD_' . $cid,
                ];
                if ($boxSecId > 0) {
                    $fields['SECTION_ID'] = $boxSecId;
                }

                if ($boxProdId !== null) {
                    \CCrmProduct::Update($boxProdId, $fields);
                } else {
                    $newId = (int)\CCrmProduct::Add($fields);
                    if ($newId > 0) {
                        $boxProdId = $newId;
                    }
                }

                if ($boxProdId !== null && $boxProdId > 0) {
                    $context->repo->setMap('crm_product', $cid, $boxProdId);
                    $prodSynced++;
                }
            }
        }

        CliOutput::success("Товаров каталога синхронизировано: {$prodSynced}");
        $context->repo->saveCheckpoint($this->getName(), 'done', $prodSynced, 'completed');
    }
}
