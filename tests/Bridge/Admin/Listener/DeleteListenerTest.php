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

use Austral\AdminBundle\Event\ObjectAdminEvent;
use Austral\AdminBundle\Module\Module;
use Austral\AdminBundle\Module\ModuleDefinition;
use Austral\AdminBundle\Routing\AdminUrlGenerator;
use Austral\AdminBundle\Security\ModuleAccess;
use Austral\NotifyBundle\Bridge\Admin\Listener\DeleteListener;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Tests\Fixtures\Entity;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * DeleteListener: after the deletion of an entity, {"type": "remove"} is published to the topic of its form.
 */
#[CoversClass(DeleteListener::class)]
final class DeleteListenerTest extends TestCase
{
  private const string TAB_ID = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';

  /**
   * testDeletionIsPublished
   *
   * @return void
   */
  public function testDeletionIsPublished(): void
  {
    $hub = new RecordingHub();
    $listener = new DeleteListener(MercureFactory::create($hub)->startContext(Mercure::CONTEXT_ADMIN, self::TAB_ID), $this->urls('/admin/pages'));
    $entity = $this->entity('12');
    $event = $this->event($entity, self::TAB_ID);

    $listener->onDeleteBefore($event);
    $entity->id = null;
    $listener->onDeleteAfter($event);

    self::assertCount(1, $hub->updates);
    self::assertSame(['https://example.com/admin/pages/12'], $hub->updates[0]->getTopics());
    self::assertSame(['type' => 'remove', 'tabId' => self::TAB_ID, 'url' => '/admin/pages'], json_decode($hub->updates[0]->getData(), true));
    self::assertTrue($hub->updates[0]->isPrivate());

    $listener->onDeleteAfter($event);
    self::assertCount(1, $hub->updates, 'Published once');
  }

  /**
   * testTabIdOfTheHeaderIgnored
   * The id of the tab is the one validated by MercureHttpSubscriber (Mercure::getTabId()), never read from the
   * header of the request.
   *
   * @return void
   */
  public function testTabIdOfTheHeaderIgnored(): void
  {
    $hub = new RecordingHub();
    $listener = new DeleteListener(MercureFactory::create($hub), $this->urls('/admin/pages'));
    $event = $this->event($this->entity('12'), 'forged-tab');

    $listener->onDeleteBefore($event);
    $listener->onDeleteAfter($event);

    self::assertCount(1, $hub->updates);
    self::assertSame(['type' => 'remove', 'tabId' => null, 'url' => '/admin/pages'], json_decode($hub->updates[0]->getData(), true));
  }

  /**
   * testIdIsEncoded
   *
   * @return void
   */
  public function testIdIsEncoded(): void
  {
    $hub = new RecordingHub();
    $listener = new DeleteListener(MercureFactory::create($hub), $this->urls('/admin/pages'));
    $event = $this->event($this->entity('a/b c'));

    $listener->onDeleteBefore($event);
    $listener->onDeleteAfter($event);

    self::assertSame(['https://example.com/admin/pages/a%2Fb%20c'], $hub->updates[0]->getTopics());
    self::assertNull(json_decode($hub->updates[0]->getData(), true)['tabId'] ?? null);
  }

  /**
   * testUrlOfTheListNotGenerated
   *
   * @return void
   */
  public function testUrlOfTheListNotGenerated(): void
  {
    $hub = new RecordingHub();
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willThrowException(new RouteNotFoundException('No route'));
    $listener = new DeleteListener(MercureFactory::create($hub), new AdminUrlGenerator($router));
    $event = $this->event($this->entity('12'));

    $listener->onDeleteBefore($event);
    $listener->onDeleteAfter($event);

    self::assertSame(['type' => 'remove', 'tabId' => null, 'url' => null], json_decode($hub->updates[0]->getData(), true));
  }

  /**
   * testNotPublished
   *
   * @return void
   */
  public function testNotPublished(): void
  {
    $hub = new RecordingHub();
    $cases = [
      'context admin not enabled' => [MercureFactory::create($hub, contexts: [Mercure::CONTEXT_WEBSITE]), $this->entity('12')],
      'Mercure disabled' => [MercureFactory::create($hub, enabled: false), $this->entity('12')],
      'entity without id' => [MercureFactory::create($hub), $this->entity(null)],
      'object without getId()' => [MercureFactory::create($hub), new \stdClass()],
    ];
    foreach ($cases as $name => [$mercure, $entity])
    {
      $listener = new DeleteListener($mercure, $this->urls('/admin/pages'));
      $event = $this->event($entity);
      $listener->onDeleteBefore($event);
      $listener->onDeleteAfter($event);
      self::assertSame([], $hub->updates, $name);
    }

    $listener = new DeleteListener(MercureFactory::create($hub), $this->urls('/admin/pages'));
    $listener->onDeleteAfter($this->event($this->entity('12')));
    self::assertSame([], $hub->updates, 'delete_after without delete_before');
  }

  /**
   * testReset
   *
   * @return void
   */
  public function testReset(): void
  {
    $hub = new RecordingHub();
    $listener = new DeleteListener(MercureFactory::create($hub), $this->urls('/admin/pages'));
    $event = $this->event($this->entity('12'));

    $listener->onDeleteBefore($event);
    $listener->reset();
    $listener->onDeleteAfter($event);

    self::assertSame([], $hub->updates);
  }

  /**
   * entity
   *
   * @param string|null $id
   *
   * @return Entity
   */
  private function entity(?string $id): Entity
  {
    return new Entity($id);
  }

  /**
   * event
   *
   * @param object      $entity
   * @param string|null $tabId  header "austral-tab-uuid" of the request
   *
   * @return ObjectAdminEvent
   */
  private function event(object $entity, ?string $tabId = null): ObjectAdminEvent
  {
    $request = Request::create('https://example.com/admin/pages/12/delete', 'POST');
    if (null !== $tabId)
    {
      $request->headers->set(Mercure::TAB_HEADER, $tabId);
    }
    $module = new Module(ModuleDefinition::fromArray(['key' => 'pages', 'path' => 'pages']), new ModuleAccess($this->createStub(AuthorizationCheckerInterface::class)));

    return new ObjectAdminEvent($module, $request, $entity);
  }

  /**
   * urls
   *
   * @param string $url URL of the list of the module
   *
   * @return AdminUrlGenerator
   */
  private function urls(string $url): AdminUrlGenerator
  {
    $router = $this->createStub(UrlGeneratorInterface::class);
    $router->method('generate')->willReturn($url);

    return new AdminUrlGenerator($router);
  }
}
