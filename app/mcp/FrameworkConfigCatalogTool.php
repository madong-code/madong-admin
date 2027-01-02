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
use core\communication\mcp\tool\system\ConfigReadTool;

/**
 * framework_config_catalog：配置键名清单与受限子键读取（只读，L2 app 桥接）
 *
 * 默认仅返回配置文件与顶层键名，不返回任何值；按需读取时委托 ConfigReadTool 脱敏，
 * 并额外拒绝凭据子树。
 */
final class FrameworkConfigCatalogTool
{
    /** 显式拒绝读取的凭据/运行时子树前缀 */
    private const DENY_PREFIXES = [
        'mcp.auth',
        'database.connections',
        'plugin.ai.ai.realtime',
        'core.security.jwt',
    ];

    public function __construct(
        private readonly ?McpUser $user = null,
    ) {
    }

    #[McpTool(
        name: 'framework_config_catalog',
        title: 'Framework Config Catalog',
        description: '只读查询 madong 配置体系：application config/*.php 与 core 分组配置的键名、core 模块 enable 状态；可选 read_key 按点号子键读取配置值（自动脱敏，禁止读取凭据子树与顶层全量）。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'section' => [
                    'type' => 'string',
                    'enum' => ['all', 'app', 'core'],
                    'default' => 'all',
                    'description' => '配置范围：all=全部，app=application，core=内核分组',
                ],
                'keyword' => [
                    'type' => 'string',
                    'description' => '按配置前缀/键名过滤（不区分大小写，空=全部）',
                ],
                'read_key' => [
                    'type' => 'string',
                    'description' => '可选：读取指定点号子键的值（如 app.debug / core.io.snowflake.node_id），敏感字段脱敏',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 200,
                    'maximum' => 500,
                    'description' => '返回配置文件条目上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function configCatalog(
        string $section = 'all',
        string $keyword = '',
        string $read_key = '',
        int $limit = 200,
    ): array {
        $limit   = min(500, max(1, $limit));
        $section = in_array($section, ['all', 'app', 'core'], true) ? $section : 'all';
        $keyword = trim($keyword);

        $items = [];
        if ($section !== 'core') {
            foreach (glob(base_path('config') . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                $prefix = pathinfo($file, PATHINFO_FILENAME);
                $keys   = $this->topLevelKeys($file);
                if ($keyword !== ''
                    && stripos($prefix, $keyword) === false
                    && stripos((string) json_encode($keys), $keyword) === false) {
                    continue;
                }
                $items[] = [
                    'type'   => 'app',
                    'prefix' => $prefix,
                    'keys'   => $keys,
                ];
            }
        }

        if ($section !== 'app') {
            $coreDir = base_path('core');
            if (is_dir($coreDir)) {
                foreach (scandir($coreDir) ?: [] as $group) {
                    if ($group === '.' || $group === '..' || str_starts_with($group, '.')) {
                        continue;
                    }
                    $configDir = $coreDir . DIRECTORY_SEPARATOR . $group . DIRECTORY_SEPARATOR . 'config';
                    if (!is_dir($configDir)) {
                        continue;
                    }
                    $appFile = $configDir . DIRECTORY_SEPARATOR . 'app.php';
                    $enabled = false;
                    if (is_file($appFile)) {
                        try {
                            $appConfig = include $appFile;
                            $enabled   = !empty($appConfig['enable']);
                        } catch (\Throwable) {
                            $enabled = false;
                        }
                    }
                    foreach (glob($configDir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                        $name   = pathinfo($file, PATHINFO_FILENAME);
                        $prefix = 'core.' . $group . '.' . $name;
                        $keys   = $this->topLevelKeys($file);
                        if ($keyword !== ''
                            && stripos($prefix, $keyword) === false
                            && stripos((string) json_encode($keys), $keyword) === false) {
                            continue;
                        }
                        $items[] = [
                            'type'    => 'core',
                            'group'   => $group,
                            'enabled' => $enabled,
                            'prefix'  => $prefix,
                            'keys'    => $keys,
                        ];
                    }
                }
            }
        }

        $read = null;
        $key  = trim($read_key);
        if ($key !== '') {
            $read = $this->readSubKey($key);
        }

        $total = count($items);
        return [
            'total'   => $total,
            'configs' => array_slice($items, 0, $limit),
            'read'    => $read,
        ];
    }

    private function readSubKey(string $key): array
    {
        if (!str_contains($key, '.')) {
            return ['found' => false, 'message' => 'read_key 必须包含点号（如 app.debug），不允许读取顶层全量配置'];
        }
        $lower = strtolower($key);
        foreach (self::DENY_PREFIXES as $deny) {
            if ($lower === $deny || str_starts_with($lower, $deny . '.')) {
                return ['found' => false, 'message' => '该配置子树包含凭据或运行时敏感信息，禁止读取'];
            }
        }
        return (new ConfigReadTool($this->user))->read($key);
    }

    private function topLevelKeys(string $file): array
    {
        try {
            $data = include $file;
            return is_array($data) ? array_values(array_map('strval', array_keys($data))) : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
