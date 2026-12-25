<?php

/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\NotifyBundle\Tests\Mercure;

use Austral\AdminBundle\Event\AdminHttpEvent;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use Austral\NotifyBundle\Tests\Fixtures\RecordingTokenFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Mercure: topics, publication, cookie of the subscriber and active subscriptions, for both protocols of the hub.
 */
#[CoversClass(Mercure::class)]
final class MercureTest extends TestCase
{
  /**
   * topicProvider
   *
   * @return iterable<string, array{string|null, string|null, string, string}>
   */
  public static function topicProvider(): iterable
  {
    yield 'host of the request' => ['example.com', null, 'admin/pages/12', 'https://example.com/admin/pages/12'];
    yield 'leading slash' => ['example.com', null, '/admin', 'https://example.com/admin'];
    yield 'configured domain' => ['example.com', 'austral.example', 'admin', 'https://austral.example/admin'];
    yield 'configured domain without request' => [null, 'austral.example/', 'admin', 'https://austral.example/admin'];
    yield 'IRI kept' => ['example.com', 'austral.example', 'https://other.example/topic', 'https://other.example/topic'];
    yield 'IRI without domain' => [null, null, 'urn://topic', 'urn://topic'];
  }

  /**
   * testTopic
   *
   * @param string|null $host     host of the main request
   * @param string|null $domain   austral_notify.mercure.domain
   * @param string      $topic
   * @param string      $expected
   *
   * @return void
   */
  #[DataProvider('topicProvider')]
  public function testTopic(?string $host, ?string $domain, string $topic, string $expected): void
  {
    self::assertSame($expected, MercureFactory::create(host: $host, domain: $domain)->topic($topic));
  }

  /**
   * testTopicWithoutDomainNorRequest
   *
   * @return void
   */
  public function testTopicWithoutDomainNorRequest(): void
  {
    $this->expectException(\LogicException::class);
    MercureFactory::create(host: null)->topic('admin');
  }

  /**
   * testContexts
   *
   * @return void
   */
  public function testContexts(): void
  {
    $mercure = MercureFactory::create(contexts: [Mercure::CONTEXT_ADMIN]);
    self::assertTrue($mercure->isEnabled());
    self::assertSame([Mercure::CONTEXT_ADMIN], $mercure->getContexts());
    self::assertTrue($mercure->isContextEnabled(Mercure::CONTEXT_ADMIN));
    self::assertFalse($mercure->isContextEnabled(Mercure::CONTEXT_WEBSITE));
    self::assertSame(Mercure::CONTEXT_ADMIN, $mercure->contextOf(new AdminHttpEvent()));
    self::assertNull($mercure->contextOf(new \stdClass()));

    self::assertNull(MercureFactory::create(contexts: [Mercure::CONTEXT_WEBSITE])->contextOf(new AdminHttpEvent()));

    $disabled = MercureFactory::create(enabled: false);
    self::assertFalse($disabled->isEnabled());
    self::assertFalse($disabled->isContextEnabled(Mercure::CONTEXT_ADMIN));
    self::assertNull($disabled->contextOf(new AdminHttpEvent()));
  }

  /**
   * testSubscriptionsEnabled
   *
   * @return void
   */
  public function testSubscriptionsEnabled(): void
  {
    self::assertFalse(MercureFactory::create()->isSubscriptionsEnabled());
    self::assertTrue(MercureFactory::create(subscriptions: true)->isSubscriptionsEnabled());
    self::assertFalse(MercureFactory::create(enabled: false, subscriptions: true)->isSubscriptionsEnabled());
  }

  /**
   * testPublish
   *
   * @return void
   */
  public function testPublish(): void
  {
    $hub = new RecordingHub();
    $mercure = MercureFactory::create($hub);
    self::assertSame($hub, $mercure->getHub());

    self::assertTrue($mercure->publish('admin', ['type' => 'reload', 'url' => 'current']));
    self::assertTrue($mercure->publish(['admin', 'https://other.example/user/1'], ['type' => 'refresh'], false, 'austral'));

    self::assertCount(2, $hub->updates);
    self::assertSame(['https://example.com/admin'], $hub->updates[0]->getTopics());
    self::assertSame('{"type":"reload","url":"current"}', $hub->updates[0]->getData());
    self::assertTrue($hub->updates[0]->isPrivate(), 'Private by default');
    self::assertNull($hub->updates[0]->getType());
    self::assertSame(['https://example.com/admin', 'https://other.example/user/1'], $hub->updates[1]->getTopics());
    self::assertFalse($hub->updates[1]->isPrivate());
    self::assertSame('austral', $hub->updates[1]->getType());
  }

