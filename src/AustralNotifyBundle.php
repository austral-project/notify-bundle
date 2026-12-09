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

namespace Austral\NotifyBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Austral Notify Bundle.
 *
 * Notifications of Austral: Push sends emails of email-bundle and the messages of symfony/notifier (SMS, chat,
 * notifications), at once or with Messenger; Mercure gives the real time of the pages (cookie of the subscriber,
 * updates, active subscriptions), used by the admin for the simultaneous editing, the deletions and the
 * deployments. Its resources follow the structure recommended by Symfony, at the root of the package: config/,
 * templates/, translations/ and assets/.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class AustralNotifyBundle extends Bundle
{
  /**
   * {@inheritDoc}
   */
  public function getPath(): string
  {
    // Modern structure: config/, templates/, translations/ and assets/ are at the root of the bundle
    return \dirname(__DIR__);
  }
}
