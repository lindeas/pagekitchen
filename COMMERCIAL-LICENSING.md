# PageKitchen Commercial Licensing Model

This document records the intended relationship between the public GPL project, commercial licensing, and hosted services. It is an operational policy, not a substitute for legal advice.

## Public license

PageKitchen is publicly licensed under the GNU General Public License, version 2 or, at the recipient's option, any later version (`GPL-2.0-or-later`).

Recipients of public GPL versions receive the GPL rights granted by that license. Offering commercial licenses does not revoke or restrict those rights for versions already distributed under the GPL.

## Commercial license option

Lindeas Ltd. may also license PageKitchen under separate commercial terms, for example to customers that:

- cannot use GPL-licensed software in their preferred deployment model;
- need proprietary integration rights;
- purchase installation, hosting, support, customization, or maintenance;
- use a hosted service operated by Lindeas Ltd. or a partner.

The intended model is dual licensing: the same project may be available under GPL terms publicly and under separate commercial terms to paying customers.

## Rights required for commercial licensing

Lindeas Ltd. may commercially license only material for which it has sufficient rights. Before selling or commercially relicensing PageKitchen, maintain evidence that:

- original project code is owned by Lindeas Ltd. or its authors have assigned/licensed the necessary rights to Lindeas Ltd.;
- every external copyrightable contribution is covered by an accepted CLA;
- CLA records are retained for the life of the project and can be matched to contributor identities and merged changes;
- no external contribution without adequate rights has been merged into the commercial codebase;
- third-party dependencies are identified and their licenses permit the intended commercial distribution or hosted use;
- copied third-party snippets and bundled assets are attributed and license-compatible;
- commercial customer terms state which parts are GPL, which parts are commercial, and which services or trademarks are not included.

## CLA enforcement policy

The CLA file alone is not enough. Lindeas Ltd. must operate the process consistently:

- require CLA acceptance before merging external contributions;
- keep a private, durable CLA register with contributor name or entity, date, method of acceptance, and version of the CLA;
- do not merge unknown-origin code;
- quarantine or remove contributions if a CLA or ownership problem is discovered;
- preserve the public GPL availability required by the CLA's outbound-license condition.

## Proprietary extensions

Commercial or proprietary plugins should be kept clearly separate from the GPL base where possible:

- separate repository or clearly separated distribution package;
- integration through documented public hooks and APIs;
- no copied GPL code inside proprietary plugins;
- no undisclosed runtime dependency of the GPL base on proprietary code;
- customer documentation that identifies proprietary extensions separately.

This separation reduces, but cannot by itself eliminate, derivative-work or combined-work arguments. Obtain legal review before large-scale commercial distribution.

## SaaS operation

GPLv2 obligations are primarily triggered by distribution, not merely by users interacting with software over a network. Nevertheless, customer-facing SaaS terms should separately define:

- what service is being provided;
- whether customers receive any software copy;
- which export, support, backup, and customization rights they receive;
- whether commercial plugins or branding are included;
- how GPL notices and source offers are handled when software is distributed.

## Trademark policy

Copyright licensing and trademark licensing are separate. Commercial licensing does not automatically transfer rights to use the PageKitchen or Lindeas names and logos. See [TRADEMARK.md](TRADEMARK.md).

## Related templates

- [legal/CLA-REGISTER-TEMPLATE.csv](legal/CLA-REGISTER-TEMPLATE.csv) — private CLA register structure.
- [legal/COMMERCIAL-LICENSE-CHECKLIST.md](legal/COMMERCIAL-LICENSE-CHECKLIST.md) — required terms for a commercial customer agreement.
- [THIRD-PARTY-LICENSES.md](THIRD-PARTY-LICENSES.md) — inventory template for bundled dependencies and assets.

## Before first public or commercial release

Complete this checklist:

- `LICENSE` is present and unmodified;
- copyright notices use `GPL-2.0-or-later` consistently;
- `NOTICE` is current;
- third-party license inventory is complete;
- CLA process is active and tested;
- the final CLA text and commercial license template have been reviewed by a qualified lawyer;
- proprietary-plugin boundary has been reviewed;
- public documentation accurately states what is GPL and what is commercial.
