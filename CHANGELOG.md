# Changelog

All notable changes to this bundle are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). All Austral bundles share the same major and minor version.

## [Unreleased]

Rewrite of the bundle for Austral 4.0. See [UPGRADE-4.0](UPGRADE-4.0.md).

### Added

- `Notification\Push::add(object $notification, RecipientInterface ...$recipients)->push(?bool $async = null): bool` (public alias `austral.notify.push`): sends a `TemplateEmail` of email-bundle, an `SmsMessage`, a `ChatMessage` or a `Notification` of symfony/notifier, or an `Update` of symfony/mercure; `add()` throws `InvalidArgumentException` when no channel sends the notification; `push()` never throws (errors logged, returns `false`); `count()`, `send()`, `isMessengerEnabled()`, `isWorkerRunning()`; reset between two requests (`kernel.reset`).
- Asynchronous sending: one Messenger message `Message\PushMessage` (scalar values and arrays only) for the notifications that can be queued, when a bus exists and a worker `messenger:consume` runs (`ServicesStatusChecker` of tools-bundle); sent at once otherwise, or when the message cannot be dispatched. `Message\PushMessageHandler` (tag `messenger.message_handler`) sends each notification with its channel, logs an invalid entry and goes on, never throws.
- Channels (`Channel\PushChannelInterface`: `getName()`, `supports()`, `send()`, `normalize()`, `denormalize()`; tag `austral.notify.channel`): `Channel\SmsChannel` (`texter`), `Channel\ChatChannel` (`chatter`), `Channel\NotificationChannel` (`notifier`), `Channel\MercureChannel` (an `Update` added to `Push`, always published private, can be queued), `Bridge\Email\EmailChannel` (`TemplateEmail` sent by `EmailSender::send($email, async: false)`, loaded only when email-bundle is enabled; an email with secret variables is never queued). A project adds its own channel with the tag.
- Errors of the transports logged with the class of the exception and the channel only, never with their message (addresses, phone numbers).
- `Mercure\Mercure` rewritten: `topic()` (IRI `https://<domain>/<topic>`), `userTopic($context, $userId)` (`<context>/user/<id>`), `tabTopic($context, $userId, $tabId)` (`<context>/user/<id>/tab/<id of the tab>`), `publish()` (private by default, never throws, returns `bool`), `subscribe()`, `watchSubscriptions()`, `getTopics()`, `authorize()` (cookie with `Authorization` of symfony/mercure, the user in its payload), `deauthorize()` (clears the cookie of the subscriber on a response), `subscribeUrl()`, `subscriptions()` (active subscriptions of a topic: `/.well-known/mercure/subscriptions`, timeout 2 s, at most 3 s), `startContext()`, `getContext()`, `getTabId()`, `isContextEnabled()`, `isSubscriptionsEnabled()`, `getContexts()`, `contextOf()`; protocols 0.x and 1.0 of the hub; nothing read in the constructor; reset between two requests.
- `EventSubscriber\MercureHttpSubscriber`: Mercure in the requests of the enabled contexts (HTTP events of http-bundle): id of the tab (header `austral-tab-uuid`), topics `<context>`, `<context>/user/<id>`, `<context>/user/<id>/tab/<id of the tab>`, cookie of the subscriber, template parameter `mercure` (`url`, `tabId`, `user`), header `austral-tab-uuid` on the response. Context `admin`: only for an authenticated user granted `ROLE_ADMIN_ACCESS`, and without it the cookie of the subscriber is always cleared; context `website`: anonymous visitors accepted.
- User given to the other subscribers: `{id, name, initial, color}` for a user of security-bundle (color kept only when it is `#rgb` / `#rrggbb`); another user is known by the SHA-256 hash of its identifier, without name.
- Configuration `mercure.contexts` (`[admin]` by default, `website` possible), `mercure.subscriptions` (`false` by default: the hub has the `subscriptions` directive), `deployment.cache_pool` (`cache.app` by default), `deployment.max_duration` (`3600` seconds by default, integer, 1 at least), `deployment.contexts` (`[admin]` by default, each one also in `mercure.contexts`); container parameters `austral_notify.async`, `austral_notify.mercure.enabled`, `austral_notify.mercure.domain`, `austral_notify.mercure.contexts`, `austral_notify.mercure.subscriptions`, `austral_notify.deployment.max_duration`, `austral_notify.deployment.contexts`.
- Deployments (`Deployment\Deployment`, `Controller\DeploymentController`, `config/routes.yaml`): routes `POST /_austral/notify/deployment/start` and `/stop` (`austral_notify_deployment_start`, `austral_notify_deployment_stop`), key of `AUSTRAL_NOTIFY_DEPLOYMENT_KEY` (32 characters at least) in the header `X-Austral-Deployment-Key`, compared with `hash_equals()`: 404 without a valid key in the environment, 403 with a wrong key, 500 `{"status": "error"}` when the state is not saved; state kept in the cache pool for `deployment.max_duration` seconds at most; update `{"type": "deployment", "status": "start"|"stop"}` published on the topics of the contexts of `deployment.contexts`.
- Bridge with admin-bundle (`src/Bridge/Admin/`, loaded only when admin-bundle is enabled): `EventSubscriber\AdminMercureSubscriber` (template parameter `mercure` of the admin: state of the deployment, texts of the banners, with the active subscriptions the template `multi-user` (`presenceTemplate`); on the form of an entity its topic `admin/<module path>/<id>` and its active subscriptions), `Listener\DeleteListener` (update `{"type": "remove", "tabId", "url"}` on the topic of the form after a deletion), `Listener\ConfigurationCheckListener` (configuration page: asynchronous sending, worker, Mercure, hub, contexts, active subscriptions, deployment routes).
- Template `@AustralNotify/admin/multi-user/multi-user.html.twig`: the other users on the same form (notification `multi-user` of design-bundle), with an accessible open button and a hidden live count.
- Scripts (`assets/admin.js`, `assets/modules/mercure/`, `encore.mjs` detected by admin-bundle): module `Mercure` of the design system, moved from design-bundle and rewritten: native `EventSource` with the cookie (`withCredentials`), header `austral-tab-uuid` on the requests of design-bundle, `EventSource` opened again after `response.refresh` (only for a page with Mercure of the same tab), banners of the deployments and of the deleted entities (live regions, close button), users on the same form, types `reload` / `refresh` (same origin only), `event` / `events` (invalid selectors ignored), `hook`.
- Translations (`austral.en.yaml`, `austral.fr.yaml`, domain `austral`): `notify.deployment.*`, `notify.remove.*`, `notify.banner.close`, `notify.multi_user.*`, `notify.configuration.*`, `configuration.descriptions.notify`, `configuration.categories.notify`.
- Structure recommended by Symfony: `src/`, `config/`, `templates/`, `translations/` and `assets/` at the root of the package.
- Tests.

