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

namespace Austral\NotifyBundle\Tests\Bridge\Admin\EventSubscriber;

use Austral\AdminBundle\Event\AdminHttpEvent;
use Austral\AdminBundle\Module\ModuleAction;
use Austral\AdminBundle\Routing\AdminRouteLoader;
use Austral\AdminBundle\Template\TemplateParameters;
use Austral\HttpBundle\Event\HttpEvent;
use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\HttpBundle\Handler\Interfaces\HttpHandlerInterface;
use Austral\NotifyBundle\Bridge\Admin\EventSubscriber\AdminMercureSubscriber;
use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\EventSubscriber\MercureHttpSubscriber;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use Austral\NotifyBundle\Tests\Fixtures\RecordingTokenFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\IdentityTranslator;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * AdminMercureSubscriber (bridge with admin-bundle): template parameter "mercure" of the pages of the admin, only
 * when MercureHttpSubscriber has started Mercure for the request in the context "admin".
 */
#[CoversClass(AdminMercureSubscriber::class)]
final class AdminMercureSubscriberTest extends TestCase
{
  private const string TEMPLATE = '@AustralNotify/admin/multi-user/multi-user.html.twig';

  private const string TAB_ID = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';

  private const array MESSAGES = [
    'deploymentStart' => 'notify.deployment.start',
    'deploymentStop' => 'notify.deployment.stop',
    'removed' => 'notify.remove.message',
    'backToList' => 'notify.remove.back',
    'close' => 'notify.banner.close',
  ];

  /**
   * testSubscribedEvents
   *
   * @return void
   */
  public function testSubscribedEvents(): void
  {
    self::assertSame(
      [HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST => ['onRequest', MercureHttpSubscriber::PRIORITY_REQUEST - 1]],
      AdminMercureSubscriber::getSubscribedEvents(),
    );
    [, $priority] = MercureHttpSubscriber::getSubscribedEvents()[HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST];
    self::assertLessThan($priority, AdminMercureSubscriber::getSubscribedEvents()[HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST][1], 'After MercureHttpSubscriber');
  }

  /**
   * testEditTopic
   *
   * @return void
   */
  public function testEditTopic(): void
  {
    self::assertSame('admin/pages/12', AdminMercureSubscriber::editTopic('/pages/', '12'));
    self::assertSame('admin/website/pages/a%2Fb', AdminMercureSubscriber::editTopic('website/pages', 'a/b'));
  }

  /**
   * testPageOfTheAdmin
   *
   * @return void
   */
  public function testPageOfTheAdmin(): void
  {
    $mercure = $this->started(MercureFactory::create());
    $deployment = $this->deployment($mercure);
    $event = $this->event([AdminRouteLoader::ATTRIBUTE_MODULE => 'pages', AdminRouteLoader::ATTRIBUTE_ACTION => ModuleAction::LIST]);
    $subscriber = $this->subscriber($mercure, $deployment);

    $subscriber->onRequest($event);
    self::assertSame(['deployment' => false, 'messages' => self::MESSAGES], $this->parameter($event));
    self::assertSame([], $mercure->getTopics(), 'No topic on a list');

    $deployment->start();
    $event = $this->event([]);
    $subscriber->onRequest($event);
    self::assertTrue($this->parameter($event)['deployment'] ?? null);
  }

  /**
   * testFormWithoutSubscriptions
   *
   * @return void
   */
  public function testFormWithoutSubscriptions(): void
  {
    $mercure = $this->started(MercureFactory::create());
    $event = $this->event($this->editAttributes());

    $this->subscriber($mercure)->onRequest($event);

    self::assertSame(['https://example.com/admin/pages/12'], $mercure->getTopics());
    self::assertArrayNotHasKey('presence', $this->parameter($event));
  }

