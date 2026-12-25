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

namespace Austral\NotifyBundle\Tests\EventSubscriber;

use Austral\AdminBundle\Event\AdminHttpEvent;
use Austral\AdminBundle\Template\TemplateParameters;
use Austral\HttpBundle\Event\HttpEvent;
use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\HttpBundle\Handler\Interfaces\HttpHandlerInterface;
use Austral\NotifyBundle\EventSubscriber\MercureHttpSubscriber;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use Austral\NotifyBundle\Tests\Fixtures\RecordingTokenFactory;
use Austral\NotifyBundle\Tests\Fixtures\WebsiteHttpEvent;
use Austral\SecurityBundle\Entity\Interfaces\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface as SymfonyUserInterface;

/**
 * MercureHttpSubscriber: Mercure in the requests of the enabled contexts (HTTP events of http-bundle), only for the
 * users granted the access to the admin in the context "admin".
 */
#[CoversClass(MercureHttpSubscriber::class)]
final class MercureHttpSubscriberTest extends TestCase
{
  private const string TAB_ID = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';

  private const string IDENTIFIER = 'ada@example.com';

  /**
   * testSubscribedEvents
   *
   * @return void
   */
  public function testSubscribedEvents(): void
  {
    self::assertSame([
      HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST => ['onRequest', 512],
      HttpEventInterface::EVENT_AUSTRAL_HTTP_CONTROLLER => ['onController', -1024],
      HttpEventInterface::EVENT_AUSTRAL_HTTP_RESPONSE => ['onResponse', 0],
      WebsiteHttpEvent::EVENT_AUSTRAL_HTTP_REQUEST => ['onRequest', 512],
      WebsiteHttpEvent::EVENT_AUSTRAL_HTTP_CONTROLLER => ['onController', -1024],
      WebsiteHttpEvent::EVENT_AUSTRAL_HTTP_RESPONSE => ['onResponse', 0],
    ], MercureHttpSubscriber::getSubscribedEvents());
    self::assertSame(UserInterface::ROLE_ADMIN_ACCESS, MercureHttpSubscriber::ADMIN_ROLE, 'Role of the admin of security-bundle');
  }

