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

namespace Austral\NotifyBundle\Channel;

use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Austral Push Channel Interface.
 *
 * A kind of notification sent by Push (service tagged austral.notify.channel): it sends the notification now, and
 * turns it into an array of scalar values for the PushMessage of the worker (never an entity nor an object), or
 * refuses it (null: the notification is sent now).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
interface PushChannelInterface
{
  /**
   * getName
   * Name of the channel in a PushMessage.
   *
   * @return string
   */
  public function getName(): string;

  /**
   * supports
   *
   * @param object $notification
   *
   * @return bool
   */
  public function supports(object $notification): bool;

  /**
   * send
   * Sends a notification now.
   *
   * @param object                   $notification
   * @param list<RecipientInterface> $recipients
   *
   * @return bool false when the notification is not sent
   *
   * @throws \Throwable an error of the transport
   */
  public function send(object $notification, array $recipients): bool;

  /**
   * normalize
   *
   * @param object                   $notification
   * @param list<RecipientInterface> $recipients
   *
   * @return array<string, mixed>|null scalar values and arrays only; null when the notification cannot be queued
   */
  public function normalize(object $notification, array $recipients): ?array;

  /**
   * denormalize
   *
   * @param array<string, mixed> $payload a payload of normalize()
   *
   * @return array{0: object, 1: list<RecipientInterface>} the notification and its recipients
   *
   * @throws \InvalidArgumentException when the payload is not valid
   */
  public function denormalize(array $payload): array;
}
