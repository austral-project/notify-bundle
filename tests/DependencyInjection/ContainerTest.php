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

namespace Austral\NotifyBundle\Tests\DependencyInjection;

use Austral\AdminBundle\Routing\AdminUrlGenerator;
use Austral\EmailBundle\Services\EmailDelivery;
use Austral\EmailBundle\Services\EmailSender;
use Austral\NotifyBundle\Bridge\Admin\EventSubscriber\AdminMercureSubscriber;
use Austral\NotifyBundle\Bridge\Admin\Listener\ConfigurationCheckListener;
use Austral\NotifyBundle\Bridge\Admin\Listener\DeleteListener;
use Austral\NotifyBundle\Bridge\Email\EmailChannel;
use Austral\NotifyBundle\Channel\ChatChannel;
use Austral\NotifyBundle\Channel\MercureChannel;
use Austral\NotifyBundle\Channel\NotificationChannel;
use Austral\NotifyBundle\Channel\SmsChannel;
use Austral\NotifyBundle\Controller\DeploymentController;
use Austral\NotifyBundle\DependencyInjection\AustralNotifyExtension;
use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\EventSubscriber\MercureHttpSubscriber;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Message\PushMessage;
use Austral\NotifyBundle\Message\PushMessageHandler;
use Austral\NotifyBundle\Notification\Push;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use Austral\ToolsBundle\Services\ServicesStatusChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\TexterInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The container of the bundle: services, public aliases, tags and parameters, with and without the bridges.
 */
#[CoversClass(AustralNotifyExtension::class)]
final class ContainerTest extends TestCase
{
  private const string KEY = '0123456789abcdef0123456789abcdef';

  private const array CORE_SERVICES = [
    Mercure::class,
    MercureHttpSubscriber::class,
    SmsChannel::class,
    ChatChannel::class,
    NotificationChannel::class,
    MercureChannel::class,
    Push::class,
    PushMessageHandler::class,
    Deployment::class,
    DeploymentController::class,
  ];

  private const array ADMIN_SERVICES = [
    AdminMercureSubscriber::class,
    DeleteListener::class,
    ConfigurationCheckListener::class,
  ];

  /**
   * tearDown
   *
   * @return void
   */
  protected function tearDown(): void
  {
    unset($_SERVER['AUSTRAL_NOTIFY_DEPLOYMENT_KEY'], $_ENV['AUSTRAL_NOTIFY_DEPLOYMENT_KEY']);
  }

  /**
   * bundlesProvider
   *
   * @return iterable<string, array{array<string, class-string>, list<string>, list<string>}>
   */
  public static function bundlesProvider(): iterable
  {
    yield 'core' => [[], self::CORE_SERVICES, [...self::ADMIN_SERVICES, EmailChannel::class]];
    yield 'admin' => [['AustralAdminBundle' => \stdClass::class], [...self::CORE_SERVICES, ...self::ADMIN_SERVICES], [EmailChannel::class]];
    yield 'email' => [['AustralEmailBundle' => \stdClass::class], [...self::CORE_SERVICES, EmailChannel::class], self::ADMIN_SERVICES];
    yield 'admin and email' => [
      ['AustralAdminBundle' => \stdClass::class, 'AustralEmailBundle' => \stdClass::class],
      [...self::CORE_SERVICES, ...self::ADMIN_SERVICES, EmailChannel::class],
      [],
    ];
  }

  /**
   * testServicesAreBuilt
   *
   * @param array<string, class-string> $bundles  kernel.bundles
   * @param list<string>                $expected services of the bundle
   * @param list<string>                $missing  services of the disabled bridges
   *
   * @return void
   */
  #[DataProvider('bundlesProvider')]
  public function testServicesAreBuilt(array $bundles, array $expected, array $missing): void
  {
    $container = $this->compile($this->load($bundles));
    foreach ($expected as $id)
    {
      self::assertInstanceOf($id, $container->get($id), $id);
    }
    foreach ($missing as $id)
    {
      self::assertFalse($container->has($id), $id);
    }
  }