  /**
   * testPublishDisabled
   *
   * @return void
   */
  public function testPublishDisabled(): void
  {
    $hub = new RecordingHub();
    self::assertFalse(MercureFactory::create($hub, enabled: false)->publish('admin', ['type' => 'reload']));
    self::assertSame([], $hub->updates);
  }

  /**
   * testWithoutHub
   * Mercure disabled in an application without hub.
   *
   * @return void
   */
  public function testWithoutHub(): void
  {
    $mercure = new Mercure(null, null, new RequestStack(), enabled: false);

    self::assertFalse($mercure->publish('admin', ['type' => 'reload']));
    self::assertSame([], $mercure->subscriptions('admin'));
    self::assertFalse($mercure->deauthorize(new Request(), new Response()));

    $this->expectException(\LogicException::class);
    $mercure->getHub();
  }

  /**
   * testPublishErrorOfTheHub
   *
   * @return void
   */
  public function testPublishErrorOfTheHub(): void
  {
    $logger = new RecordingLogger();
    $mercure = MercureFactory::create(new RecordingHub(failure: new \RuntimeException('Hub down')), logger: $logger);

    self::assertFalse($mercure->publish('admin', ['type' => 'reload']));
    self::assertSame([LogLevel::ERROR], $logger->levels());
    self::assertSame('Hub down', $logger->records[0]['context']['message']);
  }

  /**
   * testPublishWithoutDomain
   *
   * @return void
   */
  public function testPublishWithoutDomain(): void
  {
    $hub = new RecordingHub();
    $logger = new RecordingLogger();

    self::assertFalse(MercureFactory::create($hub, host: null, logger: $logger)->publish('admin', ['type' => 'reload']));
    self::assertSame([], $hub->updates);
    self::assertSame([LogLevel::ERROR], $logger->levels());
  }

  /**
   * testPublishDataThatCannotBeEncoded
   *
   * @return void
   */
  public function testPublishDataThatCannotBeEncoded(): void
  {
    $hub = new RecordingHub();
    self::assertFalse(MercureFactory::create($hub)->publish('admin', ['value' => \NAN]));
    self::assertSame([], $hub->updates);
  }

  /**
   * testTopicsOfTheRequest
   *
   * @return void
   */
  public function testTopicsOfTheRequest(): void
  {
    $mercure = MercureFactory::create(subscriptions: true);
    self::assertNull($mercure->getContext());
    self::assertNull($mercure->getTabId());

    self::assertSame($mercure, $mercure->startContext(Mercure::CONTEXT_ADMIN, 'tab-1'));
    self::assertSame(Mercure::CONTEXT_ADMIN, $mercure->getContext());
    self::assertSame('tab-1', $mercure->getTabId());

    self::assertSame($mercure, $mercure->subscribe('admin', $mercure->tabTopic(Mercure::CONTEXT_ADMIN, '12', 'tab-1'), '/admin', 'https://other.example/topic'));
    self::assertSame($mercure, $mercure->watchSubscriptions('admin/pages/12'));
    self::assertSame(['https://example.com/admin', 'https://example.com/admin/user/12/tab/tab-1', 'https://other.example/topic'], $mercure->getTopics());

    $mercure->reset();
    self::assertSame([], $mercure->getTopics());
    self::assertNull($mercure->getContext());
    self::assertNull($mercure->getTabId());
    self::assertSame('https://example.com/.well-known/mercure', $mercure->subscribeUrl(), 'Watched topics reset');
  }

