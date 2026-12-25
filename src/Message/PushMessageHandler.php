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

use Austral\NotifyBundle\Channel\PushChannelInterface;
use Austral\NotifyBundle\Notification\Push;
use Psr\Log\LoggerInterface;

/**
 * Austral Push Message Handler.
 *
 * Sends the notifications of a PushMessage now, each with its channel. An unknown channel or an invalid payload is
 * logged and the other notifications are sent; nothing is thrown (a retry would send them again): only an email is
 * tried again, in its own message (EmailChannel). Service tagged messenger.message_handler.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class PushMessageHandler
{
  /**
   * PushMessageHandler constructor
   *
   * @param iterable<PushChannelInterface> $channels services tagged austral.notify.channel
   * @param Push                           $push
   * @param LoggerInterface|null           $logger
   */
  public function __construct(
    private readonly iterable $channels,
    private readonly Push $push,
    private readonly ?LoggerInterface $logger = null,
  ) {
  }

  /**
   * __invoke
   *
   * @param PushMessage $message
   *
   * @return void
   */
  public function __invoke(PushMessage $message): void
  {
    $channels = [];
    foreach ($this->channels as $channel)
    {
      $channels[$channel->getName()] = $channel;
    }
    foreach ($message->getNotifications() as $notification)
    {
      $name = \is_array($notification) ? ($notification['channel'] ?? null) : null;
      $payload = \is_array($notification) ? ($notification['payload'] ?? null) : null;
      if (!\is_string($name) || !\is_array($payload))
      {
        $this->logger?->error('A queued notification is lost: invalid channel or payload.');

        continue;
      }
      $channel = $channels[$name] ?? null;
      if (null === $channel)
      {
        $this->logger?->error('The queued notification "{channel}" is lost: unknown channel.', ['channel' => $name]);

        continue;
      }
      try
      {
        [$object, $recipients] = $channel->denormalize($payload);
      }
      catch (\Throwable $exception)
      {
        // The message of the exception may hold an address or a phone number: only its class is logged
        $this->logger?->error('The queued notification "{channel}" is lost ({class}).', [
          'channel' => $name,
          'class' => $exception::class,
        ]);

        continue;
      }
      $this->push->send($channel, $object, $recipients);
    }
  }
}
