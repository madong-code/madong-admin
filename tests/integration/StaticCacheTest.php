<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use support\StaticResponse;
use Webman\Http\Request;

/**
 * 同域静态资源缓存策略回归测试
 */
final class StaticCacheTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/madong_static_cache_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/js', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->tmpDir . '/js', $this->tmpDir] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
    }

    private function request(string $path, array $headers = []): Request
    {
        $raw = "GET $path HTTP/1.1\r\nHost: 127.0.0.1\r\n";
        foreach ($headers as $name => $value) {
            $raw .= "$name: $value\r\n";
        }
        return new Request($raw . "\r\n");
    }

    public function testHashedAssetUsesImmutableCacheAndReturnsEmpty304(): void
    {
        $file = $this->tmpDir . '/js/index-index-Djxybvz4.js';
        file_put_contents($file, 'console.log("ok");');
        $path = '/admin/js/index-index-Djxybvz4.js';

        $response = StaticResponse::send($this->request($path), $file);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('public, max-age=31536000, immutable', $response->getHeader('Cache-Control'));
        self::assertSame('Accept-Encoding', $response->getHeader('Vary'));
        $etag = $response->getHeader('ETag');
        self::assertNotEmpty($etag);

        $cached = StaticResponse::send($this->request($path, ['If-None-Match' => $etag]), $file);
        self::assertSame(304, $cached->getStatusCode());
        self::assertSame($etag, $cached->getHeader('ETag'));
        self::assertSame('', explode("\r\n\r\n", (string) $cached, 2)[1]);
    }

    public function testHtmlAndAppConfigUseRevalidation(): void
    {
        foreach (['index.html', '_app.config.js'] as $name) {
            $file = $this->tmpDir . '/' . $name;
            file_put_contents($file, 'content');
            $path = '/admin/' . $name;

            $response = StaticResponse::send($this->request($path), $file);
            self::assertSame('no-cache, must-revalidate', $response->getHeader('Cache-Control'));
            self::assertNotEmpty($response->getHeader('ETag'));
            self::assertNotEmpty($response->getHeader('Last-Modified'));
        }
    }

    public function testGzipBranchHasDistinctEtagAndOriginalContentType(): void
    {
        $content = 'console.log("gzip");';
        $plain = $this->tmpDir . '/js/app-12345678.js';
        $gz = $plain . '.gz';
        file_put_contents($plain, $content);
        file_put_contents($gz, gzencode($content));
        $path = '/admin/js/app-12345678.js';

        $identity = StaticResponse::send($this->request($path), $plain);
        $compressed = StaticResponse::send($this->request($path), $gz, true);

        self::assertNotSame($identity->getHeader('ETag'), $compressed->getHeader('ETag'));
        self::assertSame('gzip', $compressed->getHeader('Content-Encoding'));
        self::assertSame($identity->getMimeType('js'), $compressed->getHeader('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $compressed->getHeader('Cache-Control'));
    }

    public function testLangSkipsSessionForStaticPaths(): void
    {
        $handlerCalled = false;
        $response = (new \app\middleware\Lang())->process(
            $this->request('/admin/js/index-index-Djxybvz4.js'),
            function () use (&$handlerCalled) {
                $handlerCalled = true;
                return response('ok');
            },
        );
        self::assertTrue($handlerCalled);
        self::assertSame('ok', $response->rawBody());
    }
}
