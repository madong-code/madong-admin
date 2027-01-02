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

use app\service\core\metadata\MetadataCollectorService;
use core\communication\mcp\attribute\McpTool;
use core\communication\mcp\security\McpUser;
use core\communication\mcp\tool\catalog\MenuCatalogTool;
use core\communication\mcp\tool\catalog\ToolCatalogTool;
use core\communication\mcp\tool\dev\RouteListTool;

/**
 * framework_route_catalog 等：路由、权限码与 MCP 工具自省（只读，L2 app 桥接）
 *
 * 委托 core 层已有只读实现，避免在 app 层重复维护扫描逻辑。
 */
final class FrameworkRouteCatalogTool
{
    public function __construct(
        private readonly ?McpUser $user = null,
    ) {
    }

    #[McpTool(
        name: 'framework_route_catalog',
        title: 'Framework Route Catalog',
        description: '只读查询 madong 后端已注册 HTTP 路由（方法/路径/回调/中间件），支持按方法与关键词过滤，用于确认接口端点。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按路径/回调过滤（不区分大小写，空=全部）',
                ],
                'method' => [
                    'type' => 'string',
                    'enum' => ['', 'GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'],
                    'default' => '',
                    'description' => '按 HTTP 方法过滤，空=全部',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 200,
                    'maximum' => 1000,
                    'description' => '返回条数上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function routeCatalog(string $keyword = '', string $method = '', int $limit = 200): array
    {
        return (new RouteListTool($this->user))->routeList($keyword, $method, $limit);
    }

    #[McpTool(
        name: 'framework_permission_catalog',
        title: 'Framework Permission Catalog',
        description: '只读查询框架权限码：source=menu 读取 sys_menu 菜单/按钮权限码，source=controller 反射控制器 #[Permission] 注解清单，用于选取真实权限码。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按权限码/标题/控制器过滤（不区分大小写，空=全部）',
                ],
                'type' => [
                    'type' => 'integer',
                    'enum' => [0, 1, 2, 3],
                    'default' => 0,
                    'description' => 'source=menu 时的菜单类型：0=全部，1=目录，2=菜单，3=按钮权限码',
                ],
                'source' => [
                    'type' => 'string',
                    'enum' => ['menu', 'controller'],
                    'default' => 'menu',
                    'description' => '数据来源：menu=数据库菜单表，controller=控制器注解反射',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 200,
                    'maximum' => 1000,
                    'description' => '返回条数上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function permissionCatalog(string $keyword = '', int $type = 0, string $source = 'menu', int $limit = 200): array
    {
        $limit = min(1000, max(1, $limit));
        if ($source !== 'controller') {
            return (new MenuCatalogTool($this->user))->menuCatalog($keyword, $type, $limit);
        }

        try {
            $collected = (new MetadataCollectorService())->collect();
        } catch (\Throwable $e) {
            return ['total' => 0, 'permissions' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $keyword = trim($keyword);
        $seen    = [];
        $items   = [];
        foreach ($collected as $row) {
            $code = (string) ($row['code'] ?? '');
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $haystack = $code . ' ' . (string) ($row['description'] ?? '') . ' ' . (string) ($row['controller'] ?? '');
            if ($keyword !== '' && stripos($haystack, $keyword) === false) {
                continue;
            }
            $seen[$code] = true;
            $items[] = [
                'code'        => $code,
                'description' => (string) ($row['description'] ?? ''),
                'controller'  => (string) ($row['controller'] ?? ''),
                'method'      => (string) ($row['method'] ?? ''),
                'route'       => (string) ($row['route'] ?? ''),
                'httpMethod'  => (string) ($row['httpMethod'] ?? ''),
                'module'      => (string) ($row['module'] ?? ''),
            ];
        }
        $total = count($items);
        return ['total' => $total, 'permissions' => array_slice($items, 0, $limit)];
    }

    #[McpTool(
        name: 'framework_mcp_tool_catalog',
        title: 'Framework MCP Tool Catalog',
        description: '只读查询当前 madong MCP Server 已注册的全部工具（名称/描述/权限要求/来源目录），便于 AI 了解可用工具清单。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按工具名/标题/描述过滤（不区分大小写，空=全部）',
                ],
            ],
        ],
        permission: false,
    )]
    public function mcpToolCatalog(string $keyword = ''): array
    {
        return (new ToolCatalogTool($this->user))->toolCatalog($keyword);
    }
}
