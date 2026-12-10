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

namespace app\service\core\plugin;

use app\event\plugin\PluginUninstalled;
use app\event\plugin\PluginUninstalling;
use core\business\plugin\traits\ProgressStreamTrait;
use core\foundation\tool\Sse;
use core\io\uuid\UUIDGenerator;
use support\Container;

/**
 * 插件卸载服务（统一入口）
 * CLI 和在线卸载都统一调用此服务
 * CLI 模式通过迭代器获取 SSE 事件并解析
 * 在线模式直接返回 Generator 给前端处理
 */
class PluginUninstallService extends PluginBaseService
{
    use ProgressStreamTrait;
    /**
     * 卸载插件（统一入口）
     * 卸载流程统一使用插件自带的 Install.php
     * PluginUninstallService 只负责流程控制，实际卸载逻辑完全由插件 Install.php 处理
     *
     * @param string $code 插件编码
     *
     * @return \Generator CLI 模式返回数组，在线模式返回 Generator
     * @throws \Exception
     */
    public function uninstall(string $code): \Generator
    {
        $sessionUuid = UUIDGenerator::generate();
        $request     = request();
        if ($request) {
            $sessionUuid = $request->input('uuid', $sessionUuid);
        }

        // 检查插件实体是否存在
        $pluginDir        = $this->plugin_path . DIRECTORY_SEPARATOR . $code;
        $pluginConfigFile = $pluginDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'info.php';

        if (!is_dir($pluginDir) || !is_file($pluginConfigFile)) {
            yield Sse::error('插件不存在，无法卸载', [], $sessionUuid);
            return;
        }

        // 检查插件是否允许卸载
        $pluginConfig = $this->getPluginConfig($code);
        if (isset($pluginConfig['uninstall']['undeletable']) && $pluginConfig['uninstall']['undeletable'] === true) {
            yield Sse::error('该插件为系统内置插件，不允许卸载', [], $sessionUuid);
            return;
        }

        // 检查插件是否提供 Install.php
        $className = "plugin\\{$code}\\Install";
        if (!class_exists($className)) {
            yield Sse::error("插件未提供 Install.php，无法进行卸载", [], $sessionUuid);
            return;
        }

        // 提前验证父类可加载，避免后续 fatal error 导致进程崩溃
        try {
            $reflection = new \ReflectionClass($className);
            $parentClass = $reflection->getParentClass();
            if ($parentClass) {
                $parentName = $parentClass->getName();
                if (!class_exists($parentName)) {
                    yield Sse::error("插件 Install.php 的父类 {$parentName} 不存在，请检查 use 导入路径", [], $sessionUuid);
                    return;
                }
            }
        } catch (\ReflectionException $e) {
            yield Sse::error('插件 Install.php 类反射检查失败：' . $e->getMessage(), [], $sessionUuid);
            return;
        }

        $this->pauseFrontendWatch();
        try {
            $version = $pluginConfig['version'] ?? '1.0.0';

            // 发送卸载开始事件
            yield Sse::progress('开始卸载插件', 10, ['plugin' => $code], $sessionUuid);

            // 派发卸载前事件
            (new PluginUninstalling($code, $version))->dispatch();

            // 统一调用插件的 Install::uninstall() 方法（这是唯一的卸载入口）
            yield Sse::progress('执行插件卸载逻辑', 30, [], $sessionUuid);

            // 实例化并执行插件 Install 类（传入进度回调以支持在线模式反馈）
            $installInstance = new $className();

            $installInstance->setContext('default');

            // 创建进度记录临时文件
            $outputFile = $this->createProgressFile('uninstall', $sessionUuid);
            $progressCallback = $this->createProgressCallback($outputFile);

            // 设置进度回调和在线模式
            $installInstance->setProgressCallback($progressCallback);
            $installInstance->setOnlineMode(true);

            // 开启输出缓冲，捕获 Install::uninstall() 内部的 echo 输出
            $this->captureOutputWithProgress(function() use ($installInstance, $version) {
                $installInstance->uninstall($version);
            }, $outputFile);

            // 读取文件内容并 yield 所有日志
            yield from $this->yieldProgressLines($outputFile, 30, [], $sessionUuid);

            // 清理临时文件
            $this->cleanupProgressFile($outputFile);

            yield Sse::progress('插件卸载方法执行成功', 80, [], $sessionUuid);

            // 删除 installed.php
            yield Sse::progress('删除安装配置', 90, [], $sessionUuid);
            $installedConfigPath = $this->plugin_path . DIRECTORY_SEPARATOR . $code . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'installed.php';
            if (is_file($installedConfigPath)) {
                @unlink($installedConfigPath);
            }

            // 清理插件注册的 sys_crontab 定时任务（避免卸载后遗留条目导致调度器反复 QueryException）
            yield Sse::progress('清理插件定时任务', 92, [], $sessionUuid);
            $this->purgePluginCrontab($code);

            // 清理插件注册的 sys_redis_queue consumer 配置
            $this->purgePluginQueueConsumer($code);

            // 派发卸载后事件
            (new PluginUninstalled($code, $version))->dispatch();

            // 发送卸载完成事件
            yield Sse::completed('插件卸载成功', ['plugin' => $code], $sessionUuid);

        } catch (\Throwable $e) {
            // 发送卸载失败事件
            yield Sse::error('卸载失败（已回滚依赖声明与模板改动）：' . $e->getMessage(), [
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ], $sessionUuid);
        } finally {
            $this->resumeFrontendWatch();
        }
    }

