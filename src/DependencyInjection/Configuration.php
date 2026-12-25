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

use Austral\NotifyBundle\Mercure\Mercure;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Austral Notify Configuration.
 *
 * austral_notify:
 *   async:              Push sends with Messenger when a worker messenger:consume runs (at once otherwise)
 *   mercure:
 *     enabled:          cookie of the subscriber, template parameter "mercure" and updates of the pages (false: no hub
 *                       is needed)
 *     domain:           domain of the topics (https://<domain>/<topic>), null: the host of the request
 *     contexts:         HTTP contexts of Austral with Mercure: admin, website
 *     subscriptions:    the hub has the "subscriptions" directive: active subscriptions (simultaneous editing)
 *   deployment:
 *     cache_pool:       cache pool of the state of a deployment
 *     max_duration:     seconds after which a deployment never stopped is forgotten
 *     contexts:         contexts whose topic receives the deployment, among mercure.contexts
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class Configuration implements ConfigurationInterface
{
  /**
   * {@inheritDoc}
   */
  public function getConfigTreeBuilder(): TreeBuilder
  {
    $treeBuilder = new TreeBuilder('austral_notify');
    $treeBuilder->getRootNode()
      ->addDefaultsIfNotSet()
      ->children()
        ->booleanNode('async')->defaultTrue()->info('Push sends with Messenger when a worker "messenger:consume" runs, at once otherwise')->end()
        ->arrayNode('mercure')
          ->addDefaultsIfNotSet()
          ->children()
            ->booleanNode('enabled')->defaultTrue()->info('Cookie of the subscriber, template parameter "mercure" and updates of the pages')->end()
            ->scalarNode('domain')->defaultNull()->info('Domain of the topics (https://<domain>/<topic>), null: the host of the request')->end()
            ->arrayNode('contexts')
              ->info('HTTP contexts of Austral with Mercure (cookie, header "austral-tab-uuid", template parameter)')
              ->enumPrototype()->values(array_keys(Mercure::CONTEXTS))->end()
              ->defaultValue([Mercure::CONTEXT_ADMIN])
            ->end()
            ->booleanNode('subscriptions')->defaultFalse()->info('The hub has the "subscriptions" directive: the active subscriptions show the users editing the same entity')->end()
          ->end()
        ->end()
        ->arrayNode('deployment')
          ->addDefaultsIfNotSet()
          ->children()
            ->scalarNode('cache_pool')->cannotBeEmpty()->defaultValue('cache.app')->info('Cache pool (PSR-6) of the state of a deployment, preferably a pool kept by cache:clear and shared by the servers')->end()
            ->integerNode('max_duration')->min(1)->defaultValue(3600)->info('Seconds after which a deployment never stopped is forgotten')->end()
            ->arrayNode('contexts')
              ->info('Contexts whose topic receives the deployment (banner), each one also in mercure.contexts')
              ->enumPrototype()->values(array_keys(Mercure::CONTEXTS))->end()
              ->defaultValue([Mercure::CONTEXT_ADMIN])
            ->end()
          ->end()
        ->end()
      ->end()
      ->validate()
        ->always($this->validateDeploymentContexts(...))
      ->end();

    return $treeBuilder;
  }

  /**
   * validateDeploymentContexts
   * Each context of deployment.contexts must also be in mercure.contexts.
   *
   * @param array{mercure: array{contexts: list<string>}, deployment: array{contexts: list<string>}} $config
   *
   * @return array{mercure: array{contexts: list<string>}, deployment: array{contexts: list<string>}}
   *
   * @throws \InvalidArgumentException when a context of deployment.contexts is not in mercure.contexts (turned into an
   *                                   InvalidConfigurationException by symfony/config)
   */
  private function validateDeploymentContexts(array $config): array
  {
    $missing = array_diff($config['deployment']['contexts'], $config['mercure']['contexts']);
    if ([] !== $missing)
    {
      $enabled = [] === $config['mercure']['contexts'] ? 'none' : '"'.implode('", "', $config['mercure']['contexts']).'"';

      throw new \InvalidArgumentException(\sprintf('The contexts "%s" of "austral_notify.deployment.contexts" are not enabled in "austral_notify.mercure.contexts" (enabled: %s): add them to "mercure.contexts" or remove them from "deployment.contexts".', implode('", "', $missing), $enabled));
    }

    return $config;
  }
}
