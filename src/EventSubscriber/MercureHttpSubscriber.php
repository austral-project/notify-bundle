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

namespace Austral\NotifyBundle\EventSubscriber;

use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\NotifyBundle\Mercure\Mercure;
use Austral\SecurityBundle\Entity\Interfaces\UserInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Austral Mercure Http Subscriber.
 *
 * Mercure in the requests of the enabled contexts (austral_notify.mercure.contexts, HTTP events of http-bundle and of
 * website-bundle, which gives its own names to its events):
 * - request: the id of the tab (header "austral-tab-uuid" of the request, a new one otherwise) and the topics
 *   of every page: "<context>", and when a user is logged in "<context>/user/<id>" and
 *   "<context>/user/<id>/tab/<id of the tab>" (Mercure::userTopic(), Mercure::tabTopic());
 * - controller (after the bridges, which add the topics of the page): the cookie of the subscriber, with the user
 *   in its payload, and the template parameter "mercure" (url of the EventSource, tabId, user);
 * - response: the header "austral-tab-uuid".
 * Context "admin": nothing is done (no topic, no cookie, no template parameter "mercure") without an authenticated
 * user granted ROLE_ADMIN_ACCESS (role of the admin, UserInterface::ROLE_ADMIN_ACCESS of security-bundle): the
 * login and password pages of the admin have no Mercure, and the cookie of the subscriber is always cleared on the
 * response (Mercure::deauthorize(), nothing else is set). Context "website": the anonymous visitors are accepted
 * (topic "<context>" only, cookie without user), as the updates of the website are public to its visitors.
 * The id of a user of security-bundle is its id; another user of the firewall is known by the SHA-256 hash of its
 * identifier, without name (the identifier is never given to the other subscribers).
 * A request of another context, or with Mercure disabled, is not changed.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class MercureHttpSubscriber implements EventSubscriberInterface
{
  /**
   * Priority of the request: after the subscribers of the contexts (admin and website: 1024), which set the handler.
   */
  public const int PRIORITY_REQUEST = 512;

  /**
   * Priority of the controller: after the bridges.
   */
  public const int PRIORITY_CONTROLLER = -1024;

  /**
   * Names of the events of the context "website": constants EVENT_AUSTRAL_HTTP_* of
   * Austral\WebsiteBundle\Event\WebsiteHttpEvent (website-bundle is not a dependency of the bundle).
   */
  public const string EVENT_WEBSITE_REQUEST = 'austral.event.http.website.request';
  public const string EVENT_WEBSITE_CONTROLLER = 'austral.event.http.website.controller';
  public const string EVENT_WEBSITE_RESPONSE = 'austral.event.http.website.response';

  /**
   * Role of the users of the admin (UserInterface::ROLE_ADMIN_ACCESS of security-bundle, suggested only).
   */
  public const string ADMIN_ROLE = 'ROLE_ADMIN_ACCESS';

  /**
   * Color of an avatar given to the other subscribers: #rgb or #rrggbb.
   */
  private const string COLOR_PATTERN = '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/iD';

  /**
   * MercureHttpSubscriber constructor
   *
   * @param Mercure                            $mercure
   * @param TokenStorageInterface|null         $tokenStorage
   * @param LoggerInterface|null               $logger
   * @param AuthorizationCheckerInterface|null $authorizationChecker access to the admin (none: no Mercure in the admin)
   */
  public function __construct(
    private readonly Mercure $mercure,
    private readonly ?TokenStorageInterface $tokenStorage = null,
    private readonly ?LoggerInterface $logger = null,
    private readonly ?AuthorizationCheckerInterface $authorizationChecker = null,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public static function getSubscribedEvents(): array
  {
    return [
      HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST => ['onRequest', self::PRIORITY_REQUEST],
      HttpEventInterface::EVENT_AUSTRAL_HTTP_CONTROLLER => ['onController', self::PRIORITY_CONTROLLER],
      HttpEventInterface::EVENT_AUSTRAL_HTTP_RESPONSE => ['onResponse', 0],
      self::EVENT_WEBSITE_REQUEST => ['onRequest', self::PRIORITY_REQUEST],
      self::EVENT_WEBSITE_CONTROLLER => ['onController', self::PRIORITY_CONTROLLER],
      self::EVENT_WEBSITE_RESPONSE => ['onResponse', 0],
    ];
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
    $context = $this->mercure->contextOf($httpEvent);
    $request = $httpEvent->getKernelEvent()?->getRequest();
    if (null === $context || null === $request || !$this->isGranted($context))
    {
      return;
    }
    $tabId = $request->headers->get(Mercure::TAB_HEADER);
    if (null === $tabId || !Uuid::isValid($tabId))
    {
      $tabId = Uuid::uuid4()->toString();
    }
    try
    {
      $this->mercure->startContext($context, $tabId)->subscribe($context);
      $user = $this->user();
      if (null !== $user)
      {
        $this->mercure->subscribe($this->mercure->userTopic($context, $user['id']), $this->mercure->tabTopic($context, $user['id'], $tabId));
      }
    }
    catch (\LogicException $exception)
    {
      $this->logger?->warning('Mercure is not started for the request: {message}', ['message' => $exception->getMessage()]);
      $this->mercure->reset();
    }
  }

  /**
   * onController
   *
   * @param HttpEventInterface<object> $httpEvent
   *
   * @return void
   */
  public function onController(HttpEventInterface $httpEvent): void
  {
    $request = $httpEvent->getKernelEvent()?->getRequest();
    if (null === $this->mercure->getContext() || null === $request)
    {
      return;
    }
    $user = $this->user();
    try
    {
      $this->mercure->authorize($request, null === $user ? null : ['user' => $user]);
    }
    catch (\Throwable $exception)
    {
      $this->logger?->error('The cookie of the Mercure subscriber is not set ({class}): {message}', [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
      ]);

      return;
    }
    $httpEvent->getHandler()?->getTemplateParameters()?->addParameters('mercure', [
      'url' => $this->mercure->subscribeUrl(),
      'tabId' => $this->mercure->getTabId(),
      'user' => $user['id'] ?? null,
    ], true);
  }

  /**
   * onResponse
   *
   * @param HttpEventInterface<object> $httpEvent
   *
   * @return void
   */
  public function onResponse(HttpEventInterface $httpEvent): void
  {
    $kernelEvent = $httpEvent->getKernelEvent();
    if (!$kernelEvent instanceof ResponseEvent)
    {
      return;
    }
    $tabId = $this->mercure->getTabId();
    if (null !== $tabId)
    {
      $kernelEvent->getResponse()->headers->set(Mercure::TAB_HEADER, $tabId);

      return;
    }
    $context = $this->mercure->contextOf($httpEvent);
    if (null !== $context && !$this->isGranted($context))
    {
      $this->mercure->deauthorize($kernelEvent->getRequest(), $kernelEvent->getResponse());
    }
  }

  /**
   * isGranted
   * Mercure may be used by the request of a context: always for "website", only for an authenticated user granted
   * ADMIN_ROLE for "admin".
   *
   * @param string $context
   *
   * @return bool
   */
  private function isGranted(string $context): bool
  {
    if (Mercure::CONTEXT_ADMIN !== $context)
    {
      return true;
    }
    if (null === $this->authorizationChecker || null === $this->tokenStorage?->getToken()?->getUser())
    {
      return false;
    }
    try
    {
      return $this->authorizationChecker->isGranted(self::ADMIN_ROLE);
    }
    catch (\Throwable)
    {
      return false;
    }
  }

  /**
   * user
   * The user of the request, as given to the other subscribers (payload of the cookie): a user of security-bundle
   * with its id, name, initials and avatar color; another user with the SHA-256 hash of its identifier, without
   * name nor initials (the scripts show a neutral label).
   *
   * @return array{id: string, name: string|null, initial: string|null, color: string|null}|null
   */
  private function user(): ?array
  {
    $user = $this->tokenStorage?->getToken()?->getUser();
    if (null === $user)
    {
      return null;
    }
    if (!$user instanceof UserInterface)
    {
      return ['id' => hash('sha256', $user->getUserIdentifier()), 'name' => null, 'initial' => null, 'color' => null];
    }
    $name = trim(($user->getFirstname() ?? '').' '.($user->getLastname() ?? ''));
    $initial = mb_substr($user->getFirstname() ?? '', 0, 1).mb_substr($user->getLastname() ?? '', 0, 1);
    $color = $user->getAvatarColor();

    return [
      'id' => $user->getId(),
      'name' => '' !== $name ? $name : $user->getUsername(),
      'initial' => mb_strtoupper('' !== $initial ? $initial : mb_substr($user->getUsername(), 0, 1)),
      'color' => null !== $color && 1 === preg_match(self::COLOR_PATTERN, $color) ? $color : null,
    ];
  }
}
