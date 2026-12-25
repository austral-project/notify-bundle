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

namespace Austral\NotifyBundle\Mercure;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\RemoteHubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral Mercure.
 *
 * Real time of the pages with the hub of symfony/mercure-bundle (public service austral.notify.mercure):
 *
 *   $mercure->publish('admin', ['type' => 'reload', 'url' => 'current']);
 *
 * - a topic is written relative to the domain ("admin/pages/12") and turned into an IRI by topic():
 *   https://<austral_notify.mercure.domain or host of the request>/admin/pages/12; an IRI is kept as it is;
 * - topics of every page of an enabled context (MercureHttpSubscriber): "<context>" (every subscriber of the
 *   context, anonymous visitors of the website included), and for a logged in user userTopic()
 *   ("<context>/user/<id>") and tabTopic() ("<context>/user/<id>/tab/<id of the tab>"): the topics of a user are
 *   reached only by the subscribers granted for this user in this context;
 * - the updates are private by default: only the subscribers whose cookie grants the topic receive them;
 * - during a request of an enabled context (MercureHttpSubscriber), the topics of the page are collected by
 *   subscribe() / watchSubscriptions(), then authorize() sets the cookie of the subscriber (Authorization of
 *   symfony/mercure, with the user in its payload) and subscribeUrl() gives the URL of the EventSource;
 * - deauthorize() clears the cookie of the subscriber of a request that has it (a user no longer granted);
 * - subscriptions() reads the active subscriptions of a topic (option "subscriptions" of the hub);
 * - both versions of the protocol of the hub are supported (ProtocolVersion: 0.x and 1.0).
 * Nothing is read in the constructor; the state of a request is reset between two requests (kernel.reset).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class Mercure implements ResetInterface
{
  public const string CONTEXT_ADMIN = 'admin';
  public const string CONTEXT_WEBSITE = 'website';

  /**
   * HTTP contexts of Austral: name => class of the HTTP event of the context (http-bundle).
   */
  public const array CONTEXTS = [
    self::CONTEXT_ADMIN => 'Austral\AdminBundle\Event\AdminHttpEvent',
    self::CONTEXT_WEBSITE => 'Austral\WebsiteBundle\Event\WebsiteHttpEvent',
  ];

  /**
   * Header of the id of the tab of the browser (request and response).
   */
  public const string TAB_HEADER = 'austral-tab-uuid';

  /**
   * Path of the subscriptions API and of the subscription events, relative to the hub.
   */
  public const string SUBSCRIPTIONS_PATH = '/.well-known/mercure/subscriptions';

  /**
   * Topics of the page, as IRIs.
   *
   * @var array<string, string>
   */
  private array $topics = [];

  /**
   * Topics whose subscription events are granted, as IRIs.
   *
   * @var array<string, string>
   */
  private array $watchedTopics = [];

  /**
   * @var string|null
   */
  private ?string $context = null;

  /**
   * @var string|null
   */
  private ?string $tabId = null;

  /**
   * Mercure constructor
   *
   * @param HubInterface|null        $hub           default hub of symfony/mercure-bundle, null only when Mercure is
   *                                                disabled and the application has no hub
   * @param Authorization|null       $authorization cookie of the subscriber, null as the hub
   * @param RequestStack             $requestStack
   * @param HttpClientInterface|null $httpClient    subscriptions API
   * @param LoggerInterface|null     $logger
   * @param bool                     $enabled       austral_notify.mercure.enabled
   * @param string|null              $domain        austral_notify.mercure.domain
   * @param list<string>             $contexts      austral_notify.mercure.contexts
   * @param bool                     $subscriptions austral_notify.mercure.subscriptions
   */
  public function __construct(
    private readonly ?HubInterface $hub,
    private readonly ?Authorization $authorization,
    private readonly RequestStack $requestStack,
    private readonly ?HttpClientInterface $httpClient = null,
    private readonly ?LoggerInterface $logger = null,
    private readonly bool $enabled = true,
    private readonly ?string $domain = null,
    private readonly array $contexts = [self::CONTEXT_ADMIN],
    private readonly bool $subscriptions = false,
  ) {
  }

  /**
   * isEnabled
   *
   * @return bool
   */
  public function isEnabled(): bool
  {
    return $this->enabled;
  }

  /**
   * isSubscriptionsEnabled
   * The hub has the "subscriptions" directive (austral_notify.mercure.subscriptions).
   *
   * @return bool
   */
  public function isSubscriptionsEnabled(): bool
  {
    return $this->enabled && $this->subscriptions;
  }

  /**
   * getContexts
   *
   * @return list<string>
   */
  public function getContexts(): array
  {
    return $this->contexts;
  }

  /**
   * isContextEnabled
   *
   * @param string $context one of the CONTEXT_ constants
   *
   * @return bool
   */
  public function isContextEnabled(string $context): bool
  {
    return $this->enabled && \in_array($context, $this->contexts, true);
  }

  /**
   * contextOf
   * The enabled context of an HTTP event of http-bundle.
   *
   * @param object $httpEvent
   *
   * @return string|null null when the event is not the one of an enabled context
   */
  public function contextOf(object $httpEvent): ?string
  {
    foreach ($this->contexts as $context)
    {
      if ($this->enabled && is_a($httpEvent, self::CONTEXTS[$context] ?? '', false))
      {
        return $context;
      }
    }

    return null;
  }

  /**
   * getHub
   *
   * @return HubInterface
   *
   * @throws \LogicException when the application has no hub (Mercure disabled)
   */
  public function getHub(): HubInterface
  {
    return $this->hub ?? throw new \LogicException('The application has no Mercure hub ("mercure.hubs" of symfony/mercure-bundle).');
  }

  /**
   * topic
   * The IRI of a topic: https://<domain>/<topic>; an IRI (with "://") is kept as it is.
   *
   * @param string $topic
   *
   * @return string
   *
   * @throws \LogicException when austral_notify.mercure.domain is not set and there is no request
   */
  public function topic(string $topic): string
  {
    if (str_contains($topic, '://'))
    {
      return $topic;
    }
    $domain = $this->domain ?? $this->requestStack->getMainRequest()?->getHost();
    if (null === $domain || '' === $domain)
    {
      throw new \LogicException('The domain of the Mercure topics is unknown without a request: set "austral_notify.mercure.domain".');
    }

    return 'https://'.rtrim($domain, '/').'/'.ltrim($topic, '/');
  }

  /**
   * publish
   * Publishes an update now (the data are encoded in JSON). Never throws: an error is logged.
   *
   * @param string|list<string>  $topics  topics or IRIs
   * @param array<string, mixed> $data
   * @param bool                 $private only the subscribers granted for a topic receive it
   * @param string|null          $type    SSE event type ("mercure" is reserved by the hub)
   *
   * @return bool false when Mercure is disabled or the update is not published
   */
  public function publish(string|array $topics, array $data, bool $private = true, ?string $type = null): bool
  {
    if (!$this->enabled)
    {
      return false;
    }
    try
    {
      $this->getHub()->publish(new Update(
        array_map($this->topic(...), (array) $topics),
        json_encode($data, \JSON_THROW_ON_ERROR),
        $private,
        null,
        $type,
      ));

      return true;
    }
    catch (\Throwable $exception)
    {
      $this->logger?->error('The Mercure update is not published ({class}): {message}', [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
      ]);

      return false;
    }
  }

  /**
   * userTopic
   * Topic of every page of a user in a context (relative to the domain): "<context>/user/<id>". The context is
   * given, so the topic can be built outside a request (a command, a worker).
   *
   * @param string $context one of the CONTEXT_ constants
   * @param string $userId  id given to the subscribers (MercureHttpSubscriber)
   *
   * @return string
   *
   * @throws \InvalidArgumentException when the context is not one of CONTEXTS
   */
  public function userTopic(string $context, string $userId): string
  {
    if (!\array_key_exists($context, self::CONTEXTS))
    {
      throw new \InvalidArgumentException(\sprintf('The Mercure context "%s" is unknown: use one of "%s".', $context, implode('", "', array_keys(self::CONTEXTS))));
    }

    return $context.'/user/'.rawurlencode($userId);
  }

  /**
   * tabTopic
   * Topic of a tab of the browser of a user in a context (relative to the domain):
   * "<context>/user/<id>/tab/<id of the tab>". A \InvalidArgumentException of userTopic() is thrown when the
   * context is unknown.
   *
   * @param string $context one of the CONTEXT_ constants
   * @param string $userId  id given to the subscribers (MercureHttpSubscriber)
   * @param string $tabId   id of the tab (header "austral-tab-uuid")
   *
   * @return string
   */
  public function tabTopic(string $context, string $userId, string $tabId): string
  {
    return $this->userTopic($context, $userId).'/tab/'.rawurlencode($tabId);
  }

  /**
   * startContext
   * Starts the topics of a request of an enabled context (MercureHttpSubscriber).
   *
   * @param string $context
   * @param string $tabId   id of the tab of the browser
   *
   * @return $this
   */
  public function startContext(string $context, string $tabId): self
  {
    $this->context = $context;
    $this->tabId = $tabId;

    return $this;
  }

  /**
   * getContext
   *
   * @return string|null the context of the current request, null when Mercure is not used by the request
   */
  public function getContext(): ?string
  {
    return $this->context;
  }

  /**
   * getTabId
   *
   * @return string|null
   */
  public function getTabId(): ?string
  {
    return $this->tabId;
  }

  /**
   * subscribe
   * Adds topics to the subscriber of the current request. A \LogicException of topic() is thrown when the domain of
   * the topics is unknown.
   *
   * @param string ...$topics topics or IRIs
   *
   * @return $this
   */
  public function subscribe(string ...$topics): self
  {
    foreach ($topics as $topic)
    {
      $iri = $this->topic($topic);
      $this->topics[$iri] = $iri;
    }

    return $this;
  }

  /**
   * watchSubscriptions
   * The subscriber of the current request also receives the subscription events of a topic (a subscriber arrives
   * or leaves), when the hub has the "subscriptions" directive. A \LogicException of topic() is thrown when the
   * domain of the topics is unknown.
   *
   * @param string $topic topic or IRI
   *
   * @return $this
   */
  public function watchSubscriptions(string $topic): self
  {
    if ($this->isSubscriptionsEnabled())
    {
      $iri = $this->topic($topic);
      $this->watchedTopics[$iri] = $iri;
    }

    return $this;
  }

  /**
   * getTopics
   * The topics collected for the cookie of the current request (subscribe()), to check or debug them.
   *
   * @return list<string> the topics of the current request, as IRIs
   */
  public function getTopics(): array
  {
    return array_values($this->topics);
  }

  /**
   * authorize
   * Sets the cookie of the subscriber for the topics of the current request (written on the response by
   * symfony/mercure), with a payload (the user) seen by the other subscribers in the active subscriptions.
   * Authorization::setCookie() throws an InvalidArgumentException when the hub has no token factory and a
   * RuntimeException when the hub is on another domain (exceptions of symfony/mercure).
   *
   * @param Request $request
   * @param mixed   $payload
   *
   * @return void
   */
  public function authorize(Request $request, mixed $payload = null): void
  {
    $exact = array_values($this->topics);
    $events = array_map($this->subscriptionEventsSelector(...), array_values($this->watchedTopics));
    if ($this->isProtocolV1())
    {
      $topics = [] === $events ? $exact : array_filter(['exact' => $exact, 'urlpattern' => $events]);
      $this->authorization()->setCookie($request, [new Grant([Grant::ACTION_SUBSCRIBE], $topics, $payload)]);

      return;
    }
    $this->authorization()->setCookie(
      $request,
      [new Grant([Grant::ACTION_SUBSCRIBE], array_merge($exact, $events))],
      null,
      null === $payload ? [] : ['mercure' => ['payload' => $payload]],
    );
  }

  /**
   * deauthorize
   * Clears the cookie of the subscriber on a response, whether the request has it or not (its name is the cookie
   * name of the hub, which depends on the version of the protocol): the browser can no longer subscribe to the
   * private topics of a user who is not granted any more. The path of the cookie is the path of the public URL of
   * the hub (symfony/mercure), so the browser does not send it to the pages of the site: the request cannot tell
   * whether it exists, and the cookie is always cleared (the cookie of a user who logged out is also cleared by the
   * logout listener of symfony/mercure-bundle). Never throws: an error of symfony/mercure is logged.
   *
   * @param Request  $request
   * @param Response $response
   *
   * @return bool true when the cookie is cleared
   */
  public function deauthorize(Request $request, Response $response): bool
  {
    try
    {
      $response->headers->setCookie($this->authorization()->createClearCookie($request));

      return true;
    }
    catch (\Throwable $exception)
    {
      $this->logger?->warning('The cookie of the Mercure subscriber is not cleared ({class}): {message}', [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
      ]);

      return false;
    }
  }

  /**
   * subscribeUrl
   * The URL of the EventSource of the current request: the public URL of the hub with the topics of the page and
   * the subscription events of the watched topics.
   *
   * @return string
   */
  public function subscribeUrl(): string
  {
    $parameters = [];
    $events = array_map($this->subscriptionEventsSelector(...), array_values($this->watchedTopics));
    $v1 = $this->isProtocolV1();
    foreach ($this->topics as $topic)
    {
      $parameters[] = ($v1 ? 'match=' : 'topic=').rawurlencode($topic);
    }
    foreach ($events as $selector)
    {
      $parameters[] = ($v1 ? 'match_urlpattern=' : 'topic=').rawurlencode($selector);
    }
    $url = $this->getHub()->getPublicUrl();

    return [] === $parameters ? $url : $url.(str_contains($url, '?') ? '&' : '?').implode('&', $parameters);
  }

  /**
   * subscriptions
   * The active subscriptions of a topic (subscriptions API of the hub, with a token of the token factory of the
   * hub). Never throws: an error is logged.
   *
   * @param string $topic topic or IRI
   *
   * @return list<array{subscriber: string, payload: mixed}> empty when the subscriptions are disabled or cannot be read
   */
  public function subscriptions(string $topic): array
  {
    $factory = $this->isSubscriptionsEnabled() ? $this->getHub()->getFactory() : null;
    if (null === $this->httpClient || null === $factory)
    {
      return [];
    }
    try
    {
      $path = $this->subscriptionsPath($this->topic($topic));
      $hub = $this->getHub();
      $hubUrl = $hub instanceof RemoteHubInterface ? $hub->getUrl() : $hub->getPublicUrl();
      $response = $this->httpClient->request('GET', rtrim($hubUrl, '/').substr($path, \strlen('/.well-known/mercure')), [
        'auth_bearer' => $factory->create([new Grant([Grant::ACTION_SUBSCRIBE], [$path])]),
        'timeout' => 2,
        'max_duration' => 3,
      ]);
      $content = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
      $subscriptions = [];
      foreach (\is_array($content) && \is_array($content['subscriptions'] ?? null) ? $content['subscriptions'] : [] as $subscription)
      {
        if (\is_array($subscription) && false !== ($subscription['active'] ?? true) && \is_string($subscription['subscriber'] ?? null))
        {
          $subscriptions[] = ['subscriber' => $subscription['subscriber'], 'payload' => $subscription['payload'] ?? null];
        }
      }

      return $subscriptions;
    }
    catch (\Throwable $exception)
    {
      $this->logger?->warning('The active Mercure subscriptions are not read ({class}): {message}', [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
      ]);

      return [];
    }
  }

  /**
   * {@inheritDoc}
   */
  public function reset(): void
  {
    $this->topics = [];
    $this->watchedTopics = [];
    $this->context = null;
    $this->tabId = null;
  }

  /**
   * authorization
   *
   * @return Authorization
   *
   * @throws \LogicException when the application has no hub (Mercure disabled)
   */
  private function authorization(): Authorization
  {
    return $this->authorization ?? throw new \LogicException('The application has no Mercure hub ("mercure.hubs" of symfony/mercure-bundle).');
  }

  /**
   * isProtocolV1
   *
   * @return bool
   */
  private function isProtocolV1(): bool
  {
    return ProtocolVersion::V1 === $this->getHub()->getProtocolVersion();
  }

  /**
   * subscriptionsPath
   * Path of the subscriptions of a topic: /.well-known/mercure/subscriptions/exact/<topic> (protocol 1.0),
   * /.well-known/mercure/subscriptions/<topic> (0.x), the topic percent-encoded.
   *
   * @param string $iri
   *
   * @return string
   */
  private function subscriptionsPath(string $iri): string
  {
    return self::SUBSCRIPTIONS_PATH.($this->isProtocolV1() ? '/exact/' : '/').rawurlencode($iri);
  }

  /**
   * subscriptionEventsSelector
   * Topic of the subscription events of a topic: a URL pattern (protocol 1.0) or a URI template (0.x) on the
   * subscriber.
   *
   * @param string $iri
   *
   * @return string
   */
  private function subscriptionEventsSelector(string $iri): string
  {
    return $this->subscriptionsPath($iri).($this->isProtocolV1() ? '/:subscriber' : '/{subscriber}');
  }
}
