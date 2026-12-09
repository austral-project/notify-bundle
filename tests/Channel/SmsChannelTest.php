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

use Austral\NotifyBundle\Channel\SmsChannel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\TexterInterface;

/**
 * SmsChannel: SmsMessage sent by the texter of the project.
 */
#[CoversClass(SmsChannel::class)]
final class SmsChannelTest extends TestCase
{
  /**
   * testSupports
   *
   * @return void
   */
  public function testSupports(): void
  {
    $channel = new SmsChannel($this->createStub(TexterInterface::class));
    self::assertSame('sms', $channel->getName());
    self::assertTrue($channel->supports(new SmsMessage('+33600000000', 'Hello')));
    self::assertFalse($channel->supports(new ChatMessage('Hello')));
    self::assertFalse(new SmsChannel()->supports(new SmsMessage('+33600000000', 'Hello')), 'No texter');
  }

  /**
   * testSend
   *
   * @return void
   */
  public function testSend(): void
  {
    $message = new SmsMessage('+33600000000', 'Hello');
    $texter = $this->createMock(TexterInterface::class);
    $texter->expects(self::once())->method('send')->with(self::identicalTo($message));

    $channel = new SmsChannel($texter);
    self::assertTrue($channel->send($message, []));
    self::assertFalse($channel->send(new ChatMessage('Hello'), []));
    self::assertFalse(new SmsChannel()->send($message, []));
  }

  /**
   * testSendThrowsTheErrorOfTheTransport
   *
   * @return void
   */
  public function testSendThrowsTheErrorOfTheTransport(): void
  {
    $texter = $this->createStub(TexterInterface::class);
    $texter->method('send')->willThrowException(new \RuntimeException('Transport down'));

    $this->expectException(\RuntimeException::class);
    new SmsChannel($texter)->send(new SmsMessage('+33600000000', 'Hello'), []);
  }

  /**
   * testRoundTrip
   *
   * @return void
   */
  public function testRoundTrip(): void
  {
    $channel = new SmsChannel($this->createStub(TexterInterface::class));
    $message = new SmsMessage('+33600000000', 'Hello', 'Austral');
    $message->transport('ovh');

    $payload = $channel->normalize($message, []);
    self::assertSame(['phone' => '+33600000000', 'subject' => 'Hello', 'from' => 'Austral', 'transport' => 'ovh'], $payload);
    self::assertSame($payload, json_decode(json_encode($payload, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR), 'Scalar values only');

    [$copy, $recipients] = $channel->denormalize($payload);
    self::assertEquals($message, $copy);
    self::assertSame([], $recipients);
  }

  /**
   * notQueuedProvider
   *
   * @return iterable<string, array{object}>
   */
  public static function notQueuedProvider(): iterable
  {
    yield 'chat message' => [new ChatMessage('Hello')];
    yield 'subclass' => [new class('+33600000000', 'Hello') extends SmsMessage {}];
    yield 'from a notification' => [SmsMessage::fromNotification(new Notification('Hello'), new Recipient('', '+33600000000'))];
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
    self::assertNull(new SmsChannel($this->createStub(TexterInterface::class))->normalize($notification, []));
  }

  /**
   * testNotQueuedWithOptions
   *
   * @return void
   */
  public function testNotQueuedWithOptions(): void
  {
    $message = new SmsMessage('+33600000000', 'Hello', '', $this->createStub(MessageOptionsInterface::class));

    self::assertNull(new SmsChannel($this->createStub(TexterInterface::class))->normalize($message, []));
  }

  /**
   * invalidPayloadProvider
   *
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function invalidPayloadProvider(): iterable
  {
    yield 'empty' => [[]];
    yield 'no phone' => [['subject' => 'Hello']];
    yield 'no subject' => [['phone' => '+33600000000']];
    yield 'not a string' => [['phone' => 33600000000, 'subject' => 'Hello']];
  }

  /**
   * testDenormalizeInvalidPayload
   *
   * @param array<string, mixed> $payload
   *
   * @return void
   */
  #[DataProvider('invalidPayloadProvider')]
  public function testDenormalizeInvalidPayload(array $payload): void
  {
    $this->expectException(\InvalidArgumentException::class);
    new SmsChannel()->denormalize($payload);
  }
}