  /**
   * testPublicAliases
   *
   * @return void
   */
  public function testPublicAliases(): void
  {
    $container = $this->load([]);
    self::assertTrue($container->getAlias('austral.notify.mercure')->isPublic());
    self::assertSame(Mercure::class, (string) $container->getAlias('austral.notify.mercure'));
    self::assertTrue($container->getAlias('austral.notify.push')->isPublic());
    self::assertSame(Push::class, (string) $container->getAlias('austral.notify.push'));

    $container = $this->compile($container, makePublic: false);
    self::assertInstanceOf(Mercure::class, $container->get('austral.notify.mercure'));
    self::assertInstanceOf(Push::class, $container->get('austral.notify.push'));
    self::assertSame($container->get('austral.notify.mercure'), $container->get('austral.notify.mercure'), 'Shared service');
  }

  /**
   * testServicesArePrivate
   *
   * @return void
   */
  public function testServicesArePrivate(): void
  {
    $container = $this->load(['AustralAdminBundle' => \stdClass::class, 'AustralEmailBundle' => \stdClass::class]);
    foreach ([...self::CORE_SERVICES, ...self::ADMIN_SERVICES, EmailChannel::class] as $id)
    {
      self::assertFalse($container->getDefinition($id)->isPublic(), $id);
      self::assertFalse($container->getDefinition($id)->isAutowired(), $id);
    }
  }

  /**
   * testTags
   *
   * @return void
   */
  public function testTags(): void
  {
    $container = $this->load(['AustralAdminBundle' => \stdClass::class, 'AustralEmailBundle' => \stdClass::class]);

    self::assertSame(
      [SmsChannel::class, ChatChannel::class, NotificationChannel::class, MercureChannel::class, EmailChannel::class],
      array_keys($container->findTaggedServiceIds('austral.notify.channel')),
    );
    self::assertSame([Mercure::class, Push::class, DeleteListener::class], array_keys($container->findTaggedServiceIds('kernel.reset')));
    foreach ($container->findTaggedServiceIds('kernel.reset') as $tags)
    {
      self::assertSame('reset', $tags[0]['method'] ?? null);
    }
    self::assertSame(
      [PushMessageHandler::class => [['handles' => PushMessage::class]]],
      $container->findTaggedServiceIds('messenger.message_handler'),
    );
    self::assertSame(
      [MercureHttpSubscriber::class, AdminMercureSubscriber::class],
      array_keys($container->findTaggedServiceIds('kernel.event_subscriber')),
    );
    self::assertSame(
      [
        ['event' => 'austral.admin.object.delete_before', 'method' => 'onDeleteBefore'],
        ['event' => 'austral.admin.object.delete_after', 'method' => 'onDeleteAfter'],
        ['event' => 'kernel.response', 'method' => 'onResponse'],
      ],
      $container->findTaggedServiceIds('kernel.event_listener')[DeleteListener::class],
    );
    self::assertSame(
      [['event' => 'austral.admin.configuration_check']],
      $container->findTaggedServiceIds('kernel.event_listener')[ConfigurationCheckListener::class],
    );
    self::assertArrayHasKey(DeploymentController::class, $container->findTaggedServiceIds('controller.service_arguments'));

    $channels = $container->getDefinition(Push::class)->getArgument('$channels');
    self::assertInstanceOf(TaggedIteratorArgument::class, $channels);
    self::assertSame('austral.notify.channel', $channels->getTag());
  }

  /**
   * testDefaultConfiguration
   *
   * @return void
   */
  public function testDefaultConfiguration(): void
  {
    $container = $this->load([]);
    self::assertTrue($container->getParameter('austral_notify.async'));
    self::assertTrue($container->getParameter('austral_notify.mercure.enabled'));
    self::assertNull($container->getParameter('austral_notify.mercure.domain'));
    self::assertSame([Mercure::CONTEXT_ADMIN], $container->getParameter('austral_notify.mercure.contexts'));
    self::assertFalse($container->getParameter('austral_notify.mercure.subscriptions'));
    self::assertSame(3600, $container->getParameter('austral_notify.deployment.max_duration'));
    self::assertSame([Mercure::CONTEXT_ADMIN], $container->getParameter('austral_notify.deployment.contexts'));
    self::assertSame('%austral_notify.deployment.contexts%', $container->getDefinition(Deployment::class)->getArgument('$contexts'));
    self::assertEquals(new Reference('cache.app'), $container->getDefinition(Deployment::class)->getArgument('$cache'));
    self::assertSame('%austral_notify.deployment.max_duration%', $container->getDefinition(Deployment::class)->getArgument('$maxDuration'));
    self::assertEquals(
      new Reference('security.authorization_checker', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE),
      $container->getDefinition(MercureHttpSubscriber::class)->getArgument('$authorizationChecker'),
      'Optional: without security, no Mercure in the admin',
    );

    $container = $this->compile($container);
    $mercure = $container->get(Mercure::class);
    self::assertInstanceOf(Mercure::class, $mercure);
    self::assertTrue($mercure->isEnabled());
    self::assertSame([Mercure::CONTEXT_ADMIN], $mercure->getContexts());
    self::assertFalse($mercure->isSubscriptionsEnabled());
    $deployment = $container->get(Deployment::class);
    self::assertInstanceOf(Deployment::class, $deployment);
    self::assertFalse($deployment->isEnabled(), 'No deployment route without AUSTRAL_NOTIFY_DEPLOYMENT_KEY');
  }