### Changed

- **BREAKING** An update `reload` or `refresh` without `reloadElements` loads the content of the page again: `#austral-admin-content` in the administration, the whole page (by the browser) elsewhere or for another URL; the page was requested, but nothing changed. Nothing is done when the user has typed something in it.
- **BREAKING** The worker gives the email of a `TemplateEmail` to the queue of email-bundle (`EmailSenderMessage`) instead of sending it: route this message to have a failed email tried again by Messenger. The email is sent once.
- `Mercure`: `$hub` and `$authorization` accept `null` (Mercure disabled in an application without hub); `getHub()` then throws a `\LogicException`.
- **BREAKING** PHP 8.4, Symfony 7.4, symfony/mercure `^0.10`, symfony/mercure-bundle `^0.7`, symfony/notifier `^7.4`; every PHP file is in strict mode (`declare(strict_types=1)`).
- **BREAKING** `Push` has a new API: one object by notification given to `add()`; `push(?bool $async = null)` instead of `push(bool $clear = true, ?bool $async = null)`. `Push` and `Mercure` are final.
- **BREAKING** An `Update` given to `Push` is always published private; a public update is published by `Mercure::publish($topics, $data, private: false)`.
- **BREAKING** `Mercure::publish(string|array $topics, array $data, bool $private = true, ?string $type = null): bool`: private by default (public by default in 3.1), always at once (no more Messenger), no `$id` nor `$retry`, returns `bool` instead of `$this`.
- **BREAKING** Topics are IRIs `https://<domain>/<topic>` (`<domain>/<topic>` without scheme in 3.1); topics of a page: `<context>`, `<context>/user/<id>`, `<context>/user/<id>/tab/<id of the tab>` instead of `default`, `authenticated` / `anonymous`, `/user/<id>`, `/user-tab-<uuid>`; no topic of a tab without a user.
- **BREAKING** `mercure.domain` has no default (`austral.dev` in 3.1): `null` is the host of the request.
- **BREAKING** The cookie of the subscriber is set by `Authorization` of symfony/mercure, only in the requests of the enabled contexts (on every response in 3.1); its payload is `{"user": {id, name, initial, color}}` instead of `{"user-id": <id>}`. In the admin, only for a user granted `ROLE_ADMIN_ACCESS`.
- **BREAKING** The users on the same form are read from the active subscriptions of the hub (`subscriptions` directive, `mercure.subscriptions: true`) instead of the route `ping` and the service `ConflictDetect` of admin-bundle 3.1.
- **BREAKING** Deployments: routes `POST /_austral/notify/deployment/start|stop` of notify-bundle with the key of `AUSTRAL_NOTIFY_DEPLOYMENT_KEY` (32 characters at least) in `X-Austral-Deployment-Key`, instead of the route `/deployment/push?status=…` of admin-bundle 3.1, its option `project.deployment_api_key` and its header `x-austral-deployment-api-key`; state in a cache pool, forgotten after `deployment.max_duration`, instead of the file `deployment.pid`.
- **BREAKING** Asynchronous sending: `PushMessage` is routed by the application (Messenger configuration of the project); the bundle no longer adds a Messenger configuration.
- **BREAKING** Services defined explicitly, ids = class names, private; public aliases `austral.notify.push` and `austral.notify.mercure` only.
- **BREAKING** `Listener\MercureListener` replaced by `EventSubscriber\MercureHttpSubscriber`; `Listener\ConfigurationCheckerListener` moved to `Bridge\Admin\Listener\ConfigurationCheckListener` (event `austral.admin.configuration_check` of admin-bundle 4, `ConfigurationCheck`).
- **BREAKING** Translations: `configuration.check.modules.notify.*` replaced by `notify.configuration.*`.
- **BREAKING** Scripts: the module `Mercure` is in notify-bundle (removed from `@austral/design`); no more `event-source-polyfill` nor token read by the script; types `alertMessage` and `eventsRefreshUrl` removed; `reload` / `refresh` and the links of the banners limited to the origin of the page; `event` / `events` are no longer ignored for the user who published them.
- austral/email-bundle is no longer required (suggested: bridge `Bridge\Email`); austral/admin-bundle, austral/security-bundle, symfony/messenger, symfony/http-client and symfony/mercure-notifier suggested; lcobucci/jwt removed.
- XML namespace `https://austral.dev/schema/dic/austral_notify` (`https://austral.app/…` in 3.1).

