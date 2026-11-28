<?php
namespace Board\Tests\Integration;

use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        TestServer::start();
    }

    /**
     * @param array{apiKey?: string, json?: mixed, form?: array, cookies?: CookieJar, headers?: string[]} $opts
     * @return array{status: int, headers: array<string,string>, body: string, json: mixed}
     */
    protected function request(string $method, string $path, array $opts = []): array
    {
        $ch = curl_init(TestServer::baseUrl() . '/' . ltrim($path, '/'));
        $headers = $opts['headers'] ?? [];
        if (isset($opts['apiKey'])) {
            $headers[] = 'X-API-Key: ' . $opts['apiKey'];
        }
        if (array_key_exists('json', $opts)) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json']));
        } elseif (isset($opts['form'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opts['form']));
        }
        if (isset($opts['cookies'])) {
            $headers[] = 'Cookie: ' . $opts['cookies']->header();
        }
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders, $opts) {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $value = trim($value);
                    if ($name === 'set-cookie' && isset($opts['cookies'])) {
                        $opts['cookies']->store($value);
                    }
                    $responseHeaders[$name] = $value;
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $this->assertNotFalse($body, 'HTTP request failed: ' . curl_error($ch));
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body, 'json' => json_decode($body, true)];
    }

    protected function api(string $role, string $method, string $path, $json = null): array
    {
        $opts = ['apiKey' => TestServer::apiKey($role)];
        if ($json !== null) {
            $opts['json'] = $json;
        }
        return $this->request($method, $path, $opts);
    }

    /** Sign in through login.php like a browser does; returns the session cookies. */
    protected function loginAs(string $username, string $password = TestServer::PASSWORD): CookieJar
    {
        $jar = new CookieJar();
        $page = $this->request('GET', 'login.php', ['cookies' => $jar]);
        $this->assertSame(200, $page['status']);
        $this->assertMatchesRegularExpression('/name="csrf_token" value="([^"]+)"/', $page['body']);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
        $res = $this->request('POST', 'login.php', [
            'cookies' => $jar,
            'form' => ['username' => $username, 'password' => $password, 'csrf_token' => html_entity_decode($m[1])],
        ]);
        $this->assertSame(302, $res['status'], "login as $username did not redirect:\n" . substr(strip_tags($res['body']), 0, 500));
        return $jar;
    }

    /** No PHP notice/warning/fatal leaked into the output */
    protected function assertNoPhpErrors(string $body, string $context = ''): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>|(Fatal error|Warning|Deprecated): .+ in \/.+ on line \d+/',
            $body,
            "PHP error in output $context"
        );
    }
}
