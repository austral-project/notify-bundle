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

namespace Austral\NotifyBundle\Notification;

use Austral\NotifyBundle\Channel\PushChannelInterface;
use Austral\NotifyBundle\Message\PushMessage;
use Austral\ToolsBundle\Services\ServicesStatusChecker;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral Push.
 *
 * Sends notifications, now or with a worker (public service austral.notify.push):
 *
 *   $push->add(TemplateEmail::create('contact')->vars(['name' => $name]))
 *     ->add(new SmsMessage('+33600000000', 'Hello'))
 *     ->add(new Notification('New order', ['chat/slack']), new Recipient('admin@example.com'))
 *     ->push();
 *
 * - the kinds of notifications are the channels (services tagged austral.notify.channel): TemplateEmail of
 *   email-bundle (EmailSender, when it is enabled), SmsMessage (texter), ChatMessage (chatter) and Notification
 *   (notifier, with its recipients) of symfony/notifier, Update of symfony/mercure (MercureChannel, always published
 *   private; Mercure::publish() publishes now, without Push, and publishes the public updates);
 * - push(async: null) uses austral_notify.async; asynchronous, the notifications that can be queued (scalar values
 *   only: never an entity, a TemplateEmail with secret variables, options of a message...) go in one PushMessage
 *   when a bus exists and a worker "messenger:consume" runs (ServicesStatusChecker of tools-bundle); the others,
 *   and all of them when the message cannot be dispatched, are sent now;
 * - push() never throws: an error is logged and push() returns false.
 * The notifications added are kept until push() and reset between two requests (kernel.reset).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class Push implements ResetInterface
{
  /**
   * Command of the worker of Messenger, as ServicesStatusChecker knows it.
   */
  public const string WORKER_COMMAND = 'messenger:consume';

  /**
   * @var list<array{channel: PushChannelInterface, notification: object, recipients: list<RecipientInterface>}>
   */
  private array $notifications = [];

  /**
   * Push constructor
   *
   * @param iterable<PushChannelInterface> $channels      services tagged austral.notify.channel
   * @param ServicesStatusChecker          $statusChecker
   * @param bool                           $async         austral_notify.async
   * @param MessageBusInterface|null       $bus           null without symfony/messenger
   * @param LoggerInterface|null           $logger
   */
  public function __construct(
    private readonly iterable $channels,
    private readonly ServicesStatusChecker $statusChecker,
    private readonly bool $async = true,
    private readonly ?MessageBusInterface $bus = null,
    private readonly ?LoggerInterface $logger = null,
  ) {
  }

  /**
   * add
   * An \InvalidArgumentException is thrown (by channel()) when no channel sends this notification (email-bundle
   * disabled, no texter...).
   *
   * @param object             $notification  TemplateEmail, SmsMessage, ChatMessage, Notification, Update (always published private, see MercureChannel) or the class of another channel
   * @param RecipientInterface ...$recipients the recipients of a Notification
   *
   * @return $this
   */
  public function add(object $notification, RecipientInterface ...$recipients): self
  {
    $this->notifications[] = [
      'channel' => $this->channel($notification),
      'notification' => $notification,
      'recipients' => array_values($recipients),
    ];

    return $this;
  }

  /**
   * count
   * The number of notifications added and not pushed yet, to check a Push before push() (tests, debug).
   *
   * @return int number of notifications waiting for push()
   */
  public function count(): int
  {
    return \count($this->notifications);
  }

  /**
   * push
   * Sends the notifications added, then forgets them.
   *
   * @param bool|null $async null: austral_notify.async
   *
   * @return bool false when a notification is not sent (the error is logged)
   */
  public function push(?bool $async = null): bool
  {
    $notifications = $this->notifications;
    $this->notifications = [];
    if ([] === $notifications)
    {
      return true;
    }

    $now = $notifications;
    if (($async ?? $this->async) && null !== $this->bus && $this->isWorkerRunning())
    {
      $now = [];
      $queued = [];
      foreach ($notifications as $notification)
      {
        $payload = $this->normalize($notification);
        if (null === $payload)
        {
          $now[] = $notification;
        }
        else
        {
          $queued[] = ['notification' => $notification, 'payload' => ['channel' => $notification['channel']->getName(), 'payload' => $payload]];
        }
      }
      if ([] !== $queued)
      {
        try
        {
          $this->bus->dispatch(new PushMessage(array_column($queued, 'payload')));
        }
        catch (\Throwable $exception)
        {
          $this->logger?->warning('The notifications cannot be queued, they are sent now ({class}).', ['class' => $exception::class]);
          $now = array_merge($now, array_column($queued, 'notification'));
        }
      }
    }

    $sent = true;
    foreach ($now as $notification)
    {
      $sent = $this->send($notification['channel'], $notification['notification'], $notification['recipients']) && $sent;
    }

    return $sent;
  }

  /**
   * send
   * Sends a notification now with its channel. Never throws: an error is logged.
   *
   * @param PushChannelInterface     $channel
   * @param object                   $notification
   * @param list<RecipientInterface> $recipients
   *
   * @return bool
   */
  public function send(PushChannelInterface $channel, object $notification, array $recipients = []): bool
  {
    try
    {
      return $channel->send($notification, $recipients);
    }
    catch (\Throwable $exception)
    {
      // The message of a transport error may hold an address or a phone number: only its class is logged
      $this->logger?->error('The notification "{channel}" is not sent ({class}).', [
        'channel' => $channel->getName(),
        'class' => $exception::class,
      ]);

      return false;
    }
  }

  /**
   * isMessengerEnabled
   * A Messenger bus is given: the asynchronous notifications can be queued.
   *
   * @return bool
   */
  public function isMessengerEnabled(): bool
  {
    return null !== $this->bus;
  }

  /**
   * isWorkerRunning
   * A worker "messenger:consume" runs, as seen by its heartbeat (ServicesStatusChecker of tools-bundle).
   *
   * @return bool
   */
  public function isWorkerRunning(): bool
  {
    try
    {
      return $this->statusChecker->getServiceIsRunByCommand(self::WORKER_COMMAND);
    }
    catch (\Throwable)
    {
      return false;
    }
  }

  /**
   * {@inheritDoc}
   */
  public function reset(): void
  {
    $this->notifications = [];
  }

  /**
   * channel
   *
   * @param object $notification
   *
   * @return PushChannelInterface
   *
   * @throws \InvalidArgumentException when no channel sends this notification
   */
  private function channel(object $notification): PushChannelInterface
  {
    foreach ($this->channels as $channel)
    {
      if ($channel->supports($notification))
      {
        return $channel;
      }
    }

    throw new \InvalidArgumentException(\sprintf('No channel of austral/notify-bundle sends a "%s" (email-bundle, texter, chatter or notifier of the project).', $notification::class));
  }

  /**
   * normalize
   *
   * @param array{channel: PushChannelInterface, notification: object, recipients: list<RecipientInterface>} $notification
   *
   * @return array<string, mixed>|null null when the notification cannot be queued
   */
  private function normalize(array $notification): ?array
  {
    try
    {
      return $notification['channel']->normalize($notification['notification'], $notification['recipients']);
    }
    catch (\Throwable)
    {
      return null;
    }
  }
}
