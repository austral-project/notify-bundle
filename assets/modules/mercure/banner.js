/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/**
 * A URL of the same origin as the page (http or https), or null: the URLs received from the hub are never
 * followed to another site.
 *
 * @param {*} url absolute or relative URL
 * @return {string|null} the absolute URL
 */
export function sameOriginUrl(url) {
  if (typeof url !== "string" || url === "") {
    return null;
  }
  try {
    const parsed = new URL(url, window.location.href);
    if ((parsed.protocol === "http:" || parsed.protocol === "https:") && parsed.origin === window.location.origin) {
      return parsed.href;
    }
  } catch (e) {
    // Invalid URL: ignored
  }
  return null;
}

/**
 * Banners of notify-bundle (deployment, deleted entity): one by key, stacked in a container added to the page by
 * mount() (bottom of the page, see mercure.scss), the texts written with textContent (never HTML).
 *
 * Accessibility: the container holds two live regions, created before any banner, "polite" for the banners and
 * "assertive" for the errors; the text of a banner is written after its insertion, so it is announced. Each banner
 * has a close button (keyboard), labelled by the text given to setCloseLabel() (translated by the server).
 */
export default class Banner {

  constructor() {
    this.elements = {};
    this.timers = {};
    this.container = null;
    this.regions = {};
    this.closeLabel = "";
  }

  /**
   * Adds the container of the banners to the page (again when a refresh of the page removed it).
   */
  mount() {
    if (this.container && this.container.isConnected) {
      return;
    }
    this.container = document.createElement("div");
    this.container.className = "austral-notify-banners";
    ["polite", "assertive"].forEach((politeness) => {
      const region = document.createElement("div");
      region.className = "austral-notify-banners-region";
      region.setAttribute("aria-live", politeness);
      region.setAttribute("aria-relevant", "additions text");
      this.container.append(region);
      this.regions[politeness] = region;
    });
    document.body.append(this.container);
    this.elements = {};
  }

  /**
   * @param {string} label accessible label of the close buttons
   */
  setCloseLabel(label) {
    this.closeLabel = typeof label === "string" ? label : "";
  }

  /**
   * @param {string} key
   * @param {string} text
   * @param {string} status   warning, success or error
   * @param {number} duration milliseconds before it is hidden, 0: kept
   * @param {{url: string, text: string}|null} link a URL of the same origin only
   */
  show(key, text, status = "warning", duration = 0, link = null) {
    if (!text) {
      return;
    }
    this.hide(key);
    this.mount();
    const element = document.createElement("div");
    element.className = "austral-notify-banner austral-notify-banner--" + status;
    element.dataset.notifyBanner = key;
    const content = document.createElement("span");
    content.className = "austral-notify-banner-text";
    element.append(content);
    const url = link ? sameOriginUrl(link.url) : null;
    let anchor = null;
    if (url) {
      anchor = document.createElement("a");
      anchor.className = "austral-notify-banner-link";
      anchor.href = url;
      element.append(anchor);
    }
    const close = document.createElement("button");
    close.type = "button";
    close.className = "austral-notify-banner-close";
    if (this.closeLabel) {
      close.setAttribute("aria-label", this.closeLabel);
      close.title = this.closeLabel;
    }
    const cross = document.createElement("span");
    cross.setAttribute("aria-hidden", "true");
    cross.textContent = "×";
    close.append(cross);
    close.addEventListener("click", () => this.hide(key));
    element.append(close);

    this.regions[status === "error" ? "assertive" : "polite"].append(element);
    this.elements[key] = element;
    // The text is written once the banner is in the live region, so the screen readers announce it
    const write = () => {
      content.textContent = text;
      if (anchor) {
        anchor.textContent = link.text || url;
      }
    };
    if (typeof window.requestAnimationFrame === "function") {
      window.requestAnimationFrame(write);
    } else {
      write();
    }
    if (duration > 0) {
      this.timers[key] = window.setTimeout(() => this.hide(key), duration);
    }
  }

  /**
   * @param {string} key
   */
  hide(key) {
    if (this.timers[key]) {
      window.clearTimeout(this.timers[key]);
      delete this.timers[key];
    }
    if (this.elements[key]) {
      this.elements[key].remove();
      delete this.elements[key];
    }
  }
}
