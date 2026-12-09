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

use Austral\NotifyBundle\Mercure\Mercure;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the Mercure service of the tests.
 */
final class MercureFactory
{
  /**
   * create
   *
   * @param HubInterface|null        $hub           a RecordingHub by default
   * @param string|null              $host          host of the main request, null: no request
   * @param string|null              $domain        austral_notify.mercure.domain
   * @param list<string>             $contexts      austral_notify.mercure.contexts
   * @param bool                     $enabled       austral_notify.mercure.enabled
   * @param bool                     $subscriptions austral_notify.mercure.subscriptions
   * @param HttpClientInterface|null $httpClient
   * @param LoggerInterface|null     $logger
   *
   * @return Mercure
   */
  public static function create(
    ?HubInterface $hub = null,
    ?string $host = 'example.com',
    ?string $domain = null,
    array $contexts = [Mercure::CONTEXT_ADMIN],
    bool $enabled = true,
    bool $subscriptions = false,
    ?HttpClientInterface $httpClient = null,
    ?LoggerInterface $logger = null,
  ): Mercure {
    $hub ??= new RecordingHub();
    $requestStack = new RequestStack();
    if (null !== $host)
    {
      $requestStack->push(Request::create("https://{$host}/admin"));
    }

    return new Mercure(
      $hub,
      new Authorization(new HubRegistry($hub)),
      $requestStack,
      $httpClient,
      $logger,
      $enabled,
      $domain,
      $contexts,
      $subscriptions,
    );
  }
}
