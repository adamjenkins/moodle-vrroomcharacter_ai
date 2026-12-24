// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Module resolve hook for the node tests: vrroomcharacter_ai/<name> is amd/src/<name>.js; every Moodle core module
 * becomes a stand-in that forwards, at call time, to what the test put in globalThis.amdStubs[<module name>]
 * ({default: {...}, getString, getPolicyStatus, add, addToastRegion}).
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const ROOT = new URL('../../../', import.meta.url);

/**
 * The stand-in for one core module.
 *
 * @param {string} name The module's name
 * @returns {string} Its source
 */
const stub = (name) => `const name = ${JSON.stringify(name)};
const of = () => (globalThis.amdStubs || {})[name] || {};
export default new Proxy({}, {get: (target, key) => (of().default || {})[key]});
export const getString = (...args) => (of().getString || (() => Promise.resolve('')))(...args);
export const getPolicyStatus = (...args) => of().getPolicyStatus(...args);
export const add = (...args) => (of().add || (() => Promise.resolve()))(...args);
export const addToastRegion = (...args) => (of().addToastRegion || (() => Promise.resolve()))(...args);`;

/**
 * Resolves a module name.
 *
 * @param {string} specifier
 * @param {Object} context
 * @param {Function} next
 * @returns {Promise<Object>}
 */
export const resolve = async(specifier, context, next) => {
    if (/^core(_[a-z]+)?\//.test(specifier)) {
        return {url: 'data:text/javascript,' + encodeURIComponent(stub(specifier)), shortCircuit: true};
    }
    if (specifier.startsWith('vrroomcharacter_ai/')) {
        // A module asked for with "?name" is a copy of its own, and so are the plugin's modules it uses: another student's page.
        return {url: new URL('amd/src/' + specifier.slice('vrroomcharacter_ai/'.length) + '.js', ROOT).href
            + new URL(context.parentURL || ROOT).search, shortCircuit: true};
    }
    return next(specifier, context);
};
