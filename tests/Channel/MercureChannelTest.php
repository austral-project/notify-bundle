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

use Austral\NotifyBundle\Channel\MercureChannel;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Notifier\Message\ChatMessage;

/**
 * MercureChannel: Update of symfony/mercure pushed to the hub of the Mercure service.
 */
#[CoversClass(MercureChannel::class)]
final class MercureChannelTest extends TestCase
{
  /**
   * testSupports
   *
   * @return void
   */
  public function testSupports(): void
  {
    $channel = new MercureChannel(MercureFactory::create());
    self::assertSame('mercure', $channel->getName());
    self::assertTrue($channel->supports(new Update('admin', '{}')));
    self::assertFalse($channel->supports(new ChatMessage('Hello')));
    self::assertFalse(new MercureChannel(MercureFactory::create(enabled: false))->supports(new Update('admin', '{}')), 'Mercure disabled');
  }

  /**
   * testSend
   *
   * @return void
   */
  public function testSend(): void
  {
    $hub = new RecordingHub();
    $channel = new MercureChannel(MercureFactory::create($hub));

    self::assertTrue($channel->send(new Update(['admin', 'https://other.example/topic'], '{"type":"reload"}', true, 'id-1', 'message', 3000), []));
    self::assertCount(1, $hub->updates);
    $update = $hub->updates[0];
    self::assertSame(['https://example.com/admin', 'https://other.example/topic'], $update->getTopics());
    self::assertSame('{"type":"reload"}', $update->getData());
    self::assertTrue($update->isPrivate());
    self::assertSame('id-1', $update->getId());
    self::assertSame('message', $update->getType());
    self::assertSame(3000, $update->getRetry());

    self::assertFalse($channel->send(new ChatMessage('Hello'), []));
    self::assertFalse(new MercureChannel(MercureFactory::create($hub, enabled: false))->send(new Update('admin'), []));
    self::assertCount(1, $hub->updates);
  }

  /**
   * testAlwaysPrivate
   * A public Update is published as a private one, at once or by the worker (Mercure::publish(private: false)
   * publishes a public update).
   *
   * @return void
   */
  public function testAlwaysPrivate(): void
  {
    $update = new Update('admin', '{"type":"reload"}', false);
    self::assertFalse($update->isPrivate());

    $hub = new RecordingHub();
    $channel = new MercureChannel(MercureFactory::create($hub));
    self::assertTrue($channel->send($update, []));
    self::assertTrue($hub->updates[0]->isPrivate(), 'Sent at once');

    $payload = $channel->normalize($update, []);
    self::assertIsArray($payload);
    self::assertArrayNotHasKey('private', $payload);
    [$copy] = $channel->denormalize([...$payload, 'private' => false]);
    self::assertInstanceOf(Update::class, $copy);
    self::assertTrue($copy->isPrivate(), 'A "private" of the payload is ignored');
    self::assertTrue($channel->send($copy, []));
    self::assertTrue($hub->updates[1]->isPrivate(), 'Sent by the worker');
  }

  /**
   * testSendThrowsTheErrorOfTheHub
   *
   * @return void
   */
  public function testSendThrowsTheErrorOfTheHub(): void
  {
    $channel = new MercureChannel(MercureFactory::create(new RecordingHub(failure: new \RuntimeException('Hub down'))));

    $this->expectException(\RuntimeException::class);
    $channel->send(new Update('admin'), []);
  }

  /**
   * testRoundTrip
   * The topics become IRIs when the update is added: the worker publishes them without a request.
   *
   * @return void
   */
  public function testRoundTrip(): void
  {
    $update = new Update(['admin', 'user/12'], '{"type":"reload"}', true, 'id-1', 'message', 3000);
    $payload = new MercureChannel(MercureFactory::create())->normalize($update, []);
    self::assertSame([
      'topics' => ['https://example.com/admin', 'https://example.com/user/12'],
      'data' => '{"type":"reload"}',
      'id' => 'id-1',
      'type' => 'message',
      'retry' => 3000,
    ], $payload);

    $hub = new RecordingHub();
    $worker = new MercureChannel(MercureFactory::create($hub, host: null));
    [$copy, $recipients] = $worker->denormalize($payload);
    self::assertInstanceOf(Update::class, $copy);
    self::assertSame([], $recipients);
    self::assertSame($payload['topics'], $copy->getTopics());
    self::assertSame('{"type":"reload"}', $copy->getData());
    self::assertTrue($copy->isPrivate());
    self::assertSame('id-1', $copy->getId());
    self::assertSame('message', $copy->getType());
    self::assertSame(3000, $copy->getRetry());

    self::assertTrue($worker->send($copy, []));
    self::assertSame(['https://example.com/admin', 'https://example.com/user/12'], $hub->updates[0]->getTopics());
  }

  /**
   * testDenormalizeDefaults
   *
   * @return void
   */
  public function testDenormalizeDefaults(): void
  {
    [$update] = new MercureChannel(MercureFactory::create())->denormalize(['topics' => ['https://example.com/admin']]);
    self::assertInstanceOf(Update::class, $update);
    self::assertSame('', $update->getData());
    self::assertTrue($update->isPrivate(), 'Always private');
    self::assertNull($update->getId());
    self::assertNull($update->getType());
    self::assertNull($update->getRetry());
  }

  /**
   * testNormalizeWithTheConfiguredDomain
   *
   * @return void
   */
  public function testNormalizeWithTheConfiguredDomain(): void
  {
    $payload = new MercureChannel(MercureFactory::create(host: null, domain: 'austral.example'))->normalize(new Update('admin'), []);
    self::assertSame(['https://austral.example/admin'], $payload['topics'] ?? null);
  }

  /**
   * testNormalizeWithoutDomain
   *
   * @return void
   */
  public function testNormalizeWithoutDomain(): void
  {
    $channel = new MercureChannel(MercureFactory::create(host: null));

    self::assertNull($channel->normalize(new Update('admin'), []), 'Unknown domain without request: sent now');
    self::assertNotNull($channel->normalize(new Update('https://example.com/admin'), []), 'IRIs need no domain');
    self::assertNull($channel->normalize(new ChatMessage('Hello'), []));
  }

  /**
   * invalidPayloadProvider
   *
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function invalidPayloadProvider(): iterable
  {
    yield 'no topics' => [['data' => '{}']];
    yield 'empty topics' => [['topics' => []]];
    yield 'topics not a list' => [['topics' => 'https://example.com/admin']];
    yield 'topic not a string' => [['topics' => ['https://example.com/admin', 12]]];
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
    new MercureChannel(MercureFactory::create())->denormalize($payload);
  }
}
