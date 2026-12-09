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

namespace Austral\NotifyBundle\Tests\Fixtures;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\RemoteHubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Hub of symfony/mercure keeping the published updates, or failing like an unreachable hub.
 */
final class RecordingHub implements HubInterface, RemoteHubInterface
{
  /**
   * @var list<Update>
   */
  public array $updates = [];

  /**
   * RecordingHub constructor
   *
   * @param ProtocolVersion            $protocolVersion
   * @param TokenFactoryInterface|null $factory
   * @param string                     $url             internal URL of the hub
   * @param string                     $publicUrl
   * @param \Throwable|null            $failure         thrown by publish()
   */
  public function __construct(
    private readonly ProtocolVersion $protocolVersion = ProtocolVersion::V1,
    private readonly ?TokenFactoryInterface $factory = null,
    private readonly string $url = 'http://mercure/.well-known/mercure',
    private readonly string $publicUrl = 'https://example.com/.well-known/mercure',
    private readonly ?\Throwable $failure = null,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public function getUrl(): string
  {
    return $this->url;
  }

  /**
   * {@inheritDoc}
   */
  public function getPublicUrl(): string
  {
    return $this->publicUrl;
  }

  /**
   * {@inheritDoc}
   */
  public function getFactory(): ?TokenFactoryInterface
  {
    return $this->factory;
  }

  /**
   * {@inheritDoc}
   */
  public function publish(Update $update): string
  {
    if (null !== $this->failure)
    {
      throw $this->failure;
    }
    $this->updates[] = $update;

    return 'urn:uuid:'.\count($this->updates);
  }

  /**
   * {@inheritDoc}
   */
  public function getProtocolVersion(): ProtocolVersion
  {
    return $this->protocolVersion;
  }

  /**
   * {@inheritDoc}
   */
  public function getCookieName(): string
  {
    return $this->protocolVersion->getDefaultCookieName();
  }
}
