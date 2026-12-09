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

use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use Austral\NotifyBundle\Tests\Fixtures\RecordingTokenFactory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\MercureBundle\DependencyInjection\MercureExtension;
use Symfony\Bundle\MercureBundle\EventListener\ClearSubscriberCookieOnLogoutListener;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Logout: the cookie of the subscriber set by Mercure::authorize() is cleared by the logout listener of
 * symfony/mercure-bundle (option "clear_cookie_on_logout", true by default, with symfony/security-http): notify-bundle
 * has no listener of its own.
 */
#[CoversNothing]
final class LogoutTest extends TestCase
{
  /**
   * testListenerOfMercureBundle
   *
   * @return void
   */
  public function testListenerOfMercureBundle(): void
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.debug', false);
    new MercureExtension()->load([['hubs' => ['default' => [
      'url' => 'https://example.com/.well-known/mercure',
      'jwt' => ['value' => 'token'],
    ]]]], $container);

    self::assertTrue($container->hasDefinition(ClearSubscriberCookieOnLogoutListener::class), 'clear_cookie_on_logout is true by default');
    self::assertContains(
      ['event' => LogoutEvent::class, 'method' => 'onLogout'],
      $container->getDefinition(ClearSubscriberCookieOnLogoutListener::class)->getTag('kernel.event_listener'),
    );
  }

  /**
   * testCookieClearedOnLogout
   * The cookie of the hub is cleared on the response of the logout.
   *
   * @return void
   */
  public function testCookieClearedOnLogout(): void
  {
    $hub = new RecordingHub(factory: new RecordingTokenFactory());
    $registry = new HubRegistry($hub, ['default' => $hub]);
    $authorization = new Authorization($registry);
    $listener = new ClearSubscriberCookieOnLogoutListener(static fn (): HubRegistry => $registry, static fn (): Authorization => $authorization);
    $request = Request::create('https://example.com/admin/logout');

    $listener->onLogout(new LogoutEvent($request, null));
    $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
    $listener->onKernelResponse($event);

    $cookies = $event->getResponse()->headers->getCookies();
    self::assertCount(1, $cookies);
    self::assertSame($hub->getCookieName(), $cookies[0]->getName());
    self::assertTrue($cookies[0]->isCleared());
  }
}
