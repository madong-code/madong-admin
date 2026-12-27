<?php
declare(strict_types=1);

namespace support;

use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 同域模式静态资源响应
 *
 * 带内容 hash 的构建产物可长期强缓存；index.html、_app.config.js、favicon 等
 * 非 hash 文件使用 no-cache + ETag 协商，保证发版与配置变更即时生效。
 */
class StaticResponse
{
    private const IMMUTABLE_CACHE = 'public, max-age=31536000, immutable';
    private const REVALIDATE_CACHE = 'no-cache, must-revalidate';

    public static function send(Request $request, string $file, bool $gzip = false): Response
    {
        clearstatcache(true, $file);
        $mtime = filemtime($file) ?: 0;
        $size = filesize($file) ?: 0;
        $etag = sprintf('W/"%s-%s-%s"', $gzip ? 'gzip' : 'identity', $mtime, $size);
        $headers = [
            'Cache-Control' => self::cacheControl($request->path()),
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
            'Vary' => 'Accept-Encoding',
        ];

        // 304 响应不能带 withFile()，否则 Workerman 仍会发送文件正文
        if ($request->header('if-none-match') === $etag) {
            return response('', 304, $headers);
        }

        $response = response('')->withFile($file);
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }

        if ($gzip) {
            $original = substr($file, -3) === '.gz' ? substr($file, 0, -3) : $file;
            $response->header('Content-Type', $response->getMimeType(pathinfo($original, PATHINFO_EXTENSION)));
            $response->header('Content-Encoding', 'gzip');
        }

        return $response;
    }

    public static function cacheControl(string $path): string
    {
        // 构建产物带内容 hash（如 js/index-index-Djxybvz4.js、web/_nuxt/entry.BaAHKEHJ.css）
        if (preg_match('~/(?:js|css|assets|_nuxt)/[^/]+[.-][A-Za-z0-9_-]{8,}\.(?:js|mjs|css|woff2?|ttf|eot|png|jpe?g|gif|webp|svg|ico)$~i', $path)) {
            return self::IMMUTABLE_CACHE;
        }

        return self::REVALIDATE_CACHE;
    }
}
