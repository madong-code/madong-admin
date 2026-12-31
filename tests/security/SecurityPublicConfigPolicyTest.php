<?php
declare(strict_types=1);

use core\infrastructure\config\PublicConfigPolicy;
use PHPUnit\Framework\TestCase;

/**
 * 匿名配置读取白名单与敏感键脱敏回归用例（issue #4 / CWE-863）
 */
final class SecurityPublicConfigPolicyTest extends TestCase
{
    public function testAdminPublicCodeWhitelist(): void
    {
        self::assertTrue(PublicConfigPolicy::isAdminPublicCode('site_setting'));
        self::assertFalse(PublicConfigPolicy::isAdminPublicCode('oss'));
        self::assertFalse(PublicConfigPolicy::isAdminPublicCode('web_third_party_config'));
    }

    public function testApiPublicCodeWhitelist(): void
    {
        foreach (['site_setting', 'web_login_config', 'web_site_setting', 'web_search_config', 'web_payment_config'] as $code) {
            self::assertTrue(PublicConfigPolicy::isApiPublicCode($code), $code);
        }
        foreach (['oss', 'cos', 'qiniu', 's3', 'email', 'sms', 'web_third_party_config'] as $code) {
            self::assertFalse(PublicConfigPolicy::isApiPublicCode($code), $code);
        }
    }

    public function testIsApiPublicKey(): void
    {
        self::assertTrue(PublicConfigPolicy::isApiPublicKey('web_login_config', 'is_username'));
        self::assertFalse(PublicConfigPolicy::isApiPublicKey('web_login_config', 'secret'));
        self::assertFalse(PublicConfigPolicy::isApiPublicKey('oss', 'accessKeySecret'));
    }

    public function testFilterPublicConfigStripsSecretsFromWebSiteSetting(): void
    {
        $raw = [
            'site_name'   => 'My Site',
            'site_logo'   => '/logo.png',
            'tongji_key'  => 'sensitive-tongji-key',
            'api_secret'  => 'sensitive-api-secret',
            'cdn_url'     => 'https://cdn.example.com',
        ];

        $filtered = PublicConfigPolicy::filterPublicConfig($raw, 'web_site_setting');

        self::assertSame('My Site', $filtered['site_name']);
        self::assertSame('/logo.png', $filtered['site_logo']);
        self::assertSame('https://cdn.example.com', $filtered['cdn_url']);
        self::assertArrayNotHasKey('tongji_key', $filtered);
        self::assertArrayNotHasKey('api_secret', $filtered);
    }

    public function testFilterPublicConfigKeepsOnlyBrandKeysForAdminSiteSetting(): void
    {
        $raw = [
            'site_open'  => 1,
            'site_name'  => 'Demo',
            'site_url'   => 'https://example.com',
            'site_logo'  => '/logo.png',
            'secret_key' => 'must-not-leak',
        ];

        $filtered = PublicConfigPolicy::filterPublicConfig($raw, 'site_setting');

        self::assertSame('Demo', $filtered['site_name']);
        self::assertArrayNotHasKey('secret_key', $filtered);
        self::assertArrayNotHasKey('site_keywords', $filtered);
    }

    public function testMaskSensitiveRecursively(): void
    {
        $data = [
            'accessKeySecret' => 'leak',
            'nested'          => [
                'app_secret' => 'leak-too',
                'bucket'     => 'public-bucket',
            ],
        ];

        $masked = PublicConfigPolicy::maskSensitive($data);

        self::assertSame('******', $masked['accessKeySecret']);
        self::assertSame('******', $masked['nested']['app_secret']);
        self::assertSame('public-bucket', $masked['nested']['bucket']);
    }
}
