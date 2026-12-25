# Upgrade from 3.1 to 4.0

## Requirements

- PHP 8.4 minimum
- Symfony 7.4, with symfony/notifier
- symfony/mercure `^0.10` and symfony/mercure-bundle `^0.7`
- symfony/messenger, only to send the notifications with a worker (optional)
- austral/email-bundle 4.0, only to push its emails (optional)
- austral/admin-bundle 4.0, only for the real time of the back office (optional)

## Update the dependencies

```diff
- "austral/notify-bundle": "^3.1"
+ "austral/notify-bundle": "^4.0"
```

All `austral/*` packages must be upgraded to `^4.0` at the same time. austral/email-bundle is no longer required by the bundle: require it if the project pushes its emails. lcobucci/jwt is no longer required: remove it if the project does not use it itself. Run the Flex recipe (or copy its files): `config/packages/austral_notify.yaml`, `config/routes/austral_notify.yaml` and `AUSTRAL_NOTIFY_DEPLOYMENT_KEY` in `.env`.

Before the upgrade, empty the Messenger queues that hold a `MercureMessage` of 3.1 (run the worker of 3.1 until they are empty): this class is removed and its messages cannot be read anymore.

## Breaking changes

### Structure of the bundle

The bundle follows the structure recommended by Symfony: `src/`, `config/`, `templates/`, `translations/` and `assets/` at the root of the package (the `Resources/` folder is removed). The XML namespace of the configuration is `https://austral.dev/schema/dic/austral_notify` (`https://austral.app/...` in 3.1).

The skeleton `Resources/config/squelette/austral_notify.yaml` is removed: the configuration is copied by the Flex recipe.

### Sending notifications: `Push`

`Push::add(string $type, array $values)` and the constants `Push::TYPE_MERCURE` and `Push::TYPE_MAIL` are removed. Give one object by notification to `add()`: a `TemplateEmail` of email-bundle, an `SmsMessage`, a `ChatMessage` or a `Notification` of symfony/notifier (with its recipients), or an `Update` of symfony/mercure.

```diff
- use Austral\NotifyBundle\Notification\Push;
-
- $push->add(Push::TYPE_MAIL, [
-   'email_template_keyname' => 'contact',
-   'language' => 'fr',
-   'object' => $contact,
-   'vars' => ['name' => $name],
- ])->push();
+ use Austral\EmailBundle\Model\TemplateEmail;
+
+ $push->add(TemplateEmail::create('contact')->language('fr')->object($contact)->vars(['name' => $name]))
+   ->push();
```

```diff
- $push->add(Push::TYPE_MERCURE, [
-   'topics' => ['admin/orders'],
-   'values' => ['type' => 'reload', 'url' => 'current'],
-   'options' => ['private' => true],
- ])->push();
+ use Symfony\Component\Mercure\Update;
+
+ $push->add(new Update('admin/orders', json_encode(['type' => 'reload', 'url' => 'current'])))->push();
```

| 3.1 | 4.0 |
|-----|-----|
| `add(Push::TYPE_MAIL, [...])` | `add(TemplateEmail::create($keyname)->language(...)->object(...)->vars(...))`, sent by `EmailSender` of email-bundle 4 (bridge loaded only when email-bundle is enabled) |
| `add(Push::TYPE_MERCURE, ['topics', 'values', 'options' => ['private', 'id', 'type', 'retry']])` | `add(new Update($topics, json_encode($values), ...))`, always published **private**; a public update: `Mercure::publish($topics, $values, private: false)` |
| (none) | `add(new SmsMessage(...))`, `add(new ChatMessage(...))`, `add(new Notification(...), new Recipient(...))` (symfony/notifier of the project) |
| `push(bool $clear = true, ?bool $async = null)` | `push(?bool $async = null): bool` (the notifications are always forgotten after `push()`) |
| `push()` returned nothing; an exception of a mail stopped the mails that followed | `push()` never throws and returns `false` when a notification is not sent (the error is logged) |

`add()` throws an `\InvalidArgumentException` when no channel sends the notification (email-bundle not enabled, no texter, no chatter, no notifier of the project, Mercure disabled). There is no replacement by `sed`: search the calls with:

```bash
grep -rnE 'TYPE_MERCURE|TYPE_MAIL|austral\.notify\.push|->push\(' src/ templates/
```

