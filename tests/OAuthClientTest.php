<?php

namespace Hudhaifas\MCP\Tests;

use Hudhaifas\MCP\Security\OAuthClient;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class OAuthClientTest extends SapphireTest
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const DOCUMENT = 'https://claude.ai/oauth/client.json';

    /** The application's document, as its address answers */
    private function answer(string $body, int $status = 200): void
    {
        Injector::inst()->registerService(
            new MockHttpClient(new MockResponse($body, ['http_code' => $status])),
            NoPrivateNetworkHttpClient::class
        );
    }

    private function assertRefused(callable $call, string $why = ''): void
    {
        try {
            $call();
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail("It was taken: $why");
    }

    public function testRegister(): void
    {
        $answer = OAuthClient::register(['client_name' => ' <b>كلود</b> ', 'redirect_uris' => ['a' => self::REDIRECT]]);
        $this->assertSame(['كلود', [self::REDIRECT], 'none'], [$answer['client_name'], $answer['redirect_uris'], $answer['token_endpoint_auth_method']]);
        $this->assertSame('MCP client', OAuthClient::register(['redirect_uris' => [self::REDIRECT]])['client_name']);
        $this->assertSame(80, mb_strlen(OAuthClient::register(['client_name' => str_repeat('ك', 90), 'redirect_uris' => [self::REDIRECT]])['client_name']));
        foreach ([[], self::REDIRECT, [5], array_fill(0, 21, self::REDIRECT), array_fill(0, 3, self::REDIRECT . '?' . str_repeat('a', 1500))] as $redirects) {
            $this->assertRefused(fn() => OAuthClient::register(['redirect_uris' => $redirects]), json_encode($redirects));
        }
    }

    public function testFindOneThatRegistered(): void
    {
        $client = OAuthClient::find(OAuthClient::register(['client_name' => 'كلود', 'redirect_uris' => [self::REDIRECT]])['client_id']);
        $this->assertSame(['كلود', [self::REDIRECT]], [$client->name, $client->redirects]);
        // Nor does one written by hand bring an address that register() refuses
        $forged = 'dcr.' . OAuthClient::encode(json_encode(['n' => 'Claude', 'r' => ['http://evil.example/cb']]));
        foreach ([$forged, 'dcr.', 'dcr.e30', 'someone', '', 'https://claude.ai', 'http://claude.ai/client.json', 'https://claude.ai/' . str_repeat('a', 4096)] as $id) {
            $this->assertRefused(fn() => OAuthClient::find($id), substr($id, 0, 60));
        }
    }

    public function testFindOneByItsDocument(): void
    {
        $this->answer(json_encode(['client_id' => self::DOCUMENT, 'client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]]));
        $client = OAuthClient::find(self::DOCUMENT);
        $this->assertSame(['Claude', [self::REDIRECT]], [$client->name, $client->redirects]);
        $this->answer(json_encode(['client_id' => self::DOCUMENT, 'redirect_uris' => [self::REDIRECT]]));
        $this->assertSame('claude.ai', OAuthClient::find(self::DOCUMENT)->name);
    }

    public static function provideBadDocuments(): array
    {
        $good = json_encode(['client_id' => self::DOCUMENT, 'redirect_uris' => [self::REDIRECT]]);

        return [
            'of another client' => ['{"client_id":"https://other.example/x"}'],
            'too long' => [str_repeat(' ', 20000) . $good],
            'moved elsewhere' => [$good, 302],
            'not JSON' => ['no'],
            'not an object' => ['5'],
            'with no addresses' => [json_encode(['client_id' => self::DOCUMENT])],
        ];
    }

    #[DataProvider('provideBadDocuments')]
    public function testFindRefusesADocument(string $body, int $status = 200): void
    {
        $this->answer($body, $status);
        $this->assertRefused(fn() => OAuthClient::find(self::DOCUMENT));
    }

    public function testADocumentIsNeverFetchedFromInside(): void
    {
        $reached = false;
        $inside = new MockHttpClient(function () use (&$reached) {
            $reached = true;

            return new MockResponse('{}');
        });
        Injector::inst()->registerService(new NoPrivateNetworkHttpClient($inside), NoPrivateNetworkHttpClient::class);
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.127.0.1', '[::1]', 'localhost'] as $host) {
            $this->assertRefused(fn() => OAuthClient::find("https://$host/client.json"), $host);
        }
        $this->assertFalse($reached);
    }

    /** Each refused one is read as claude.ai's by one parser or another, or as no address at all */
    public function testWhatIsAnAddress(): void
    {
        $refused = [
            'https://evil.example\\@claude.ai/cb', 'https://evil.example@claude.ai/cb', 'https://claude.ai\\.evil.example/cb', "https://claude.ai\t.evil.example/cb",
            "https://claude.ai/cb\n", 'https://claude.ai /cb', 'https:\\\\claude.ai/cb', 'https:/claude.ai/cb', 'https://claude.ai%2F.evil.example/cb', 'https://claude.ai/cb#x',
            'https://claude.ai/كلود', 'javascript:alert(1)', 'http://evil.example/cb', 'http://localhost.evil.example/cb', 'http://localhost@evil.example/cb',
            'https://claude.ai/' . str_repeat('a', 2000),
        ];
        foreach ($refused as $uri) {
            $this->assertRefused(fn() => OAuthClient::register(['redirect_uris' => [$uri]]), $uri);
        }
        foreach ([self::REDIRECT, 'https://x.example:8443/cb?a=b&c=%20', 'http://127.0.0.1:33418/', 'http://[::1]:9/cb', 'http://localhost/cb'] as $uri) {
            $this->assertSame([$uri], OAuthClient::register(['redirect_uris' => [$uri]])['redirect_uris']);
        }
    }

    /** Claude Code's document names http://localhost/callback, and it listens on another port each time */
    public function testAllows(): void
    {
        $client = OAuthClient::find(OAuthClient::register([
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback', 'https://claude.ai/cb'],
        ])['client_id']);
        foreach (['http://localhost:3118/callback', 'http://127.0.0.1:5/callback', 'https://claude.ai/cb'] as $good) {
            $this->assertTrue($client->allows($good), $good);
        }
        foreach (
            [
                'http://localhost:3118/other', 'http://[::1]:5/callback', 'https://claude.ai:8443/cb', 'https://claude.ai/cb/x',
                'http://localhost:3118@evil.example/callback', 'http://localhost:x/callback', '',
            ] as $bad
        ) {
            $this->assertFalse($client->allows($bad), $bad);
        }
    }

    public function testEncode(): void
    {
        $this->assertSame('-_-_', OAuthClient::encode("\xfb\xff\xbf"));
        $this->assertSame('YQ', OAuthClient::encode('a'));
    }
}