  /**
   * testConfiguration
   *
   * @return void
   */
  public function testConfiguration(): void
  {
    $container = $this->load([], [
      'async' => false,
      'mercure' => [
        'enabled' => false,
        'domain' => 'austral.example',
        'contexts' => [Mercure::CONTEXT_WEBSITE, Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE],
        'subscriptions' => true,
      ],
      'deployment' => ['cache_pool' => 'cache.notify', 'max_duration' => 600, 'contexts' => [Mercure::CONTEXT_WEBSITE, Mercure::CONTEXT_WEBSITE]],
    ]);
    self::assertFalse($container->getParameter('austral_notify.async'));
    self::assertFalse($container->getParameter('austral_notify.mercure.enabled'));
    self::assertSame('austral.example', $container->getParameter('austral_notify.mercure.domain'));
    self::assertSame([Mercure::CONTEXT_WEBSITE, Mercure::CONTEXT_ADMIN], $container->getParameter('austral_notify.mercure.contexts'));
    self::assertTrue($container->getParameter('austral_notify.mercure.subscriptions'));
    self::assertEquals(new Reference('cache.notify'), $container->getDefinition(Deployment::class)->getArgument('$cache'));
    self::assertSame(600, $container->getParameter('austral_notify.deployment.max_duration'));
    self::assertSame([Mercure::CONTEXT_WEBSITE], $container->getParameter('austral_notify.deployment.contexts'));
  }

