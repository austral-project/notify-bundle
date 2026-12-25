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

namespace Austral\NotifyBundle\DependencyInjection;

use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\Mercure\Mercure;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubInterface;

/**
 * Austral Notify Extension.
 *
 * Bridges: config/bridge/admin.yaml when AustralAdminBundle is enabled, config/bridge/email.yaml when
 * AustralEmailBundle is enabled. The hub of mercure-bundle is needed only when austral_notify.mercure.enabled is true.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class AustralNotifyExtension extends Extension
{
  /**
   * load
   *
   * @param array<array-key, mixed> $configs
   * @param ContainerBuilder        $container
   *
   * @return void
   */
  public function load(array $configs, ContainerBuilder $container): void
  {
    $config = $this->processConfiguration(new Configuration(), $configs);
    $container->setParameter('austral_notify.async', $config['async']);
    $container->setParameter('austral_notify.mercure.enabled', $config['mercure']['enabled']);
    $container->setParameter('austral_notify.mercure.domain', $config['mercure']['domain']);
    $container->setParameter('austral_notify.mercure.contexts', array_values(array_unique($config['mercure']['contexts'])));
    $container->setParameter('austral_notify.mercure.subscriptions', $config['mercure']['subscriptions']);
    $container->setParameter('austral_notify.deployment.max_duration', $config['deployment']['max_duration']);
    $container->setParameter('austral_notify.deployment.contexts', array_values(array_unique($config['deployment']['contexts'])));

    $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config'));
    $loader->load('services.yaml');
    if (!$config['mercure']['enabled'])
    {
      // Without Mercure, the application needs no hub: the ones of mercure-bundle are given when they exist
      $container->getDefinition(Mercure::class)
        ->setArgument('$hub', new Reference(HubInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
        ->setArgument('$authorization', new Reference(Authorization::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
    }
    $container->getDefinition(Deployment::class)->setArgument('$cache', new Reference($config['deployment']['cache_pool']));
    if ($this->isBundleEnabled($container, 'AustralAdminBundle'))
    {
      $loader->load('bridge/admin.yaml');
    }
    if ($this->isBundleEnabled($container, 'AustralEmailBundle'))
    {
      $loader->load('bridge/email.yaml');
    }
  }

  /**
   * isBundleEnabled
   *
   * @param ContainerBuilder $container
   * @param string           $name      name of the bundle in kernel.bundles
   *
   * @return bool
   */
  private function isBundleEnabled(ContainerBuilder $container, string $name): bool
  {
    $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];

    return \is_array($bundles) && isset($bundles[$name]);
  }

  /**
   * {@inheritDoc}
   */
  public function getNamespace(): string
  {
    return 'https://austral.dev/schema/dic/austral_notify';
  }
}