> **Warning:** a call `push(true, false)` of 3.1 (clear, then send at once) still runs without error in 4.0: PHP ignores the extra argument and `true` becomes `$async`, so the notifications are queued instead of being sent at once. Write `push(async: false)`, and `push()` for `push(true)`.

> **Warning:** in 3.1, an `Update` pushed with `'private' => false` (the default of 3.1) reached every subscriber of its topics. In 4.0 an `Update` given to `Push` is always private: the subscribers not granted for its topics (an anonymous visitor of the website, for example) no longer receive it, and no error is raised. Publish the public updates with `Mercure::publish($topics, $data, private: false)`.

### Asynchronous sending with Messenger

The bundle no longer configures Messenger: `MessengerPass`, the prepend of `framework.messenger` and the parameter `austral.resolve.messenger.routing.notify` are removed. `MercureMessage` and `MercureMessageHandler` are removed: `Mercure::publish()` always publishes at once, and the asynchronous notifications (an `Update` included) go in one `Austral\NotifyBundle\Message\PushMessage`. Configure the transport and route the message in the Messenger configuration of the project:

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      async: '%env(MESSENGER_TRANSPORT_DSN)%'
    routing:
      'Austral\NotifyBundle\Message\PushMessage': async
```

```diff
- 'Austral\NotifyBundle\Message\MercureMessage': async
+ 'Austral\NotifyBundle\Message\PushMessage': async
```

> **Warning:** 3.1 prepended this Messenger configuration to every project with symfony/messenger: `failure_transport: failed`, a bus `command_bus` with the middleware `router_context`, the transports `async` (`%env(MESSENGER_TRANSPORT_DSN)%`) and `failed` (`doctrine://default?queue_name=failed`). A project that used them must define them itself. A bus or a transport that is missing makes the container fail, but a missing `failure_transport` raises no error: the failed messages are no longer kept. Write what the project uses:

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    failure_transport: failed
    buses:
      command_bus:
        middleware:
          - router_context
    transports:
      async: '%env(MESSENGER_TRANSPORT_DSN)%'
      failed: 'doctrine://default?queue_name=failed'
```

A notification is queued when it is asynchronous (`async` of `push()`, else `austral_notify.async`), symfony/messenger is installed (`messenger.default_bus`), a worker `messenger:consume` runs and the notification can be queued (scalar values only: never an entity, a `TemplateEmail` with secret variables, a message with options...). Otherwise, or when the message cannot be dispatched, it is sent at once. The worker is seen through its heartbeat (tools-bundle, pool `austral_tools.status.cache_pool`): share this pool between the web server and the worker, otherwise every notification is sent at once. Without routing, `PushMessage` is handled at once by the bus, in the request.

### Mercure service

`Austral\NotifyBundle\Mercure\Mercure` is rewritten (final, without state between two requests). It is still available with the public alias `austral.notify.mercure`.

| 3.1 | 4.0 |
|-----|-----|
| `publish($topics, array $data = [], bool $private = false, ?string $id = null, ?string $type = null, ?int $retry = null): Mercure` | `publish(string\|array $topics, array $data, bool $private = true, ?string $type = null): bool` |
| `setAsync()` (queued with `MercureMessage`) | removed: `publish()` publishes at once; asynchronous: `Push::add(new Update(...))->push(async: true)` |
| `getEnabled()` | `isEnabled()` |
| `setEnabled()` | removed: `austral_notify.mercure.enabled` |
| `topicWithDomain()` | `topic()` (returns an IRI `https://<domain>/<topic>`) |
| `topicWithoutDomain()` | removed |
| `generateCookie()` | `authorize(Request $request, mixed $payload = null)` (cookie set by `Authorization` of symfony/mercure), called by `MercureHttpSubscriber`; `deauthorize(Request $request, Response $response)` clears it |
| `addSubscribe()`, `setSubscribe()`, `getSubscribes()` | `subscribe(string ...$topics)`, `getTopics()` |
| `setUserTabId()`, `getUserTabId()` | `getTabId()` (the id of the tab is read by `MercureHttpSubscriber`) |
| `listSubscribes()`, `listSubscribesByTopics()` | `subscriptions(string $topic)`: active subscriptions of a topic (option `mercure.subscriptions`) |
| `setPublish()`, `addPublish()`, `setAdditionalClaims()`, `addAdditionalClaims()`, `setUser()` | removed |
| `getHub()` | `getHub()` |

