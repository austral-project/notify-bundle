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

namespace Austral\NotifyBundle\Deployment;

use Austral\NotifyBundle\Mercure\Mercure;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Austral Deployment.
 *
 * State of a deployment of the project, started and stopped by the deployment script (DeploymentController, key
 * of AUSTRAL_NOTIFY_DEPLOYMENT_KEY, at least KEY_MIN_LENGTH characters): kept in a cache pool
 * (austral_notify.deployment.cache_pool) for austral_notify.deployment.max_duration seconds at most (a deployment
 * never stopped is forgotten), and published with Mercure to the topics of the contexts of
 * austral_notify.deployment.contexts that are enabled in austral_notify.mercure.contexts
 * ({"type": "deployment", "status": "start"|"stop"}, IRIs on austral_notify.mercure.domain, or on the host of the
 * request of the deployment script when it is not set); the admin shows a banner while it runs.
 * An error of the cache pool is logged and the deployment script receives {"status": "error"}.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class Deployment
{
  public const string CACHE_KEY = 'austral_notify.deployment';

  public const string STATUS_START = 'start';
  public const string STATUS_STOP = 'stop';

  /**
   * Minimum length of the key: a shorter key is ignored (no deployment route).
   */
  public const int KEY_MIN_LENGTH = 32;

  /**
   * The warning of a key too short is logged once by instance.
   *
   * @var bool
   */
  private bool $shortKeyLogged = false;

  /**
   * Deployment constructor
   *
   * @param CacheItemPoolInterface $cache       austral_notify.deployment.cache_pool
   * @param Mercure                $mercure
   * @param string|null            $key         AUSTRAL_NOTIFY_DEPLOYMENT_KEY, null, empty or too short: no deployment route
   * @param int                    $maxDuration austral_notify.deployment.max_duration, in seconds
   * @param list<string>           $contexts    austral_notify.deployment.contexts
   * @param LoggerInterface|null   $logger
   */
  public function __construct(
    private readonly CacheItemPoolInterface $cache,
    private readonly Mercure $mercure,
    #[\SensitiveParameter] private readonly ?string $key = null,
    private readonly int $maxDuration = 3600,
    private readonly array $contexts = [Mercure::CONTEXT_ADMIN],
    private readonly ?LoggerInterface $logger = null,
  ) {
  }

  /**
   * isEnabled
   * A key of KEY_MIN_LENGTH characters at least is set: the deployment routes answer. A shorter key is ignored,
   * with a warning in the log (without the key), logged once by instance.
   *
   * @return bool
   */
  public function isEnabled(): bool
  {
    if (null === $this->key || '' === $this->key)
    {
      return false;
    }
    if (\strlen($this->key) < self::KEY_MIN_LENGTH)
    {
      if (!$this->shortKeyLogged)
      {
        $this->shortKeyLogged = true;
        $this->logger?->warning('The deployment key AUSTRAL_NOTIFY_DEPLOYMENT_KEY is ignored: it needs {length} characters at least.', ['length' => self::KEY_MIN_LENGTH]);
      }

      return false;
    }

    return true;
  }

  /**
   * isKeyValid
   *
   * @param string|null $key key given by the deployment script
   *
   * @return bool
   */
  public function isKeyValid(#[\SensitiveParameter] ?string $key): bool
  {
    return $this->isEnabled() && null !== $key && hash_equals((string) $this->key, $key);
  }

  /**
   * isStarted
   *
   * @return bool
   */
  public function isStarted(): bool
  {
    try
    {
      return $this->cache->getItem(self::CACHE_KEY)->isHit();
    }
    catch (\Throwable)
    {
      return false;
    }
  }

  /**
   * start
   * Saves the state for max_duration seconds at most. Never throws: an error of the cache pool is logged.
   *
   * @return bool false when the state is not saved
   */
  public function start(): bool
  {
    try
    {
      $item = $this->cache->getItem(self::CACHE_KEY);
      $item->set(time());
      $item->expiresAfter($this->maxDuration);
      if (!$this->cache->save($item))
      {
        return false;
      }
    }
    catch (\Throwable $exception)
    {
      $this->logger?->error('The state of the deployment is not saved ({class}).', ['class' => $exception::class]);

      return false;
    }
    $this->publish(self::STATUS_START);

    return true;
  }

  /**
   * stop
   * Never throws: an error of the cache pool is logged.
   *
   * @return bool false when the state is not removed
   */
  public function stop(): bool
  {
    try
    {
      if (!$this->cache->deleteItem(self::CACHE_KEY))
      {
        return false;
      }
    }
    catch (\Throwable $exception)
    {
      $this->logger?->error('The state of the deployment is not removed ({class}).', ['class' => $exception::class]);

      return false;
    }
    $this->publish(self::STATUS_STOP);

    return true;
  }

  /**
   * publish
   * To the contexts of austral_notify.deployment.contexts enabled in austral_notify.mercure.contexts.
   *
   * @param string $status
   *
   * @return void
   */
  private function publish(string $status): void
  {
    $contexts = array_values(array_intersect($this->contexts, $this->mercure->getContexts()));
    if ([] !== $contexts)
    {
      $this->mercure->publish($contexts, ['type' => 'deployment', 'status' => $status]);
    }
  }
}
