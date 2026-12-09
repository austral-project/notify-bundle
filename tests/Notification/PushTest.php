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

namespace Austral\NotifyBundle\Tests\Notification;

use Austral\NotifyBundle\Message\PushMessage;
use Austral\NotifyBundle\Notification\Push;
use Austral\NotifyBundle\Tests\Fixtures\RecordingChannel;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use Austral\ToolsBundle\Services\ServicesStatusChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * Push: channels, sending now, queuing in one PushMessage and the fallbacks.
 */
#[CoversClass(Push::class)]
final class PushTest extends TestCase
{
  /**
   * @var list<object>
   */
  private array $dispatched = [];

  /**
   * testAddWithoutChannel
   *
   * @return void
   */
  public function testAddWithoutChannel(): void
  {
    $push = new Push([new RecordingChannel(\ArrayObject::class)], $this->statusChecker(true));

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('stdClass');
    $push->add(new \stdClass());
  }

  /**
   * testAddChoosesTheFirstChannelSupportingTheNotification
   *
   * @return void
   */
  public function testAddChoosesTheFirstChannelSupportingTheNotification(): void
  {
    $other = new RecordingChannel(\ArrayObject::class, 'other');
    $channel = new RecordingChannel();
    $second = new RecordingChannel(name: 'second');
    $push = new Push([$other, $channel, $second], $this->statusChecker(false), false);

    $recipient = new Recipient('admin@example.com');
    self::assertSame($push, $push->add($notification = new \stdClass(), $recipient));
    self::assertSame(1, $push->count());
    self::assertTrue($push->push());
    self::assertSame([['notification' => $notification, 'recipients' => [$recipient]]], $channel->sent);
    self::assertSame([], $other->sent);
    self::assertSame([], $second->sent);
    self::assertSame(0, $push->count(), 'The notifications are forgotten after push()');
  }

  /**
   * testPushWithoutNotification
   *
   * @return void
   */
  public function testPushWithoutNotification(): void
  {
    $push = new Push([new RecordingChannel()], $this->statusChecker(true), true, $this->bus());
    self::assertTrue($push->push());
    self::assertSame([], $this->dispatched);
  }

  /**
   * testPushSynchronous
   *
   * @return void
   */
  public function testPushSynchronous(): void
  {
    $channel = new RecordingChannel();
    $push = new Push([$channel], $this->statusChecker(true), true, $this->bus());

    self::assertTrue($push->add(new \stdClass())->add(new \stdClass())->push(async: false));
    self::assertCount(2, $channel->sent);
    self::assertSame([], $this->dispatched, 'async: false never uses the bus');
  }

  /**
   * testPushAsynchronous
   *
   * @return void
   */
  public function testPushAsynchronous(): void
  {
    $channel = new RecordingChannel(payload: ['value' => 1]);
    $other = new RecordingChannel(\ArrayObject::class, 'other', ['value' => 2]);
    $push = new Push([$channel, $other], $this->statusChecker(true), true, $this->bus());

    self::assertTrue($push->add(new \stdClass())->add(new \ArrayObject())->push());
    self::assertSame([], $channel->sent);
    self::assertSame([], $other->sent);
    self::assertCount(1, $this->dispatched, 'One PushMessage for all the notifications');
    self::assertInstanceOf(PushMessage::class, $this->dispatched[0]);
    self::assertSame([
      ['channel' => 'recording', 'payload' => ['value' => 1]],
      ['channel' => 'other', 'payload' => ['value' => 2]],
    ], $this->dispatched[0]->getNotifications());
  }

  /**
   * asyncProvider
   *
   * @return iterable<string, array{bool, bool|null, bool}>
   */
  public static function asyncProvider(): iterable
  {
    yield 'configuration true, null' => [true, null, true];
    yield 'configuration false, null' => [false, null, false];
    yield 'configuration false, true' => [false, true, true];
    yield 'configuration true, false' => [true, false, false];
  }

  /**
   * testAsyncArgument
   *
   * @param bool      $configuration austral_notify.async
   * @param bool|null $async         argument of push()
   * @param bool      $queued
   *
   * @return void
   */
  #[DataProvider('asyncProvider')]
  public function testAsyncArgument(bool $configuration, ?bool $async, bool $queued): void
  {
    $channel = new RecordingChannel();
    $push = new Push([$channel], $this->statusChecker(true), $configuration, $this->bus());

    self::assertTrue($push->add(new \stdClass())->push($async));
    self::assertCount($queued ? 1 : 0, $this->dispatched);
    self::assertCount($queued ? 0 : 1, $channel->sent);
  }

  /**
   * testFallbackWithoutBus
   *
   * @return void
   */
  public function testFallbackWithoutBus(): void
  {
    $channel = new RecordingChannel();
    $push = new Push([$channel], $this->statusChecker(true), true);

    self::assertFalse($push->isMessengerEnabled());
    self::assertTrue($push->add(new \stdClass())->push(true));
    self::assertCount(1, $channel->sent);
  }

  /**
   * testFallbackWhenTheWorkerIsStopped
   *
   * @return void
   */
  public function testFallbackWhenTheWorkerIsStopped(): void
  {
    $channel = new RecordingChannel();
    $push = new Push([$channel], $this->statusChecker(false), true, $this->bus());

    self::assertTrue($push->isMessengerEnabled());
    self::assertFalse($push->isWorkerRunning());
    self::assertTrue($push->add(new \stdClass())->push());
    self::assertCount(1, $channel->sent);
    self::assertSame([], $this->dispatched);
  }

