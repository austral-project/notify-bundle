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

namespace Austral\NotifyBundle\Tests\Bridge\Admin\Listener;

use Austral\AdminBundle\Configuration\ConfigurationCheck;
use Austral\AdminBundle\Event\ConfigurationCheckEvent;
use Austral\NotifyBundle\Bridge\Admin\Listener\ConfigurationCheckListener;
use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Notification\Push;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\ToolsBundle\Services\ServicesStatusChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * ConfigurationCheckListener (bridge with admin-bundle): checks of the configuration page of the admin.
 */
#[CoversClass(ConfigurationCheckListener::class)]
final class ConfigurationCheckListenerTest extends TestCase
{
  /**
   * testEverythingEnabled
   *
   * @return void
   */
  public function testEverythingEnabled(): void
  {
    $mercure = MercureFactory::create(contexts: [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], subscriptions: true);
    $checks = $this->checks(new ConfigurationCheckListener($this->push(true, true), $mercure, new Deployment(new ArrayAdapter(), $mercure, str_repeat('k', Deployment::KEY_MIN_LENGTH)), true));

    self::assertSame([
      'notify_async' => ConfigurationCheck::STATUS_SUCCESS,
      'notify_worker' => ConfigurationCheck::STATUS_SUCCESS,
      'notify_mercure' => ConfigurationCheck::STATUS_SUCCESS,
      'notify_mercure_hub' => null,
      'notify_mercure_contexts' => null,
      'notify_mercure_subscriptions' => ConfigurationCheck::STATUS_SUCCESS,
      'notify_deployment' => ConfigurationCheck::STATUS_SUCCESS,
    ], array_map(static fn (ConfigurationCheck $check): ?string => $check->status, $checks));
    self::assertSame('https://example.com/.well-known/mercure', $checks['notify_mercure_hub']->value);
    self::assertSame([Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], $checks['notify_mercure_contexts']->value);
    foreach ($checks as $check)
    {
      self::assertSame(ConfigurationCheckListener::CATEGORY, $check->category);
      self::assertStringStartsWith('notify.configuration.', $check->label);
    }
  }

  /**
   * testWorkerStopped
   *
   * @return void
   */
  public function testWorkerStopped(): void
  {
    $mercure = MercureFactory::create();
    $checks = $this->checks(new ConfigurationCheckListener($this->push(true, false), $mercure, new Deployment(new ArrayAdapter(), $mercure), true));

    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['notify_worker']->status);
    self::assertSame('notify.configuration.worker.description', $checks['notify_worker']->description);
    self::assertSame(ConfigurationCheck::STATUS_INFO, $checks['notify_mercure_subscriptions']->status);
    self::assertSame(ConfigurationCheck::STATUS_INFO, $checks['notify_deployment']->status, 'No deployment key');
  }

  /**
   * testWithoutMessenger
   *
   * @return void
   */
  public function testWithoutMessenger(): void
  {
    $mercure = MercureFactory::create();
    $checks = $this->checks(new ConfigurationCheckListener($this->push(false, true), $mercure, new Deployment(new ArrayAdapter(), $mercure), true));

    self::assertSame(ConfigurationCheck::STATUS_WARNING, $checks['notify_worker']->status);
    self::assertSame('notify.configuration.worker.no_messenger', $checks['notify_worker']->description);
  }

  /**
   * testEverythingDisabled
   *
   * @return void
   */
  public function testEverythingDisabled(): void
  {
    $mercure = MercureFactory::create(enabled: false);
    $checks = $this->checks(new ConfigurationCheckListener($this->push(true, true), $mercure, new Deployment(new ArrayAdapter(), $mercure), false));

    self::assertSame([
      'notify_async' => ConfigurationCheck::STATUS_INFO,
      'notify_mercure' => ConfigurationCheck::STATUS_INFO,
      'notify_deployment' => ConfigurationCheck::STATUS_INFO,
    ], array_map(static fn (ConfigurationCheck $check): ?string => $check->status, $checks));
  }

  /**
   * checks
   *
   * @param ConfigurationCheckListener $listener
   *
   * @return array<string, ConfigurationCheck> by key
   */
  private function checks(ConfigurationCheckListener $listener): array
  {
    $event = new ConfigurationCheckEvent(Request::create('https://example.com/admin/configuration'));
    $listener($event);
    $checks = [];
    foreach ($event->getChecks() as $check)
    {
      $checks[$check->key] = $check;
    }

    return $checks;
  }

  /**
   * push
   *
   * @param bool $messenger a bus is given
   * @param bool $running   a worker runs
   *
   * @return Push
   */
  private function push(bool $messenger, bool $running): Push
  {
    $statusChecker = $this->createStub(ServicesStatusChecker::class);
    $statusChecker->method('getServiceIsRunByCommand')->willReturn($running);

    return new Push([], $statusChecker, true, $messenger ? $this->createStub(MessageBusInterface::class) : null);
  }
}
