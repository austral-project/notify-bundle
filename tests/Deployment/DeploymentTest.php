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

namespace Austral\NotifyBundle\Tests\Deployment;

use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

/**
 * Deployment: key, state in the cache pool and publication to the topics of the enabled contexts.
 */
#[CoversClass(Deployment::class)]
final class DeploymentTest extends TestCase
{
  private const string KEY = '0123456789abcdef0123456789abcdef';

  /**
   * keyProvider
   *
   * @return iterable<string, array{string|null, string|null, bool}>
   */
  public static function keyProvider(): iterable
  {
    yield 'valid' => [self::KEY, self::KEY, true];
    yield 'longer key configured' => [self::KEY.'-more', self::KEY.'-more', true];
    yield 'wrong' => [self::KEY, strrev(self::KEY), false];
    yield 'prefix' => [self::KEY, substr(self::KEY, 0, -1), false];
    yield 'longer given' => [self::KEY, self::KEY.'0', false];
    yield 'missing' => [self::KEY, null, false];
    yield 'empty given' => [self::KEY, '', false];
    yield 'no key configured' => [null, null, false];
    yield 'empty key configured' => ['', '', false];
    yield 'short key configured' => ['secret', 'secret', false];
    yield 'key of 31 characters' => [substr(self::KEY, 0, 31), substr(self::KEY, 0, 31), false];
  }

  /**
   * testKey
   *
   * @param string|null $key   AUSTRAL_NOTIFY_DEPLOYMENT_KEY
   * @param string|null $given key of the deployment script
   * @param bool        $valid
   *
   * @return void
   */
  #[DataProvider('keyProvider')]
  public function testKey(?string $key, ?string $given, bool $valid): void
  {
    $deployment = new Deployment(new ArrayAdapter(), MercureFactory::create(), $key);
    self::assertSame(null !== $key && \strlen($key) >= Deployment::KEY_MIN_LENGTH, $deployment->isEnabled());
    self::assertSame($valid, $deployment->isKeyValid($given));
  }

  /**
   * testStartAndStop
   *
   * @return void
   */
  public function testStartAndStop(): void
  {
    $cache = new ArrayAdapter();
    $hub = new RecordingHub();
    $deployment = new Deployment($cache, MercureFactory::create($hub, contexts: [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE]), self::KEY, contexts: [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE]);
    self::assertFalse($deployment->isStarted());

    self::assertTrue($deployment->start());
    self::assertTrue($deployment->isStarted());
    self::assertTrue($cache->hasItem(Deployment::CACHE_KEY));
    self::assertTrue($deployment->isStarted(), 'Read again from the pool');

    self::assertTrue($deployment->stop());
    self::assertFalse($deployment->isStarted());
    self::assertFalse($cache->hasItem(Deployment::CACHE_KEY));

    self::assertCount(2, $hub->updates);
    foreach (['start', 'stop'] as $index => $status)
    {
      self::assertSame(['https://example.com/admin', 'https://example.com/website'], $hub->updates[$index]->getTopics());
      self::assertSame(['type' => 'deployment', 'status' => $status], json_decode($hub->updates[$index]->getData(), true));
      self::assertTrue($hub->updates[$index]->isPrivate());
    }
  }

  /**
   * deploymentContextsProvider
   *
   * @return iterable<string, array{list<string>|null, list<string>, list<string>}>
   */
  public static function deploymentContextsProvider(): iterable
  {
    yield 'default: admin only' => [null, [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], ['https://example.com/admin']];
    yield 'website only' => [[Mercure::CONTEXT_WEBSITE], [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], ['https://example.com/website']];
    yield 'context not enabled in Mercure ignored' => [[Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], [Mercure::CONTEXT_WEBSITE], ['https://example.com/website']];
  }

