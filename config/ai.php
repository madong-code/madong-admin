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

/**
 * AI 助手应用级配置
 *
 * webman 启动时自动加载为 config('ai.*')；由 plugin/ai 的 AiMcpToolBridge 读取，
 * 用于向 AI 暴露 app/mcp 下的只读框架基础能力工具，无需在插件配置中声明。
 */
return [
    'mcp' => [
        // 白名单：#[McpTool] 的精确工具名（不含 mcp: 前缀），需避开 plugin/ai 的 mcp.deny
        'allow' => [
            'framework_core_catalog',
            'framework_config_catalog',
            'framework_route_catalog',
            'framework_permission_catalog',
            'framework_mcp_tool_catalog',
            'framework_enum_catalog',
            'framework_dict_catalog',
            'framework_command_catalog',
            'framework_skill_catalog',
        ],
    ],
];
