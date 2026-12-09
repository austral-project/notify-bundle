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

use Austral\NotifyBundle\Channel\ChatChannel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;

/**
 * ChatChannel: ChatMessage sent by the chatter of the project.
 */
#[CoversClass(ChatChannel::class)]
final class ChatChannelTest extends TestCase
{
  /**
   * testSupports
   *
   * @return void
   */
  public function testSupports(): void
  {
    $channel = new ChatChannel($this->createStub(ChatterInterface::class));
    self::assertSame('chat', $channel->getName());
    self::assertTrue($channel->supports(new ChatMessage('Hello')));
    self::assertFalse($channel->supports(new SmsMessage('+33600000000', 'Hello')));
    self::assertFalse(new ChatChannel()->supports(new ChatMessage('Hello')), 'No chatter');
  }

  /**
   * testSend
   *
   * @return void
   */
  public function testSend(): void
  {
    $message = new ChatMessage('Hello');
    $chatter = $this->createMock(ChatterInterface::class);
    $chatter->expects(self::once())->method('send')->with(self::identicalTo($message));

    $channel = new ChatChannel($chatter);
    self::assertTrue($channel->send($message, []));
    self::assertFalse($channel->send(new SmsMessage('+33600000000', 'Hello'), []));
    self::assertFalse(new ChatChannel()->send($message, []));
  }

  /**
   * testRoundTrip
   *
   * @return void
   */
  public function testRoundTrip(): void
  {
    $channel = new ChatChannel($this->createStub(ChatterInterface::class));
    $message = new ChatMessage('Hello');
    $message->transport('slack');

    $payload = $channel->normalize($message, []);
    self::assertSame(['subject' => 'Hello', 'transport' => 'slack'], $payload);

    [$copy, $recipients] = $channel->denormalize($payload);
    self::assertEquals($message, $copy);
    self::assertSame([], $recipients);

    [$copy] = $channel->denormalize(['subject' => 'Hello']);
    self::assertInstanceOf(ChatMessage::class, $copy);
    self::assertNull($copy->getTransport());
  }

  /**
   * notQueuedProvider
   *
   * @return iterable<string, array{object}>
   */
  public static function notQueuedProvider(): iterable
  {
    yield 'sms' => [new SmsMessage('+33600000000', 'Hello')];
    yield 'subclass' => [new class('Hello') extends ChatMessage {}];
    yield 'from a notification' => [ChatMessage::fromNotification(new Notification('Hello'))];
  }

  /**
   * testNotQueued
   *
   * @param object $notification
   *
   * @return void
   */
  #[DataProvider('notQueuedProvider')]
  public function testNotQueued(object $notification): void
  {
    self::assertNull(new ChatChannel($this->createStub(ChatterInterface::class))->normalize($notification, []));
  }

  /**
   * testNotQueuedWithOptions
   *
   * @return void
   */
  public function testNotQueuedWithOptions(): void
  {
    $message = new ChatMessage('Hello', $this->createStub(MessageOptionsInterface::class));

    self::assertNull(new ChatChannel($this->createStub(ChatterInterface::class))->normalize($message, []));
  }

  /**
   * testDenormalizeInvalidPayload
   *
   * @return void
   */
  public function testDenormalizeInvalidPayload(): void
  {
    $this->expectException(\InvalidArgumentException::class);
    new ChatChannel()->denormalize(['subject' => ['Hello']]);
  }
}