```bash
grep -rlF 'topicWithDomain(' src/ | xargs sed -i -e 's/->topicWithDomain(/->topic(/g'
grep -rnE 'getEnabled\(\)|setAsync\(|generateCookie\(|UserTabId\(|listSubscribes' src/   # to replace by hand
```

> **Warning:** `topic()` returns an IRI with its scheme (`https://admin.example.com/admin`), `topicWithDomain()` returned `admin.example.com/admin`: a code that compared or cut the result must be checked. `getEnabled()` is a common name: replace it by hand on the `Mercure` service only.

> **Warning:** the default of `$private` of `publish()` changes from `false` to `true`, and its fourth argument is now `$type` (it was `$id`). A call `publish($topics, $data)` that reached every subscriber now reaches only the granted subscribers, and a call with a fourth positional argument sends it as the SSE event type, both without error. Give `private: false` to the public updates and use named arguments. `publish()` returns `bool`: a chained call (`->publish(...)->publish(...)`) fails.

> **Warning:** the topics of a method `getMercureSubscribe()` of the user were added to the cookie in 3.1. They are no longer read, and no error is raised: the page no longer receives these topics.

### Topics

The topics are IRIs `https://<domain>/<topic>` (built by `topic()`); in 3.1 they were `<domain>/<topic>`, without scheme. A topic written with a scheme (`://`) is kept as it is.

| 3.1 | 4.0 |
|-----|-----|
| `default` (every page) | `<context>`: `admin`, `website` (every page of an enabled context) |
| `authenticated`, `anonymous` | removed: `<context>`, `<context>/user/<id>` |
| `/user/<id>` (user of security-bundle) | `<context>/user/<id>` (`userTopic($context, $userId)`), for example `admin/user/12`; another user: `<context>/user/<SHA-256 hash of its identifier>` |
| `/user-tab-<uuid>` | `<context>/user/<id>/tab/<uuid>` (`tabTopic($context, $userId, $tabId)`); no topic of a tab without a user |
| `<domain>/...` | `https://<domain>/...` |

> **Warning:** an update published on a topic of 3.1 (`default`, `authenticated`, `anonymous`, `user-tab-...`) or written with the domain without scheme reaches no subscriber anymore, and no error is raised. Publish on the topics above.

The topics of a user are under the topic of the context: a user receives on the website (`website/user/<id>`) nothing of what is published for the admin (`admin/user/<id>`). `userTopic()` and `tabTopic()` take the context as first argument (one of `Mercure::CONTEXT_ADMIN`, `Mercure::CONTEXT_WEBSITE`; another value throws an `\InvalidArgumentException`), so they can be used outside a request (a command, a worker):

```php
$this->mercure->publish($this->mercure->userTopic(Mercure::CONTEXT_ADMIN, (string) $user->getId()), ['type' => 'hook', 'export' => 'ready']);
```

### Contexts and cookie of the subscriber

`Listener\MercureListener` (service `austral.notify.mercure.listener`, on `kernel.response`) is replaced by `EventSubscriber\MercureHttpSubscriber`, on the HTTP events of http-bundle of the contexts of `austral_notify.mercure.contexts` (`[admin]` by default):

- in 3.1 the cookie `mercureAuthorization` was set on every response when Mercure was enabled (domain of the request, not HTTP-only, with the lifetime of the session); in 4.0 it is set by `Authorization` of symfony/mercure, only in the requests of the enabled contexts, with the cookie name of the hub, HTTP-only, secure when the hub is on HTTPS, `SameSite=Strict` by default;
- its payload is `{"user": {"id", "name", "initial", "color"}}` instead of `{"user-id": <id>}`; a user that is not a user of security-bundle is known by the SHA-256 hash of its identifier, without name;
- context `admin`: only for an authenticated user granted `ROLE_ADMIN_ACCESS`; nothing on the login and forgotten password pages, except that the cookie of the subscriber is always cleared on their response (see the README, "Warnings"); on logout, the listener of symfony/mercure-bundle clears it (`mercure.clear_cookie_on_logout`, `true` by default, with symfony/security-http): keep it enabled;
- the template parameter `mercure` is `{url, tabId, user}` (the topics are in `url`) instead of `{url, subscribes}`; with admin-bundle, the bridge adds `deployment`, `messages`, with the active subscriptions `presenceTemplate`, and on a form `presence`.

To keep Mercure on the website as in 3.1:

