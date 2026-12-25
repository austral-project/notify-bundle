# Austral Notify

[![Version](https://img.shields.io/packagist/v/austral/notify-bundle?label=version)](https://packagist.org/packages/austral/notify-bundle)
[![CI](https://github.com/austral-project/notify-bundle/actions/workflows/ci.yml/badge.svg?branch=4.x)](https://github.com/austral-project/notify-bundle/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/austral/notify-bundle/php?version=4.x-dev)](https://packagist.org/packages/austral/notify-bundle)
[![Symfony](https://img.shields.io/badge/symfony-7.4-black)](https://symfony.com/releases/7.4)
[![License](https://img.shields.io/github/license/austral-project/notify-bundle)](LICENSE)

Notifications of the site sent at once or by a Messenger worker (emails of email-bundle, SMS, chat messages and notifications of symfony/notifier, Mercure updates), and the real time of the pages with Mercure: users on the same form, deleted entities and deployments shown in the back office.

> This bundle is part of [Austral](https://github.com/austral-project), a modular back office and CMS for Symfony.

## Requirements

- PHP 8.4 or higher
- Symfony 7.4
- A Mercure hub (symfony/mercure-bundle, installed with the bundle), except with `mercure.enabled: false`
- Optional:
  - symfony/messenger, to send the notifications with a worker;
  - the transports of symfony/notifier of the project (texter, chatter, notifier), for SMS, chat messages and notifications;
  - [austral/email-bundle](https://github.com/austral-project/email-bundle), to push its emails (`TemplateEmail`);
  - [austral/admin-bundle](https://github.com/austral-project/admin-bundle), for the real time of the back office and the configuration page;
  - [austral/security-bundle](https://github.com/austral-project/security-bundle), for the name, the initials and the color of a user shown to the other users;
  - symfony/http-client, to read the active subscriptions of the hub (users on the same form);
  - symfony/mercure-notifier, to send the notifications of symfony/notifier to a Mercure hub (chatter transport).

## Installation

```bash
composer require austral/notify-bundle
```

The Flex recipe registers the bundle, copies `config/packages/austral_notify.yaml` and `config/routes/austral_notify.yaml`, and adds `AUSTRAL_NOTIFY_DEPLOYMENT_KEY` (empty) to `.env`. Then:

1. Configure the Mercure hub (recipe of symfony/mercure-bundle: `MERCURE_URL`, `MERCURE_PUBLIC_URL`, `MERCURE_JWT_SECRET` in `.env.local`). The public URL of the hub must be on the domain of the site (or a sub-domain of it): the browser sends the cookie of the subscriber to the hub. See [Hub](#hub) for the version of its protocol.
2. Set `austral_notify.mercure.domain`, or restrict the hosts with `framework.trusted_hosts` (see [Warnings](#warnings)).
3. Optional: route `Austral\NotifyBundle\Message\PushMessage` to a transport (see [Asynchronous sending](#asynchronous-sending)).
4. Optional: write the deployment key (see [Deployments](#deployments)).
5. With admin-bundle, build the administration again (`npm run build`): the scripts of the bundle are added to it (see [Scripts](#scripts)).

If you do not use Symfony Flex, register the bundle in `config/bundles.php`:

```php
return [
    // ...
    Austral\NotifyBundle\AustralNotifyBundle::class => ['all' => true],
];
```

and import the routes of the deployments:

```yaml
# config/routes/austral_notify.yaml
austral_notify:
  resource: '@AustralNotifyBundle/config/routes.yaml'
```

## Configuration

All the keys are optional; the values below are the defaults:

```yaml
# config/packages/austral_notify.yaml
austral_notify:
  async: true                 # Push sends with Messenger when a worker "messenger:consume" runs, at once otherwise
  mercure:
    enabled: true             # cookie of the subscriber, template parameter "mercure" and updates of the pages
    domain: ~                 # domain of the topics (https://<domain>/<topic>); null: the host of the request
    contexts: [ admin ]       # HTTP contexts of Austral with Mercure: admin, website
    subscriptions: false      # true when the hub has the "subscriptions" directive (users on the same form)
  deployment:
    cache_pool: cache.app     # cache pool (PSR-6) of the state of a deployment
    max_duration: 3600        # seconds after which a deployment never stopped is forgotten (integer, 1 at least)
    contexts: [ admin ]       # contexts whose topic receives the deployment, each one also in mercure.contexts
```

| Key | Default | Container parameter |
|-----|---------|---------------------|
| `async` | `true` | `austral_notify.async` |
| `mercure.enabled` | `true` | `austral_notify.mercure.enabled` |
| `mercure.domain` | `null` (host of the request) | `austral_notify.mercure.domain` |
| `mercure.contexts` | `[admin]` (values: `admin`, `website`) | `austral_notify.mercure.contexts` |
| `mercure.subscriptions` | `false` | `austral_notify.mercure.subscriptions` |
| `deployment.cache_pool` | `cache.app` | none (the service of the pool is given to `Deployment`) |
| `deployment.max_duration` | `3600` | `austral_notify.deployment.max_duration` |
| `deployment.contexts` | `[admin]` (values: `admin`, `website`, each one also in `mercure.contexts`) | `austral_notify.deployment.contexts` |

A context of `deployment.contexts` missing from `mercure.contexts` makes the configuration invalid (the message names the contexts): with `mercure.contexts: [ website ]` only, set `deployment.contexts` too (`[ website ]` or `[]`).

The XML namespace of the configuration is `https://austral.dev/schema/dic/austral_notify`.

### Hub

`protocol_version` of symfony/mercure-bundle 0.7 must be the one of the hub. It is `1.0` by default: write `0.x` for an older hub.

```yaml
# config/packages/mercure.yaml
mercure:
  hubs:
    default:
      url: '%env(MERCURE_URL)%'                 # address of the hub for PHP
      public_url: '%env(MERCURE_PUBLIC_URL)%'   # address of the hub for the browser
      protocol_version: '1.0'
      jwt:
        secret: '%env(MERCURE_JWT_SECRET)%'
        publish: ['*']
        claims:                                 # needed by the protocol 1.0 with "secret"
          iss: https://www.example.com          # who signs the tokens: the site
          sub: my-site                          # for whom: the application
          client_id: my-site
```

| | `0.x` | `1.0` |
|---|---|---|
| `jwt.claims` | not needed | `iss`, `sub` and `client_id` needed: the container is not built without them |
| Cookie | `mercureAuthorization` | `__Secure-mercure_access_token`: the public URL of the hub must be in HTTPS |

With `austral_notify.mercure.enabled: false`, the application needs no hub: `mercure.hubs` can be empty.

## Usage

### Push: send notifications

`Push` is the API of the bundle: inject `Austral\NotifyBundle\Notification\Push` (or the public alias `austral.notify.push`), add the notifications with `add()`, then send them with `push()`:

```php
use Austral\EmailBundle\Model\TemplateEmail;
use Austral\NotifyBundle\Notification\Push;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\Recipient;

public function __construct(private readonly Push $push) {}

$this->push
  ->add(TemplateEmail::create('contact')->object($contact)->vars(['name' => $name]))
  ->add(new SmsMessage('+33600000000', 'Your order is ready'))
  ->add(new ChatMessage('A new order is waiting'))
  ->add(new Notification('New order', ['email', 'sms']), new Recipient('admin@example.com', '+33600000000'))
  ->add(new Update('admin/orders', json_encode(['type' => 'reload', 'url' => 'current'])))
  ->push();
```

- `add(object $notification, RecipientInterface ...$recipients)`: the recipients are those of a `Notification`. Each kind of notification is sent by a channel (a service tagged `austral.notify.channel`). `add()` throws an `\InvalidArgumentException` when no channel sends it (email-bundle not enabled, no texter, no chatter, no notifier, Mercure disabled…).
- `push(?bool $async = null): bool` sends the notifications added, then forgets them. It never throws: an error is logged and `push()` returns `false`.
- `count()` gives the number of notifications waiting for `push()` (tests, debug).
- The notifications added and not pushed are forgotten between two requests (`kernel.reset`).

| Notification | Channel | Sent by |
|---|---|---|
| `Austral\EmailBundle\Model\TemplateEmail` | `email` (`Bridge\Email\EmailChannel`, only when email-bundle is enabled) | `EmailSender::send($email, async: false)` of email-bundle |
| `Symfony\Component\Notifier\Message\SmsMessage` | `sms` (`Channel\SmsChannel`) | the texter of the project (`framework.notifier.texter_transports`) |
| `Symfony\Component\Notifier\Message\ChatMessage` | `chat` (`Channel\ChatChannel`) | the chatter of the project (`framework.notifier.chatter_transports`) |
| `Symfony\Component\Notifier\Notification\Notification` | `notification` (`Channel\NotificationChannel`) | the notifier of the project, to the recipients given to `add()`, on the channels of the notification (`framework.notifier.channel_policy` when it has none) |
| `Symfony\Component\Mercure\Update` | `mercure` (`Channel\MercureChannel`, only when Mercure is enabled) | the hub of symfony/mercure-bundle, **always as a private update** |

An `Update` given to `Push` is always published private, whatever `Update::isPrivate()` says: only the subscribers granted for its topics receive it. Its topics are written relative to the domain (`admin/orders`) or as IRIs, and are turned into IRIs when it is pushed (see [Mercure](#mercure)). To publish a public update, or to publish at once without `Push`, use `Mercure::publish()`.

The errors of the transports are logged with the class of the exception and the channel only, never with their message (it may hold an address or a phone number).

### Asynchronous sending

`push(async: null)` uses `austral_notify.async`; `push(async: true)` and `push(async: false)` force it. Asynchronous notifications are queued in **one** Messenger message, `Austral\NotifyBundle\Message\PushMessage` (scalar values and arrays only, never an entity nor an object), when:

- symfony/messenger is installed (the bus `messenger.default_bus`);
- a worker `messenger:consume` runs, as seen by its heartbeat (`ServicesStatusChecker` of tools-bundle, written by the worker in the pool `austral_tools.status.cache_pool`: a pool shared by the web server and the worker when they run in separate containers);
- the notification can be queued.

These notifications are always sent at once (they cannot be queued):

- a `TemplateEmail` with secret variables (`secretVars()`);
- an `SmsMessage` or a `ChatMessage` with options, linked to a `Notification`, or of a class of the project;
- a `Notification` of a class of the project, with an exception, or with recipients that are not `Recipient`;
- an `Update` whose topics cannot be turned into IRIs (no `mercure.domain` and no request).

When the message cannot be dispatched, the notifications are sent at once (a warning is logged). The handler `Austral\NotifyBundle\Message\PushMessageHandler` (tag `messenger.message_handler`) sends each notification of the message with its channel; an unknown channel or an invalid payload is logged and the other notifications are sent. It never throws: a failed notification is logged and not retried (a retry would send the others again), except an email, tried again alone (see below). The entity of a `TemplateEmail` is queued by its class and id and read again by the worker (`EmailDelivery::findObject()` of email-bundle).

The worker gives the email of a `TemplateEmail` to the queue of email-bundle (`Austral\EmailBundle\Message\EmailSenderMessage`): when the mail server fails, email-bundle lets Messenger try this email again (`retry_strategy`), and it is sent once. Route this message too: without its routing, the email is sent at once by the worker, without another try.

The bundle does not configure Messenger: route the messages to a transport of the project.

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      async: '%env(MESSENGER_TRANSPORT_DSN)%'
    routing:
      'Austral\NotifyBundle\Message\PushMessage': async
      'Austral\EmailBundle\Message\EmailSenderMessage': async   # with email-bundle
```

```bash
php bin/console messenger:consume async
```

Without routing, the message is handled at once by the bus, in the request.

### Mercure

`Austral\NotifyBundle\Mercure\Mercure` (public alias `austral.notify.mercure`) gives the real time of the pages with the hub of symfony/mercure-bundle.

#### Topics

A topic is written relative to the domain (`admin/pages/12`) and turned into an IRI by `topic()`: `https://<austral_notify.mercure.domain or host of the request>/admin/pages/12`. An IRI (with `://`) is kept as it is. Without `mercure.domain` and without a request (a command, a worker), `topic()` throws a `\LogicException`.

| Topic | Subscribed by |
|---|---|
| `<context>` (`admin`, `website`) | every page of an enabled context: every subscriber of the context (in `website`, the anonymous visitors too) |
| `<context>/user/<id>` (`userTopic($context, $userId)`) | every page of a logged in user in this context |
| `<context>/user/<id>/tab/<id of the tab>` (`tabTopic($context, $userId, $tabId)`) | one tab of the browser of a logged in user in this context |
| `admin/<module path>/<entity id>` (`AdminMercureSubscriber::editTopic()`) | the form of an entity in the admin |

The id of the tab is a UUID, sent by the scripts in the header `austral-tab-uuid` of their requests (a new one otherwise) and given back in the header `austral-tab-uuid` of the response. The topics of a user are reached only by the subscribers granted for this user in this context: a user on the website (`website/user/12`) receives nothing published for the admin (`admin/user/12`). `userTopic()` and `tabTopic()` take the context (`Mercure::CONTEXT_ADMIN`, `Mercure::CONTEXT_WEBSITE`; another value throws an `\InvalidArgumentException`), so they work outside a request too (with `mercure.domain` set).

The topic of a context is the topic "for everyone" of this context. A general announcement to the visitors of the website, logged in or not, is published on `website` (with `website` in `mercure.contexts`): `$this->mercure->publish('website', ['type' => 'hook', 'announcement' => 12])`. The website has no script in the browser yet (it will come with website-bundle): see [Scripts](#scripts).

Nobody listens to a topic of the project until a page subscribes to it. Subscribe the page in a listener of the request, after `MercureHttpSubscriber` and before the controller:

```php
use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\NotifyBundle\EventSubscriber\MercureHttpSubscriber;
use Austral\NotifyBundle\Mercure\Mercure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class OrderTopicSubscriber implements EventSubscriberInterface
{
  public function __construct(private readonly Mercure $mercure) {}

  public static function getSubscribedEvents(): array
  {
    // On the website: MercureHttpSubscriber::EVENT_WEBSITE_REQUEST
    return [HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST => ['onRequest', MercureHttpSubscriber::PRIORITY_REQUEST - 1]];
  }

  public function onRequest(HttpEventInterface $httpEvent): void
  {
    $route = $httpEvent->getKernelEvent()?->getRequest()->attributes->get('_route');
    if (Mercure::CONTEXT_ADMIN === $this->mercure->getContext() && 'austral_admin.module.orders.list' === $route)
    {
      $this->mercure->subscribe('admin/orders');
    }
  }
}
```

#### Publish

```php
use Austral\NotifyBundle\Mercure\Mercure;

public function __construct(private readonly Mercure $mercure) {}

$this->mercure->publish('admin', ['type' => 'reload', 'url' => 'current']);
$this->mercure->publish(['website', 'https://example.com/news'], ['type' => 'hook', 'news' => 12], private: false);
```

`publish(string|array $topics, array $data, bool $private = true, ?string $type = null): bool` publishes at once (the data are encoded in JSON). The update is **private by default**: only the subscribers whose cookie grants one of its topics receive it. `$type` is the SSE event type (`mercure` is reserved by the hub). It never throws: it returns `false` when Mercure is disabled or the update is not published (the error is logged).

#### Contexts and cookie of the subscriber

In the requests of the contexts of `mercure.contexts` (HTTP events of http-bundle, and those of website-bundle for `website`), `MercureHttpSubscriber`:

- subscribes the page to its topics: `<context>`, and with a logged in user `<context>/user/<id>` and `<context>/user/<id>/tab/<id of the tab>`; the bridges add the topics of the page (form of an entity);
- sets the cookie of the subscriber (`Authorization` of symfony/mercure), with the user in its payload;
- gives the template parameter `mercure`: `url` (URL of the EventSource with the topics of the page), `tabId`, `user` (id of the user, or `null`);
- writes the header `austral-tab-uuid` on the response.

| Context | Mercure is used |
|---|---|
| `admin` | only for an authenticated user granted `ROLE_ADMIN_ACCESS` (checked with `security.authorization_checker`; without it, never). The login and forgotten password pages have no Mercure; the cookie of the subscriber is always cleared on the response of such a page (`Mercure::deauthorize()`, nothing else is set). |
| `website` | for every visitor: an anonymous visitor gets the topic `website` only, with a cookie without user. |

A request of another context, or with Mercure disabled, is not changed.

Lifetime of the cookie: it is the one of `Authorization` of symfony/mercure, not an option of notify-bundle: `mercure.default_cookie_lifetime` (seconds), else `framework.session.cookie_lifetime` (else the `session.cookie_lifetime` of PHP). The JWT expires (`exp`) after this lifetime, or after **1 hour** when it is `0` (the cookie then lasts for the session of the browser). Each page of the context sets the cookie again.

Logout: the listener of symfony/mercure-bundle clears the cookie of every hub on the response of the logout (`mercure.clear_cookie_on_logout`, `true` by default, needs symfony/security-http): keep it enabled. notify-bundle has no listener of its own.

The user given to the other subscribers (payload of the cookie, `{"user": {...}}`):

- a user of security-bundle: `id`, `name` (first name and last name, else the username), `initial`, `color` (avatar color, kept only when it is `#rgb` or `#rrggbb`);
- another user of the firewall: `id` is the SHA-256 hash of its identifier (`getUserIdentifier()`), `name`, `initial` and `color` are `null` (the scripts show the translated label `notify.multi_user.unknown`). The identifier itself is never given to the other subscribers.

`Mercure` also offers `subscribe()`, `watchSubscriptions()`, `authorize()`, `deauthorize()`, `subscribeUrl()` and `getTopics()` for the topics of the current request, `getContext()`, `getTabId()`, `isEnabled()`, `isContextEnabled()`, `isSubscriptionsEnabled()`, `getContexts()` and `getHub()`. Both versions of the protocol of the hub (0.x and 1.0) are supported.

#### Users on the same form (active subscriptions)

With admin-bundle, the form of an entity subscribes to `admin/<module path>/<entity id>`. When the hub has the `subscriptions` directive and `mercure.subscriptions` is `true`:

- the page also receives the subscription events of this topic (a subscriber arrives or leaves);
- `subscriptions()` reads the active subscriptions of the topic from the subscriptions API of the hub (`/.well-known/mercure/subscriptions`, timeout 2 s, at most 3 s; symfony/http-client is needed); without it, or on error, the list is empty (a warning is logged);
- the admin shows the other users on the form (notification `multi-user` of design-bundle, template `@AustralNotify/admin/multi-user/multi-user.html.twig`, given on every page of the admin as `presenceTemplate` and read once by the script from the page loaded by the browser): initials and color, the current user not shown, a user with several tabs shown once.

```caddyfile
# Caddyfile of the hub
mercure {
  # ...
  subscriptions
}
```

```yaml
# config/packages/austral_notify.yaml
austral_notify:
  mercure:
    subscriptions: true
```

Only the users granted `ROLE_ADMIN_ACCESS` in the context `admin` get the cookie of the admin, so only they are seen and see the others.

### Deleted entities

With admin-bundle, when an entity is deleted in the admin (events `austral.admin.object.delete_before` and `austral.admin.object.delete_after`), `{"type": "remove", "tabId": "<tab of the deletion>", "url": "<list of the module>"}` is published on the topic of its form, once at the end of the request (`kernel.response`): one update with the topics of all the entities deleted (by 500), also for the action "delete all"; an update that is not published stops the next ones. The other tabs open on this form show a banner (`notify.remove.message`) with a link back to the list (`notify.remove.back`): the page is not redirected. The tab that deleted the entity shows nothing.

### Deployments

A deployment script tells the admin that a deployment runs: a banner (`notify.deployment.start`) is shown on the pages of the contexts of `deployment.contexts` (`[admin]` by default) until it stops (`notify.deployment.stop`).

1. Write a random key of **32 characters at least** in `AUSTRAL_NOTIFY_DEPLOYMENT_KEY` (`.env.local` or a secret):

   ```bash
   openssl rand -hex 32
   ```

   Without a key, or with a shorter key (a warning is logged, without the key), the routes answer 404.

2. Call the routes from the deployment script, before and after the deployment, with the key in the header `X-Austral-Deployment-Key`:

   ```bash
   curl -X POST -H "X-Austral-Deployment-Key: $KEY" https://example.com/_austral/notify/deployment/start
   # ... deployment ...
   curl -X POST -H "X-Austral-Deployment-Key: $KEY" https://example.com/_austral/notify/deployment/stop
   ```

| Route | Path |
|---|---|
| `austral_notify_deployment_start` | `POST /_austral/notify/deployment/start` |
| `austral_notify_deployment_stop` | `POST /_austral/notify/deployment/stop` |

| Answer | When |
|---|---|
| 200 `{"status": "deployment-start"}` / `{"status": "deployment-stop"}` | the state is saved (start) or removed (stop) and published |
| 403 `{"status": "forbidden"}` | wrong or missing key in the header (compared with `hash_equals()`) |
| 404 | no key of 32 characters at least in the environment |
| 500 `{"status": "error"}` | the state cannot be saved in the cache pool (logged) |

The state is kept in the cache pool of `deployment.cache_pool` for `deployment.max_duration` seconds at most: a deployment never stopped is forgotten. `{"type": "deployment", "status": "start"|"stop"}` is published on the topics of the contexts of `deployment.contexts` (IRIs on `mercure.domain`, or on the host of the request of the script). On `website`, the update reaches every visitor, but the website has no script to show it yet.

Security:

- call the routes over **HTTPS** only: the key is in a header;
- the routes are called without a session: make them reachable by the script, in `config/packages/security.yaml`, either with a rule of `access_control` before the rules of the admin:

  ```yaml
  security:
    access_control:
      - { path: ^/_austral/notify/deployment/, roles: PUBLIC_ACCESS }
  ```

  or with a firewall without security, placed **before** the other firewalls (the first firewall whose pattern matches is used):

  ```yaml
  security:
    firewalls:
      austral_notify_deployment:
        pattern: ^/_austral/notify/deployment/
        security: false
      # ... the other firewalls (dev, admin, main) after it
  ```

- add a **rate limiter** on these routes, for example with nginx (adapt the location to the configuration of the server):

  ```nginx
  # http { ... }
  limit_req_zone $binary_remote_addr zone=austral_notify_deployment:1m rate=6r/m;

  # server { ... }
  location ^~ /_austral/notify/deployment/ {
      limit_req zone=austral_notify_deployment burst=2 nodelay;
      try_files $uri /index.php$is_args$args;
  }
  ```

- use a **persistent** cache pool that `cache:clear` does not empty and that all the servers share (a Redis pool, for example):

  ```yaml
  framework:
    cache:
      pools:
        cache.austral_notify:
          adapter: cache.adapter.redis
  austral_notify:
    deployment:
      cache_pool: cache.austral_notify
  ```

### Scripts

The bundle ships no build. With admin-bundle, its `encore.mjs` is detected by the `encore.mjs` of admin-bundle (`vendor/austral/notify-bundle/encore.mjs`), and `configureAustralAdmin()` adds `assets/admin.js` to the entry of the administration, after the scripts of admin-bundle: nothing to write in `webpack.config.mjs`, and no npm package is needed (native `EventSource`). Build the administration again after the installation:

```bash
npm run build
```

`assets/admin.js` registers the module `Mercure` of the design system (`assets/modules/mercure`), disabled with `Config.disableModule("Mercure")`. It reads the template parameter `mercure` in `body[data-mercure]` (written by the layout of admin-bundle) and opens an `EventSource` on its `url` with the cookie of the subscriber (`withCredentials`): the script never reads a token. It sends the id of the tab in the header `austral-tab-uuid` of the requests of design-bundle, and opens the `EventSource` again after a page loaded by a request (hook `response.refresh`) only when the new page has Mercure (`body[data-mercure]`) with the same `tabId`: any other response keeps the current parameters and `EventSource`. The template of the users on the same form (`presenceTemplate`) is read once from the page loaded by the browser and never replaced by a response.

| Data of an update (JSON) | Effect |
|---|---|
| `{"type": "deployment", "status": "start"\|"stop"}` | banner of the deployment |
| `{"type": "remove", "tabId", "url"}` | banner of the deleted entity, link to `url` (same origin only), not in the tab `tabId` |
| `{"type": "reload"\|"refresh", "url", "reloadElements"}` | loads again the page (`url` empty or `current`) or a URL of the same origin (another URL is ignored); `reloadElements`: CSS selectors of the elements to replace, none: see below. `reload` also updates the title and the classes of the page |
| `{"event": {"name", "query"}}`, `{"events": [{"name", "query", "vars"}]}` | events dispatched on the elements of the selector `query` |
| `{"type": "hook"}` | hook `mercure.event` (`{module, data}`) |
| subscription event of the hub | users on the same form |

Without `reloadElements`, the content of the page of the administration (`#austral-admin-content`) is replaced; any other page, or another URL, is loaded again by the browser. Nothing is done when the user has typed something in it: it would be lost. The elements of `reloadElements` are always replaced, with what is typed in them.

An invalid selector received from the hub is ignored (`console.warn`). Hooks: `mercure.initialise` (`{module}`) before the `EventSource` is opened, `mercure.event` for the type `hook`. The DOM event `mercure::initialise` opens the `EventSource` again. The banners are stacked at the bottom of the window, in live regions (`polite`, `assertive` for the errors), each with a close button (`notify.banner.close`); their colors are variables of the theme of design-bundle.

The context `website` gets the template parameter `mercure` and the cookie, but the website has **no script in the browser yet**: it will come with website-bundle. Until then, the scripts of the bundle are added to the administration only; a project may print `body[data-mercure]` in the layout of the website and load its own script that reads it. `encore.mjs` exports the `assets/` folder of the bundle as `assetsPath`.

### Configuration page

With admin-bundle, the configuration page of the admin (event `austral.admin.configuration_check`, category `notify`) shows: asynchronous sending (`async`), the state of the worker (or the absence of symfony/messenger), Mercure enabled, the public URL of the hub, the contexts with Mercure, the active subscriptions, and the deployment routes (key set or not).

### Custom channel

A channel sends one kind of notification: implement `Austral\NotifyBundle\Channel\PushChannelInterface` and tag the service `austral.notify.channel`.

```php
use Austral\NotifyBundle\Channel\PushChannelInterface;

final class WebhookChannel implements PushChannelInterface
{
  public function getName(): string { return 'webhook'; }                  // name of the channel in a PushMessage

  public function supports(object $notification): bool { return $notification instanceof WebhookCall; }

  public function send(object $notification, array $recipients): bool { /* send now */ return true; }

  public function normalize(object $notification, array $recipients): ?array
  {
    return ['url' => $notification->url, 'body' => $notification->body]; // scalar values and arrays only; null: sent now
  }

  public function denormalize(array $payload): array
  {
    return [new WebhookCall($payload['url'], $payload['body']), []];      // the notification and its recipients
  }
}
```

```yaml
# config/services.yaml
services:
  App\Notify\WebhookChannel:
    tags:
      - { name: austral.notify.channel }
```

`Push` gives a notification to the first channel whose `supports()` returns `true`; the worker finds the channel of a queued notification by `getName()`. `send()` may throw (an error of the transport): `Push` logs it. `denormalize()` throws an `\InvalidArgumentException` for an invalid payload. Never put an entity or an object in the payload of `normalize()`: return `null` to send the notification at once.

## Warnings

- **Domain of the topics.** Without `mercure.domain`, the topics are built on the host of the request: restrict the hosts with `framework.trusted_hosts`, or set `mercure.domain`. A command or a worker has no request: `topic()` throws a `\LogicException`, an `Update` pushed there is not queued and is not published (`push()` logs the error and returns `false`), and `Mercure::publish()` returns `false`.
- **Domain of the hub.** The public URL of the hub must be on the domain of the site or a sub-domain of it: otherwise the cookie of the subscriber cannot be set (the error is logged and the page has no Mercure).
- **One cookie by browser.** The cookie of the subscriber has one name by hub, and each page sets it with its own topics (its tab, its form): the browser keeps one cookie for all its tabs. After a page loaded in another tab (a new login, another form), an `EventSource` of a former tab that reconnects (network, hub restarted) gets the cookie of the other tab: the topics of its tab and of its form are lost until it is reloaded.
- **Admin and website on the same hub.** With `admin` and `website` in `mercure.contexts` and the same domain of hub, a visit of the website writes the cookie of the admin again, with the topics of the website only: an admin open in the same browser that reconnects loses its topics until it is reloaded. `Mercure` uses the default hub of mercure-bundle only.
- **Shared cache and website.** With `website` in `mercure.contexts`, each page sets the cookie of its visitor (a token) and has its own `tabId`: never put these pages in a shared cache (CDN, `s-maxage`).
- **Path of the cookie.** symfony/mercure sets the cookie on the path of the public URL of the hub (`/.well-known/mercure`): the browser sends it only to the hub, never to the pages of the site. A page of the admin without a granted user cannot know whether the cookie exists, so it always clears it (`Set-Cookie` on the login page); the logout is also covered by the listener of mercure-bundle. A user who is no longer granted and opens no page of the admin keeps the cookie until the expiry of its JWT (see the lifetime of the cookie in [Contexts and cookie of the subscriber](#contexts-and-cookie-of-the-subscriber)).
- **Updates of `Push`.** An `Update` given to `Push` is always private. A subscriber that is not granted its topics (an anonymous visitor of the website, a page of another context) does not receive it: publish public updates with `Mercure::publish(..., private: false)`.
- **Worker.** When the web server and the worker do not share the pool `austral_tools.status.cache_pool` (default `cache.app` on the filesystem, in separate containers), the worker is never seen and every notification is sent at once.
- **Admin.** Without security (`security.authorization_checker`), or for a user without `ROLE_ADMIN_ACCESS`, the admin has no Mercure: no banner, no users on the same form.

## Administration

With [austral/admin-bundle](https://github.com/austral-project/admin-bundle), the bridge `src/Bridge/Admin/` is loaded (nothing to configure):

- `AdminMercureSubscriber`: the template parameter `mercure` of the admin (state of the deployment, texts of the banners, and on the form of an entity its topic, its active subscriptions and the template `multi-user`), only when Mercure is started for the request;
- `DeleteListener`: the update `remove` at the end of a request that deleted entities;
- `ConfigurationCheckListener`: the checks of the configuration page.

The template `@AustralNotify/admin/multi-user/multi-user.html.twig` can be overridden in `templates/bundles/AustralNotifyBundle/admin/multi-user/multi-user.html.twig`. The texts are in the domain `austral` (`notify.*`).

## Documentation

The full documentation is available at https://austral.dev.

## Versions

| Bundle | Symfony | PHP | Branch |
|--------|---------|-----|---------|
| 4.x    | 7.4     | ≥ 8.4 | `4.x` |
| 3.1    | 5.4 / 6.4 | ≥ 8.0 | `3.1` (maintenance) |

See the [CHANGELOG](CHANGELOG.md) and, to upgrade from 3.1, [UPGRADE-4.0](UPGRADE-4.0.md).

## Contributing

Contributions are welcome: see the [contributing guide](https://github.com/austral-project/.github/blob/master/CONTRIBUTING.md). To report a security issue, follow the [security policy](https://github.com/austral-project/.github/blob/master/SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).

## Credits

Created by [Matthieu Beurel](https://www.mbeurel.com). Sponsored by [Yipikai Studio](https://yipikai.studio).
