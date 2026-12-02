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

namespace core\communication\notify;

use app\adminapi\event\content\MessagePushEvent;
use app\enum\system\MessagePriority;
use app\model\content\message\Definition;
use app\model\content\message\Template;
use core\communication\notify\enum\PushClientType;
use core\communication\template\MessageTemplateFacade;
use core\infrastructure\logger\Logger;
use madong\helper\Arr;

class MessagePusher
{
    /** @var array<string, Definition|null> */
    private array $definitionCache = [];

    /** @var array<string, string|null> */
    private array $templateCache = [];

    private const DEFAULT_MODULE = 'admin';
    private const DEFAULT_EVENT = 'message';

    public function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * 发送消息通知（标题/正文由调用方直接提供）
     */
    public function send(
        string|array $userIds,
        string       $definitionKey,
        string       $title,
        string       $content,
        ?string      $relatedId = null,
        ?string      $actionUrl = null,
        array        $options = []
    ): array {
        $definition = $this->resolveDefinition($definitionKey);
        if ($definition === null) {
            return ['push_count' => 0, 'messages' => [], 'delivered' => false];
        }
        return $this->dispatch($userIds, $definitionKey, $definition, $title, $content, $relatedId, $actionUrl, $options);
    }

    /**
     * 基于内联字符串渲染发送消息（保留旧入口）
     */
    public function sendWithContent(
        string|array $userIds,
        string       $definitionKey,
        string       $title,
        string       $content,
        array        $contentVars,
        ?string      $relatedId = null,
        ?string      $actionUrl = null,
        array        $options = []
    ): array {
        $title   = !empty($contentVars) ? strtr($title, $contentVars) : $title;
        $content = !empty($contentVars) ? strtr($content, $contentVars) : $content;

        return $this->send($userIds, $definitionKey, $title, $content, $relatedId, $actionUrl, $options);
    }

    /**
     * 基于统一模板机制发送消息
     *
     * options 支持：template/source/subject/definition_key/scene/tenant_id，
     * 以及 send() 的 priority/sender_id/force/module/event/extra_data 等原有字段。
     * 显式模板（含 inline）在未找到消息定义时仍可投递，订阅过滤跳过。
     */
    public function sendWithTemplate(
        string|array $userIds,
        string       $definitionKey,
        array        $templateVars,
        ?string      $relatedId = null,
        ?string      $actionUrl = null,
        array        $options = []
    ): array {
        $explicit = array_key_exists('template', $options)
            || array_key_exists('source', $options)
            || array_key_exists('subject', $options);

        $context = $options;
        $context['definition_key'] = $definitionKey;
        if (!isset($context['scene']) && isset($context['event'])) {
            $context['scene'] = $context['event'];
        }

        $rendered = MessageTemplateFacade::render('system', $options['template'] ?? null, $templateVars, $context);
        $definition = $this->resolveDefinition($definitionKey);

        if ($rendered !== null) {
            $title   = (string)($rendered['title'] ?? '');
            $content = (string)($rendered['content'] ?? '');
        } else {
            if ($definition === null) {
                return ['push_count' => 0, 'messages' => [], 'delivered' => false];
            }
            $title = $options['title'] ?? $options['subject'] ?? $definition->name;
            $content = $options['content'] ?? '';
            if ($content === '') {
                $content = $this->resolveTemplate($definition->id) ?? '';
            }
            if (!empty($templateVars)) {
                $title = strtr((string)$title, $templateVars);
                $content = strtr($content, $templateVars);
            }
        }

        if ($definition === null && !$explicit) {
            return ['push_count' => 0, 'messages' => [], 'delivered' => false];
        }

        $sendOptions = $options;
        unset($sendOptions['template'], $sendOptions['source'], $sendOptions['subject'], $sendOptions['title'], $sendOptions['definition_key']);
        if (isset($rendered['button_template'])) {
            $sendOptions['button_template'] = $rendered['button_template'];
        }
        if (isset($rendered['url'])) {
            $sendOptions['url'] = $rendered['url'];
        }
        if (isset($rendered['uni_url'])) {
            $sendOptions['uni_url'] = $rendered['uni_url'];
        }

        return $this->dispatch($userIds, $definitionKey, $definition, $title, $content, $relatedId, $actionUrl, $sendOptions);
    }

