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

use core\business\plugin\PluginPath;
use core\foundation\base\BaseService;

/**
 * 插件基类服务
 *
 * 提供基础路径属性和插件方法执行能力
 * CLI 和在线模式共享同一套逻辑
 */
abstract class PluginBaseService extends BaseService
{
    /**
     * 插件临时目录基础路径
     */
    const RUNTIME_PLUGIN_PATH = 'install/plugin';

    /**
     * 获取插件构建目录
     */
    public static function getPluginBuildPath(): string
    {
        return self::RUNTIME_PLUGIN_PATH . '/build';
    }

    /**
     * 获取插件包输出目录
     */
    public static function getPluginPackagesPath(): string
    {
        return self::RUNTIME_PLUGIN_PATH . '/packages';
    }

    /**
     * 获取插件终端输出目录
     */
    public static function getPluginTerminalPath(): string
    {
        return self::RUNTIME_PLUGIN_PATH . '/terminal';
    }

    /**
     * 插件根目录
     */
    protected string $plugin_path;

    public function __construct()
    {
        $this->plugin_path = base_path('plugin');
    }

    /**
     * 获取前端基础目录
     * 前端代码统一在 frontend 目录下
     *
     * @return string 前端基础目录
     */
    public function getFrontendPath(): string
    {
        return PluginPath::frontendPath();
    }

    /**
     * 获取前端指定项目目录
     *
     * @param string $frontendType 前端类型（admin/web/uni-app）
     * @return string 前端项目目录
     */
    public function getFrontendProjectPath(string $frontendType): string
    {
        return PluginPath::frontendProjectPath($frontendType);
    }

    /**
     * 获取各前端 dev server 的监听暂停标记文件
     *
     * 路径由 template.{端}（模版部署目标）推导，与模版落盘共用同一份配置；
     * 前端改目录时只需改该配置，不需要再维护一份“相对后端目录”的约定。
     * 标记放在前端 node_modules/.cache 下，不会被 watcher 当作业务文件。
     *
     * @return array<string>
     */
    protected function getFrontendWatchPauseFiles(): array
    {
        $configFile = base_path('core/business/config/plugin.php');
        $config     = [];
        if (is_file($configFile)) {
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($configFile, true);
            }
            $config = include $configFile;
        }

