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

use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * Austral Notification Channel.
 *
 * Notification of symfony/notifier, sent by the notifier of the project to its recipients, on its channels
 * (framework.notifier.channel_policy when it has none). Queued only when it is a Notification (not a class of
 * the project), without exception, and its recipients are Recipient (email, phone); sent now otherwise.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class NotificationChannel implements PushChannelInterface
{
  public const string NAME = 'notification';

  /**
   * NotificationChannel constructor
   *
   * @param NotifierInterface|null $notifier null without notifier
   */
  public function __construct(private readonly ?NotifierInterface $notifier = null)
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
    return null !== $this->notifier && $notification instanceof Notification;
  }

  /**
   * {@inheritDoc}
   */
  public function send(object $notification, array $recipients): bool
  {
    if (null === $this->notifier || !$notification instanceof Notification)
    {
      return false;
    }
    $this->notifier->send($notification, ...$recipients);

    return true;
  }

  /**
   * {@inheritDoc}
   */
  public function normalize(object $notification, array $recipients): ?array
  {
    if (!$notification instanceof Notification || Notification::class !== $notification::class || '' !== $notification->getExceptionAsString())
    {
      return null;
    }
    $values = [];
    foreach ($recipients as $recipient)
    {
      if (!$recipient instanceof Recipient || Recipient::class !== $recipient::class)
      {
        return null;
      }
      $values[] = ['email' => $recipient->getEmail(), 'phone' => $recipient->getPhone()];
    }

    return [
      'subject' => $notification->getSubject(),
      'content' => $notification->getContent(),
      'importance' => $notification->getImportance(),
      'emoji' => $notification->getEmoji(),
      'channels' => $notification->getChannels(new NoRecipient()),
      'recipients' => $values,
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function denormalize(array $payload): array
  {
    $channels = \is_array($payload['channels'] ?? null) ? array_values(array_filter($payload['channels'], \is_string(...))) : [];
    $notification = new Notification(\is_string($payload['subject'] ?? null) ? $payload['subject'] : '', $channels);
    $notification->content(\is_string($payload['content'] ?? null) ? $payload['content'] : '')
      ->importance(\is_string($payload['importance'] ?? null) ? $payload['importance'] : Notification::IMPORTANCE_HIGH);
    if (\is_string($payload['emoji'] ?? null) && '' !== $payload['emoji'])
    {
      $notification->emoji($payload['emoji']);
    }
    $recipients = [];
    foreach (\is_array($payload['recipients'] ?? null) ? $payload['recipients'] : [] as $recipient)
    {
      if (!\is_array($recipient))
      {
        throw new \InvalidArgumentException('A recipient of a notification of the worker is an array.');
      }
      $recipients[] = new Recipient(\is_string($recipient['email'] ?? null) ? $recipient['email'] : '', \is_string($recipient['phone'] ?? null) ? $recipient['phone'] : '');
    }

    return [$notification, $recipients];
  }
}