### Fixed

- The context `website` had no effect: `MercureHttpSubscriber` now listens to the events of `WebsiteHttpEvent` of website-bundle, which have their own names (`austral.event.http.website.*`). The class of the event is still not a dependency.
- `mercure.enabled: false` needs no hub any more: the container was not built without `mercure.hubs`.
- After a `reload` or a `refresh`, the links and the forms of the elements replaced are loaded in AJAX again (`reload-trigger::load`).
- `Bridge\Admin\Listener\DeleteListener` publishes the deletions once, at the end of the request (`kernel.response`): one update with the topics of all the entities deleted (`MAX_TOPICS` by update) instead of one request to the hub by entity, so "delete all" no longer waits for the hub at each entity nor logs one error by entity when the hub does not answer.
- The JWT of the subscriber is no longer readable by the scripts (no more `Authorization` header built from the cookie in JavaScript).
- The identifier of a user outside security-bundle is never given to the other subscribers (SHA-256 hash).
- The tab of a user is reached only by the subscribers granted for this user; the topics of a user are separated by context (a user of the website does not receive the updates of the admin).
- The cookie of the subscriber is always cleared on a page of the admin without a user granted `ROLE_ADMIN_ACCESS` (see the README, "Warnings", for the path of the cookie); on logout, the listener of symfony/mercure-bundle clears it (`clear_cookie_on_logout`).
- The scripts keep their parameters when a page loaded by a request is not a page with Mercure of the same tab, and read the template of the users on the same form once, from the page loaded by the browser.
- The warning of a deployment key too short is logged once.
- The deployment key is compared in constant time (`hash_equals()`), with a minimum length; the routes accept POST only.
- A URL or a selector received from the hub can no longer send the page to another site nor break the script.
- An error of a channel, of the hub or of the cache pool no longer stops the caller: it is logged.