        $projectRoot = rtrim(dirname(base_path()), DIRECTORY_SEPARATOR);
        $files       = [];
        foreach ($config['template'] ?? [] as $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }
            $path = str_replace('\\', '/', $value);
            if (!str_ends_with($path, '/src/plugin')) {
                continue;
            }
            $frontendRoot = substr($path, 0, -strlen('/src/plugin'));
            if ($frontendRoot === '' || $frontendRoot === '.') {
                continue;
            }
            if (!str_starts_with($frontendRoot, '/') && !preg_match('/^[A-Za-z]:\//', $frontendRoot)) {
                $frontendRoot = $projectRoot . '/' . ltrim($frontendRoot, '/');
            }
            $files[] = rtrim($frontendRoot, '/') . '/node_modules/.cache/madong/dev-watch-paused';
        }

        // 显式覆盖（某些端模版不在 src/plugin 下时使用）
        foreach ($config['watch_pause_files'] ?? [] as $path) {
            if (is_string($path) && $path !== '') {
                $files[] = $path;
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * 哨兵有效期（秒）：安装过程会持续续租，进程异常退出后最多暂停这么久
     */
    protected const WATCH_PAUSE_TTL = 180;

    /**
     * 剩余租期低于该秒数才续租，避免高频写入
     */
    protected const WATCH_PAUSE_RENEW_THRESHOLD = 60;

    /**
     * 读取哨兵状态，兼容旧版纯数字格式
     */
    protected function readWatchPauseState(string $flag): array
    {
        if (!is_file($flag)) {
            return ['count' => 0, 'expires_at' => 0];
        }
        $raw = trim((string) file_get_contents($flag));
        if ($raw !== '') {
            $data = json_decode($raw, true);
            if (is_array($data) && isset($data['count'])) {
                return [
                    'count'      => max(0, (int) $data['count']),
                    'expires_at' => (int) ($data['expires_at'] ?? 0),
                ];
            }
            if (ctype_digit($raw)) {
                return [
                    'count'      => max(0, (int) $raw),
                    'expires_at' => (int) (filemtime($flag) ?: time()) + self::WATCH_PAUSE_TTL,
                ];
            }
        }
        return ['count' => 0, 'expires_at' => 0];
    }

    /**
     * 原子写入哨兵状态，避免前端读到半截 JSON 误判为陈旧
     */
    protected function writeWatchPauseState(string $flag, int $count): void
    {
        $dir = dirname($flag);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $tmp = $flag . '.tmp.' . getmypid();
        file_put_contents($tmp, json_encode([
            'count'      => $count,
            'expires_at' => time() + self::WATCH_PAUSE_TTL,
        ], JSON_UNESCAPED_UNICODE));
        if (DIRECTORY_SEPARATOR === '\\' && is_file($flag)) {
            @unlink($flag);
        }
        @rename($tmp, $flag);
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }

    /**
     * 暂停前端 dev server 的文件监听（计数标记，支持并发操作）
     */
    protected function pauseFrontendWatch(): void
    {
        foreach ($this->getFrontendWatchPauseFiles() as $flag) {
            $state = $this->readWatchPauseState($flag);
            $count = $state['expires_at'] > time() ? $state['count'] : 0;
            $this->writeWatchPauseState($flag, $count + 1);
        }
    }

    /**
     * 安装/卸载过程中续租哨兵，避免长任务被前端当成陈旧标记
     */
    protected function renewFrontendWatch(): void
    {
        $now = time();
        foreach ($this->getFrontendWatchPauseFiles() as $flag) {
            $state = $this->readWatchPauseState($flag);
            if ($state['count'] <= 0) {
                continue;
            }
            if (($state['expires_at'] - $now) > self::WATCH_PAUSE_RENEW_THRESHOLD) {
                continue;
            }
            $this->writeWatchPauseState($flag, $state['count']);
        }
    }

    /**
     * 恢复前端 dev server 的文件监听（多次 pause 需对应多次 resume）
     */
    protected function resumeFrontendWatch(): void
    {
        foreach ($this->getFrontendWatchPauseFiles() as $flag) {
            $state = $this->readWatchPauseState($flag);
            $count = max(0, $state['count']);
            if ($count <= 1) {
                @unlink($flag);
                continue;
            }
            $this->writeWatchPauseState($flag, $count - 1);
        }
    }

    /**
     * 获取插件配置（兼容 ConfigTrait）
     *
     * @param string $code 插件编码
     * @return array|null
     */
    protected function getPluginConfig(string $code): ?array
    {
        $configFile = $this->plugin_path . DIRECTORY_SEPARATOR . $code . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'info.php';
        if (is_file($configFile)) {
            return include $configFile;
        }
        return null;
    }

    /**
     * 执行插件 Install 类方法
     * 
     * 统一调用插件的 install/uninstall/update 方法
     * CLI 和在线模式都通过此方法调用
     *
     * @param string $code 插件编码
     * @param string $action 方法名 (install/uninstall/update)
     * @param string|null $version 版本（对于 install 是目标版本，对于 update 是新版本）
     * @param string|null $oldVersion 旧版本（仅 update 时使用）
     * @param bool $silent 是否静默执行失败（true: 失败不抛出异常, false: 失败抛出异常）
     * @return bool 是否成功执行
     * @throws \Exception 当 silent=false 且执行失败时抛出异常
     */
    protected function executePluginMethod(string $code, string $action, ?string $version = null, ?string $oldVersion = null, bool $silent = false): bool
    {
        $className = "plugin\\" . $code . "\\Install";
        if (!class_exists($className)) {
            // 插件未提供 Install 类，静默跳过
            return true;
        }

        try {
            $pluginConfig = $this->getPluginConfig($code);
            $version = $pluginConfig['version'] ?? ($version ?? '1.0.0');

            // 实例化插件 Install 类
            $installInstance = new $className();
            
            switch ($action) {
                case 'install':
                    if (method_exists($installInstance, 'install')) {
                        $installInstance->install($version);
                    }
                    break;
                    
                case 'uninstall':
                    if (method_exists($installInstance, 'uninstall')) {
                        $installInstance->uninstall($version);
                    }
                    break;
                    
                case 'update':
                    if (method_exists($installInstance, 'update')) {
                        $installInstance->update($oldVersion ?? '1.0.0', $version);
                    }
                    break;
                    
                default:
                    return false;
            }
            
            return true;
        } catch (\Exception $e) {
            // 插件方法执行失败，记录日志
            $logContext = [
                'plugin'     => $code,
                'action'     => $action,
                'version'    => $version,
                'old_version' => $oldVersion,
                'exception'  => $e->getMessage(),
                'file'       => $e->getFile(),
                'line'       => $e->getLine(),
            ];
            if ($silent) {
                \support\Log::warning('插件方法执行失败', $logContext);
            } else {
                \support\Log::error('插件方法执行失败', $logContext);
            }
            
            // 静默模式不抛出异常，非静默模式抛出异常
            if (!$silent) {
                throw $e;
            }
            return false;
        }
    }

    /**
     * 调用插件 Install 类的方法（兼容 CLI 模式）
     * 
     * 此方法专门用于 CLI 命令直接调用插件方法
     * 与在线模式的区别：CLI 模式不需要 SSE 返回，直接执行
     *
     * @param string $code 插件编码
     * @param string $action 方法名 (install/uninstall/update)
     * @param string|null $version 版本
     * @param string|null $oldVersion 旧版本（仅 update 时使用）
     * @return bool 是否成功
     * @throws \Exception
     */
    public function callPluginInstallMethod(string $code, string $action, ?string $version = null, ?string $oldVersion = null): bool
    {
        return $this->executePluginMethod($code, $action, $version, $oldVersion, false);
    }
}
