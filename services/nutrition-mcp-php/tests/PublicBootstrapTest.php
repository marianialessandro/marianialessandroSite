<?php

namespace Tests;

use App\Services\SigningKeys;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class PublicBootstrapTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_health_and_resource_metadata_boot_without_private_configuration(): void
    {
        putenv('APP_KEY=');
        putenv('MCP_ENABLED=false');
        $_ENV['APP_KEY'] = '';
        $_ENV['MCP_ENABLED'] = 'false';
        $_SERVER['APP_KEY'] = '';
        $_SERVER['MCP_ENABLED'] = 'false';

        $app = require __DIR__.'/../bootstrap/app.php';

        $health = $app->handle(Request::create('/health', 'GET', [], [], [], ['HTTP_HOST' => 'mcp.marianialessandro.com', 'HTTPS' => 'on']));
        $this->assertSame(200, $health->getStatusCode());
        $this->assertSame(['status' => 'ok'], json_decode($health->getContent(), true));

        $metadata = $app->handle(Request::create('/.well-known/oauth-protected-resource/mcp', 'GET', [], [], [], ['HTTP_HOST' => 'mcp.marianialessandro.com', 'HTTPS' => 'on']));
        $this->assertSame(200, $metadata->getStatusCode());
        $this->assertSame('https://mcp.marianialessandro.com/mcp', json_decode($metadata->getContent(), true)['resource']);

        $jwks = $app->handle(Request::create('/.well-known/jwks.json', 'GET', [], [], [], ['HTTP_HOST' => 'mcp.marianialessandro.com', 'HTTPS' => 'on']));
        $this->assertSame(503, $jwks->getStatusCode());
        $this->assertSame(['error' => 'service_unavailable'], json_decode($jwks->getContent(), true));

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $pem = openssl_pkey_get_details($key)['key'];
        config(['passport.public_key' => str_replace("\n", '\\n', $pem)]);
        $jwks = $app->handle(Request::create('/.well-known/jwks.json', 'GET', [], [], [], ['HTTP_HOST' => 'mcp.marianialessandro.com', 'HTTPS' => 'on']));
        $published = json_decode($jwks->getContent(), true)['keys'][0];
        $this->assertSame(200, $jwks->getStatusCode());
        $this->assertSame('RSA', $published['kty']);
        $this->assertSame(SigningKeys::kid($pem), $published['kid']);
        $this->assertSame([], $jwks->headers->getCookies());

        config(['passport.public_key' => 'invalid RSA key']);
        $invalid = $app->handle(Request::create('/.well-known/jwks.json', 'GET', [], [], [], ['HTTP_HOST' => 'mcp.marianialessandro.com', 'HTTPS' => 'on']));
        $this->assertSame(503, $invalid->getStatusCode());

        $disabled = $app->handle(Request::create('/mcp', 'POST', [], [], [], ['HTTP_HOST' => 'mcp.marianialessandro.com', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json'], '{}'));
        $this->assertSame(503, $disabled->getStatusCode());
    }
}
