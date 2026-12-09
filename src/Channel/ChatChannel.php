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

use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;

/**
 * Austral Chat Channel.
 *
 * ChatMessage of symfony/notifier, sent by the chatter of the project (framework.notifier.chatter_transports). A
 * ChatMessage with options, or of another class, is sent now (not queued).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class ChatChannel implements PushChannelInterface
{
  public const string NAME = 'chat';

  /**
   * ChatChannel constructor
   *
   * @param ChatterInterface|null $chatter null without chatter
   */
  public function __construct(private readonly ?ChatterInterface $chatter = null)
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
    return null !== $this->chatter && $notification instanceof ChatMessage;
  }

  /**
   * {@inheritDoc}
   */
  public function send(object $notification, array $recipients): bool
  {
    if (null === $this->chatter || !$notification instanceof ChatMessage)
    {
      return false;
    }
    $this->chatter->send($notification);

    return true;
  }

  /**
   * {@inheritDoc}
   */
  public function normalize(object $notification, array $recipients): ?array
  {
    if (!$notification instanceof ChatMessage || ChatMessage::class !== $notification::class || null !== $notification->getOptions() || null !== $notification->getNotification())
    {
      return null;
    }

    return [
      'subject' => $notification->getSubject(),
      'transport' => $notification->getTransport(),
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function denormalize(array $payload): array
  {
    $subject = $payload['subject'] ?? null;
    if (!\is_string($subject))
    {
      throw new \InvalidArgumentException('A chat message of the worker needs a subject.');
    }
    $message = new ChatMessage($subject);
    $message->transport(\is_string($payload['transport'] ?? null) ? $payload['transport'] : null);

    return [$message, []];
  }
}