  /**
   * testUserAndTabTopics
   * The topics of a user are under the topic of the context, the tab under the topic of the user; the ids are
   * percent-encoded. The context is given: no request is needed.
   *
   * @return void
   */
  public function testUserAndTabTopics(): void
  {
    $mercure = MercureFactory::create(host: null);
    self::assertSame('admin/user/12', $mercure->userTopic(Mercure::CONTEXT_ADMIN, '12'));
    self::assertSame('website/user/12', $mercure->userTopic(Mercure::CONTEXT_WEBSITE, '12'));
    self::assertSame('admin/user/12/tab/1b4e28ba-2fa1-41d2-883f-0016d3cca427', $mercure->tabTopic(Mercure::CONTEXT_ADMIN, '12', '1b4e28ba-2fa1-41d2-883f-0016d3cca427'));
    self::assertSame('website/user/12/tab/tab-1', $mercure->tabTopic(Mercure::CONTEXT_WEBSITE, '12', 'tab-1'));
    self::assertSame('admin/user/a%2Fb%20c', $mercure->userTopic(Mercure::CONTEXT_ADMIN, 'a/b c'));
    self::assertSame('admin/user/a%2Fb/tab/x%2F..%2Fy', $mercure->tabTopic(Mercure::CONTEXT_ADMIN, 'a/b', 'x/../y'));
    self::assertStringStartsWith($mercure->userTopic(Mercure::CONTEXT_ADMIN, '12').'/', $mercure->tabTopic(Mercure::CONTEXT_ADMIN, '12', 'tab-1'));
    self::assertStringStartsWith(Mercure::CONTEXT_ADMIN.'/', $mercure->userTopic(Mercure::CONTEXT_ADMIN, '12'));
    self::assertNotSame($mercure->userTopic(Mercure::CONTEXT_ADMIN, '12'), $mercure->userTopic(Mercure::CONTEXT_WEBSITE, '12'), 'A user of the website does not receive the updates of the admin');
    self::assertSame('https://example.com/admin/user/12/tab/tab-1', MercureFactory::create()->topic($mercure->tabTopic(Mercure::CONTEXT_ADMIN, '12', 'tab-1')));
  }

  /**
   * testUnknownContextOfAUserTopic
   *
   * @return void
   */
  public function testUnknownContextOfAUserTopic(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The Mercure context "api" is unknown');
    MercureFactory::create()->tabTopic('api', '12', 'tab-1');
  }

