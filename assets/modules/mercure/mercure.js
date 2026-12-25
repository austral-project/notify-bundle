/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

import { abstractModule, Debug, DomEventManager, Hook, Request, RequestHook, Response, ResponseHook } from "@austral/design";
import Banner, { sameOriginUrl } from "./banner.js";
import Presence from "./presence.js";

/**
 * Real time of the pages with Mercure (moved from design-bundle in 4.0).
 *
 * Reads the template parameter "mercure" of notify-bundle in body[data-mercure] (JSON):
 *
 *   {"url": "<hub>?topic=…", "tabId": "<uuid>", "user": "<id>", "deployment": false,
 *    "messages": {…}, "presenceTemplate": "<html>", "presence": {"subscriptions": […]}}
 *
 * and opens an EventSource on "url" with the cookie of the subscriber (withCredentials: no polyfill, no token
 * read by the script). The id of the tab is sent in the header "austral-tab-uuid" of the requests of design-bundle
 * (Request); after a page loaded by a Request (ResponseHook "response.refresh"), the parameters of the new page
 * replace the current ones only when the new page is a page with Mercure (body[data-mercure]) of the same tab (same
 * "tabId"): the EventSource is then opened again (new cookie, new topics). Any other response keeps the current
 * parameters and EventSource. The template of the notification of the users on the same form (presenceTemplate) is
 * read once from the page loaded by the browser and never replaced by a response.
 *
 * Updates (JSON):
 * - {"type": "deployment", "status": "start"|"stop"}: banner of the deployment;
 * - {"type": "remove", "tabId", "url"}: the entity of the form has been deleted (by another tab): banner with a
 *   link to the list;
 * - {"type": "reload"|"refresh", "url", "reloadElements"}: the page ("current", or no url) or a URL of the same
 *   origin is loaded again (another URL is ignored); reloadElements: selectors of the elements replaced. Without them,
 *   the content of the page of the administration is replaced (CONTENT_SELECTOR), another page (or another URL) is
 *   loaded again by the browser; nothing is done when the user has typed something there, which would be lost;
 * - {"event": {"name", "query"}} / {"events": [{"name", "query", "vars"}]}: events dispatched on the elements;
 * The URLs (reload, refresh, link of a banner) are followed only on the origin of the page, and an invalid selector
 * received from the hub is ignored (console warning).
 * - {"type": "hook"}: Hook "mercure.event" ({module, data});
 * - a subscription event of the hub (type "subscription"): the users on the same form (Presence).
 * Hooks: "mercure.initialise" ({module}) before the EventSource is opened, "mercure.event" for the type "hook".
 * Event "mercure::initialise": opens the EventSource again.
 */
export default class Mercure extends abstractModule {

  /**
   * Header of the id of the tab.
   *
   * @type {string}
   */
  static TAB_HEADER = "austral-tab-uuid";

  /**
   * Content of the pages of the administration (layout of admin-bundle).
   *
   * @type {string}
   */
  static CONTENT_SELECTOR = "#austral-admin-content";

  create() {
    super.create();
    this.parameters = {};
    this.presenceTemplate = null;
    this.eventSource = null;
    this.presence = null;
    this.typedElements = new Set();
    this.banner = new Banner();
  }

  async load() {
    if (this.isInitialise) {
      return;
    }
    this.isInitialise = true;
    Debug.log("Mercure - Load");
    this.banner.mount();
    RequestHook.register("request.start", ({ request }) => {
      if (this.parameters.tabId && request && typeof request.setHeader === "function") {
        request.setHeader(Mercure.TAB_HEADER, this.parameters.tabId);
      }
    });
    ResponseHook.register("response.refresh", async ({ response }) => {
      if (response && response.refreshDom && response.responseDom && response.responseDom.body) {
        const parameters = response.responseDom.body.dataset.mercure;
        if (!this.isSameTab(parameters)) {
          Debug.log("Mercure - Parameters of the response ignored (not a page with Mercure of this tab)");
          return;
        }
        document.body.dataset.mercure = parameters;
        await this.initialise();
      }
    });
    DomEventManager.addListener("mercure::initialise", this.initialise.bind(this));
    // The fields changed by the user, not by the scripts (event.isTrusted)
    ["input", "change"].forEach((name) => document.addEventListener(name, (event) => {
      if (event.isTrusted) {
        this.typedElements.add(event.target);
      }
    }, true));
    const presenceTemplate = this.readParameters().presenceTemplate;
    this.presenceTemplate = typeof presenceTemplate === "string" ? presenceTemplate : "";
    await this.initialise();
  }

  /**
   * @param {string|undefined} parameters body[data-mercure] of a page loaded by a Request
   * @return {boolean} the page has Mercure and the same id of tab as the current page
   */
  isSameTab(parameters) {
    if (typeof parameters !== "string" || !this.parameters.tabId) {
      return false;
    }
    try {
      const data = JSON.parse(parameters);
      return !!data && typeof data === "object" && data.tabId === this.parameters.tabId;
    } catch (e) {
      return false;
    }
  }

