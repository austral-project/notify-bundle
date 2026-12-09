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

namespace Austral\NotifyBundle\Tests\DependencyInjection;

use Austral\NotifyBundle\DependencyInjection\Configuration;
use Austral\NotifyBundle\Mercure\Mercure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * Configuration austral_notify: default values and validation.
 */
#[CoversClass(Configuration::class)]
final class ConfigurationTest extends TestCase
{
  /**
   * testDefaultValues
   *
   * @return void
   */
  public function testDefaultValues(): void
  {
    self::assertSame([
      'async' => true,
      'mercure' => [
        'enabled' => true,
        'domain' => null,
        'contexts' => [Mercure::CONTEXT_ADMIN],
        'subscriptions' => false,
      ],
      'deployment' => [
        'cache_pool' => 'cache.app',
        'max_duration' => 3600,
        'contexts' => [Mercure::CONTEXT_ADMIN],
      ],
    ], $this->process([]));
  }

  /**
   * testDeploymentContexts
   *
   * @return void
   */
  public function testDeploymentContexts(): void
  {
    $config = $this->process([
      'mercure' => ['contexts' => [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE]],
      'deployment' => ['contexts' => [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE]],
    ]);
    self::assertSame([Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], $config['deployment']['contexts']);

    $config = $this->process(['mercure' => ['contexts' => [Mercure::CONTEXT_WEBSITE]], 'deployment' => ['contexts' => [Mercure::CONTEXT_WEBSITE]]]);
    self::assertSame([Mercure::CONTEXT_WEBSITE], $config['deployment']['contexts']);

    self::assertSame([], $this->process(['deployment' => ['contexts' => []]])['deployment']['contexts'], 'No context: the deployment is not published');
  }

  /**
   * testUnknownDeploymentContext
   *
   * @return void
   */
  public function testUnknownDeploymentContext(): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->expectExceptionMessage('austral_notify.deployment.contexts');
    $this->process(['deployment' => ['contexts' => ['api']]]);
  }

  /**
   * deploymentContextNotEnabledProvider
   *
   * @return iterable<string, array{array<string, mixed>, string, string}>
   */
  public static function deploymentContextNotEnabledProvider(): iterable
  {
    yield 'website not enabled' => [['deployment' => ['contexts' => [Mercure::CONTEXT_WEBSITE]]], '"website"', '(enabled: "admin")'];
    yield 'default admin, admin not enabled' => [['mercure' => ['contexts' => [Mercure::CONTEXT_WEBSITE]]], '"admin"', '(enabled: "website")'];
    yield 'no Mercure context' => [['mercure' => ['contexts' => []]], '"admin"', '(enabled: none)'];
  }

  /**
   * testDeploymentContextNotEnabled
   * A context of deployment.contexts must also be in mercure.contexts.
   *
   * @param array<string, mixed> $config
   * @param string               $contexts the contexts in the message
   * @param string               $enabled  the enabled contexts in the message
   *
   * @return void
   */
  #[DataProvider('deploymentContextNotEnabledProvider')]
  public function testDeploymentContextNotEnabled(array $config, string $contexts, string $enabled): void
  {
    try
    {
      $this->process($config);
      self::fail('An InvalidConfigurationException is expected');
    }
    catch (InvalidConfigurationException $exception)
    {
      self::assertStringContainsString('The contexts '.$contexts.' of "austral_notify.deployment.contexts" are not enabled in "austral_notify.mercure.contexts" '.$enabled, $exception->getMessage());
    }
  }

  /**
   * testWebsiteContext
   *
   * @return void
   */
  public function testWebsiteContext(): void
  {
    $config = $this->process(['mercure' => ['contexts' => [Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE]]]);
    self::assertSame([Mercure::CONTEXT_ADMIN, Mercure::CONTEXT_WEBSITE], $config['mercure']['contexts']);
  }

  /**
   * testUnknownContext
   *
   * @return void
   */
  public function testUnknownContext(): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->process(['mercure' => ['contexts' => ['api']]]);
  }

  /**
   * testEmptyCachePool
   *
   * @return void
   */
  public function testEmptyCachePool(): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->process(['deployment' => ['cache_pool' => '']]);
  }

  /**
   * testMaxDuration
   *
   * @return void
   */
  public function testMaxDuration(): void
  {
    self::assertSame(120, $this->process(['deployment' => ['max_duration' => 120]])['deployment']['max_duration']);
    self::assertSame(1, $this->process(['deployment' => ['max_duration' => 1]])['deployment']['max_duration']);
  }

  /**
   * invalidMaxDurationProvider
   *
   * @return iterable<string, array{mixed}>
   */
  public static function invalidMaxDurationProvider(): iterable
  {
    yield 'zero' => [0];
    yield 'negative' => [-60];
    yield 'string' => ['3600'];
    yield 'float' => [1.5];
  }

  /**
   * testInvalidMaxDuration
   *
   * @param mixed $maxDuration
   *
   * @return void
   */
  #[DataProvider('invalidMaxDurationProvider')]
  public function testInvalidMaxDuration(mixed $maxDuration): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->process(['deployment' => ['max_duration' => $maxDuration]]);
  }

  /**
   * process
   *
   * @param array<string, mixed> $config
   *
   * @return array<string, mixed>
   */
  private function process(array $config): array
  {
    return new Processor()->processConfiguration(new Configuration(), [$config]);
  }
}
