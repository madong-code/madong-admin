<?php
declare(strict_types=1);

namespace core\communication\webhook;

use core\communication\template\MessageTemplateFacade;
use core\foundation\exception\handler\AdminException;

/**
 * Webhook 模板渲染服务
 *
 * 本服务只返回渲染结果，不执行 HTTP POST；发送由调用方处理。
 */
final class WebhookService
{
    /**
     * @return array{url:string,payload:array|string}
     */
    public function renderWithTemplate(?string $code, array $payload, array $options = []): array
    {
        if ($code !== null) {
            $options['template'] = $code;
        }

        $rendered = MessageTemplateFacade::render('webhook', $code, $payload, $options);
        if ($rendered === null) {
            throw new AdminException('Webhook 模板未找到');
        }

        return [
            'url'     => (string)($rendered['url'] ?? ''),
            'payload' => $rendered['payload'] ?? [],
        ];
    }
}