  /**
   * Reads the parameters of the page and opens the EventSource.
   *
   * @return {Promise<void>}
   */
  async initialise() {
    this.close();
    this.parameters = this.readParameters();
    if (!this.parameters.url) {
      return;
    }
    Debug.log("Mercure - Initialise - Start");
    await Hook.run("mercure.initialise", { module: this });

    const messages = this.parameters.messages || {};
    this.banner.setCloseLabel(messages.close || "");
    if (this.parameters.deployment === true) {
      this.banner.show("deployment", messages.deploymentStart || "", "warning");
    } else {
      this.banner.hide("deployment");
    }
    this.banner.hide("remove");
    if (this.parameters.presence) {
      this.presence = new Presence(this.parameters.presence, this.presenceTemplate || "", this.parameters.user);
      this.presence.mount();
    }

    this.eventSource = new EventSource(this.parameters.url, { withCredentials: true });
    this.eventSource.onmessage = (event) => this.receive(event);
    // Subscription events of the protocol 1.0 of the hub (SSE event "mercure")
    this.eventSource.addEventListener("mercure", (event) => this.receive(event));
    Debug.log("Mercure - Initialise - End");
  }

  /**
   * Closes the EventSource and removes the notification of the users.
   */
  close() {
    if (this.eventSource) {
      this.eventSource.close();
      this.eventSource = null;
    }
    if (this.presence) {
      this.presence.destroy();
      this.presence = null;
    }
  }

  /**
   * @return {Object} the template parameter "mercure" of the page
   */
  readParameters() {
    try {
      const parameters = JSON.parse(document.body.dataset.mercure || "{}");
      return parameters && typeof parameters === "object" ? parameters : {};
    } catch (e) {
      Debug.log("Mercure - Invalid parameters");
      return {};
    }
  }

  /**
   * @param {MessageEvent} event
   * @return {Promise<void>}
   */
  async receive(event) {
    let data;
    try {
      data = JSON.parse(event.data);
    } catch (e) {
      return;
    }
    if (!data || typeof data !== "object") {
      return;
    }
    Debug.log("**** Mercure - Receive Notification");
    Debug.log(data);

    if (typeof data.type === "string" && data.type.toLowerCase() === "subscription") {
      this.presence?.update(data);
      return;
    }

    const messages = this.parameters.messages || {};
    if (data.type === "deployment") {
      if (data.status === "start") {
        this.banner.show("deployment", messages.deploymentStart || "", "warning");
      } else {
        this.banner.hide("deployment");
        this.banner.show("deployment-stop", messages.deploymentStop || "", "success", 5000);
      }
    }

    if (data.type === "remove" && data.tabId !== this.parameters.tabId) {
      const url = sameOriginUrl(data.url);
      this.banner.show("remove", messages.removed || "", "error", 0, url ? { url: url, text: messages.backToList || "" } : null);
    }

    if (data.type === "reload" || data.type === "refresh") {
      const url = !data.url || data.url === "current" ? window.location.href : sameOriginUrl(data.url);
      if (url === null) {
        console.warn("Mercure - URL of another origin ignored");
      } else {
        const selectors = data.reloadElements === undefined || data.reloadElements === null ? [] : (Array.isArray(data.reloadElements) ? data.reloadElements : [data.reloadElements]);
        if (selectors.length > 0) {
          await this.reload(url, data.type, selectors.filter((selector) => this.isSelector(selector)));
        } else {
          await this.reloadPage(url, data.type);
        }
      }
    }

    if (data.event && data.event.name && data.event.query) {
      this.elements(data.event.query).forEach((element) => {
        DomEventManager.dispatch(data.event.name, data, element);
      });
    }

    if (Array.isArray(data.events)) {
      data.events.forEach((item) => {
        if (item && item.name && item.query) {
          this.elements(item.query).forEach((element) => {
            DomEventManager.dispatch(item.name, { vars: item.vars || {} }, element);
          });
        }
      });
    }

    if (data.type === "hook") {
      await Hook.run("mercure.event", { module: this, data: data });
    }
  }

  /**
   * Loads a URL again and replaces the elements.
   *
   * @param {string} url
   * @param {string} type "reload" (also the title and the classes of the page) or "refresh"
   * @param {Array<string>} selectors
   * @return {Promise<void>}
   */
  async reload(url, type, selectors) {
    const response = new Response(false, false, type === "reload", selectors, []);
    const request = new Request(url, "GET");
    await request.execute(response);
    DomEventManager.dispatch("components::load");
    DomEventManager.dispatch("reload-trigger::load");
  }

  /**
   * Loads the page again without the elements to replace: its content in the administration, else the whole page by the
   * browser.
   *
   * @param {string} url
   * @param {string} type
   * @return {Promise<void>}
   */
  async reloadPage(url, type) {
    const content = url === window.location.href ? document.querySelector(Mercure.CONTENT_SELECTOR) : null;
    if (this.isTyped(content || document)) {
      Debug.log("Mercure - Page not loaded again: something is typed in it");
      return;
    }
    if (content) {
      await this.reload(url, type, [Mercure.CONTENT_SELECTOR]);
    } else if (url === window.location.href) {
      window.location.reload();
    } else {
      window.location.assign(url);
    }
  }

  /**
   * @param {Document|Element} area
   * @return {boolean} the user changed a field still in this area
   */
  isTyped(area) {
    this.typedElements.forEach((element) => {
      if (!document.contains(element)) {
        this.typedElements.delete(element);
      }
    });
    return Array.from(this.typedElements).some((element) => area.contains(element));
  }

  /**
   * @param {*} selector a selector received from the hub
   * @return {boolean} a valid CSS selector
   */
  isSelector(selector) {
    if (typeof selector !== "string" || selector === "") {
      return false;
    }
    try {
      document.querySelectorAll(selector);
      return true;
    } catch (e) {
      console.warn("Mercure - Invalid selector ignored", selector);
      return false;
    }
  }

  /**
   * @param {*} selector a selector received from the hub
   * @return {Array<Element>} the elements, none for an invalid selector
   */
  elements(selector) {
    return this.isSelector(selector) ? Array.from(document.querySelectorAll(selector)) : [];
  }
}