  /**
   * testDeploymentContextNotEnabled
   *
   * @return void
   */
  public function testDeploymentContextNotEnabled(): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->expectExceptionMessage('are not enabled in "austral_notify.mercure.contexts"');
    $this->load([], ['deployment' => ['contexts' => [Mercure::CONTEXT_WEBSITE]]]);
  }

  /**
   * testDeploymentKeyFromEnvironment
   *
   * @return void
   */
  public function testDeploymentKeyFromEnvironment(): void
  {
    $_SERVER['AUSTRAL_NOTIFY_DEPLOYMENT_KEY'] = self::KEY;
    $deployment = $this->compile($this->load([]))->get(Deployment::class);
    self::assertInstanceOf(Deployment::class, $deployment);
    self::assertTrue($deployment->isEnabled());
    self::assertTrue($deployment->isKeyValid(self::KEY));

    $_SERVER['AUSTRAL_NOTIFY_DEPLOYMENT_KEY'] = 'secret';
    $deployment = $this->compile($this->load([]))->get(Deployment::class);
    self::assertInstanceOf(Deployment::class, $deployment);
    self::assertFalse($deployment->isEnabled(), 'Key too short');
  }

  /**
   * testOptionalServices
   *
   * @return void
   */
  public function testOptionalServices(): void
  {
    $container = $this->load([]);
    $container->register('messenger.default_bus', MessageBusInterface::class)->setSynthetic(true);
    $container->register('texter', TexterInterface::class)->setSynthetic(true);
    $container = $this->compile($container);
    $container->set('messenger.default_bus', $this->createStub(MessageBusInterface::class));
    $container->set('texter', $this->createStub(TexterInterface::class));

    $push = $container->get(Push::class);
    self::assertInstanceOf(Push::class, $push);
    self::assertTrue($push->isMessengerEnabled());
    $sms = $container->get(SmsChannel::class);
    self::assertInstanceOf(SmsChannel::class, $sms);
    self::assertTrue($sms->supports(new SmsMessage('+33600000000', 'Hello')));

    $container = $this->compile($this->load([]));
    $push = $container->get(Push::class);
    self::assertInstanceOf(Push::class, $push);
    self::assertFalse($push->isMessengerEnabled());
  }

  /**
   * testWithoutHub
   * "mercure.enabled: false" needs no hub of mercure-bundle; enabled, a missing hub is an error of the container.
   *
   * @return void
   */
  public function testWithoutHub(): void
  {
    $bundles = ['AustralAdminBundle' => \stdClass::class];
    $container = $this->compile($this->load($bundles, ['mercure' => ['enabled' => false]]), hub: false);
    $mercure = $container->get(Mercure::class);
    self::assertInstanceOf(Mercure::class, $mercure);
    self::assertFalse($mercure->publish('admin', ['type' => 'reload']));
    self::assertSame([], $mercure->subscriptions('admin'));
    self::assertInstanceOf(Push::class, $container->get(Push::class));

    $this->expectException(ServiceNotFoundException::class);
    $this->compile($this->load($bundles), hub: false);
  }

  /**
   * testDisabledWithAHub
   *
   * @return void
   */
  public function testDisabledWithAHub(): void
  {
    $mercure = $this->compile($this->load([], ['mercure' => ['enabled' => false]]))->get(Mercure::class);

    self::assertInstanceOf(Mercure::class, $mercure);
    self::assertInstanceOf(RecordingHub::class, $mercure->getHub(), 'The hub of the application is still given.');
  }

  /**
   * testNamespace
   *
   * @return void
   */
  public function testNamespace(): void
  {
    self::assertSame('https://austral.dev/schema/dic/austral_notify', new AustralNotifyExtension()->getNamespace());
    self::assertSame('austral_notify', new AustralNotifyExtension()->getAlias());
  }

  /**
   * load
   *
   * @param array<string, class-string> $bundles kernel.bundles
   * @param array<string, mixed>        $config  austral_notify
   *
   * @return ContainerBuilder
   */
  private function load(array $bundles, array $config = []): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.bundles', $bundles);
    new AustralNotifyExtension()->load([$config], $container);

    return $container;
  }

  /**
   * compile
   * Compiles the container with the services of the other bundles (synthetic), every service of the bundle public.
   *
   * @param ContainerBuilder $container
   * @param bool             $makePublic
   * @param bool             $hub        mercure-bundle has a hub
   *
   * @return ContainerBuilder
   */
  private function compile(ContainerBuilder $container, bool $makePublic = true, bool $hub = true): ContainerBuilder
  {
    $services = [
      ...$hub ? [HubInterface::class, Authorization::class] : [],
      'request_stack',
      ServicesStatusChecker::class,
      'cache.app',
      'translator',
      'twig',
      'austral.admin.url_generator',
      EmailSender::class,
      EmailDelivery::class,
    ];
    foreach ($services as $id)
    {
      $container->register($id)->setSynthetic(true)->setPublic(true);
    }
    if ($makePublic)
    {
      foreach ($container->getDefinitions() as $id => $definition)
      {
        if (str_starts_with($id, 'Austral\\NotifyBundle\\'))
        {
          $definition->setPublic(true);
        }
      }
    }
    // The environment variables are resolved as in a dumped container
    $container->compile(true);

    if ($hub)
    {
      $recordingHub = new RecordingHub();
      $container->set(HubInterface::class, $recordingHub);
      $container->set(Authorization::class, new Authorization(new HubRegistry($recordingHub)));
    }
    $container->set('request_stack', new RequestStack());
    $container->set(ServicesStatusChecker::class, new ServicesStatusChecker(new ArrayAdapter()));
    $container->set('cache.app', new ArrayAdapter());
    $container->set('translator', new IdentityTranslator());
    $container->set('twig', new Environment(new ArrayLoader()));
    $container->set('austral.admin.url_generator', new AdminUrlGenerator($this->createStub(UrlGeneratorInterface::class)));
    $container->set(EmailSender::class, new \ReflectionClass(EmailSender::class)->newInstanceWithoutConstructor());
    $container->set(EmailDelivery::class, new \ReflectionClass(EmailDelivery::class)->newInstanceWithoutConstructor());

    return $container;
  }
}
