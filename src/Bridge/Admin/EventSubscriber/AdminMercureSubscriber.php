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

namespace Austral\NotifyBundle\Bridge\Admin\EventSubscriber;

use Austral\AdminBundle\Event\AdminHttpEvent;
use Austral\AdminBundle\Module\ModuleAction;
use Austral\AdminBundle\Routing\AdminRouteLoader;
use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\EventSubscriber\MercureHttpSubscriber;
use Austral\NotifyBundle\Mercure\Mercure;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Austral Admin Mercure Subscriber (bridge with admin-bundle).
 *
 * Adds to the template parameter "mercure" of the pages of the admin, read by the scripts of the bundle
 * (assets/admin.js), only when MercureHttpSubscriber has started Mercure for the request (context "admin" enabled,
 * user granted the access to the admin), so after it:
 * - deployment: a deployment runs (banner), messages: the texts of the banners (and of their close button);
 * - with the active subscriptions (austral_notify.mercure.subscriptions), presenceTemplate on every page: the
 *   notification "multi-user" of design-bundle, read once by the scripts from the page loaded by the browser (never
 *   from a page loaded by a request);
 * - on the form of an entity (action "edit"), the topic "admin/<path of the module>/<id>": a deletion of the entity
 *   is published there (DeleteListener); with the active subscriptions, presence: the users already on the form,
 *   updated by the subscription events of the topic.
 * The topics of the user ("admin/user/<id>", "admin/user/<id>/tab/<id of the tab>") are added by
 * MercureHttpSubscriber.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class AdminMercureSubscriber implements EventSubscriberInterface
{
  /**
   * AdminMercureSubscriber constructor
   *
   * @param Mercure              $mercure
   * @param Deployment           $deployment
   * @param TranslatorInterface  $translator
   * @param Environment          $twig
   * @param LoggerInterface|null $logger
   */
  public function __construct(
    private readonly Mercure $mercure,
    private readonly Deployment $deployment,
    private readonly TranslatorInterface $translator,
    private readonly Environment $twig,
    private readonly ?LoggerInterface $logger = null,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public static function getSubscribedEvents(): array
  {
    return [
      HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST => ['onRequest', MercureHttpSubscriber::PRIORITY_REQUEST - 1],
    ];
  }

  /**
   * editTopic
   * Topic of the form of an entity of a module.
   *
   * @param string $modulePath
   * @param string $id
   *
   * @return string
   */
  public static function editTopic(string $modulePath, string $id): string
  {
    return 'admin/'.trim($modulePath, '/').'/'.rawurlencode($id);
  }

  /**
   * onRequest
   *
   * @param HttpEventInterface<object> $httpEvent
   *
   * @return void
   */
  public function onRequest(HttpEventInterface $httpEvent): void
  {
    $request = $httpEvent->getKernelEvent()?->getRequest();
    $templateParameters = $httpEvent->getHandler()?->getTemplateParameters();
    if (!$httpEvent instanceof AdminHttpEvent || null === $request || null === $templateParameters || Mercure::CONTEXT_ADMIN !== $this->mercure->getContext())
    {
      return;
    }
    $parameters = [
      'deployment' => $this->deployment->isStarted(),
      'messages' => [
        'deploymentStart' => $this->translator->trans('notify.deployment.start', [], 'austral'),
        'deploymentStop' => $this->translator->trans('notify.deployment.stop', [], 'austral'),
        'removed' => $this->translator->trans('notify.remove.message', [], 'austral'),
        'backToList' => $this->translator->trans('notify.remove.back', [], 'austral'),
        'close' => $this->translator->trans('notify.banner.close', [], 'austral'),
      ],
    ];

    try
    {
      if ($this->mercure->isSubscriptionsEnabled())
      {
        $parameters['presenceTemplate'] = $this->twig->render('@AustralNotify/admin/multi-user/multi-user.html.twig');
      }
    }
    catch (\Throwable $exception)
    {
      $this->logger?->warning('The notification of the users on the same form is not rendered ({class}): {message}', [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
      ]);
    }

    $modulePath = $request->attributes->get(AdminRouteLoader::ATTRIBUTE_MODULE);
    $id = $request->attributes->get('id');
    if (ModuleAction::EDIT === $request->attributes->get(AdminRouteLoader::ATTRIBUTE_ACTION) && \is_string($modulePath) && \is_scalar($id))
    {
      try
      {
        $topic = self::editTopic($modulePath, (string) $id);
        $this->mercure->subscribe($topic)->watchSubscriptions($topic);
        if ($this->mercure->isSubscriptionsEnabled())
        {
          $parameters['presence'] = [
            'subscriptions' => $this->mercure->subscriptions($topic),
          ];
        }
      }
      catch (\Throwable $exception)
      {
        $this->logger?->warning('The topic of the form is not followed ({class}): {message}', [
          'class' => $exception::class,
          'message' => $exception->getMessage(),
        ]);
      }
    }
    $templateParameters->addParameters('mercure', $parameters, true);
  }
}
