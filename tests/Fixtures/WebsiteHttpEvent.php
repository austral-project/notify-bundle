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
 * the class of Mercure::CONTEXTS['website'] for the tests.
 *
 * @extends HttpEvent<object>
 */
final class WebsiteHttpEvent extends HttpEvent
{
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