```yaml
# config/packages/austral_notify.yaml
austral_notify:
  mercure:
    contexts: [ admin, website ]
```

> **Warning:** the public URL of the hub must be on the domain of the site or a sub-domain of it: otherwise `Authorization` cannot set the cookie (the error is logged) and the page has no Mercure, without other error. A hub on the same second-level domain is accepted.

### Configuration

The configuration has its defaults in its tree, and the parameter `austral_notify` (the whole configuration) is replaced by one parameter by key:

```yaml
# config/packages/austral_notify.yaml
austral_notify:
  async: true
  mercure:
    enabled: true
    domain: ~                 # null: the host of the request
    contexts: [ admin ]
    subscriptions: false
  deployment:
    cache_pool: cache.app
    max_duration: 3600
    contexts: [ admin ]       # each one also in mercure.contexts
```

| 3.1 | 4.0 |
|-----|-----|
| `austral_notify` (parameter, the whole configuration) | `austral_notify.async`, `austral_notify.mercure.enabled`, `austral_notify.mercure.domain`, `austral_notify.mercure.contexts`, `austral_notify.mercure.subscriptions`, `austral_notify.deployment.max_duration`, `austral_notify.deployment.contexts` |

> **Warning:** each context of `deployment.contexts` must also be in `mercure.contexts`, otherwise the configuration is invalid. With `mercure.contexts: [ website ]` only, set `deployment.contexts: [ website ]` (or `[]`): the default `[ admin ]` is refused.
| `austral.notify.config` (`Configuration\NotifyConfiguration`, `get('mercure.domain')`...) | removed: the parameters above |
| `austral.resolve.messenger.routing.notify` | removed: routing of the project |
| `mercure.domain` (default `austral.dev`) | `mercure.domain` (default `null`: the host of the request) |

> **Warning:** 3.1 used `austral.dev` as the domain of the topics by default, and its skeleton wrote `domain: "austral.dev"` in the configuration of the projects. Remove this line or write the domain of the site. Without `mercure.domain`, the topics are built on the host of the request: restrict the hosts with `framework.trusted_hosts`, and set `mercure.domain` when the commands or the workers publish (they have no request: `topic()` throws a `\LogicException`, `publish()` returns `false`).

```diff
  # config/packages/austral_notify.yaml
  austral_notify:
    mercure:
-     domain: "austral.dev"
+     domain: admin.example.com
```

### Services

The services are defined explicitly (no autowiring, no autoconfiguration). Their ids are the class names, private: inject them through the constructor of your services. Only the public aliases can be fetched from the container.

| 3.1 | 4.0 |
|-----|-----|
| `austral.notify.push` | unchanged (public alias of `Notification\Push`) |
| `austral.notify.mercure` | unchanged (public alias of `Mercure\Mercure`) |
| `austral.notify.mercure.listener` (`Listener\MercureListener`) | removed: `EventSubscriber\MercureHttpSubscriber` (private) |
| `austral.notify.configuration_checker.listener` (`Listener\ConfigurationCheckerListener`) | removed: `Bridge\Admin\Listener\ConfigurationCheckListener` (private, loaded only with admin-bundle) |
| `austral.notify.message_handler.mercure` (`Message\MercureMessageHandler`) | removed: `Message\PushMessageHandler` (private, tag `messenger.message_handler`) |
| `austral.notify.config` (`Configuration\NotifyConfiguration`) | removed: parameters `austral_notify.*` |
| `austral.notify.mercure.cookie` (`Mercure\Cookie`) | removed: `Authorization` of symfony/mercure |
| class aliases (`Austral\NotifyBundle\Notification\Push`...) | the ids of the kept classes are their names, private |

```bash
grep -rlE 'Austral\\NotifyBundle\\Listener\\' src/ config/ | xargs sed -i -E \
  -e 's/Austral\\NotifyBundle\\Listener\\MercureListener/Austral\\NotifyBundle\\EventSubscriber\\MercureHttpSubscriber/g' \
  -e 's/Austral\\NotifyBundle\\Listener\\ConfigurationCheckerListener/Austral\\NotifyBundle\\Bridge\\Admin\\Listener\\ConfigurationCheckListener/g'
```

> **Warning:** the classes of the bundle are final and their constructors change: a service of the project that extended or decorated `Push`, `Mercure`, `MercureListener` or `ConfigurationCheckerListener` must be written again, and a definition that overrode the ids of 3.1 (`austral.notify.mercure.listener`, `austral.notify.config`...) no longer replaces anything, without error.