    /**
     * 删除插件（仅删除插件包）
     * 删除条件：
     * 1. 插件必须为已卸载状态（installed.php 不存在）
     * 2. 非官方插件（undeletable != true）
     *
     * @param string $code 插件编码
     *
     * @return void 删除成功返回 true
     * @throws \Exception
     */
    public function delete(string $code): void
    {
        // 1. 检查插件实体是否存在
        $pluginDir        = $this->plugin_path . DIRECTORY_SEPARATOR . $code;
        $pluginConfigFile = $pluginDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'info.php';

        if (!is_dir($pluginDir) || !is_file($pluginConfigFile)) {
            throw new \Exception('插件不存在，无法删除');
        }

        // 2. 检查插件配置
        $pluginConfig = $this->getPluginConfig($code);

        // 3. 检查是否为系统内置插件（不允许删除）
        if (isset($pluginConfig['uninstall']['undeletable']) && $pluginConfig['uninstall']['undeletable'] === true) {
            throw new \Exception('系统内置插件不允许删除');
        }

        // 4. 检查插件安装状态（installed.php 不存在）
        $installedConfigPath = $pluginDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'installed.php';
        $isInstalled         = is_file($installedConfigPath);

        if ($isInstalled) {
            throw new \Exception('插件已安装，请先卸载后再删除');
        }

        // 5. 检查插件是否提供 Install.php
        $className = "plugin\\{$code}\\Install";
        if (!class_exists($className)) {
            throw new \Exception("插件未提供 Install.php，无法进行删除");
        }

        $this->pauseFrontendWatch();
        try {
            $version = $pluginConfig['version'] ?? '1.0.0';

            // 实例化并执行插件 Install 类
            $installInstance = new $className();

            // 设置为 CLI 模式（不使用回调）
            $installInstance->setOnlineMode(false);

            // 执行删除
            $installInstance->delete($version);

            // 删除后，需要清理数据库中的插件记录
            $this->deletePluginRecord($code);
        } catch (\Throwable $e) {
            throw new \Exception('删除失败：' . $e->getMessage());
        } finally {
            $this->resumeFrontendWatch();
        }
    }

    /**
     * 删除插件数据库记录
     */
    protected function deletePluginRecord(string $code): void
    {
        try {
            /** @var PluginService $service */
            $service = Container::make(PluginService::class);
            $model   = $service->dao->query()->where('key', $code)->first();
            if ($model) {
                $model->delete();
            }
        } catch (\Throwable $e) {
            \support\Log::error('插件卸载删除记录失败: ' . $e->getMessage(), [
                'plugin'    => $code,
                'exception' => $e,
            ]);
        }
    }

    /**
     * 卸载时清理 sys_crontab 里 source='plugin:{code}' 的所有条目（软删）。
     *
     * 为什么必须做这步：
     *   sys_crontab 调度器每轮会扫描 enabled=1 的条目反射调 target 类。
     *   如果插件卸载但 crontab 条目遗留，每到触发时间都会 new $className() →
     *   查不存在的插件表 → QueryException 被外层 catch 吞掉 → 下一轮继续炸。
     *
     * 软删优先（deleted_at 置位）保留审计链；硬删作为兜底（表无 deleted_at 字段时）。
     */
    protected function purgePluginCrontab(string $code): void
    {
        $source = 'plugin:' . $code;
        try {
            $schema = \support\Db::connection()->getSchemaBuilder();
            if (!$schema->hasTable('sys_crontab')) {
                return;
            }
            $count = \support\Db::connection()->table('sys_crontab')
                ->where('source', $source)
                ->count();
            if ($count === 0) {
                return;
            }
            if ($schema->hasColumn('sys_crontab', 'deleted_at')) {
                \support\Db::connection()->table('sys_crontab')
                    ->where('source', $source)
                    ->update([
                        'enabled'    => 0,
                        'deleted_at' => time(),
                        'updated_at' => time(),
                    ]);
            } else {
                \support\Db::connection()->table('sys_crontab')
                    ->where('source', $source)
                    ->delete();
            }
            \support\Log::info("plugin [{$code}] purged {$count} sys_crontab rows");
        } catch (\Throwable $e) {
            \support\Log::warning("plugin [{$code}] crontab purge failed: " . $e->getMessage());
        }
    }

    /**
     * 卸载时清理 sys_redis_queue 中插件注册的 consumer 配置（enabled=0 兜底）。
     */
    protected function purgePluginQueueConsumer(string $code): void
    {
        try {
            $schema = \support\Db::connection()->getSchemaBuilder();
            foreach (['sys_redis_queue', 'sys_queue_consumer'] as $table) {
                if (!$schema->hasTable($table) || !$schema->hasColumn($table, 'source')) {
                    continue;
                }
                \support\Db::connection()->table($table)
                    ->where('source', 'plugin:' . $code)
                    ->update(['enabled' => 0, 'updated_at' => time()]);
            }
        } catch (\Throwable $e) {
            \support\Log::warning("plugin [{$code}] queue consumer purge failed: " . $e->getMessage());
        }
    }
}