  /**
   * testDeploymentContexts
   * The deployment is published only to the contexts of austral_notify.deployment.contexts enabled in
   * austral_notify.mercure.contexts.
   *
   * @param list<string>|null $contexts        austral_notify.deployment.contexts, null: default
   * @param list<string>      $mercureContexts austral_notify.mercure.contexts
   * @param list<string>      $expected        topics of the update
   *
   * @return void
   */
  #[DataProvider('deploymentContextsProvider')]
  public function testDeploymentContexts(?array $contexts, array $mercureContexts, array $expected): void
  {
    $hub = new RecordingHub();
    $mercure = MercureFactory::create($hub, contexts: $mercureContexts);
    $deployment = null === $contexts ? new Deployment(new ArrayAdapter(), $mercure, self::KEY) : new Deployment(new ArrayAdapter(), $mercure, self::KEY, contexts: $contexts);

    self::assertTrue($deployment->start());
    self::assertCount(1, $hub->updates);
    self::assertSame($expected, $hub->updates[0]->getTopics());
  }

  /**
   * testNoDeploymentContext
   *
   * @return void
   */
  public function testNoDeploymentContext(): void
  {
    $hub = new RecordingHub();
    $deployment = new Deployment(new ArrayAdapter(), MercureFactory::create($hub), self::KEY, contexts: []);

    self::assertTrue($deployment->start());
    self::assertTrue($deployment->isStarted());
    self::assertSame([], $hub->updates);
  }

  /**
   * testStateSharedByThePool
   *
   * @return void
   */
  public function testStateSharedByThePool(): void
  {
    $cache = new ArrayAdapter();
    new Deployment($cache, MercureFactory::create(), self::KEY)->start();

    self::assertTrue(new Deployment($cache, MercureFactory::create(), self::KEY)->isStarted());
  }

  /**
   * testWithoutContext
   *
   * @return void
   */
  public function testWithoutContext(): void
  {
    $hub = new RecordingHub();
    $deployment = new Deployment(new ArrayAdapter(), MercureFactory::create($hub, contexts: []), self::KEY);

    self::assertTrue($deployment->start());
    self::assertSame([], $hub->updates);
  }

  /**
   * testPublicationErrorDoesNotStopTheDeployment
   *
   * @return void
   */
  public function testPublicationErrorDoesNotStopTheDeployment(): void
  {
    $deployment = new Deployment(new ArrayAdapter(), MercureFactory::create(new RecordingHub(failure: new \RuntimeException('Hub down'))), self::KEY);

    self::assertTrue($deployment->start());
    self::assertTrue($deployment->isStarted());
  }

  /**
   * testStateNotSaved
   *
   * @return void
   */
  public function testStateNotSaved(): void
  {
    $pool = new ArrayAdapter();
    $cache = $this->createStub(CacheItemPoolInterface::class);
    $cache->method('getItem')->willReturn($pool->getItem(Deployment::CACHE_KEY));
    $cache->method('save')->willReturn(false);
    $cache->method('deleteItem')->willReturn(false);
    $hub = new RecordingHub();
    $deployment = new Deployment($cache, MercureFactory::create($hub), self::KEY);

    self::assertFalse($deployment->start());
    self::assertFalse($deployment->stop());
    self::assertSame([], $hub->updates, 'Nothing published');
  }

  /**
   * testShortKeyIsLogged
   * A key of less than KEY_MIN_LENGTH characters is ignored with a warning, without the key.
   *
   * @return void
   */
  public function testShortKeyIsLogged(): void
  {
    $logger = new RecordingLogger();
    $deployment = new Deployment(new ArrayAdapter(), MercureFactory::create(), 'short-secret', logger: $logger);

    self::assertFalse($deployment->isEnabled());
    self::assertFalse($deployment->isKeyValid('short-secret'));
    self::assertFalse($deployment->isEnabled());
    self::assertCount(1, $logger->records, 'Logged once by instance');
    foreach ($logger->records as $record)
    {
      self::assertSame(LogLevel::WARNING, $record['level']);
      self::assertSame(['length' => Deployment::KEY_MIN_LENGTH], $record['context']);
      self::assertStringNotContainsString('short-secret', $record['message']);
      self::assertStringNotContainsString('short-secret', var_export($record['context'], true));
    }

    $logger = new RecordingLogger();
    self::assertTrue(new Deployment(new ArrayAdapter(), MercureFactory::create(), self::KEY, logger: $logger)->isEnabled());
    self::assertFalse(new Deployment(new ArrayAdapter(), MercureFactory::create(), null, logger: $logger)->isEnabled());
    self::assertSame([], $logger->records, 'No warning for a valid key or without key');
  }

