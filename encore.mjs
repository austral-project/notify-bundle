/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const ASSETS = path.resolve(__dirname, "assets");

/**
 * Scripts and styles of notify-bundle in the administration: the module Mercure (real time, banners of the
 * deployments and of the deletions, users on the same form).
 *
 * The bundle ships no build. admin-bundle detects this file (vendor/austral/notify-bundle/encore.mjs) and calls this
 * function when it configures the build of the administration (configureAustralAdmin() of its encore.mjs): the files
 * returned in "admin" are added to the entry of the administration, after the scripts of admin-bundle. No package
 * of npm is needed (native EventSource).
 *
 * @param {object} Encore          The Encore instance.
 * @param {object} context
 * @param {object} context.options The options given to configureAustralAdmin().
 * @return {{admin: string[]}} The files added to the entry of the administration.
 */
export default function configureAustralNotify(Encore, context = {})
{
  return {
    admin: [path.join(ASSETS, "admin.js")]
  };
}

export { ASSETS as assetsPath };