### Removed

- **BREAKING** `Push::add(string $type, array $values)` and the constants `Push::TYPE_MERCURE`, `Push::TYPE_MAIL`.
- **BREAKING** `Message\MercureMessage`, `Message\MercureMessageHandler` (service `austral.notify.message_handler.mercure`).
- **BREAKING** `Configuration\NotifyConfiguration` (service `austral.notify.config`) and the parameter `austral_notify` (the whole configuration): parameters `austral_notify.*`.
- **BREAKING** `Mercure\Cookie` (service `austral.notify.mercure.cookie`): `Authorization` of symfony/mercure.
- **BREAKING** `DependencyInjection\Compiler\MessengerPass`, the prepend of `framework.messenger` (`failure_transport: failed`, bus `command_bus` with the middleware `router_context`, transports `async` and `failed`) and the parameter `austral.resolve.messenger.routing.notify`.
- **BREAKING** The services `austral.notify.mercure.listener` and `austral.notify.configuration_checker.listener`, and the aliases of the class names.
- **BREAKING** Methods of `Mercure` of 3.1: `generateCookie()`, `setAsync()`, `getEnabled()`, `setEnabled()`, `listSubscribes()`, `listSubscribesByTopics()`, `setSubscribe()`, `addSubscribe()`, `getSubscribes()`, `getUserTabId()`, `setUserTabId()`, `setPublish()`, `addPublish()`, `setAdditionalClaims()`, `addAdditionalClaims()`, `setUser()`, `topicWithDomain()`, `topicWithoutDomain()`; the topics of a method `getMercureSubscribe()` of the user are no longer read.
- `Resources/config/squelette/austral_notify.yaml`: the configuration is copied by the Flex recipe.

## [3.1.1] - 2022-12-16

- Fix deprecated functions for security compatibility from symfony 5.4

## [3.1.0] - 2022-09-17

- Updated bundles version to 3.1
- Used a Push const for check push type
- Added option for enabled mercure service
- Added option in Config checker

## [3.0.0] - 2021-02-10

- Created new repository and new branch in to Github
- Changed the project License to the MIT
- Writing and publish documentation
- Add to Packagist Service for installation with composer

## 2.x and 1.x

These versions were not open source and have no public documentation.

[Unreleased]: https://github.com/austral-project/notify-bundle/compare/v3.1.2...4.x
[3.1.1]: https://github.com/austral-project/notify-bundle/compare/v3.1.0...v3.1.1
[3.1.0]: https://github.com/austral-project/notify-bundle/compare/v3.0.0...v3.1.0
[3.0.0]: https://github.com/austral-project/notify-bundle/releases/tag/v3.0.0
