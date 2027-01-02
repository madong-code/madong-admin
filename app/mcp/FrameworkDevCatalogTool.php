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
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Finder\Finder;

/**
 * framework_command_catalog / framework_skill_catalog：CLI 命令与 AI 开发规范只读查询（L2 app 桥接）
 *
 * 仅扫描与读取文件，不执行任何命令；技能文档读取限定在白名单目录内。
 */
final class FrameworkDevCatalogTool
{
    public function __construct(
        private readonly ?McpUser $user = null,
    ) {
    }

    #[McpTool(
        name: 'framework_command_catalog',
        title: 'Framework Command Catalog',
        description: '只读列出 madong 后端可用的 CLI 命令（#[AsCommand] 名称/别名/描述/类名），支持关键词过滤；仅展示清单，不执行命令。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按命令名/描述/类名过滤（不区分大小写，空=全部）',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 100,
                    'maximum' => 300,
                    'description' => '返回命令条数上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function commandCatalog(string $keyword = '', int $limit = 100): array
    {
        $limit   = min(300, max(1, $limit));
        $keyword = trim($keyword);
        $dirs    = [base_path('app/command')];
        foreach (glob(base_path('plugin/*/app/command')) ?: [] as $pluginDir) {
            if (is_dir($pluginDir)) {
                $dirs[] = $pluginDir;
            }
        }
        $dirs = array_values(array_filter($dirs, static fn (string $dir): bool => is_dir($dir)));
        if ($dirs === []) {
            return ['total' => 0, 'commands' => []];
        }

        $commands = [];
        $finder   = (new Finder())->files()->name('*.php')->in($dirs)->sortByName();
        foreach ($finder as $file) {
            $class = $this->classFor($file->getPathname());
            if ($class === null || !is_a($class, Command::class, true)) {
                continue;
            }
            $ref     = new \ReflectionClass($class);
            $attr    = $ref->getAttributes(AsCommand::class);
            $name    = '';
            $desc    = '';
            $aliases = [];
            if ($attr !== []) {
                /** @var AsCommand $instance */
                $instance = $attr[0]->newInstance();
                $parts    = array_values(array_filter(explode('|', $instance->name), static fn (string $v): bool => $v !== ''));
                $name     = $parts[0] ?? '';
                $aliases  = array_values(array_unique(array_filter(
                    array_slice($parts, 1),
                    static fn (string $alias): bool => $alias !== $name,
                )));
                $desc     = (string) ($instance->description ?? '');
            } elseif ($ref->hasProperty('defaultName')) {
                $name = (string) ($ref->getStaticPropertyValue('defaultName') ?: '');
                if ($ref->hasProperty('defaultDescription')) {
                    $desc = (string) ($ref->getStaticPropertyValue('defaultDescription') ?: '');
                }
            }
            if ($name === '') {
                continue;
            }
            $row = [
                'name'        => $name,
                'aliases'     => $aliases,
                'description' => $desc,
                'class'       => $class,
            ];
            if ($keyword !== '' && stripos((string) json_encode($row, JSON_UNESCAPED_UNICODE), $keyword) === false) {
                continue;
            }
            $commands[$name] = $row;
        }

        $list = array_values($commands);
        return ['total' => count($list), 'commands' => array_slice($list, 0, $limit)];
    }

    #[McpTool(
        name: 'framework_skill_catalog',
        title: 'Framework Skill Catalog',
        description: '只读查询项目 AI 开发规范清单（.codebuddy/skills/*/SKILL.md 的 name/description/globs）；传入 name 可读取对应规范全文，用于遵循后端/前端/跨端约定。',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'keyword' => [
                    'type' => 'string',
                    'description' => '按规范名/描述过滤（不区分大小写，空=全部）',
                ],
                'name' => [
                    'type' => 'string',
                    'description' => '可选：指定规范目录名或 frontmatter name，读取该 SKILL.md 全文（截断至输出上限）',
                ],
                'limit' => [
                    'type' => 'integer',
                    'default' => 100,
                    'maximum' => 200,
                    'description' => '返回规范条目上限',
                ],
            ],
        ],
        permission: false,
    )]
    public function skillCatalog(string $keyword = '', string $name = '', int $limit = 100): array
    {
        $limit   = min(200, max(1, $limit));
        $keyword = trim($keyword);
        $name    = trim($name);
        $base    = project_path();

        $primary = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . '.codebuddy' . DIRECTORY_SEPARATOR . 'skills';
        $fallback = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'skills';
        $dirs    = is_dir($primary) ? [$primary] : (is_dir($fallback) ? [$fallback] : []);
        if ($dirs === []) {
            return ['total' => 0, 'skills' => [], 'content' => null];
        }

        $skills     = [];
        $fileByName = [];
        $finder     = (new Finder())->files()->name('SKILL.md')->in($dirs)->sortByName();
        foreach ($finder as $file) {
            $parent = basename(dirname($file->getPathname()));
            $raw    = (string) file_get_contents($file->getPathname());
            $meta   = $this->frontmatter($raw);
            $skill  = [
                'name'        => $meta['name'] !== '' ? $meta['name'] : $parent,
                'dir'         => $parent,
                'description' => $meta['description'],
                'globs'       => $meta['globs'],
                'path'        => str_replace('\\', '/', $file->getPathname()),
            ];
            $fileByName[$skill['name']] = $file->getPathname();
            $fileByName[$parent]        = $file->getPathname();

            $haystack = $skill['name'] . ' ' . $skill['description'] . ' ' . $skill['dir'];
            if ($keyword !== '' && stripos($haystack, $keyword) === false) {
                continue;
            }
            $skills[$skill['name']] = $skill;
        }

        $content = null;
        if ($name !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $name) === 1 && isset($fileByName[$name])) {
            $max = (int) config('plugin.ai.ai.limits.tool_output_max_chars', 8000);
            $max = $max > 0 ? $max : 8000;
            $raw = (string) file_get_contents($fileByName[$name]);
            $content = mb_substr($raw, 0, $max);
        }

        $list = array_values($skills);
        return ['total' => count($list), 'skills' => array_slice($list, 0, $limit), 'content' => $content];
    }

    private function classFor(string $file): ?string
    {
        $base     = str_replace('\\', '/', base_path());
        $relative = str_replace('\\', '/', $file);
        if (str_starts_with($relative, $base . '/')) {
            $relative = substr($relative, strlen($base) + 1);
        }
        $class = str_replace('/', '\\', preg_replace('/\.php$/', '', $relative) ?? '');
        return $class !== '' && class_exists($class) ? $class : null;
    }

    private function frontmatter(string $raw): array
    {
        $result = ['name' => '', 'description' => '', 'globs' => []];
        if (!preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $raw, $m)) {
            return $result;
        }
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^(name|description)\s*:\s*(.+)$/', trim($line), $kv)) {
                $result[$kv[1]] = trim($kv[2], " \t\"'");
            } elseif (preg_match('/^-\s+(.+)$/', trim($line), $g)) {
                $result['globs'][] = trim($g[1], " \t\"'");
            }
        }
        return $result;
    }
}
