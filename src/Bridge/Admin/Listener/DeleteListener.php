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

namespace Austral\NotifyBundle\Bridge\Admin\Listener;

use Austral\AdminBundle\Event\ObjectAdminEvent;
use Austral\AdminBundle\Routing\AdminUrlGenerator;
use Austral\NotifyBundle\Bridge\Admin\EventSubscriber\AdminMercureSubscriber;
use Austral\NotifyBundle\Mercure\Mercure;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral Delete Listener (bridge with admin-bundle).
 *
 * After the deletion of an entity of the admin (also each entity of a truncate), publishes
 * {"type": "remove", "tabId", "url"} to the topic of its form (AdminMercureSubscriber::editTopic()): the other tabs
 * on the form show a banner with a link to the list. tabId is the id of the tab that deleted it, as validated by
 * MercureHttpSubscriber (Mercure::getTabId(), null outside a request with Mercure). The id is read before the deletion (Doctrine may clear it).
 * Events austral.admin.object.delete_before / delete_after; the ids are reset between two requests (kernel.reset).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DeleteListener implements ResetInterface
{
  /**
   * Topic of the form of the entities being deleted, by object id.
   *
   * @var array<int, string>
   */
  private array $topics = [];

  /**
   * DeleteListener constructor
   *
   * @param Mercure           $mercure
   * @param AdminUrlGenerator $urls
   */
  public function __construct(
    private readonly Mercure $mercure,
    private readonly AdminUrlGenerator $urls,
  ) {
  }

  /**
   * onDeleteBefore
   *
   * @param ObjectAdminEvent $event
   *
   * @return void
   */
  public function onDeleteBefore(ObjectAdminEvent $event): void
  {
    if (!$this->mercure->isContextEnabled(Mercure::CONTEXT_ADMIN))
    {
      return;
    }
    try
    {
      $this->topics[spl_object_id($event->getObject())] = AdminMercureSubscriber::editTopic($event->getModule()->getPath(), AdminUrlGenerator::id($event->getObject()));
    }
    catch (\InvalidArgumentException)
    {
      // An entity without id has no form
    }
  }

  /**
   * onDeleteAfter
   *
   * @param ObjectAdminEvent $event
   *
   * @return void
   */
  public function onDeleteAfter(ObjectAdminEvent $event): void
  {
    $key = spl_object_id($event->getObject());
    $topic = $this->topics[$key] ?? null;
    unset($this->topics[$key]);
    if (null === $topic)
    {
      return;
    }
    try
    {
      $url = $this->urls->module($event->getModule());
    }
    catch (\Throwable)
    {
      $url = null;
    }
    $this->mercure->publish($topic, [
      'type' => 'remove',
      'tabId' => $this->mercure->getTabId(),
      'url' => $url,
    ]);
  }

  /**
   * {@inheritDoc}
   */
  public function reset(): void
  {
    $this->topics = [];
  }
}