  /**
   * testDeauthorize
   * The cookie of the subscriber (name of the cookie of the hub) is cleared, whether the request has it or not.
   *
   * @return void
   */
  public function testDeauthorize(): void
  {
    $mercure = MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()));

    $response = new Response();
    self::assertTrue($mercure->deauthorize(Request::create('https://example.com/admin'), $response));
    self::assertCount(1, $response->headers->getCookies(), 'Cleared without the cookie in the request');

    $response = new Response();
    self::assertTrue($mercure->deauthorize(Request::create('https://example.com/admin', cookies: ['__Secure-mercure_access_token' => 'token']), $response));
    $cookies = $response->headers->getCookies();
    self::assertCount(1, $cookies);
    self::assertSame('__Secure-mercure_access_token', $cookies[0]->getName());
    self::assertTrue($cookies[0]->isCleared());
    self::assertTrue($cookies[0]->isSecure());
    self::assertTrue($cookies[0]->isHttpOnly());
  }

  /**
   * testSubscribeWithoutDomain
   *
   * @return void
   */
  public function testSubscribeWithoutDomain(): void
  {
    $this->expectException(\LogicException::class);
    MercureFactory::create(host: null)->subscribe('admin');
  }

  /**
   * testWatchSubscriptionsDisabled
   *
   * @return void
   */
  public function testWatchSubscriptionsDisabled(): void
  {
    $mercure = MercureFactory::create(host: null);
    // Without the subscriptions of the hub, nothing is watched (and the domain is not needed)
    self::assertSame($mercure, $mercure->watchSubscriptions('admin/pages/12'));
    self::assertSame('https://example.com/.well-known/mercure', $mercure->subscribeUrl());
  }

  /**
   * testSubscribeUrl
   *
   * @return void
   */
  public function testSubscribeUrl(): void
  {
    $mercure = MercureFactory::create(subscriptions: true);
    $mercure->subscribe('admin')->watchSubscriptions('admin/pages/12');
    self::assertSame(
      'https://example.com/.well-known/mercure?match='.rawurlencode('https://example.com/admin')
        .'&match_urlpattern='.rawurlencode('/.well-known/mercure/subscriptions/exact/'.rawurlencode('https://example.com/admin/pages/12').'/:subscriber'),
      $mercure->subscribeUrl(),
    );

    $legacy = MercureFactory::create(new RecordingHub(ProtocolVersion::Legacy, publicUrl: 'https://example.com/hub?x=1'), subscriptions: true);
    $legacy->subscribe('admin')->watchSubscriptions('admin/pages/12');
    self::assertSame(
      'https://example.com/hub?x=1&topic='.rawurlencode('https://example.com/admin')
        .'&topic='.rawurlencode('/.well-known/mercure/subscriptions/'.rawurlencode('https://example.com/admin/pages/12').'/{subscriber}'),
      $legacy->subscribeUrl(),
    );
  }

  /**
   * testAuthorizeProtocolV1
   *
   * @return void
   */
  public function testAuthorizeProtocolV1(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(ProtocolVersion::V1, $factory), subscriptions: true);
    $mercure->subscribe('admin', 'user/1')->watchSubscriptions('admin/pages/12');
    $request = Request::create('https://example.com/admin');

    $mercure->authorize($request, ['user' => ['id' => '1']]);

    $cookie = $this->cookie($request);
    self::assertSame('__Secure-mercure_access_token', $cookie->getName());
    self::assertSame('token-1', $cookie->getValue());
    self::assertTrue($cookie->isHttpOnly());
    self::assertCount(1, $factory->tokens);
    self::assertEquals([new Grant([Grant::ACTION_SUBSCRIBE], [
      'exact' => ['https://example.com/admin', 'https://example.com/user/1'],
      'urlpattern' => ['/.well-known/mercure/subscriptions/exact/'.rawurlencode('https://example.com/admin/pages/12').'/:subscriber'],
    ], ['user' => ['id' => '1']])], $factory->tokens[0]['grants']);
    self::assertArrayNotHasKey('mercure', $factory->tokens[0]['claims']);
  }

  /**
   * testAuthorizeProtocolV1WithoutWatchedTopics
   *
   * @return void
   */
  public function testAuthorizeProtocolV1WithoutWatchedTopics(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(ProtocolVersion::V1, $factory));
    $mercure->subscribe('admin');
    $request = Request::create('https://example.com/admin');

    $mercure->authorize($request);

    $this->cookie($request);
    // A flat list of topics: matched as "exact" by the hub
    self::assertEquals([new Grant([Grant::ACTION_SUBSCRIBE], ['https://example.com/admin'])], $factory->tokens[0]['grants']);
  }

  /**
   * testAuthorizeLegacyProtocol
   *
   * @return void
   */
  public function testAuthorizeLegacyProtocol(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(ProtocolVersion::Legacy, $factory), subscriptions: true);
    $mercure->subscribe('admin')->watchSubscriptions('admin/pages/12');
    $request = Request::create('https://example.com/admin');

    $mercure->authorize($request, ['user' => ['id' => '1']]);

    $cookie = $this->cookie($request);
    self::assertSame('mercureAuthorization', $cookie->getName());
    self::assertEquals([new Grant([Grant::ACTION_SUBSCRIBE], [
      'https://example.com/admin',
      '/.well-known/mercure/subscriptions/'.rawurlencode('https://example.com/admin/pages/12').'/{subscriber}',
    ])], $factory->tokens[0]['grants']);
    self::assertSame(['payload' => ['user' => ['id' => '1']]], $factory->tokens[0]['claims']['mercure'] ?? null, 'The payload is a claim with the protocol 0.x');

    $request = Request::create('https://example.com/admin');
    $mercure->authorize($request);
    self::assertArrayNotHasKey('mercure', $factory->tokens[1]['claims']);
  }

  /**
   * testAuthorizeWithoutTokenFactory
   *
   * @return void
   */
  public function testAuthorizeWithoutTokenFactory(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    MercureFactory::create()->subscribe('admin')->authorize(Request::create('https://example.com/admin'));
  }

  /**
   * subscriptionsProvider
   *
   * @return iterable<string, array{ProtocolVersion, string}>
   */
  public static function subscriptionsProvider(): iterable
  {
    yield 'protocol 1.0' => [ProtocolVersion::V1, '/.well-known/mercure/subscriptions/exact/'];
    yield 'protocol 0.x' => [ProtocolVersion::Legacy, '/.well-known/mercure/subscriptions/'];
  }

  /**
   * testSubscriptions
   *
   * @param ProtocolVersion $protocol
   * @param string          $path     path of the subscriptions of a topic, before the topic
   *
   * @return void
   */
  #[DataProvider('subscriptionsProvider')]
  public function testSubscriptions(ProtocolVersion $protocol, string $path): void
  {
    $requests = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): ResponseInterface {
      $requests[] = [
        'method' => $method,
        'url' => $url,
        'authorization' => $options['normalized_headers']['authorization'][0] ?? null,
        'timeout' => $options['timeout'] ?? null,
        'max_duration' => $options['max_duration'] ?? null,
      ];

      return new MockResponse(json_encode(['subscriptions' => [
        ['subscriber' => 'urn:uuid:1', 'active' => true, 'payload' => ['user' => ['id' => '1']]],
        ['subscriber' => 'urn:uuid:2', 'active' => false, 'payload' => ['user' => ['id' => '2']]],
        ['subscriber' => 'urn:uuid:3'],
        ['active' => true],
        'invalid',
      ]], \JSON_THROW_ON_ERROR));
    });
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub($protocol, $factory), subscriptions: true, httpClient: $client);

    self::assertSame([
      ['subscriber' => 'urn:uuid:1', 'payload' => ['user' => ['id' => '1']]],
      ['subscriber' => 'urn:uuid:3', 'payload' => null],
    ], $mercure->subscriptions('admin/pages/12'));

    $topicPath = $path.rawurlencode('https://example.com/admin/pages/12');
    self::assertSame([[
      'method' => 'GET',
      'url' => 'http://mercure/.well-known/mercure'.substr($topicPath, \strlen('/.well-known/mercure')),
      'authorization' => 'Authorization: Bearer token-1',
      'timeout' => 2.0,
      'max_duration' => 3.0,
    ]], $requests, 'Short timeouts: the subscriptions are read during the request of a page');
    self::assertEquals([new Grant([Grant::ACTION_SUBSCRIBE], [$topicPath])], $factory->tokens[0]['grants']);
  }

  /**
   * testSubscriptionsNotRead
   *
   * @return void
   */
  public function testSubscriptionsNotRead(): void
  {
    $client = new MockHttpClient(static fn (): ResponseInterface => throw new \LogicException('No request expected'));
    $factory = new RecordingTokenFactory();

    self::assertSame([], MercureFactory::create(new RecordingHub(factory: $factory), subscriptions: false, httpClient: $client)->subscriptions('admin'), 'Subscriptions disabled');
    self::assertSame([], MercureFactory::create(new RecordingHub(factory: $factory), enabled: false, subscriptions: true, httpClient: $client)->subscriptions('admin'), 'Mercure disabled');
    self::assertSame([], MercureFactory::create(new RecordingHub(factory: $factory), subscriptions: true)->subscriptions('admin'), 'No HTTP client');
    self::assertSame([], MercureFactory::create(new RecordingHub(), subscriptions: true, httpClient: $client)->subscriptions('admin'), 'No token factory');
    self::assertSame(0, $client->getRequestsCount());
  }

  /**
   * errorProvider
   *
   * @return iterable<string, array{MockResponse}>
   */
  public static function errorProvider(): iterable
  {
    yield 'HTTP error' => [new MockResponse('', ['http_code' => 500])];
    yield 'invalid JSON' => [new MockResponse('{')];
  }

  /**
   * testSubscriptionsError
   *
   * @param MockResponse $response
   *
   * @return void
   */
  #[DataProvider('errorProvider')]
  public function testSubscriptionsError(MockResponse $response): void
  {
    $logger = new RecordingLogger();
    $mercure = MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()), subscriptions: true, httpClient: new MockHttpClient($response), logger: $logger);

    self::assertSame([], $mercure->subscriptions('admin'));
    self::assertSame([LogLevel::WARNING], $logger->levels());
  }

  /**
   * testSubscriptionsWithoutDomain
   *
   * @return void
   */
  public function testSubscriptionsWithoutDomain(): void
  {
    $logger = new RecordingLogger();
    $client = new MockHttpClient();
    $mercure = MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()), host: null, subscriptions: true, httpClient: $client, logger: $logger);

    self::assertSame([], $mercure->subscriptions('admin'));
    self::assertSame([LogLevel::WARNING], $logger->levels());
    self::assertSame(0, $client->getRequestsCount());
  }

  /**
   * cookie
   *
   * @param Request $request
   *
   * @return Cookie the cookie of the default hub, written on the response by symfony/mercure
   */
  private function cookie(Request $request): Cookie
  {
    $cookies = $request->attributes->get('_mercure_authorization_cookies');
    self::assertIsArray($cookies);
    self::assertArrayHasKey('', $cookies);
    self::assertInstanceOf(Cookie::class, $cookies['']);

    return $cookies[''];
  }
}
