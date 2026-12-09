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

namespace Austral\NotifyBundle\Message;

/**
 * Austral Push Message.
 *
 * Notifications sent by a worker (Messenger): for each one, the name of its channel and its payload (scalar values
 * and arrays only, see PushChannelInterface::normalize()). Routed by the application (the recipe explains how to
 * route it to the transport "async").
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final readonly class PushMessage
{
  /**
   * PushMessage constructor
   *
   * @param list<array{channel: string, payload: array<string, mixed>}> $notifications
   */
  public function __construct(private array $notifications)
  {
  }

  /**
   * getNotifications
   * The notifications as read from the transport of Messenger: their shape is checked by PushMessageHandler.
   *
   * @return array<mixed>
   */
  public function getNotifications(): array
  {
    return $this->notifications;
  }
}
