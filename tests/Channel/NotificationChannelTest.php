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

namespace Austral\NotifyBundle\Tests\Channel;

use Austral\NotifyBundle\Channel\NotificationChannel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * NotificationChannel: Notification sent by the notifier of the project to its recipients.
 */
#[CoversClass(NotificationChannel::class)]
final class NotificationChannelTest extends TestCase
{
  /**
   * testSupports
   *
   * @return void
   */
  public function testSupports(): void
  {
    $channel = new NotificationChannel($this->createStub(NotifierInterface::class));
    self::assertSame('notification', $channel->getName());
    self::assertTrue($channel->supports(new Notification('Hello')));
    self::assertFalse($channel->supports(new ChatMessage('Hello')));
    self::assertFalse(new NotificationChannel()->supports(new Notification('Hello')), 'No notifier');
  }

  /**
   * testSend
   *
   * @return void
   */
  public function testSend(): void
  {
    $notification = new Notification('Hello', ['email']);
    $first = new Recipient('admin@example.com');
    $second = new Recipient('', '+33600000000');
    $notifier = $this->createMock(NotifierInterface::class);
    $notifier->expects(self::once())->method('send')->with(self::identicalTo($notification), self::identicalTo($first), self::identicalTo($second));

    $channel = new NotificationChannel($notifier);
    self::assertTrue($channel->send($notification, [$first, $second]));
    self::assertFalse($channel->send(new ChatMessage('Hello'), []));
    self::assertFalse(new NotificationChannel()->send($notification, []));
  }

  /**
   * testRoundTrip
   *
   * @return void
   */
  public function testRoundTrip(): void
  {
    $channel = new NotificationChannel($this->createStub(NotifierInterface::class));
    $notification = new Notification('New order', ['email', 'chat/slack']);
    $notification->content('Order 12')->importance(Notification::IMPORTANCE_URGENT)->emoji('📦');
    $recipients = [new Recipient('admin@example.com', '+33600000000'), new Recipient('', '+33611111111')];

    $payload = $channel->normalize($notification, $recipients);
    self::assertSame([
      'subject' => 'New order',
      'content' => 'Order 12',
      'importance' => Notification::IMPORTANCE_URGENT,
      'emoji' => '📦',
      'channels' => ['email', 'chat/slack'],
      'recipients' => [
        ['email' => 'admin@example.com', 'phone' => '+33600000000'],
        ['email' => '', 'phone' => '+33611111111'],
      ],
    ], $payload);

    [$copy, $copyRecipients] = $channel->denormalize($payload);
    self::assertInstanceOf(Notification::class, $copy);
    self::assertSame('New order', $copy->getSubject());
    self::assertSame('Order 12', $copy->getContent());
    self::assertSame(Notification::IMPORTANCE_URGENT, $copy->getImportance());
    self::assertSame('📦', $copy->getEmoji());
    self::assertSame(['email', 'chat/slack'], $copy->getChannels(new NoRecipient()));
    self::assertEquals($recipients, $copyRecipients);
  }

  /**
   * testDenormalizeDefaults
   *
   * @return void
   */
  public function testDenormalizeDefaults(): void
  {
    [$notification, $recipients] = new NotificationChannel()->denormalize(['subject' => 'Hello', 'channels' => ['email', 12]]);
    self::assertInstanceOf(Notification::class, $notification);
    self::assertSame('Hello', $notification->getSubject());
    self::assertSame(Notification::IMPORTANCE_HIGH, $notification->getImportance());
    self::assertSame(['email'], $notification->getChannels(new NoRecipient()));
    self::assertSame([], $recipients);
  }

  /**
   * testNotQueued
   *
   * @return void
   */
  public function testNotQueued(): void
  {
    $channel = new NotificationChannel($this->createStub(NotifierInterface::class));
    $recipient = new Recipient('admin@example.com');

    self::assertNull($channel->normalize(new ChatMessage('Hello'), []));
    self::assertNull($channel->normalize(new class('Hello') extends Notification {}, []), 'A notification class of the project');
    self::assertNull($channel->normalize(new Notification('Hello')->exception(new \RuntimeException('Error')), []), 'A notification with an exception');
    self::assertNull($channel->normalize(new Notification('Hello'), [$recipient, new NoRecipient()]), 'A recipient that is not a Recipient');
    self::assertNull($channel->normalize(new Notification('Hello'), [new class('admin@example.com') extends Recipient {}]), 'A recipient class of the project');
  }

  /**
   * testDenormalizeInvalidRecipient
   *
   * @return void
   */
  public function testDenormalizeInvalidRecipient(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    new NotificationChannel()->denormalize(['subject' => 'Hello', 'recipients' => ['admin@example.com']]);
  }

  /**
   * testDenormalizeRecipientWithoutAddress
   *
   * @return void
   */
  public function testDenormalizeRecipientWithoutAddress(): void
  {
    // Recipient of symfony/notifier: an email or a phone (\InvalidArgumentException of the notifier)
    $this->expectException(\InvalidArgumentException::class);
    new NotificationChannel()->denormalize(['subject' => 'Hello', 'recipients' => [[]]]);
  }
}