### Configuration page

`Listener\ConfigurationCheckerListener` (event `austral.event.admin.configuration_checker`) is replaced by `Bridge\Admin\Listener\ConfigurationCheckListener`, on the event `austral.admin.configuration_check` of admin-bundle 4 (category `notify`). Its translations change:

| 3.1 | 4.0 |
|-----|-----|
| `configuration.check.modules.notify.title` | `configuration.categories.notify` (`configuration.descriptions.notify`) |
| `configuration.check.modules.notify.async.entitled` | `notify.configuration.async.entitled` |
| `configuration.check.modules.notify.enabled.entitled` | `notify.configuration.mercure.entitled` |
| `configuration.check.modules.notify.mercure.entitled` | `notify.configuration.hub.entitled` (public URL of the hub, the domain is no longer shown) |

```bash
grep -rlF 'configuration.check.modules.notify.' src/ templates/ | xargs sed -i -E \
  -e 's/configuration\.check\.modules\.notify\.title/configuration.categories.notify/g' \
  -e 's/configuration\.check\.modules\.notify\.async\.entitled/notify.configuration.async.entitled/g' \
  -e 's/configuration\.check\.modules\.notify\.enabled\.entitled/notify.configuration.mercure.entitled/g' \
  -e 's/configuration\.check\.modules\.notify\.mercure\.entitled/notify.configuration.hub.entitled/g'
```

> **Warning:** these `sed` commands change the keys used in the code and the templates, not the nested keys of the translation files: an override of `configuration.check.modules.notify.*` in `translations/austral.*.yaml` of the project is no longer used, and no error is raised. Write it again under `notify.configuration` (see `translations/austral.en.yaml` of the bundle).

### Users on the same form (admin)

The route `ping` of admin-bundle 3.1 (`/ping`), the service `ConflictDetect` and the command `austral:admin:conflict-detect` are removed, and so are the updates `multi-user` they pushed. The users on the same form are now read from the active subscriptions of the hub, without route nor command:

1. add the `subscriptions` directive to the `mercure` block of the Caddyfile of the hub;
2. set `austral_notify.mercure.subscriptions: true` (`false` by default);
3. symfony/http-client must be installed (`subscriptions()` reads the subscriptions API of the hub).

```yaml
# config/packages/austral_notify.yaml
austral_notify:
  mercure:
    subscriptions: true
```

> **Warning:** without the `subscriptions` directive and the option, the users on the same form are no longer shown, and no error is raised. A process (supervisor, cron) that ran `austral:admin:conflict-detect --service` fails: the command no longer exists, remove it. A script that called `/ping` receives a 404.

Only the users granted `ROLE_ADMIN_ACCESS` get the cookie of the admin, so only they are seen and see the others. Their initials and their color come from security-bundle (a user of another provider has no name: the label `notify.multi_user.unknown` is shown).

### Deployments

The deployment of admin-bundle 3.1 (route `/deployment/push?status=start|stop` under the path of the admin, any method, option `austral_admin.project.deployment_api_key`, header `x-austral-deployment-api-key`, file `deployment.pid` at the root of the project) is replaced by the deployment of notify-bundle:

| 3.1 (admin-bundle) | 4.0 (notify-bundle) |
|-----|-----|
| `austral_admin.project.deployment_api_key` | environment variable `AUSTRAL_NOTIFY_DEPLOYMENT_KEY`, **32 characters at least** |
| header `x-austral-deployment-api-key` | header `X-Austral-Deployment-Key` (compared with `hash_equals()`) |
| `GET <admin path>/deployment/push?status=start`, `...?status=stop` (no status: toggles) | `POST /_austral/notify/deployment/start`, `POST /_austral/notify/deployment/stop` |
| answer `{"status": "deployment-start"\|"deployment-stop"\|"Unauthorized"\|"no-push"}` (always 200) | 200 `{"status": "deployment-start"\|"deployment-stop"}`, 403 `{"status": "forbidden"}`, 404 without a valid key in the environment, 500 `{"status": "error"}` |
| file `deployment.pid` | cache pool `austral_notify.deployment.cache_pool` (`cache.app` by default), forgotten after `austral_notify.deployment.max_duration` seconds (3600) |
| update `{"type": "deployment-start", "message"}` on `authenticated` | update `{"type": "deployment", "status": "start"\|"stop"}` on the topics of the contexts of `austral_notify.deployment.contexts` (`[admin]` by default) |

