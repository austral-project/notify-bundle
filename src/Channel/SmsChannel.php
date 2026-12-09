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

use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\TexterInterface;

/**
 * Austral Sms Channel.
 *
 * SmsMessage of symfony/notifier, sent by the texter of the project (framework.notifier.texter_transports). An
 * SmsMessage with options, or of another class, is sent now (not queued).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class SmsChannel implements PushChannelInterface
{
  public const string NAME = 'sms';

  /**
   * SmsChannel constructor
   *
   * @param TexterInterface|null $texter null without texter
   */
  public function __construct(private readonly ?TexterInterface $texter = null)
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
    return null !== $this->texter && $notification instanceof SmsMessage;
  }

  /**
   * {@inheritDoc}
   */
  public function send(object $notification, array $recipients): bool
  {
    if (null === $this->texter || !$notification instanceof SmsMessage)
    {
      return false;
    }
    $this->texter->send($notification);

    return true;
  }

  /**
   * {@inheritDoc}
   */
  public function normalize(object $notification, array $recipients): ?array
  {
    if (!$notification instanceof SmsMessage || SmsMessage::class !== $notification::class || null !== $notification->getOptions() || null !== $notification->getNotification())
    {
      return null;
    }

    return [
      'phone' => $notification->getPhone(),
      'subject' => $notification->getSubject(),
      'from' => $notification->getFrom(),
      'transport' => $notification->getTransport(),
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function denormalize(array $payload): array
  {
    $phone = $payload['phone'] ?? null;
    $subject = $payload['subject'] ?? null;
    if (!\is_string($phone) || !\is_string($subject))
    {
      throw new \InvalidArgumentException('An SMS of the worker needs a phone and a subject.');
    }
    $message = new SmsMessage($phone, $subject, \is_string($payload['from'] ?? null) ? $payload['from'] : '');
    $message->transport(\is_string($payload['transport'] ?? null) ? $payload['transport'] : null);

    return [$message, []];
  }
}
