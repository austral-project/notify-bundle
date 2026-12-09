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

namespace Austral\NotifyBundle\Bridge\Admin\Listener;

use Austral\AdminBundle\Configuration\ConfigurationCheck;
use Austral\AdminBundle\Event\ConfigurationCheckEvent;
use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\NotifyBundle\Notification\Push;

/**
 * Austral Configuration Check Listener (austral.admin.configuration_check, bridge with admin-bundle).
 *
 * The checks of notify-bundle on the configuration page of the admin: asynchronous sending and the state of the
 * worker of Messenger, Mercure (hub, contexts, active subscriptions) and the deployment routes.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class ConfigurationCheckListener
{
  public const string CATEGORY = 'notify';

  /**
   * ConfigurationCheckListener constructor
   *
   * @param Push       $push
   * @param Mercure    $mercure
   * @param Deployment $deployment
   * @param bool       $async      austral_notify.async
   */
  public function __construct(
    private readonly Push $push,
    private readonly Mercure $mercure,
    private readonly Deployment $deployment,
    private readonly bool $async,
  ) {
  }

  /**
   * __invoke
   *
   * @param ConfigurationCheckEvent $event
   *
   * @return void
   */
  public function __invoke(ConfigurationCheckEvent $event): void
  {
    $event->add(ConfigurationCheck::check(self::CATEGORY, 'notify_async', $this->async, 'notify.configuration.async.entitled', 'notify.configuration.async.description', ConfigurationCheck::STATUS_INFO));
    if ($this->async)
    {
      if (!$this->push->isMessengerEnabled())
      {
        $event->add(new ConfigurationCheck(self::CATEGORY, 'notify_worker', ConfigurationCheck::STATUS_WARNING, 'notify.configuration.worker.entitled', 'notify.configuration.worker.no_messenger'));
      }
      else
      {
        $event->add(ConfigurationCheck::check(self::CATEGORY, 'notify_worker', $this->push->isWorkerRunning(), 'notify.configuration.worker.entitled', 'notify.configuration.worker.description'));
      }
    }

    $event->add(ConfigurationCheck::check(self::CATEGORY, 'notify_mercure', $this->mercure->isEnabled(), 'notify.configuration.mercure.entitled', 'notify.configuration.mercure.description', ConfigurationCheck::STATUS_INFO));
    if ($this->mercure->isEnabled())
    {
      try
      {
        $hub = $this->mercure->getHub()->getPublicUrl();
      }
      catch (\Throwable)
      {
        $hub = null;
      }
      $event->add(new ConfigurationCheck(self::CATEGORY, 'notify_mercure_hub', null === $hub ? ConfigurationCheck::STATUS_ERROR : null, 'notify.configuration.hub.entitled', 'notify.configuration.hub.description', $hub));
      $event->add(new ConfigurationCheck(self::CATEGORY, 'notify_mercure_contexts', null, 'notify.configuration.contexts.entitled', 'notify.configuration.contexts.description', $this->mercure->getContexts()));
      $event->add(ConfigurationCheck::check(self::CATEGORY, 'notify_mercure_subscriptions', $this->mercure->isSubscriptionsEnabled(), 'notify.configuration.subscriptions.entitled', 'notify.configuration.subscriptions.description', ConfigurationCheck::STATUS_INFO));
    }
    $event->add(ConfigurationCheck::check(self::CATEGORY, 'notify_deployment', $this->deployment->isEnabled(), 'notify.configuration.deployment.entitled', 'notify.configuration.deployment.description', ConfigurationCheck::STATUS_INFO));
  }
}
