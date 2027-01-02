<?php
declare(strict_types=1);

/**
 *+------------------
 * madong
 *+------------------
 * Copyright (c) https://gitee.com/motion-code  All rights reserved.
 *+------------------
 * Author: Mr. April (405784684@qq.com)
 *+------------------
 * Official Website: http://www.madong.tech
 */

namespace app\mcp;

use core\communication\mcp\attribute\McpTool;
use core\communication\mcp\security\McpUser;

/**
 * framework_core_catalog：框架内核能力清单（只读，L2 app 桥接）
 *
 * 扫描 core/ 六大分组的 enable 状态、配置模块与常用入口，供 AI 理解框架基础能力。
 */
final class FrameworkCoreCatalogTool
{
    /** 分组下建议对外暴露的基础子目录 */
    private const ENTRY_DIRS = ['base', 'tool', 'interface', 'exception', 'trait', 'enum'];

    public function __construct(
        private readonly ?McpUser $user = null,
    ) {
    }

    #[McpTool(
        name: 'framework_core_catalog',
        title: 'Framework Core Catalog',
        description: '只读查询 madong 框架内核（core/）基础能力：六大分组、模块、配置命名空间前缀、enable 状态与常用基类/工具入口。可按分组与关键词过滤，用于 AI 了解框架结构与正确复用入口。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'group' => [
                    'type' => 'string',
                    'description' => '按分组名精确过滤（foundation/infrastructure/security/communication/io/business，空=全部）',
                ],
                'keyword' => [
                    'type' => 'string',
                    'description' => '按分组/模块/入口名过滤（不区分大小写，空=全部）',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 100,
                    'maximum' => 200,
                    'description' => '返回分组条数上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function coreCatalog(string $group = '', string $keyword = '', int $limit = 100): array
    {
        $limit   = min(200, max(1, $limit));
        $group   = strtolower(trim($group));
        $keyword = trim($keyword);
        $coreDir = base_path('core');

        if (!is_dir($coreDir)) {
            return ['total' => 0, 'groups' => [], 'entry_points' => []];
        }

        $groups = [];
        foreach (scandir($coreDir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || !is_dir($coreDir . DIRECTORY_SEPARATOR . $name)) {
                continue;
            }
            if ($group !== '' && strtolower($name) !== $group) {
                continue;
            }
            if (str_starts_with($name, '.')) {
                continue;
            }

            $dir      = $coreDir . DIRECTORY_SEPARATOR . $name;
            $appFile  = $dir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php';
            $enabled  = false;
            if (is_file($appFile)) {
                try {
                    $appConfig = include $appFile;
                    $enabled   = !empty($appConfig['enable']);
                } catch (\Throwable) {
                    $enabled = false;
                }
            }

            $modules = [];
            foreach (scandir($dir) ?: [] as $sub) {
                if ($sub === '.' || $sub === '..' || $sub === 'config' || str_starts_with($sub, '.')) {
                    continue;
                }
                if (is_dir($dir . DIRECTORY_SEPARATOR . $sub)) {
                    $modules[] = $sub;
                }
            }
            sort($modules);

            $configFiles = [];
            $configDir   = $dir . DIRECTORY_SEPARATOR . 'config';
            if (is_dir($configDir)) {
                foreach (scandir($configDir) ?: [] as $file) {
                    if (str_ends_with($file, '.php') && $file !== 'app.php') {
                        $configFiles[] = 'core.' . $name . '.' . substr($file, 0, -4);
                    }
                }
                sort($configFiles);
            }

            $entries = [];
            foreach (self::ENTRY_DIRS as $entryDir) {
                $entryPath = $dir . DIRECTORY_SEPARATOR . $entryDir;
                if (!is_dir($entryPath)) {
                    continue;
                }
                foreach (glob($entryPath . DIRECTORY_SEPARATOR . '*.php') ?: [] as $phpFile) {
                    $entries[] = 'core\\' . $name . '\\' . $entryDir . '\\' . pathinfo($phpFile, PATHINFO_FILENAME);
                }
            }
            sort($entries);

            $item = [
                'group'           => $name,
                'enabled'         => $enabled,
                'config_prefix'   => 'core.' . $name,
                'modules'         => $modules,
                'config_keys'     => $configFiles,
                'entry_classes'   => $entries,
            ];

            if ($keyword !== '' && stripos((string) json_encode($item, JSON_UNESCAPED_UNICODE), $keyword) === false) {
                continue;
            }
            $groups[] = $item;
        }

        $total = count($groups);
        return [
            'total'        => $total,
            'groups'       => array_slice($groups, 0, $limit),
            'entry_points' => [
                'core/functions.php',
                'app/functions.php',
                'core\\foundation\\base\\BaseController',
                'core\\foundation\\base\\BaseService',
                'core\\foundation\\base\\BaseDao',
                'core\\foundation\\base\\BaseModel',
                'core\\foundation\\base\\BaseValidate',
                'core\\foundation\\tool\\Json',
                'core\\security\\jwt\\JwtToken',
                'core\\io\\upload\\UploadFile',
                'core\\io\\uuid\\UUIDGenerator',
            ],
        ];
    }
}