  /**
   * maxDurationProvider
   *
   * @return iterable<string, array{int|null, int}>
   */
  public static function maxDurationProvider(): iterable
  {
    yield 'default' => [null, 3600];
    yield 'austral_notify.deployment.max_duration' => [120, 120];
  }

  /**
   * testMaxDuration
   * The state expires after max_duration seconds: a deployment never stopped is forgotten.
   *
   * @param int|null $maxDuration argument of the constructor, null: default
   * @param int      $expected    seconds given to expiresAfter()
   *
   * @return void
   */
  #[DataProvider('maxDurationProvider')]
  public function testMaxDuration(?int $maxDuration, int $expected): void
  {
    $item = $this->createMock(CacheItemInterface::class);
    $item->expects(self::once())->method('set')->willReturnSelf();
    $item->expects(self::once())->method('expiresAfter')->with($expected)->willReturnSelf();
    $cache = $this->createStub(CacheItemPoolInterface::class);
    $cache->method('getItem')->willReturn($item);
    $cache->method('save')->willReturn(true);
    $mercure = MercureFactory::create();
    $deployment = null === $maxDuration ? new Deployment($cache, $mercure, self::KEY) : new Deployment($cache, $mercure, self::KEY, $maxDuration);

    self::assertTrue($deployment->start());
  }

  /**
   * poolErrorProvider
   *
   * @return iterable<string, array{string}>
   */
  public static function poolErrorProvider(): iterable
  {
    yield 'getItem' => ['getItem'];
    yield 'save' => ['save'];
    yield 'deleteItem' => ['deleteItem'];
  }

  /**
   * testPoolErrors
   * An exception of the cache pool is logged with its class only: start() and stop() return false, nothing is
   * published.
   *
   * @param string $method method of the pool throwing
   *
   * @return void
   */
  #[DataProvider('poolErrorProvider')]
  public function testPoolErrors(string $method): void
  {
    $pool = new ArrayAdapter();
    $cache = $this->createStub(CacheItemPoolInterface::class);
    $cache->method('getItem')->willReturn($pool->getItem(Deployment::CACHE_KEY));
    $cache->method('save')->willReturn(true);
    $cache->method('deleteItem')->willReturn(true);
    $cache->method($method)->willThrowException(new InvalidArgumentException('Redis down: redis://secret@cache'));
    $hub = new RecordingHub();
    $logger = new RecordingLogger();
    $deployment = new Deployment($cache, MercureFactory::create($hub), self::KEY, logger: $logger);

    $started = $deployment->start();
    $stopped = $deployment->stop();

    self::assertSame('deleteItem' === $method, $started);
    self::assertSame('deleteItem' !== $method, $stopped);
    self::assertSame([LogLevel::ERROR], $logger->levels());
    self::assertSame(['class' => InvalidArgumentException::class], $logger->records[0]['context']);
    self::assertStringNotContainsString('secret', $logger->records[0]['message']);
    self::assertCount(1, $hub->updates, 'Only the operation that succeeded is published');
  }

  /**
   * testStateNotRead
   *
   * @return void
   */
  public function testStateNotRead(): void
  {
    $cache = $this->createStub(CacheItemPoolInterface::class);
    $cache->method('getItem')->willThrowException(new \RuntimeException('Redis down'));

    self::assertFalse(new Deployment($cache, MercureFactory::create(), self::KEY)->isStarted());
  }
}
