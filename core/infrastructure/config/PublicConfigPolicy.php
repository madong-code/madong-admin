<?php
declare(strict_types=1);

namespace core\infrastructure\config;

use core\security\jwt\JwtToken;

/**
 * 公开配置访问策略
 *
 * 匿名请求仅能读取白名单内的配置 code 与键；所有含凭据的键一律不可匿名获取。
 * 认证状态由与 AccessTokenMiddleware 一致的 JwtToken::getVerifiedPayload() 判定，
 * 伪造或过期的 Authorization 头不会被当作已认证。
 */
final class PublicConfigPolicy
{
    /** 后台允许匿名读取的配置 code（仅公开品牌字段） */
    public const ADMIN_PUBLIC_CODES = ['site_setting'];

    /** 前台允许匿名读取的配置 code => 允许返回的字段 */
    public const API_PUBLIC_KEYS = [
        'site_setting' => [
            'site_open', 'site_url', 'site_name', 'site_logo', 'site_keywords',
            'site_description', 'site_record_no', 'site_icp_url',
            'site_network_security', 'site_network_security_url',
            'upload_mode', 'cdn_url', 'static_url', 'is_private', 'storage_prefix',
        ],
        'web_login_config' => [
            'is_username', 'is_mobile', 'is_auth_register', 'is_bind_mobile',
            'is_wechat_scan', 'is_third_party', 'agreement_show',
        ],
        'web_site_setting' => [
            'site_open', 'site_url', 'site_name', 'site_logo', 'site_keywords',
            'site_description', 'site_copyright', 'site_record_no', 'site_icp_url',
            'site_network_security', 'site_network_security_url',
            'show_apply', 'show_powered', 'tongji_enabled',
            'upload_mode', 'cdn_url', 'static_url', 'is_private', 'storage_prefix',
        ],
        'web_search_config' => ['keyword', 'keyword_enabled'],
        'web_payment_config' => ['is_wechat_enabled', 'is_alipay_enabled'],
    ];

    private const SENSITIVE_KEY_PATTERN = '/(secret|password|passwd|token|access[_-]?key|private[_-]?key|api[_-]?key|tongji[_-]?key)/i';

    public static function isAuthenticated(): bool
    {
        $payload = (new JwtToken())->getVerifiedPayload();
        return !empty($payload) && (string) ($payload['id'] ?? '') !== '';
    }

    public static function isAdminPublicCode(string $code): bool
    {
        return in_array($code, self::ADMIN_PUBLIC_CODES, true);
    }

    public static function isApiPublicCode(string $code): bool
    {
        return array_key_exists($code, self::API_PUBLIC_KEYS);
    }

    public static function isApiPublicKey(string $code, string $key): bool
    {
        return in_array($key, self::API_PUBLIC_KEYS[$code] ?? [], true);
    }

    /**
     * 仅保留指定 code 的公开键，并对敏感键兜底脱敏
     */
    public static function filterPublicConfig(mixed $config, string $code): mixed
    {
        if (!is_array($config)) {
            return $config;
        }
        $allowed = self::API_PUBLIC_KEYS[$code] ?? self::API_PUBLIC_KEYS['site_setting'];
        return self::maskSensitive(array_intersect_key($config, array_flip($allowed)));
    }

    /**
     * 递归掩码敏感键，作为白名单之外的纵深防御
     */
    public static function maskSensitive(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $data[$key] = '******';
            } elseif (is_array($value)) {
                $data[$key] = self::maskSensitive($value);
            }
        }
        return $data;
    }
}
