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

use app\service\core\enum\EnumService;
use core\communication\mcp\attribute\McpTool;
use core\communication\mcp\security\McpUser;
use core\communication\mcp\tool\catalog\DictCatalogTool;
use support\Container;

/**
 * framework_enum_catalog / framework_dict_catalog：枚举与业务字典只读查询（L2 app 桥接）
 */
final class FrameworkEnumCatalogTool
{
    public function __construct(
        private readonly ?McpUser $user = null,
    ) {
    }

    #[McpTool(
        name: 'framework_enum_catalog',
        title: 'Framework Enum Catalog',
        description: '只读查询框架与插件的 PHP 原生枚举清单（类/分类/用例值与标签），支持按分类和关键词过滤，用于生成代码时选取正确枚举值。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按枚举类名/编码/用例标签过滤（不区分大小写，空=全部）',
                ],
                'category' => [
                    'type' => 'string',
                    'description' => '按枚举目录分类精确过滤（如 common / system，空=全部）',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 50,
                    'maximum' => 200,
                    'description' => '返回枚举类数量上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function enumCatalog(string $keyword = '', string $category = '', int $limit = 50): array
    {
        $limit    = min(200, max(1, $limit));
        $keyword  = trim($keyword);
        $category = trim($category);

        try {
            /** @var EnumService $service */
            $service = Container::make(EnumService::class);
            $all     = $service->getEnumsList('', $category);
        } catch (\Throwable $e) {
            return ['total' => 0, 'enums' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        $items = [];
        foreach ($all as $enum) {
            $options = (array) ($enum['options'] ?? []);
            if ($keyword !== '') {
                $haystack = (string) ($enum['name'] ?? '') . ' ' . (string) ($enum['code'] ?? '')
                    . ' ' . (string) ($enum['category'] ?? '') . ' ' . (string) ($enum['category_label'] ?? '');
                foreach ($options as $option) {
                    $haystack .= ' ' . (string) ($option['label'] ?? '') . ' ' . (string) ($option['value'] ?? '');
                }
                if (stripos($haystack, $keyword) === false) {
                    continue;
                }
            }
            $items[] = [
                'code'           => (string) ($enum['code'] ?? ''),
                'name'           => (string) ($enum['name'] ?? ''),
                'namespace'      => (string) ($enum['namespace'] ?? ''),
                'category'       => (string) ($enum['category'] ?? ''),
                'category_label' => (string) ($enum['category_label'] ?? ''),
                'count'          => (int) ($enum['count'] ?? count($options)),
                'options'        => array_slice($options, 0, 50),
            ];
        }

        $total = count($items);
        return ['total' => $total, 'enums' => array_slice($items, 0, $limit)];
    }

    #[McpTool(
        name: 'framework_dict_catalog',
        title: 'Framework Dict Catalog',
        description: '只读查询 madong 业务字典（sys_dict 及 sys_dict_item），用于理解状态码与枚举值的业务含义。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按字典编码/名称/描述过滤（空=全部）',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 100,
                    'maximum' => 500,
                    'description' => '返回字典组数上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function dictCatalog(string $keyword = '', int $limit = 100): array
    {
        return (new DictCatalogTool($this->user))->dictCatalog($keyword, $limit);
    }
}
