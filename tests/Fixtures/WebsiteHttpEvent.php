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

use Austral\HttpBundle\Event\HttpEvent;
use Austral\NotifyBundle\Mercure\Mercure;

/**
 * HTTP event of the context "website" (website-bundle is not a dependency of the bundle): register() makes it
 * the class of Mercure::CONTEXTS['website'] for the tests. Its constants are those of website-bundle, whose events have
 * their own names.
 *
 * @extends HttpEvent<object>
 */
final class WebsiteHttpEvent extends HttpEvent
{
  /**
   * Event of kernel.request (priority 30 of http-bundle) for the requests of the website.
   */
  public const string EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE = 'austral.event.http.website.request.initialise';

  /**
   * Event of kernel.request (after the router and the firewall) for the requests of the website.
   */
  public const string EVENT_AUSTRAL_HTTP_REQUEST = 'austral.event.http.website.request';

  /**
   * Event of kernel.controller for the requests of the website.
   */
  public const string EVENT_AUSTRAL_HTTP_CONTROLLER = 'austral.event.http.website.controller';

  /**
   * Event of kernel.response (priority -2048 of http-bundle) for the requests of the website.
   */
  public const string EVENT_AUSTRAL_HTTP_RESPONSE = 'austral.event.http.website.response';

  /**
   * Event of kernel.exception (priority 2048 of http-bundle) for the requests of the website.
   */
  public const string EVENT_AUSTRAL_HTTP_EXCEPTION = 'austral.event.http.website.exception';

  /**
   * register
   * Alias of the class of the HTTP event of website-bundle, when website-bundle is not installed.
   *
   * @return void
   */
  public static function register(): void
  {
    $class = Mercure::CONTEXTS[Mercure::CONTEXT_WEBSITE];
    if (!class_exists($class))
    {
      class_alias(self::class, $class);
    }
  }
}