    /**
     * 按消息定义查找
     */
    private function resolveDefinition(string $definitionKey): ?Definition
    {
        if (array_key_exists($definitionKey, $this->definitionCache)) {
            return $this->definitionCache[$definitionKey];
        }

        try {
            $definition = Definition::withoutGlobalScopes()
                ->where('key', $definitionKey)
                ->where('enabled', 1)
                ->first();
        } catch (\Throwable $e) {
            Logger::debug('MessagePusher: 查询消息定义失败', ['key' => $definitionKey, 'error' => $e->getMessage()]);
            $definition = null;
        }

        $this->definitionCache[$definitionKey] = $definition;
        if ($definition === null) {
            Logger::warning('MessagePusher: 消息定义未找到', ['key' => $definitionKey]);
        }
        return $definition;
    }

    /**
     * 旧逻辑回退：取定义关联的 system 模板正文
     */
    private function resolveTemplate(int|string $definitionId): ?string
    {
        $cacheKey = (string)$definitionId;
        if (array_key_exists($cacheKey, $this->templateCache)) {
            return $this->templateCache[$cacheKey];
        }

        $template = Template::withoutGlobalScopes()
            ->whereHas('definitions', fn ($q) => $q->where('definition_id', $definitionId))
            ->where('enabled', 1)
            ->orderByRaw("FIELD(type, 'system', 'email', 'sms', 'webhook')")
            ->first();

        $this->templateCache[$cacheKey] = $template?->content_template;
        return $this->templateCache[$cacheKey];
    }

    /**
     * 构建消息记录并派发 MessagePushEvent
     */
    private function dispatch(
        string|array $userIds,
        string       $definitionKey,
        ?Definition  $definition,
        string       $title,
        string       $content,
        ?string      $relatedId,
        ?string      $actionUrl,
        array        $options
    ): array {
        $messageData = [
            'title'    => $title,
            'content'  => $content,
            'priority' => $options['priority'] ?? MessagePriority::NORMAL->value,
            'related_id' => $relatedId,
        ];
        if ($definition) {
            $messageData['definition_id'] = $definition->id;
            $messageData['category_id']   = $definition->category_id;
        }
        if (isset($options['sender_id'])) {
            $messageData['sender_id'] = $options['sender_id'];
        }
        if (isset($options['related_type'])) {
            $messageData['related_type'] = $options['related_type'];
        }
        if ($actionUrl !== null) {
            $messageData['action_url'] = $actionUrl;
        }
        if (isset($options['action_params'])) {
            $messageData['action_params'] = is_array($options['action_params'])
                ? json_encode($options['action_params'], JSON_UNESCAPED_UNICODE)
                : $options['action_params'];
        }
        if (!empty($options['extra_data'])) {
            $messageData['extra_data'] = is_array($options['extra_data'])
                ? json_encode($options['extra_data'], JSON_UNESCAPED_UNICODE)
                : $options['extra_data'];
        }

        $pushData = array_merge(
            $options['extra_data'] ?? [],
            array_filter([
                'related_id'     => $relatedId,
                'action_url'     => $actionUrl,
                'definition_key' => $definitionKey,
            ], fn ($v) => $v !== null)
        );

        $event = new MessagePushEvent(
            PushClientType::BACKEND,
            $options['module'] ?? self::DEFAULT_MODULE,
            $userIds,
            $options['event'] ?? self::DEFAULT_EVENT,
            $pushData,
            $messageData,
            null,
            $options['scene'] ?? '',
            !empty($options['force']),
        );
        $event->dispatch();

        Logger::info('MessagePusher: 消息已投递', [
            'definition_key' => $definitionKey,
            'definition_id'  => $definition?->id,
            'title'          => $title,
            'user_count'     => count(Arr::normalize($userIds)),
            'force'          => !empty($options['force']),
            'scene'          => $options['scene'] ?? '',
        ]);

        return ['push_count' => 0, 'messages' => [], 'delivered' => true];
    }

    public function clearCache(): void
    {
        $this->definitionCache = [];
        $this->templateCache = [];
    }
}
