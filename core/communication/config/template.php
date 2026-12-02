<?php
declare(strict_types=1);

return [
    'priority' => [
        'default' => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'sms'     => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'email'   => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'system'  => ['inline', 'user', 'plugin:*', 'system', 'operator'],
        'webhook' => ['inline', 'user', 'plugin:*', 'system', 'operator'],
    ],
    'gateways' => [
        'aliyun'  => [
            '10001' => ['subject' => '验证码', 'content' => '', 'template_id' => '10001'],
        ],
        'tencent' => [],
    ],
    'defaults' => [
        'system'  => 'system_notice',
        'email'   => 'email_notice',
        'sms'     => 'sms_notice',
        'webhook' => 'webhook_notice',
    ],
];
