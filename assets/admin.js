/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Scripts of notify-bundle in the administration: added to the entry of admin-bundle by its encore.mjs (detection
// of the encore.mjs of the Austral bundles, see encore.mjs of this bundle).
import Mercure from "./modules/mercure";

// The module is not in the modules of design-bundle: it is registered here, before Loader.initialize() (module
// "Mercure", disabled with Config.disableModule("Mercure")), and loaded on "modules::load".
Mercure.initialize("Mercure");
