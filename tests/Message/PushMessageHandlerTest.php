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

namespace Austral\NotifyBundle\Tests\Message;

use Austral\NotifyBundle\Message\PushMessage;
use Austral\NotifyBundle\Message\PushMessageHandler;
use Austral\NotifyBundle\Notification\Push;
use Austral\NotifyBundle\Tests\Fixtures\RecordingChannel;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use Austral\ToolsBundle\Services\ServicesStatusChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * PushMessageHandler: the worker sends the notifications of a PushMessage now, errors logged without retry.
 */
#[CoversClass(PushMessageHandler::class)]
#[CoversClass(PushMessage::class)]
final class PushMessageHandlerTest extends TestCase
{
  /**
   * testSend
   *
   * @return void
   */
  public function testSend(): void
  {
    $first = new RecordingChannel(name: 'first');
    $second = new RecordingChannel(name: 'second');
    $bus = $this->createMock(MessageBusInterface::class);
    $bus->expects(self::never())->method('dispatch');
    $handler = new PushMessageHandler([$first, $second], $this->push([$first, $second], $bus));

    $handler(new PushMessage([
      ['channel' => 'second', 'payload' => ['value' => 'b']],
      ['channel' => 'first', 'payload' => ['value' => 'a']],
    ]));
    self::assertCount(1, $first->sent);
    self::assertCount(1, $second->sent);
    self::assertInstanceOf(\stdClass::class, $first->sent[0]['notification']);
    self::assertSame('a', $first->sent[0]['notification']->value ?? null);
    self::assertSame('b', $second->sent[0]['notification']->value ?? null);
  }

  /**
   * testErrorsAreLoggedWithoutRetry
   *
   * @return void
   */
  public function testErrorsAreLoggedWithoutRetry(): void
  {
    $logger = new RecordingLogger();
    $channel = new RecordingChannel();
    $failing = new RecordingChannel(name: 'failing', failure: new \RuntimeException('Transport down'));
    $handler = new PushMessageHandler([$channel, $failing], $this->push([$channel, $failing], null, $logger), $logger);

    $handler(new PushMessage([
      ['channel' => 'unknown', 'payload' => ['value' => 1]],
      ['channel' => 'recording', 'payload' => []],
      ['channel' => 'failing', 'payload' => ['value' => 2]],
      ['channel' => 'recording', 'payload' => ['value' => 3]],
    ]));

    self::assertCount(1, $channel->sent, 'The other notifications are sent');
    self::assertSame(3, $channel->sent[0]['notification']->value ?? null);
    self::assertSame([LogLevel::ERROR, LogLevel::ERROR, LogLevel::ERROR], $logger->levels());
    self::assertSame('unknown', $logger->records[0]['context']['channel']);
    self::assertSame(\InvalidArgumentException::class, $logger->records[1]['context']['class']);
    self::assertSame(['channel' => 'failing', 'class' => \RuntimeException::class], $logger->records[2]['context'], 'Without the message of the exception');
    foreach ($logger->records as $record)
    {
      self::assertStringNotContainsString('Transport down', $record['message']);
    }
  }

  /**
   * testInvalidNotifications
   * A notification of the transport without a string channel or an array payload is logged, the next ones are sent.
   *
   * @return void
   */
  public function testInvalidNotifications(): void
  {
    $logger = new RecordingLogger();
    $channel = new RecordingChannel();
    $handler = new PushMessageHandler([$channel], $this->push([$channel], null, $logger), $logger);
    /** @var list<array{channel: string, payload: array<string, mixed>}> $notifications as read from the transport */
    $notifications = [
      'not an array',
      ['payload' => ['value' => 1]],
      ['channel' => 12, 'payload' => ['value' => 2]],
      ['channel' => 'recording'],
      ['channel' => 'recording', 'payload' => 'value'],
      ['channel' => 'recording', 'payload' => ['value' => 3]],
    ];

    $handler(new PushMessage($notifications));

    self::assertCount(1, $channel->sent, 'The next notifications are sent');
    self::assertSame(3, $channel->sent[0]['notification']->value ?? null);
    self::assertSame(array_fill(0, 5, LogLevel::ERROR), $logger->levels());
  }

  /**
   * push
   *
   * @param list<RecordingChannel>   $channels
   * @param MessageBusInterface|null $bus
   * @param RecordingLogger|null     $logger
   *
   * @return Push
   */
  private function push(array $channels, ?MessageBusInterface $bus = null, ?RecordingLogger $logger = null): Push
  {
    $statusChecker = $this->createStub(ServicesStatusChecker::class);
    $statusChecker->method('getServiceIsRunByCommand')->willReturn(true);
    if (null === $bus)
    {
      $bus = $this->createStub(MessageBusInterface::class);
      $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
    }

    return new Push($channels, $statusChecker, true, $bus, $logger);
  }
}
