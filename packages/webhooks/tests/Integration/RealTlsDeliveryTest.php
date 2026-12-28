<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Integration;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\Certificate;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\InternetAddress;
use Amp\Socket\ServerTlsContext;
use Kinetis\Container\AppScope;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Queue\QueueWorker;
use Kinetis\Webhooks\DeliverWebhook;
use Kinetis\Webhooks\Events\WebhookDelivered;
use Kinetis\Webhooks\Events\WebhookFailure;
use Kinetis\Webhooks\GuardedSocketConnector;
use Kinetis\Webhooks\StandardWebhookVerifier;
use Kinetis\Webhooks\Tests\Fixtures\Endpoints;
use Kinetis\Webhooks\Tests\Fixtures\EventLog;
use Kinetis\Webhooks\Tests\Fixtures\InMemoryQueue;
use Kinetis\Webhooks\Tests\Fixtures\RecordingListener;
use Kinetis\Webhooks\Tests\Fixtures\RecordingLogger;
use Kinetis\Webhooks\Tests\Fixtures\StaticResolver;
use Kinetis\Webhooks\Tests\SignatureTest;
use Kinetis\Webhooks\WebhookDelivery;
use Kinetis\Webhooks\WebhookEndpoint;
use Kinetis\Webhooks\WebhookEndpoints;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A real TLS receiver on 127.0.0.1, reached by the name `webhooks.test`,
 * which only the test resolver knows.
 *
 * The receiver presents the `webhooks.test` certificate only to a client
 * whose SNI names it; any other client gets a `wrong.test` default
 * certificate, which the sender's peer verification rejects. A delivery
 * that succeeds therefore sent SNI `webhooks.test` and verified the peer
 * against the URL host, while dialling the address the guard vetted:
 * nothing else could have reached a listener bound to 127.0.0.1 under a
 * name no real resolver answers.
 */
final class RealTlsDeliveryTest extends TestCase
{
    private static string $directory;

    private SocketHttpServer $server;

    private int $port;

    /** @var list<array{host: string, path: string, local: string, headers: array<string, string>, body: string}> */
    private array $received = [];

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/kinetis-webhooks-tls-' . bin2hex(random_bytes(4));
        mkdir(self::$directory);

        foreach (['webhooks.test', 'wrong.test'] as $name) {
            self::selfSignedCertificate($name);
        }

        file_put_contents(self::$directory . '/ca.pem', file_get_contents(self::$directory . '/webhooks.test.pem') . file_get_contents(self::$directory . '/wrong.test.pem'));
    }

    public static function tearDownAfterClass(): void
    {
        array_map(unlink(...), glob(self::$directory . '/*') ?: []);
        rmdir(self::$directory);
    }

    private static function selfSignedCertificate(string $name): void
    {
        $config = self::$directory . "/{$name}.cnf";
        file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nsubjectAltName = DNS:{$name}\nbasicConstraints = critical,CA:TRUE\nkeyUsage = digitalSignature,keyCertSign\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => $name], $key, $options);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1, $options);
        self::assertNotFalse($certificate);

        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $config]);
        file_put_contents(self::$directory . "/{$name}.pem", $pem);
        file_put_contents(self::$directory . "/{$name}.key", $keyPem);
    }

    protected function setUp(): void
    {
        $tls = new ServerTlsContext()
            ->withDefaultCertificate(new Certificate(self::$directory . '/wrong.test.pem', self::$directory . '/wrong.test.key'))
            ->withCertificates(['webhooks.test' => new Certificate(self::$directory . '/webhooks.test.pem', self::$directory . '/webhooks.test.key')]);

        $this->server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $this->server->expose(new InternetAddress('127.0.0.1', 0), new BindContext()->withTlsContext($tls));
        $this->server->start(new ClosureRequestHandler(function (Request $request): Response {
            $headers = [];

            foreach ($request->getHeaders() as $name => $values) {
                $headers[$name] = implode(', ', $values);
            }

            $this->received[] = [
                'host' => $request->getHeader('host') ?? '',
                'path' => $request->getUri()->getPath(),
                'local' => $request->getClient()->getLocalAddress()->toString(),
                'headers' => $headers,
                'body' => $request->getBody()->buffer(),
            ];

            return $request->getUri()->getPath() === '/redirect'
                ? new Response(302, ['location' => '/hooks'])
                : new Response(204);
        }), new DefaultErrorHandler());

        $address = $this->server->getServers()[0]->getAddress();
        \assert($address instanceof InternetAddress);
        $this->port = $address->getPort();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    /**
     * @return array{QueueWorker, InMemoryQueue, EventLog, StaticResolver}
     */
    private function worker(string $path, bool $allowPrivateNetworks): array
    {
        $resolver = new StaticResolver(['webhooks.test' => ['127.0.0.1']]);
        $guard = new GuardedSocketConnector($allowPrivateNetworks, $resolver);
        $transport = WebhookDelivery::transport($guard, new ClientTlsContext('')->withCaFile(self::$directory . '/ca.pem'));

        $endpoints = new Endpoints();
        $endpoints->endpoints['ep_1'] = new WebhookEndpoint("https://webhooks.test:{$this->port}{$path}", [SignatureTest::SECRET]);

        $registry = new EventListenerRegistry();
        $registry->register(RecordingListener::class);
        $events = new EventLog();

        $app = new AppScope();
        $app->instance(WebhookEndpoints::class, $endpoints);
        $app->instance(WebhookDelivery::class, new WebhookDelivery($guard, 5.0, $transport));
        $app->instance(EventLog::class, $events);
        $app->instance(LoggerInterface::class, new RecordingLogger());
        $app->instance(EventListenerRegistry::class, $registry);
        $app->boot();

        $queue = new InMemoryQueue();
        $queue->push(DeliverWebhook::create('ep_1', 'invoice.paid', ['id' => 'in_1']), maxAttempts: WebhookDelivery::MAX_ATTEMPTS);

        return [new QueueWorker($app, $queue), $queue, $events, $resolver];
    }

    public function test_the_receiver_sees_the_url_host_as_sni_and_host_over_the_vetted_address(): void
    {
        [$worker, $queue, $events, $resolver] = $this->worker('/hooks', allowPrivateNetworks: true);

        $worker->processNext();

        self::assertSame(1, $queue->acked, 'the TLS handshake verified webhooks.test, which only SNI webhooks.test is served');
        self::assertInstanceOf(WebhookDelivered::class, $events->events[0]);
        self::assertSame(['webhooks.test'], array_values(array_unique($resolver->asked)));

        [$request] = $this->received;
        self::assertSame("webhooks.test:{$this->port}", $request['host']);
        self::assertSame("127.0.0.1:{$this->port}", $request['local']);

        new StandardWebhookVerifier([SignatureTest::SECRET])->verify(
            new ServerRequest('POST', '/hooks', $request['headers'], $request['body']),
        );
    }

    public function test_without_the_private_network_flag_nothing_reaches_the_receiver(): void
    {
        [$worker, $queue, $events] = $this->worker('/hooks', allowPrivateNetworks: false);

        $worker->processNext();

        self::assertSame([], $this->received);
        self::assertSame(1, $queue->acked);
        self::assertSame(WebhookFailure::Refused, $events->events[0]->reason ?? null);
    }

    public function test_a_302_on_the_wire_is_not_followed(): void
    {
        [$worker, $queue] = $this->worker('/redirect', allowPrivateNetworks: true);

        $worker->processNext();

        self::assertSame(['/redirect'], array_column($this->received, 'path'));
        self::assertSame([5], $queue->releaseDelays);
    }
}