```diff
  # .env.local (or a secret)
+ AUSTRAL_NOTIFY_DEPLOYMENT_KEY=<openssl rand -hex 32>
```

```diff
  # config/packages/austral_admin.yaml
  austral_admin:
    project:
-     deployment_api_key: '<key>'
```

```diff
  # deployment script
- curl -H "x-austral-deployment-api-key: $KEY" "https://example.com/austral-admin/deployment/push?status=start"
+ curl -X POST -H "X-Austral-Deployment-Key: $KEY" https://example.com/_austral/notify/deployment/start
  # ... deployment ...
- curl -H "x-austral-deployment-api-key: $KEY" "https://example.com/austral-admin/deployment/push?status=stop"
+ curl -X POST -H "X-Austral-Deployment-Key: $KEY" https://example.com/_austral/notify/deployment/stop
```

> **Warning:** the key of `deployment_api_key` is no longer read, and a key of less than 32 characters is ignored (a warning is logged, without the key): until `AUSTRAL_NOTIFY_DEPLOYMENT_KEY` is set with 32 characters at least, the routes answer 404 and no banner is shown. The calls of the deployment script with GET, or with the old header, do not start a deployment.

The routes are called without a session: make them reachable (an `access_control` rule `PUBLIC_ACCESS` on `^/_austral/notify/deployment/`, before the rules of the admin, or a firewall `security: false` on this path), call them over HTTPS only, add a rate limiter, and keep the state in a persistent cache pool shared by the servers, that `cache:clear` does not empty (see the README, "Deployments"). Import the routes if the recipe did not:

```yaml
# config/routes/austral_notify.yaml
austral_notify:
  resource: '@AustralNotifyBundle/config/routes.yaml'
```

### Scripts: the module `Mercure` leaves `@austral/design`

The JavaScript module `Mercure` is moved from design-bundle (`assets/modules/Mercure.js`, exported by `@austral/design`) to notify-bundle (`assets/modules/mercure/`). With admin-bundle, the `encore.mjs` of notify-bundle is detected and its `assets/admin.js` is added to the entry of the administration: build the administration again (`npm run build`). The module keeps its name: `Config.disableModule("Mercure")` still disables it.

| 3.1 (design-bundle) | 4.0 (notify-bundle) |
|-----|-----|
| `import { modules } from '@austral/design'`, `modules.Mercure` | `assets/modules/mercure/` of notify-bundle, registered by its `assets/admin.js` |
| `EventSourcePolyfill` (`event-source-polyfill`) with the header `Authorization: Bearer <cookie mercureAuthorization>` | native `EventSource` with `withCredentials` (the cookie is HTTP-only, never read by the script) |
| `body[data-mercure]`: `{url, subscribes}` (topics added by the script) | `body[data-mercure]`: `{url, tabId, user, ...}` (topics in `url`) |
| `Response.js` of design-bundle copied `body[data-mercure]` after a reload | hook `response.refresh` of the module: `body[data-mercure]` of the new page is copied only when it has the same `tabId` (otherwise the current parameters and `EventSource` are kept) |
| `alertMessage` (HTML of an alert) | removed |
| `eventsRefreshUrl` | removed |
| `reload` / `refresh` on any URL | same origin only (another URL is ignored, `console.warn`); `reloadElements` absent: the content of the page of the administration, else the whole page; nothing when the user has typed something in it |
| `event` / `events` ignored for the user who published them (`data.user.id`) | dispatched for every subscriber; `events` need `name` and `query`; an invalid selector is ignored |
| (none) | `deployment`, `remove`, subscription events (users on the same form) |

> **Warning:** a project that imported `Mercure` from `@austral/design` (or `@austral/design/modules/Mercure`) fails at the build; a project that declared `event-source-polyfill` only for this module can remove it. A publisher that sent `alertMessage` or `eventsRefreshUrl`, or a `reload` / `refresh` to another origin, has no effect anymore, without error.

### Templates and translations

The bundle adds the template `@AustralNotify/admin/multi-user/multi-user.html.twig` (override: `templates/bundles/AustralNotifyBundle/admin/multi-user/multi-user.html.twig`) and the translations `notify.*` (domain `austral`). The translations `configuration.check.modules.notify.*` of 3.1 are removed (see [Configuration page](#configuration-page)).