  /**
   * testRequestOfAnEnabledContext
   *
   * @return void
   */
  public function testRequestOfAnEnabledContext(): void
  {
    $mercure = MercureFactory::create();

    $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null))->onRequest($this->event(self::TAB_ID));

    $id = hash('sha256', self::IDENTIFIER);
    self::assertSame(Mercure::CONTEXT_ADMIN, $mercure->getContext());
    self::assertSame(self::TAB_ID, $mercure->getTabId(), 'The id of the tab of the request header is kept');
    self::assertSame([
      'https://example.com/admin',
      "https://example.com/admin/user/{$id}",
      "https://example.com/admin/user/{$id}/tab/".self::TAB_ID,
    ], $mercure->getTopics());
  }

  /**
   * testRequestWithoutValidTabId
   *
   * @return void
   */
  public function testRequestWithoutValidTabId(): void
  {
    $id = hash('sha256', self::IDENTIFIER);
    foreach ([null, 'not-a-uuid'] as $header)
    {
      $mercure = MercureFactory::create();
      $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null))->onRequest($this->event($header));

      $tabId = $mercure->getTabId();
      self::assertNotNull($tabId);
      self::assertNotSame($header, $tabId);
      self::assertTrue(Uuid::isValid($tabId));
      self::assertSame([
        'https://example.com/admin',
        "https://example.com/admin/user/{$id}",
        "https://example.com/admin/user/{$id}/tab/{$tabId}",
      ], $mercure->getTopics());
    }
  }

  /**
   * adminNotGrantedProvider
   *
   * @return iterable<string, array{SymfonyUserInterface|null, bool|\Throwable|null, bool}>
   */
  public static function adminNotGrantedProvider(): iterable
  {
    $user = new InMemoryUser(self::IDENTIFIER, null);
    yield 'anonymous' => [null, true, true];
    yield 'no token storage' => [null, true, false];
    yield 'user without the role' => [$user, false, true];
    yield 'no authorization checker' => [$user, null, true];
    yield 'authorization checker throwing' => [$user, new \LogicException('No firewall'), true];
  }

  /**
   * testAdminNotGranted
   * Context "admin" without an authenticated user granted ROLE_ADMIN_ACCESS: no topic, no cookie, no template
   * parameter, no header.
   *
   * @param SymfonyUserInterface|null $user         user of the token
   * @param bool|\Throwable|null      $granted      answer of the authorization checker, null: no checker
   * @param bool                      $tokenStorage a token storage is given
   *
   * @return void
   */
  #[DataProvider('adminNotGrantedProvider')]
  public function testAdminNotGranted(?SymfonyUserInterface $user, bool|\Throwable|null $granted, bool $tokenStorage): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(factory: $factory));
    $subscriber = $this->subscriber($mercure, $user, $granted, tokenStorage: $tokenStorage);
    $event = $this->event(self::TAB_ID);

    $subscriber->onRequest($event);
    $subscriber->onController($event);

    self::assertNull($mercure->getContext());
    self::assertNull($mercure->getTabId());
    self::assertSame([], $mercure->getTopics());
    self::assertSame([], $factory->tokens, 'No cookie');
    self::assertFalse($event->getKernelEvent()?->getRequest()->attributes->has('_mercure_authorization_cookies'));
    self::assertFalse($event->getHandler()?->getTemplateParameters()?->hasParameter('mercure') ?? true);

    $response = $this->responseEvent();
    $subscriber->onResponse($this->event(self::TAB_ID, kernelEvent: $response));
    self::assertFalse($response->getResponse()->headers->has(Mercure::TAB_HEADER));
    $cookies = $response->getResponse()->headers->getCookies();
    self::assertCount(1, $cookies, 'The cookie is cleared even when the request does not have it');
    self::assertTrue($cookies[0]->isCleared());
  }

  /**
   * testCookieClearedWhenNotGranted
   * Context "admin" without an authenticated user granted ROLE_ADMIN_ACCESS: the cookie of the subscriber is cleared
   * on the response, and nothing else is set.
   *
   * @param SymfonyUserInterface|null $user         user of the token
   * @param bool|\Throwable|null      $granted      answer of the authorization checker, null: no checker
   * @param bool                      $tokenStorage a token storage is given
   *
   * @return void
   */
  #[DataProvider('adminNotGrantedProvider')]
  public function testCookieClearedWhenNotGranted(?SymfonyUserInterface $user, bool|\Throwable|null $granted, bool $tokenStorage): void
  {
    $mercure = MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()));
    $subscriber = $this->subscriber($mercure, $user, $granted, tokenStorage: $tokenStorage);
    $subscriber->onRequest($this->event(self::TAB_ID));

    $response = $this->responseEvent(['__Secure-mercure_access_token' => 'token of the previous user']);
    $subscriber->onResponse($this->event(self::TAB_ID, kernelEvent: $response));

    $cookies = $response->getResponse()->headers->getCookies();
    self::assertCount(1, $cookies);
    self::assertSame('__Secure-mercure_access_token', $cookies[0]->getName());
    self::assertTrue($cookies[0]->isCleared());
    self::assertSame('/.well-known/mercure', $cookies[0]->getPath(), 'Path of the cookie of symfony/mercure');
    self::assertFalse($response->getResponse()->headers->has(Mercure::TAB_HEADER));
  }

  /**
   * testCookieNameOfTheLegacyProtocol
   *
   * @return void
   */
  public function testCookieNameOfTheLegacyProtocol(): void
  {
    $mercure = MercureFactory::create(new RecordingHub(ProtocolVersion::Legacy, new RecordingTokenFactory()));
    $subscriber = $this->subscriber($mercure, null);

    $response = $this->responseEvent();
    $subscriber->onResponse($this->event(self::TAB_ID, kernelEvent: $response));
    $cookies = $response->getResponse()->headers->getCookies();
    self::assertCount(1, $cookies);
    self::assertSame('mercureAuthorization', $cookies[0]->getName());
    self::assertTrue($cookies[0]->isCleared());
  }

  /**
   * testCookieKept
   * The cookie is not cleared for a user granted the access to the admin, for a visitor of the website, for a context
   * not enabled or with Mercure disabled.
   *
   * @return void
   */
  public function testCookieKept(): void
  {
    $cookies = ['__Secure-mercure_access_token' => 'token'];
    $hub = new RecordingHub(factory: new RecordingTokenFactory());
    $cases = [
      'granted' => [MercureFactory::create($hub), new InMemoryUser(self::IDENTIFIER, null), null],
      'website' => [MercureFactory::create($hub, contexts: [Mercure::CONTEXT_WEBSITE]), null, $this->websiteEvent()],
      'context not enabled' => [MercureFactory::create($hub, contexts: [Mercure::CONTEXT_WEBSITE]), null, null],
      'Mercure disabled' => [MercureFactory::create($hub, enabled: false), null, null],
      'other context' => [MercureFactory::create($hub), null, new class extends HttpEvent {}],
    ];
    foreach ($cases as $name => [$mercure, $user, $event])
    {
      $subscriber = $this->subscriber($mercure, $user);
      $subscriber->onRequest($this->event(self::TAB_ID, null === $event ? null : clone $event));
      $response = $this->responseEvent($cookies);
      $subscriber->onResponse($this->event(self::TAB_ID, null === $event ? null : clone $event, $response));
      self::assertSame([], $response->getResponse()->headers->getCookies(), $name);
    }
  }

  /**
   * testCookieNotCleared
   * An error of symfony/mercure (a cookie name prefixed "__Secure-" with a hub over HTTP) is logged.
   *
   * @return void
   */
  public function testCookieNotCleared(): void
  {
    $logger = new RecordingLogger();
    $mercure = MercureFactory::create(new RecordingHub(publicUrl: 'http://example.com/.well-known/mercure'), logger: $logger);
    $response = new Response();

    self::assertFalse($mercure->deauthorize(Request::create('https://example.com/admin', cookies: ['__Secure-mercure_access_token' => 'token']), $response));
    self::assertSame([], $response->headers->getCookies());
    self::assertSame([LogLevel::WARNING], $logger->levels());
  }

  /**
   * testRoleChecked
   *
   * @return void
   */
  public function testRoleChecked(): void
  {
    $checker = $this->createMock(AuthorizationCheckerInterface::class);
    $checker->expects(self::once())->method('isGranted')->with(MercureHttpSubscriber::ADMIN_ROLE)->willReturn(true);
    $mercure = MercureFactory::create();

    new MercureHttpSubscriber($mercure, $this->tokenStorage(new InMemoryUser(self::IDENTIFIER, null)), null, $checker)->onRequest($this->event(self::TAB_ID));

    self::assertSame(Mercure::CONTEXT_ADMIN, $mercure->getContext());
  }

  /**
   * testRequestNotChanged
   * Another context, a context not enabled or Mercure disabled: nothing is done.
   *
   * @return void
   */
  public function testRequestNotChanged(): void
  {
    $cases = [
      'context not enabled' => [MercureFactory::create(contexts: [Mercure::CONTEXT_WEBSITE]), $this->event(self::TAB_ID)],
      'Mercure disabled' => [MercureFactory::create(enabled: false), $this->event(self::TAB_ID)],
      'other context' => [MercureFactory::create(), $this->event(self::TAB_ID, new class extends HttpEvent {})],
      'no kernel event' => [MercureFactory::create(), new AdminHttpEvent()],
    ];
    foreach ($cases as $name => [$mercure, $event])
    {
      $subscriber = $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null));
      $subscriber->onRequest($event);
      $subscriber->onController($event);
      self::assertNull($mercure->getContext(), $name);
      self::assertSame([], $mercure->getTopics(), $name);
      $request = $event->getKernelEvent()?->getRequest();
      self::assertFalse(null !== $request && $request->attributes->has('_mercure_authorization_cookies'), $name);
      self::assertFalse($event->getHandler()?->getTemplateParameters()?->hasParameter('mercure') ?? false, $name);

      $response = $this->responseEvent();
      $subscriber->onResponse($this->event(self::TAB_ID, kernelEvent: $response));
      self::assertFalse($response->getResponse()->headers->has(Mercure::TAB_HEADER), $name);
    }
  }

  /**
   * testRequestWithoutDomain
   *
   * @return void
   */
  public function testRequestWithoutDomain(): void
  {
    $logger = new RecordingLogger();
    $mercure = MercureFactory::create(host: null);

    $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null), logger: $logger)->onRequest($this->event(self::TAB_ID));

    self::assertNull($mercure->getContext());
    self::assertNull($mercure->getTabId());
    self::assertSame([LogLevel::WARNING], $logger->levels());
  }

  /**
   * testController
   *
   * @return void
   */
  public function testController(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(factory: $factory));
    $subscriber = $this->subscriber($mercure, $this->user('#ff0000'));
    $event = $this->event(self::TAB_ID);
    $templateParameters = $event->getHandler()?->getTemplateParameters();
    self::assertNotNull($templateParameters);
    $templateParameters->addParameters('mercure', ['deployment' => false]);

    $subscriber->onRequest($event);
    $subscriber->onController($event);

    $payload = ['user' => ['id' => '12', 'name' => 'ada Lovelace', 'initial' => 'AL', 'color' => '#ff0000']];
    self::assertEquals([new Grant([Grant::ACTION_SUBSCRIBE], [
      'https://example.com/admin',
      'https://example.com/admin/user/12',
      'https://example.com/admin/user/12/tab/'.self::TAB_ID,
    ], $payload)], $factory->tokens[0]['grants'] ?? null);
    self::assertNotNull($event->getKernelEvent()?->getRequest()->attributes->get('_mercure_authorization_cookies'));
    self::assertSame([
      'deployment' => false,
      'url' => $mercure->subscribeUrl(),
      'tabId' => self::TAB_ID,
      'user' => '12',
    ], $templateParameters->getParameter('mercure'), 'Merged with the parameters of the bridges');
  }

  /**
   * testUserOutsideSecurityBundle
   * The identifier of the user is never given to the other subscribers: its SHA-256 hash, without name.
   *
   * @return void
   */
  public function testUserOutsideSecurityBundle(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(factory: $factory));
    $subscriber = $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null));
    $event = $this->event(self::TAB_ID);

    $subscriber->onRequest($event);
    $subscriber->onController($event);

    $id = hash('sha256', self::IDENTIFIER);
    $grant = $factory->tokens[0]['grants'][0] ?? null;
    self::assertInstanceOf(Grant::class, $grant);
    self::assertSame(['user' => ['id' => $id, 'name' => null, 'initial' => null, 'color' => null]], $grant->payload);
    self::assertStringNotContainsString(self::IDENTIFIER, json_encode([$grant->topics, $grant->payload], \JSON_THROW_ON_ERROR));
    self::assertStringNotContainsString(rawurlencode(self::IDENTIFIER), $mercure->subscribeUrl());
    self::assertSame($id, ($event->getHandler()?->getTemplateParameters()?->getParameter('mercure') ?? [])['user'] ?? null);
  }

  /**
   * testUserWithoutName
   *
   * @return void
   */
  public function testUserWithoutName(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(factory: $factory));
    $user = $this->createStub(UserInterface::class);
    $user->method('getId')->willReturn('12');
    $user->method('getUsername')->willReturn('éloïse');
    $subscriber = $this->subscriber($mercure, $user);
    $event = $this->event(self::TAB_ID);

    $subscriber->onRequest($event);
    $subscriber->onController($event);

    self::assertSame(
      ['user' => ['id' => '12', 'name' => 'éloïse', 'initial' => 'É', 'color' => null]],
      $factory->tokens[0]['grants'][0]->payload ?? null,
    );
  }

  /**
   * colorProvider
   *
   * @return iterable<string, array{string|null, string|null}>
   */
  public static function colorProvider(): iterable
  {
    yield '#rrggbb' => ['#a1B2c3', '#a1B2c3'];
    yield '#rgb' => ['#F00', '#F00'];
    yield 'none' => [null, null];
    yield 'empty' => ['', null];
    yield 'name' => ['red', null];
    yield 'without #' => ['ff0000', null];
    yield 'too long' => ['#ff00000', null];
    yield 'alpha' => ['#ff000080', null];
    yield 'not hexadecimal' => ['#ggg', null];
    yield 'injection' => ['#fff;background:url(https://example.com)', null];
    yield 'new line' => ["#fff\n", null];
  }

  /**
   * testColor
   * The color of the avatar is given to the other subscribers only as #rgb or #rrggbb.
   *
   * @param string|null $color    avatar color of the user
   * @param string|null $expected color of the payload
   *
   * @return void
   */
  #[DataProvider('colorProvider')]
  public function testColor(?string $color, ?string $expected): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(factory: $factory));
    $subscriber = $this->subscriber($mercure, $this->user($color));
    $event = $this->event(self::TAB_ID);

    $subscriber->onRequest($event);
    $subscriber->onController($event);

    $payload = $factory->tokens[0]['grants'][0]->payload ?? null;
    self::assertIsArray($payload);
    self::assertIsArray($payload['user'] ?? null);
    self::assertSame($expected, $payload['user']['color'] ?? null);
  }

  /**
   * testWebsiteAnonymous
   * Context "website": an anonymous visitor receives the topic of the context, without user nor authorization
   * checker.
   *
   * @return void
   */
  public function testWebsiteAnonymous(): void
  {
    $factory = new RecordingTokenFactory();
    $mercure = MercureFactory::create(new RecordingHub(factory: $factory), contexts: [Mercure::CONTEXT_WEBSITE]);
    $subscriber = new MercureHttpSubscriber($mercure);
    $event = $this->event(self::TAB_ID, $this->websiteEvent());

    $subscriber->onRequest($event);
    self::assertSame(Mercure::CONTEXT_WEBSITE, $mercure->getContext());
    self::assertSame(self::TAB_ID, $mercure->getTabId());
    self::assertSame(['https://example.com/website'], $mercure->getTopics(), 'No user topic, no tab topic without user');

    $subscriber->onController($event);
    self::assertEquals([new Grant([Grant::ACTION_SUBSCRIBE], ['https://example.com/website'])], $factory->tokens[0]['grants'] ?? null, 'Cookie without user');
    self::assertSame([
      'url' => $mercure->subscribeUrl(),
      'tabId' => self::TAB_ID,
      'user' => null,
    ], $event->getHandler()?->getTemplateParameters()?->getParameter('mercure'));

    $response = $this->responseEvent();
    $subscriber->onResponse($this->event(self::TAB_ID, kernelEvent: $response));
    self::assertSame(self::TAB_ID, $response->getResponse()->headers->get(Mercure::TAB_HEADER));
  }

  /**
   * testWebsiteEvents
   * The events of the website, dispatched under the names of the constants of their class (HttpListener of http-bundle:
   * $httpEvent::EVENT_AUSTRAL_HTTP_REQUEST...), reach the subscriber.
   *
   * @return void
   */
  public function testWebsiteEvents(): void
  {
    $mercure = MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()), contexts: [Mercure::CONTEXT_WEBSITE]);
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new MercureHttpSubscriber($mercure));
    $event = $this->event(self::TAB_ID, $this->websiteEvent());

    $dispatcher->dispatch($event, $event::EVENT_AUSTRAL_HTTP_REQUEST);
    self::assertSame(Mercure::CONTEXT_WEBSITE, $mercure->getContext());

    $dispatcher->dispatch($event, $event::EVENT_AUSTRAL_HTTP_CONTROLLER);
    self::assertIsArray($event->getHandler()?->getTemplateParameters()?->getParameter('mercure'));

    $response = $this->responseEvent();
    $event->setKernelEvent($response);
    $dispatcher->dispatch($event, $event::EVENT_AUSTRAL_HTTP_RESPONSE);
    self::assertSame(self::TAB_ID, $response->getResponse()->headers->get(Mercure::TAB_HEADER));
  }

  /**
   * testWebsiteUser
   * Context "website": a logged in user receives its topics, without role nor authorization checker.
   *
   * @return void
   */
  public function testWebsiteUser(): void
  {
    $mercure = MercureFactory::create(contexts: [Mercure::CONTEXT_WEBSITE]);

    $this->subscriber($mercure, $this->user(null), null)->onRequest($this->event(self::TAB_ID, $this->websiteEvent()));

    self::assertSame([
      'https://example.com/website',
      'https://example.com/website/user/12',
      'https://example.com/website/user/12/tab/'.self::TAB_ID,
    ], $mercure->getTopics());
  }

  /**
   * testControllerError
   *
   * @return void
   */
  public function testControllerError(): void
  {
    $logger = new RecordingLogger();
    // No token factory: the cookie cannot be created
    $mercure = MercureFactory::create();
    $subscriber = $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null), logger: $logger);
    $event = $this->event(self::TAB_ID);

    $subscriber->onRequest($event);
    $subscriber->onController($event);

    self::assertSame([LogLevel::ERROR], $logger->levels());
    self::assertFalse($event->getHandler()?->getTemplateParameters()?->hasParameter('mercure') ?? true);
  }

  /**
   * testResponse
   *
   * @return void
   */
  public function testResponse(): void
  {
    $mercure = MercureFactory::create();
    $subscriber = $this->subscriber($mercure, new InMemoryUser(self::IDENTIFIER, null));
    $subscriber->onRequest($this->event(self::TAB_ID));

    $response = $this->responseEvent();
    $subscriber->onResponse($this->event(self::TAB_ID, kernelEvent: $response));
    self::assertSame(self::TAB_ID, $response->getResponse()->headers->get(Mercure::TAB_HEADER));

    // Not a response event: nothing to do
    $subscriber->onResponse($this->event(self::TAB_ID));
  }

  /**
   * subscriber
   *
   * @param Mercure                   $mercure
   * @param SymfonyUserInterface|null $user         user of the token, null: anonymous
   * @param bool|\Throwable|null      $granted      answer of the authorization checker for ADMIN_ROLE, null: no checker
   * @param RecordingLogger|null      $logger
   * @param bool                      $tokenStorage a token storage is given
   *
   * @return MercureHttpSubscriber
   */
  private function subscriber(
    Mercure $mercure,
    ?SymfonyUserInterface $user = null,
    bool|\Throwable|null $granted = true,
    ?RecordingLogger $logger = null,
    bool $tokenStorage = true,
  ): MercureHttpSubscriber {
    $checker = null;
    if (null !== $granted)
    {
      $checker = $this->createStub(AuthorizationCheckerInterface::class);
      if ($granted instanceof \Throwable)
      {
        $checker->method('isGranted')->willThrowException($granted);
      }
      else
      {
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $granted && MercureHttpSubscriber::ADMIN_ROLE === $attribute);
      }
    }
    $storage = null;
    if ($tokenStorage)
    {
      $storage = null === $user ? new TokenStorage() : $this->tokenStorage($user);
    }

    return new MercureHttpSubscriber($mercure, $storage, $logger, $checker);
  }

  /**
   * user
   * A user of security-bundle: id 12, Ada Lovelace.
   *
   * @param string|null $color avatar color
   *
   * @return UserInterface
   */
  private function user(?string $color): UserInterface
  {
    $user = $this->createStub(UserInterface::class);
    $user->method('getId')->willReturn('12');
    $user->method('getFirstname')->willReturn('ada');
    $user->method('getLastname')->willReturn('Lovelace');
    $user->method('getUsername')->willReturn('ada');
    $user->method('getAvatarColor')->willReturn($color);

    return $user;
  }

  /**
   * websiteEvent
   * HTTP event of the context "website" (Mercure::CONTEXTS), the class of website-bundle being an alias of
   * WebsiteHttpEvent (WebsiteHttpEvent::register()).
   *
   * @return HttpEvent<object>
   */
  private function websiteEvent(): HttpEvent
  {
    WebsiteHttpEvent::register();
    $event = new WebsiteHttpEvent();
    self::assertTrue(is_a($event, Mercure::CONTEXTS[Mercure::CONTEXT_WEBSITE]), 'Event of the context "website"');

    return $event;
  }

  /**
   * event
   *
   * @param string|null                     $tabId       header "austral-tab-uuid" of the request
   * @param HttpEvent<object>|null          $event       AdminHttpEvent by default
   * @param RequestEvent|ResponseEvent|null $kernelEvent a main RequestEvent by default
   *
   * @return HttpEventInterface<object>
   */
  private function event(?string $tabId, ?HttpEvent $event = null, RequestEvent|ResponseEvent|null $kernelEvent = null): HttpEventInterface
  {
    $request = Request::create('https://example.com/admin');
    if (null !== $tabId)
    {
      $request->headers->set(Mercure::TAB_HEADER, $tabId);
    }
    $handler = $this->createStub(HttpHandlerInterface::class);
    $handler->method('getTemplateParameters')->willReturn(new TemplateParameters());

    $event ??= new AdminHttpEvent();
    $event->setKernelEvent($kernelEvent ?? new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    $event->setHandler($handler);

    return $event;
  }

  /**
   * responseEvent
   *
   * @param array<string, string> $cookies cookies of the request
   *
   * @return ResponseEvent
   */
  private function responseEvent(array $cookies = []): ResponseEvent
  {
    return new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('https://example.com/admin', cookies: $cookies), HttpKernelInterface::MAIN_REQUEST, new Response());
  }

  /**
   * tokenStorage
   *
   * @param SymfonyUserInterface $user
   *
   * @return TokenStorage
   */
  private function tokenStorage(SymfonyUserInterface $user): TokenStorage
  {
    $tokenStorage = new TokenStorage();
    $tokenStorage->setToken(new UsernamePasswordToken($user, 'admin'));

    return $tokenStorage;
  }
}
