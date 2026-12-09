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

use Austral\NotifyBundle\Mercure\Mercure;
use Symfony\Component\Mercure\Update;

/**
 * Austral Mercure Channel.
 *
 * Update of symfony/mercure added to Push, published on the hub of the Mercure service, always as a private update
 * (only the subscribers granted for its topics receive it), whatever Update::isPrivate() says: a public update is
 * published by Mercure::publish($topics, $data, private: false), which also publishes it now, without Push.
 * The topics are turned into IRIs (Mercure::topic()) by normalize() or send(), so during Push::push(): pushed
 * during a request, a queued update keeps the domain of this request for the worker.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class MercureChannel implements PushChannelInterface
{
  public const string NAME = 'mercure';

  /**
   * MercureChannel constructor
   *
   * @param Mercure $mercure
   */
  public function __construct(private readonly Mercure $mercure)
  {
  }

  /**
   * {@inheritDoc}
   */
  public function getName(): string
  {
    return self::NAME;
  }

  /**
   * {@inheritDoc}
   */
  public function supports(object $notification): bool
  {
    return $this->mercure->isEnabled() && $notification instanceof Update;
  }

  /**
   * {@inheritDoc}
   */
  public function send(object $notification, array $recipients): bool
  {
    if (!$this->mercure->isEnabled() || !$notification instanceof Update)
    {
      return false;
    }
    $this->mercure->getHub()->publish(new Update(
      array_map($this->mercure->topic(...), $notification->getTopics()),
      $notification->getData(),
      true,
      $notification->getId(),
      $notification->getType(),
      $notification->getRetry(),
    ));

    return true;
  }

  /**
   * {@inheritDoc}
   */
  public function normalize(object $notification, array $recipients): ?array
  {
    if (!$notification instanceof Update)
    {
      return null;
    }
    try
    {
      $topics = array_map($this->mercure->topic(...), $notification->getTopics());
    }
    catch (\LogicException)
    {
      return null;
    }

    return [
      'topics' => $topics,
      'data' => $notification->getData(),
      'id' => $notification->getId(),
      'type' => $notification->getType(),
      'retry' => $notification->getRetry(),
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function denormalize(array $payload): array
  {
    $topics = $payload['topics'] ?? null;
    if (!\is_array($topics) || [] === $topics || [] !== array_filter($topics, static fn (mixed $topic): bool => !\is_string($topic)))
    {
      throw new \InvalidArgumentException('A Mercure update of the worker needs topics.');
    }

    return [new Update(
      array_values($topics),
      \is_string($payload['data'] ?? null) ? $payload['data'] : '',
      true,
      \is_string($payload['id'] ?? null) ? $payload['id'] : null,
      \is_string($payload['type'] ?? null) ? $payload['type'] : null,
      \is_int($payload['retry'] ?? null) ? $payload['retry'] : null,
    ), []];
  }
}