  /**
   * testFormWithSubscriptions
   *
   * @return void
   */
  public function testFormWithSubscriptions(): void
  {
    $client = new MockHttpClient(new MockResponse(json_encode(['subscriptions' => [
      ['subscriber' => 'urn:uuid:1', 'active' => true, 'payload' => ['user' => ['id' => '1']]],
    ]], \JSON_THROW_ON_ERROR)));
    $mercure = $this->started(MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()), subscriptions: true, httpClient: $client));
    $event = $this->event($this->editAttributes());
    $parameters = $event->getHandler()?->getTemplateParameters();
    self::assertNotNull($parameters);
    $parameters->addParameters('mercure', ['url' => 'https://example.com/.well-known/mercure']);

    $this->subscriber($mercure)->onRequest($event);

    self::assertSame(['https://example.com/admin/pages/12'], $mercure->getTopics());
    self::assertStringContainsString('match_urlpattern=', $mercure->subscribeUrl(), 'Subscription events of the form watched');
    self::assertSame([
      'url' => 'https://example.com/.well-known/mercure',
      'deployment' => false,
      'messages' => self::MESSAGES,
      'presenceTemplate' => '<div data-notify-multi-user></div>',
      'presence' => [
        'subscriptions' => [['subscriber' => 'urn:uuid:1', 'payload' => ['user' => ['id' => '1']]]],
      ],
    ], $this->parameter($event));
  }

  /**
   * testPresenceTemplateOnEveryPage
   * With the active subscriptions, the notification of the users is given on every page of the admin (read once by
   * the scripts from the page loaded by the browser), the users only on a form.
   *
   * @return void
   */
  public function testPresenceTemplateOnEveryPage(): void
  {
    $mercure = $this->started(MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()), subscriptions: true));
    $event = $this->event([AdminRouteLoader::ATTRIBUTE_MODULE => 'pages', AdminRouteLoader::ATTRIBUTE_ACTION => ModuleAction::LIST]);

    $this->subscriber($mercure)->onRequest($event);

    self::assertSame(['deployment' => false, 'messages' => self::MESSAGES, 'presenceTemplate' => '<div data-notify-multi-user></div>'], $this->parameter($event));
  }

  /**
   * testPresenceTemplateError
   * An error of Twig is logged: the other parameters and the users of the form are kept.
   *
   * @return void
   */
  public function testPresenceTemplateError(): void
  {
    $logger = new RecordingLogger();
    $mercure = $this->started(MercureFactory::create(new RecordingHub(factory: new RecordingTokenFactory()), subscriptions: true));
    $event = $this->event($this->editAttributes());
    $subscriber = new AdminMercureSubscriber(
      $mercure,
      $this->deployment($mercure),
      new IdentityTranslator(),
      new Environment(new ArrayLoader([])),
      $logger,
    );

    $subscriber->onRequest($event);

    self::assertSame([LogLevel::WARNING], $logger->levels());
    self::assertSame(['deployment' => false, 'messages' => self::MESSAGES, 'presence' => ['subscriptions' => []]], $this->parameter($event));
  }

  /**
   * testFormError
   *
   * @return void
   */
  public function testFormError(): void
  {
    $logger = new RecordingLogger();
    $mercure = $this->started(MercureFactory::create(host: null));
    $event = $this->event($this->editAttributes());

    $this->subscriber($mercure, logger: $logger)->onRequest($event);

    self::assertSame([LogLevel::WARNING], $logger->levels());
    self::assertSame(['deployment' => false, 'messages' => self::MESSAGES], $this->parameter($event), 'The other parameters are kept');
  }

  /**
   * testNotChanged
   *
   * @return void
   */
  public function testNotChanged(): void
  {
    $cases = [
      'Mercure not started for the request (user not granted, context not enabled, Mercure disabled)' => [MercureFactory::create(), $this->event($this->editAttributes())],
      'Mercure started for the website' => [MercureFactory::create(contexts: [Mercure::CONTEXT_WEBSITE])->startContext(Mercure::CONTEXT_WEBSITE, self::TAB_ID), $this->event($this->editAttributes())],
      'not the admin' => [$this->started(MercureFactory::create()), $this->event($this->editAttributes(), new class extends HttpEvent {})],
    ];
    foreach ($cases as $name => [$mercure, $event])
    {
      $this->subscriber($mercure)->onRequest($event);
      self::assertFalse($event->getHandler()?->getTemplateParameters()?->hasParameter('mercure') ?? true, $name);
      self::assertSame([], $mercure->getTopics(), $name);
    }

    $this->subscriber($this->started(MercureFactory::create()))->onRequest(new AdminHttpEvent());
  }

  /**
   * testAfterMercureHttpSubscriber
   * With the dispatcher: the parameters are added only when MercureHttpSubscriber has started Mercure for a user
   * granted the access to the admin.
   *
   * @return void
   */
  public function testAfterMercureHttpSubscriber(): void
  {
    foreach ([true, false] as $granted)
    {
      $mercure = MercureFactory::create();
      $checker = $this->createStub(AuthorizationCheckerInterface::class);
      $checker->method('isGranted')->willReturn($granted);
      $tokenStorage = new TokenStorage();
      $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('ada@example.com', null), 'admin'));
      $dispatcher = new EventDispatcher();
      // Added first: the priorities give the order
      $dispatcher->addSubscriber($this->subscriber($mercure));
      $dispatcher->addSubscriber(new MercureHttpSubscriber($mercure, $tokenStorage, null, $checker));
      $event = $this->event($this->editAttributes());

      $dispatcher->dispatch($event, HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST);

      $name = $granted ? 'granted' : 'not granted';
      self::assertSame($granted, $event->getHandler()?->getTemplateParameters()?->hasParameter('mercure'), $name);
      self::assertSame($granted, \in_array('https://example.com/admin/pages/12', $mercure->getTopics(), true), $name);
    }
  }

  /**
   * testTemplateExists
   *
   * @return void
   */
  public function testTemplateExists(): void
  {
    self::assertFileExists(\dirname(__DIR__, 4).'/templates/admin/multi-user/multi-user.html.twig');
  }

  /**
   * subscriber
   *
   * @param Mercure              $mercure
   * @param Deployment|null      $deployment
   * @param RecordingLogger|null $logger
   *
   * @return AdminMercureSubscriber
   */
  private function subscriber(Mercure $mercure, ?Deployment $deployment = null, ?RecordingLogger $logger = null): AdminMercureSubscriber
  {
    return new AdminMercureSubscriber(
      $mercure,
      $deployment ?? $this->deployment($mercure),
      new IdentityTranslator(),
      new Environment(new ArrayLoader([self::TEMPLATE => '<div data-notify-multi-user></div>'])),
      $logger,
    );
  }

  /**
   * started
   * Mercure started for a request of the admin, as by MercureHttpSubscriber for a user granted the access.
   *
   * @param Mercure $mercure
   *
   * @return Mercure
   */
  private function started(Mercure $mercure): Mercure
  {
    return $mercure->startContext(Mercure::CONTEXT_ADMIN, self::TAB_ID);
  }

  /**
   * deployment
   *
   * @param Mercure $mercure
   *
   * @return Deployment
   */
  private function deployment(Mercure $mercure): Deployment
  {
    return new Deployment(new ArrayAdapter(), $mercure, str_repeat('k', Deployment::KEY_MIN_LENGTH));
  }

  /**
   * editAttributes
   *
   * @return array<string, string>
   */
  private function editAttributes(): array
  {
    return [AdminRouteLoader::ATTRIBUTE_MODULE => 'pages', AdminRouteLoader::ATTRIBUTE_ACTION => ModuleAction::EDIT, 'id' => '12'];
  }

  /**
   * event
   *
   * @param array<string, mixed>   $attributes attributes of the request
   * @param HttpEvent<object>|null $event      AdminHttpEvent by default
   *
   * @return HttpEventInterface<object>
   */
  private function event(array $attributes, ?HttpEvent $event = null): HttpEventInterface
  {
    $request = Request::create('https://example.com/admin/pages/12');
    $request->attributes->add($attributes);
    $handler = $this->createStub(HttpHandlerInterface::class);
    $handler->method('getTemplateParameters')->willReturn(new TemplateParameters());

    $event ??= new AdminHttpEvent();
    $event->setKernelEvent(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    $event->setHandler($handler);

    return $event;
  }

  /**
   * parameter
   *
   * @param HttpEventInterface<object> $event
   *
   * @return array<string, mixed> template parameter "mercure"
   */
  private function parameter(HttpEventInterface $event): array
  {
    $parameter = $event->getHandler()?->getTemplateParameters()?->getParameter('mercure');
    self::assertIsArray($parameter);

    return $parameter;
  }
}
