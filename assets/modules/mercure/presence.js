/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

import { DomEventManager } from "@austral/design";

/**
 * The other users on the form of the same entity, with the notification "multi-user" of design-bundle.
 *
 * The template of the notification is given by Mercure: read once from the page loaded by the browser
 * (presenceTemplate), never from a page loaded by a request.
 * The active subscriptions of the topic of the form are given by the page (presence.subscriptions: [{subscriber,
 * payload}]), then each subscription event of the hub adds (active) or removes a subscriber. The user of a
 * subscriber is the payload of its cookie ({"user": {id, name, initial, color}}); the current user is not shown,
 * a user with several tabs is shown once. The names are written with textContent; a user without name (a user
 * outside security-bundle, known by a hash) is shown with the translated label data-notify-multi-user-unknown.
 * Accessibility: the number of users is written in a hidden live text ([data-notify-multi-user-count-text],
 * %count% of its data-label), and aria-expanded of the open button follows the class is-open set by multi-user.js
 * of design-bundle.
 */
export default class Presence {

  /**
   * @param {{subscriptions: Array}} options
   * @param {string} template the notification "multi-user" (presenceTemplate of the page loaded by the browser)
   * @param {string|null} userId the current user
   */
  constructor(options, template, userId = null) {
    this.template = typeof template === "string" ? template : "";
    this.userId = userId;
    this.subscribers = new Map();
    (Array.isArray(options.subscriptions) ? options.subscriptions : []).forEach((subscription) => this.add(subscription));
    this.element = null;
    this.observer = null;
  }

  /**
   * Adds the notification to the page.
   */
  mount() {
    if (!this.template) {
      return;
    }
    const container = document.createElement("template");
    container.innerHTML = this.template.trim();
    this.element = container.content.firstElementChild;
    if (!this.element) {
      return;
    }
    document.body.append(this.element);
    DomEventManager.dispatch("components::load");
    this.watchExpanded();
    this.render();
  }

  /**
   * Keeps aria-expanded of the open button in step with the class is-open of the notification (multi-user.js).
   */
  watchExpanded() {
    const container = this.element.querySelector("[data-multi-user]");
    const button = this.element.querySelector("[data-notify-multi-user-open]");
    if (!container || !button || typeof MutationObserver === "undefined") {
      return;
    }
    const update = () => button.setAttribute("aria-expanded", container.classList.contains("is-open") ? "true" : "false");
    this.observer = new MutationObserver(update);
    this.observer.observe(container, { attributes: true, attributeFilter: ["class"] });
    update();
  }

  destroy() {
    if (this.observer) {
      this.observer.disconnect();
      this.observer = null;
    }
    if (this.element) {
      this.element.remove();
      this.element = null;
    }
    this.subscribers.clear();
  }

  /**
   * @param {Object} subscription a subscription of the hub
   */
  update(subscription) {
    if (!subscription || typeof subscription.subscriber !== "string") {
      return;
    }
    if (subscription.active === false) {
      this.subscribers.delete(subscription.subscriber);
    } else {
      this.add(subscription);
    }
    this.render();
  }

  /**
   * @param {Object} subscription
   */
  add(subscription) {
    const user = subscription && subscription.payload && subscription.payload.user;
    if (typeof subscription.subscriber === "string" && user && user.id !== undefined) {
      this.subscribers.set(subscription.subscriber, user);
    }
  }

  /**
   * @return {Array<Object>} the other users, once each
   */
  users() {
    const users = new Map();
    this.subscribers.forEach((user) => {
      if (String(user.id) !== String(this.userId)) {
        users.set(String(user.id), user);
      }
    });
    return Array.from(users.values());
  }

  render() {
    if (!this.element) {
      return;
    }
    const users = this.users();
    this.element.hidden = users.length === 0;
    const count = this.element.querySelector("[data-notify-multi-user-count]");
    if (count) {
      count.dataset.nbItems = String(users.length);
    }
    const countText = this.element.querySelector("[data-notify-multi-user-count-text]");
    if (countText) {
      countText.textContent = users.length > 0 ? (countText.dataset.label || "").replace("%count%", String(users.length)) : "";
    }
    const list = this.element.querySelector("[data-notify-multi-user-list]");
    if (!list) {
      return;
    }
    list.replaceChildren(...users.map((user) => this.avatar(user)));
  }

  /**
   * Avatar of design-bundle (Austral:Avatar, initials).
   *
   * @param {{name: string|null, initial: string|null, color: string|null}} user
   * @return {HTMLElement}
   */
  avatar(user) {
    const label = (typeof user.name === "string" && user.name) || (this.element && this.element.dataset.notifyMultiUserUnknown) || "";
    const area = document.createElement("div");
    area.className = "avatar-area";
    area.title = label;
    const avatar = document.createElement("div");
    avatar.className = "avatar without-image theme-light size-xs";
    if (typeof user.color === "string" && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(user.color)) {
      avatar.style.setProperty("--avatar-background-color", user.color);
    }
    const initial = document.createElement("span");
    initial.className = "initial";
    initial.textContent = (typeof user.initial === "string" && user.initial) || label.charAt(0).toUpperCase();
    initial.setAttribute("aria-hidden", "true");
    avatar.append(initial);
    const name = document.createElement("span");
    name.className = "austral-notify-multi-user-name";
    name.textContent = label;
    area.append(avatar, name);
    return area;
  }
}
