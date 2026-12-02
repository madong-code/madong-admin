<?php
declare(strict_types=1);

namespace core\communication\template\listener;

use core\communication\template\event\MessageTemplateRegisterEvent;
use core\foundation\base\BaseListener;

/**
 * 框架内置模板注册
 */
final class FrameworkTemplateListener extends BaseListener
{
    protected function process($event): void
    {
        if (!$event instanceof MessageTemplateRegisterEvent) {
            return;
        }

        $file = dirname(__DIR__, 2) . '/email/templates/verification_code.php';
        if (is_file($file)) {
            $event->addTemplate(require $file);
        }
    }
}