  /**
   * testFallbackWhenTheStatusCannotBeRead
   *
   * @return void
   */
  public function testFallbackWhenTheStatusCannotBeRead(): void
  {
    $statusChecker = $this->createMock(ServicesStatusChecker::class);
    $statusChecker->method('getServiceIsRunByCommand')->willThrowException(new \RuntimeException('No status file'));
    $channel = new RecordingChannel();
    $push = new Push([$channel], $statusChecker, true, $this->bus());

    self::assertFalse($push->isWorkerRunning());
    self::assertTrue($push->add(new \stdClass())->push());
    self::assertCount(1, $channel->sent);
  }

  /**
   * testWorkerCommand
   *
   * @return void
   */
  public function testWorkerCommand(): void
  {
    $statusChecker = $this->createMock(ServicesStatusChecker::class);
    $statusChecker->expects(self::once())->method('getServiceIsRunByCommand')->with('messenger:consume')->willReturn(true);

    self::assertTrue(new Push([], $statusChecker)->isWorkerRunning());
  }

  /**
   * testNotificationThatCannotBeQueued
   *
   * @return void
   */
  public function testNotificationThatCannotBeQueued(): void
  {
    $now = new RecordingChannel(payload: null);
    $queued = new RecordingChannel(\ArrayObject::class, 'queued');
    $push = new Push([$now, $queued], $this->statusChecker(true), true, $this->bus());

    self::assertTrue($push->add(new \stdClass())->add(new \ArrayObject())->push());
    self::assertCount(1, $now->sent, 'normalize() null: sent now');
    self::assertSame([], $queued->sent);
    self::assertCount(1, $this->dispatched);
    self::assertInstanceOf(PushMessage::class, $this->dispatched[0]);
    self::assertSame([['channel' => 'queued', 'payload' => ['value' => 1]]], $this->dispatched[0]->getNotifications());
  }

  /**
   * testOnlyNotificationsThatCannotBeQueued
   *
   * @return void
   */
  public function testOnlyNotificationsThatCannotBeQueued(): void
  {
    $channel = new RecordingChannel(payload: null);
    $push = new Push([$channel], $this->statusChecker(true), true, $this->bus());

    self::assertTrue($push->add(new \stdClass())->push());
    self::assertCount(1, $channel->sent);
    self::assertSame([], $this->dispatched, 'No empty PushMessage');
  }

  /**
   * testFallbackWhenTheDispatchFails
   *
   * @return void
   */
  public function testFallbackWhenTheDispatchFails(): void
  {
    $bus = $this->createMock(MessageBusInterface::class);
    $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException('Transport down'));
    $logger = new RecordingLogger();
    $channel = new RecordingChannel();
    $push = new Push([$channel], $this->statusChecker(true), true, $bus, $logger);

    self::assertTrue($push->add(new \stdClass())->add(new \stdClass())->push());
    self::assertCount(2, $channel->sent);
    self::assertSame([LogLevel::WARNING], $logger->levels());
  }

  /**
   * testPushNeverThrows
   *
   * @return void
   */
  public function testPushNeverThrows(): void
  {
    $logger = new RecordingLogger();
    $failing = new RecordingChannel(\ArrayObject::class, 'failing', failure: new \RuntimeException('SMTP down'));
    $channel = new RecordingChannel();
    $push = new Push([$failing, $channel], $this->statusChecker(false), true, null, $logger);

    self::assertFalse($push->add(new \ArrayObject())->add(new \stdClass())->push());
    self::assertCount(1, $channel->sent, 'The other notifications are sent');
    self::assertSame([LogLevel::ERROR], $logger->levels());
    self::assertSame(['channel' => 'failing', 'class' => \RuntimeException::class], $logger->records[0]['context'], 'Without the message of the exception');
    self::assertStringNotContainsString('SMTP down', $logger->records[0]['message']);
  }

  /**
   * testPushReturnsFalseWhenAChannelDoesNotSend
   *
   * @return void
   */
  public function testPushReturnsFalseWhenAChannelDoesNotSend(): void
  {
    $push = new Push([new RecordingChannel(result: false)], $this->statusChecker(false));

    self::assertFalse($push->add(new \stdClass())->push());
  }

  /**
   * testReset
   *
   * @return void
   */
  public function testReset(): void
  {
    $channel = new RecordingChannel();
    $push = new Push([$channel], $this->statusChecker(false));
    $push->add(new \stdClass())->add(new \stdClass());
    self::assertSame(2, $push->count());

    $push->reset();
    self::assertSame(0, $push->count());
    self::assertTrue($push->push());
    self::assertSame([], $channel->sent);
  }

  /**
   * statusChecker
   *
   * @param bool $running a worker "messenger:consume" runs
   *
   * @return ServicesStatusChecker
   */
  private function statusChecker(bool $running): ServicesStatusChecker
  {
    $statusChecker = $this->createStub(ServicesStatusChecker::class);
    $statusChecker->method('getServiceIsRunByCommand')->willReturn($running);

    return $statusChecker;
  }

  /**
   * bus
   * A bus keeping the messages dispatched in $this->dispatched.
   *
   * @return MessageBusInterface
   */
  private function bus(): MessageBusInterface
  {
    $bus = $this->createStub(MessageBusInterface::class);
    $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
      $this->dispatched[] = $message;

      return new Envelope($message);
    });

    return $bus;
  }
}
