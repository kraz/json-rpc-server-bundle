<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Tests;

use Kraz\JsonRpcServer\Server;
use Kraz\JsonRpcServerBundle\KrazJsonRpcServerBundle;
use Kraz\JsonRpcServerBundle\ServerRegistry;
use Kraz\JsonRpcServerBundle\Tests\Fixtures\AuditMiddleware;
use Kraz\JsonRpcServerBundle\Tests\Fixtures\CatalogService;
use Kraz\JsonRpcServerBundle\Tests\Fixtures\DuplicateService;
use Kraz\JsonRpcServerBundle\Tests\Fixtures\TestKernel;
use Kraz\JsonRpcServerBundle\Tests\Fixtures\UnknownServerService;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_fill;
use function array_keys;
use function implode;
use function json_decode;
use function restore_exception_handler;
use function sprintf;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;

final class BundleTest extends TestCase
{
    /** @var list<TestKernel> */
    private array $kernels = [];

    public static function setUpBeforeClass(): void
    {
        new Filesystem()->remove(sys_get_temp_dir() . '/kraz_json_rpc_server_bundle');
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }

        $this->kernels = [];
        restore_exception_handler();
    }

    public function testCallOverHttp(): void
    {
        $response = $this->post('/rpc', '{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('{"jsonrpc":"2.0","result":"pong","id":1}', $response->getContent());
    }

    public function testNotificationsAreAnsweredWithNoContent(): void
    {
        $kernel   = $this->kernel();
        $response = $this->post('/rpc', '{"jsonrpc": "2.0", "method": "catalog.touch", "params": ["this"]}', 'reader-key', $kernel);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame(['this'], $this->service($kernel, CatalogService::class)->notifications);
    }

    public function testTheFirewallAuthenticatesAndTheServerAuthorizes(): void
    {
        $whoami = '{"jsonrpc": "2.0", "method": "catalog.whoami", "id": 1}';

        // Anonymous: the method is refused, the endpoint is not.
        $response = $this->post('/rpc', $whoami);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['code' => -32001, 'message' => 'Authentication required'], $this->decode($response)['error']);

        // The key in the header of the bundle, or as a bearer token.
        $response = $this->post('/rpc', $whoami, 'reader-key');
        self::assertSame(['user' => 'reader', 'roles' => ['ROLE_READER'], 'path' => '/rpc'], $this->decode($response)['result']);
        $response = $this->post('/rpc', $whoami, headers: ['HTTP_AUTHORIZATION' => 'Bearer admin-key']);
        self::assertSame('admin', $this->decode($response)['result']['user']);

        // A wrong key never reaches the server: the firewall answers.
        self::assertSame(401, $this->post('/rpc', $whoami, 'wrong-key')->getStatusCode());
    }

    public function testAnApiKeyInTheQueryStringIsAcceptedOnlyWhenConfigured(): void
    {
        $whoami = '{"jsonrpc": "2.0", "method": "catalog.whoami", "id": 1}';

        // Off by default: the parameter is ignored and the caller is anonymous.
        self::assertSame(-32001, $this->decode($this->post('/rpc?key=reader-key', $whoami))['error']['code']);

        $kernel = $this->kernel(['api_keys' => ['query_parameter' => 'key']]);

        $response = $this->post('/rpc?key=reader-key', $whoami, kernel: $kernel);
        self::assertSame(['user' => 'reader', 'roles' => ['ROLE_READER'], 'path' => '/rpc'], $this->decode($response)['result']);

        // Authorization works as with any other credential, and a header wins over the URI.
        $purge = '{"jsonrpc": "2.0", "method": "admin.purge", "id": 1}';
        self::assertSame(-32003, $this->decode($this->post('/admin/rpc?key=reader-key', $purge, kernel: $kernel))['error']['code']);
        self::assertSame('purged cache', $this->decode($this->post('/admin/rpc?key=admin-key', $purge, kernel: $kernel))['result']);
        self::assertSame('purged cache', $this->decode($this->post('/admin/rpc?key=reader-key', $purge, 'admin-key', $kernel))['result']);

        // A wrong key is refused by the firewall; a malformed parameter is no key at all.
        self::assertSame(401, $this->post('/rpc?key=wrong', $whoami, kernel: $kernel)->getStatusCode());
        self::assertSame(-32001, $this->decode($this->post('/rpc?key[]=reader-key', $whoami, kernel: $kernel))['error']['code']);

        // The description is the one of the caller, and its target never carries the key.
        $smd = $this->decode($this->request('GET', '/rpc?smd&key=reader-key', kernel: $kernel));
        self::assertSame('http://localhost/rpc', $smd['target']);
        self::assertArrayHasKey('catalog.whoami', $smd['services']);
    }

    public function testPermissionsAreSecurityAttributes(): void
    {
        $add = '{"jsonrpc": "2.0", "method": "catalog.add", "params": {"product": {"name": "Lamp", "price": 9.5}}, "id": 1}';

        self::assertSame(['code' => -32003, 'message' => 'Access denied'], $this->decode($this->post('/rpc', $add, 'reader-key'))['error']);
        self::assertSame(
            ['name' => 'Lamp', 'price' => 9.5, 'availableFrom' => null],
            $this->decode($this->post('/rpc', $add, 'admin-key'))['result'],
        );
    }

    public function testObjectParametersAreValidatedAndResultsNormalized(): void
    {
        $response = $this->post('/rpc', '{"jsonrpc": "2.0", "method": "catalog.add", "params": [{"name": "", "price": -1, "availableFrom": "2026-12-01"}], "id": 1}', 'admin-key');

        self::assertSame([
            'code' => -32602,
            'message' => 'Invalid params: "product" is not valid.',
            'data' => [
                'parameter' => 'product',
                'violations' => [
                    ['path' => 'product.name', 'message' => 'This value should not be blank.'],
                    ['path' => 'product.price', 'message' => 'This value should be positive.'],
                ],
            ],
        ], $this->decode($response)['error']);

        $response = $this->post('/rpc', '{"jsonrpc": "2.0", "method": "catalog.add", "params": [{"name": "Lamp", "price": 5, "availableFrom": "2026-12-01T00:00:00+00:00"}], "id": 1}', 'admin-key');
        self::assertSame(['name' => 'Lamp', 'price' => 5.0, 'availableFrom' => '2026-12-01T00:00:00+00:00'], $this->decode($response)['result']);
    }

    public function testObjectParametersCanBeMappedByTheSerializer(): void
    {
        $kernel  = $this->kernel(['object_mapping' => 'serializer']);
        $payload = '{"jsonrpc": "2.0", "method": "catalog.add", "params": [%s], "id": 1}';

        $response = $this->post('/rpc', sprintf($payload, '{"name": "Lamp", "price": 5.5, "availableFrom": "2026-12-01T00:00:00+00:00"}'), 'admin-key', $kernel);
        self::assertSame(['name' => 'Lamp', 'price' => 5.5, 'availableFrom' => '2026-12-01T00:00:00+00:00'], $this->decode($response)['result']);

        $error = $this->decode($this->post('/rpc', sprintf($payload, '{"name": ["not", "a", "string"], "price": 5.5}'), 'admin-key', $kernel))['error'];
        self::assertSame(-32602, $error['code']);
        self::assertStringStartsWith('Invalid params: "product" cannot be mapped', $error['message']);

        $error = $this->decode($this->post('/rpc', sprintf($payload, '{"name": "Lamp", "price": -5.5}'), 'admin-key', $kernel))['error'];
        self::assertSame([['path' => 'product.price', 'message' => 'This value should be positive.']], $error['data']['violations']);
    }

    public function testExceptionsAreConvertedAndInternalsStayHidden(): void
    {
        $call = static fn (string $method): string => sprintf('{"jsonrpc": "2.0", "method": "catalog.%s", "id": 1}', $method);

        // An exception of the security component.
        self::assertSame(['code' => -32003, 'message' => 'Access denied'], $this->decode($this->post('/rpc', $call('guarded'), 'reader-key'))['error']);
        // A converter of the application, autoconfigured.
        self::assertSame(['code' => 4000, 'message' => 'Out of stock'], $this->decode($this->post('/rpc', $call('broken'), 'reader-key'))['error']);
        // Anything else.
        self::assertSame(['code' => -32603, 'message' => 'Internal error'], $this->decode($this->post('/rpc', $call('crash'), 'reader-key'))['error']);

        $debug = $this->kernel(debug: true);
        $error = $this->decode($this->post('/rpc', $call('crash'), 'reader-key', $debug))['error'];
        self::assertSame('The database password is hunter2', $error['data']['message']);
    }

    public function testEveryServerHasItsOwnMethodsAndSettings(): void
    {
        $purge = '{"jsonrpc": "2.0", "method": "admin.purge", "id": 1}';

        self::assertSame(-32601, $this->decode($this->post('/rpc', $purge, 'admin-key'))['error']['code']);
        self::assertSame('purged cache', $this->decode($this->post('/admin/rpc', $purge, 'admin-key'))['result']);
        self::assertSame(-32003, $this->decode($this->post('/admin/rpc', $purge, 'reader-key'))['error']['code']);
        self::assertSame(-32601, $this->decode($this->post('/admin/rpc', '{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}', 'admin-key'))['error']['code']);

        // max_batch_size: 2 and max_body_size: 300 on the admin server.
        $response = $this->post('/admin/rpc', '[' . $purge . ',' . $purge . ',' . $purge . ']', 'admin-key');
        self::assertSame(['maxBatchSize' => 2], $this->decode($response)['error']['data']);
        $response = $this->post('/admin/rpc', '[' . implode(',', array_fill(0, 10, $purge)) . ']', 'admin-key');
        self::assertSame(413, $response->getStatusCode());
    }

    public function testServiceMappingDescription(): void
    {
        $response = $this->request('GET', '/rpc?smd');
        $smd      = $this->decode($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('JSON-RPC-2.0', $smd['envelope']);
        self::assertSame('2.0', $smd['SMDVersion']);
        self::assertSame('http://localhost/rpc', $smd['target']);
        self::assertSame('The public API', $smd['description']);
        // An anonymous caller is shown the public methods only.
        self::assertSame(['catalog.ping'], array_keys($smd['services']));
        self::assertSame(['description' => 'Server time, for anyone.', 'parameters' => [], 'returns' => ['type' => 'string']], $smd['services']['catalog.ping']);

        $reader = array_keys($this->decode($this->request('GET', '/rpc?smd', key: 'reader-key'))['services']);
        self::assertContains('catalog.whoami', $reader);
        self::assertNotContains('catalog.add', $reader);

        $admin = $this->decode($this->request('GET', '/rpc?smd', key: 'admin-key'))['services'];
        self::assertSame(
            [
                [
                    'name' => 'product',
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'price' => ['type' => 'number'],
                        'availableFrom' => ['type' => ['string', 'null'], 'format' => 'date-time', 'optional' => true],
                    ],
                    'description' => 'the product to add',
                ],
            ],
            $admin['catalog.add']['parameters'],
        );
    }

    public function testHttpMethods(): void
    {
        // Without "?smd" a GET is not a call, and the admin server has its description turned off.
        self::assertSame(405, $this->request('GET', '/rpc')->getStatusCode());
        self::assertSame(405, $this->request('GET', '/admin/rpc?smd')->getStatusCode());
        self::assertSame(405, $this->request('DELETE', '/rpc')->getStatusCode());
        self::assertSame(415, $this->post('/rpc', '<xml/>', headers: ['CONTENT_TYPE' => 'text/xml'])->getStatusCode());
    }

    public function testRateLimiter(): void
    {
        $kernel = $this->kernel();
        $ping   = '{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}';

        $response = $this->post('/limited/rpc', '[' . $ping . ',' . $ping . ']', kernel: $kernel);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('3', $response->headers->get('X-RateLimit-Limit'));
        self::assertSame('1', $response->headers->get('X-RateLimit-Remaining'));

        // Two more calls do not fit in what is left of the budget of three.
        $response = $this->post('/limited/rpc', '[' . $ping . ',' . $ping . ']', kernel: $kernel);
        self::assertSame(429, $response->getStatusCode());
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        self::assertSame(-32029, $this->decode($response)[0]['error']['code']);

        // The budget is per caller: an authenticated client has its own.
        self::assertSame(200, $this->post('/limited/rpc', $ping, 'reader-key', $kernel)->getStatusCode());
        self::assertSame(200, $this->post('/limited/rpc', $ping, kernel: $kernel)->getStatusCode());
        self::assertSame(429, $this->post('/limited/rpc', $ping, kernel: $kernel)->getStatusCode());

        // A batch larger than the whole budget can never pass.
        self::assertSame(429, $this->post('/limited/rpc', '[' . $ping . ',' . $ping . ',' . $ping . ',' . $ping . ']', 'admin-key', $kernel)->getStatusCode());
    }

    public function testMiddlewareIsAutoconfiguredForEveryServer(): void
    {
        $kernel = $this->kernel();
        $this->post('/rpc', '{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}', kernel: $kernel);
        $this->post('/admin/rpc', '{"jsonrpc": "2.0", "method": "admin.purge", "id": 1}', 'admin-key', $kernel);

        self::assertSame(['anonymous catalog.ping', 'admin admin.purge'], $this->service($kernel, AuditMiddleware::class)->calls);
    }

    public function testMethodServicesAreLazy(): void
    {
        CatalogService::$instances = 0;
        $kernel                    = $this->kernel();

        $this->request('GET', '/rpc?smd', key: 'admin-key', kernel: $kernel);
        $this->post('/admin/rpc', '{"jsonrpc": "2.0", "method": "admin.purge", "id": 1}', 'admin-key', $kernel);
        self::assertSame(0, CatalogService::$instances);

        $this->post('/rpc', '{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}', kernel: $kernel);
        self::assertSame(1, CatalogService::$instances);
    }

    public function testServersAreServices(): void
    {
        $kernel = $this->kernel();
        $kernel->boot();
        $registry = $this->service($kernel, ServerRegistry::class);

        self::assertSame(['default', 'admin', 'limited'], $registry->getNames());
        self::assertSame('admin', $registry->get('admin')->getName());
        self::assertSame($registry->get('default'), $this->service($kernel, Server::class));

        // Usable without HTTP at all.
        self::assertSame('{"jsonrpc":"2.0","result":"pong","id":1}', $registry->get('default')->handle('{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}')->body);
    }

    public function testAServerWithoutAPathHasNoRoute(): void
    {
        $kernel = $this->kernel(['servers' => ['default' => ['path' => '/json-rpc'], 'admin' => ['path' => null], 'limited' => ['path' => null]]]);

        self::assertSame(200, $this->post('/json-rpc', '{"jsonrpc": "2.0", "method": "catalog.ping", "id": 1}', kernel: $kernel)->getStatusCode());
        self::assertSame(404, $this->post('/admin/rpc', '{}', kernel: $kernel)->getStatusCode());
    }

    public function testADefaultServerIsCreatedWhenNoneIsConfigured(): void
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.debug' => false, 'kernel.environment' => 'test', 'kernel.build_dir' => sys_get_temp_dir()]));
        $extension = new KrazJsonRpcServerBundle()->getContainerExtension();
        self::assertNotNull($extension);
        self::assertSame('kraz_json_rpc_server', $extension->getAlias());

        $extension->load([], $container);

        self::assertSame(['default'], $container->getParameter('kraz_json_rpc_server.servers'));
        self::assertTrue($container->hasDefinition('kraz_json_rpc_server.server.default'));
        self::assertSame('/json-rpc', $container->getDefinition('kraz_json_rpc_server.route_loader')->getArgument(0)['default']['path']);
        self::assertSame('kraz_json_rpc_server.server.default', (string) $container->getAlias(Server::class));
    }

    public function testDebugCommand(): void
    {
        $kernel = $this->kernel();
        $tester = new CommandTester(new Application($kernel)->find('debug:json-rpc'));

        self::assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Server "default"', $display);
        self::assertStringContainsString('catalog.add', $display);
        self::assertStringContainsString('ROLE_ADMIN', $display);
        self::assertStringContainsString('admin.purge', $display);

        self::assertSame(0, $tester->execute(['server' => 'admin']));
        self::assertStringNotContainsString('catalog.add', $tester->getDisplay());
        self::assertSame(1, $tester->execute(['server' => 'missing']));
    }

    public function testADuplicateMethodFailsTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The JSON-RPC method "catalog.ping" of the server "default" is exposed by both the service');

        $this->kernel(services: [DuplicateService::class => []])->boot();
    }

    public function testAnUnknownServerFailsTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is declared for the server "nowhere", which is not configured');

        $this->kernel(services: [UnknownServerService::class => []])->boot();
    }

    /**
     * @param array<string, mixed>          $config
     * @param array<class-string, string[]> $services
     */
    private function kernel(array $config = [], array $services = [], bool $debug = false): TestKernel
    {
        return $this->kernels[] = new TestKernel($config, $services, $debug);
    }

    /** @param array<string, string> $headers */
    private function post(string $uri, string $body, string|null $key = null, TestKernel|null $kernel = null, array $headers = []): Response
    {
        return $this->request('POST', $uri, $body, $key, $kernel, $headers + ['CONTENT_TYPE' => 'application/json']);
    }

    /** @param array<string, string> $headers */
    private function request(string $method, string $uri, string|null $body = null, string|null $key = null, TestKernel|null $kernel = null, array $headers = []): Response
    {
        if ($key !== null) {
            $headers['HTTP_X_API_KEY'] = $key;
        }

        return ($kernel ?? $this->kernel())->handle(Request::create($uri, $method, server: $headers, content: $body));
    }

    /**
     * @param class-string<T> $id
     *
     * @return T
     *
     * @template T of object
     */
    private function service(TestKernel $kernel, string $id): object
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        $service = $container->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    /** @return array<array-key, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
