# Third-party files served from this folder

These are copied from npm packages and served by OrderPilot itself, so no page depends on an outside
CDN (a hijacked CDN could otherwise run its own code inside the admin panel). `npm audit` reported
0 known vulnerabilities for these versions on 2026-12-14.

| Library | Version | Licence |
|---|---|---|
| Bootstrap (CSS + JS bundle) | 5.3.9 | MIT |
| Chart.js | 4.6.3 | MIT |
| html2pdf.js (invoice PDF) | 0.14.0 | MIT |
| JsBarcode (shipping labels) | 3.12.3 | MIT |
| Inter font (latin, 400/500/600/700) | @fontsource/inter 5.3.2 | SIL OFL 1.1 |

To update: install the newer version with npm in a scratch folder, run `npm audit`, copy the same files
here, and update this table.

| qrcode-generator | 1.4.4 | MIT (Kazuhiko Arase) | Draws the QR code on the Account page (two-step login setup) |
| Instrument Serif font (latin, regular + italic) | @fontsource/instrument-serif 5.3.1 | SIL OFL 1.1 | Italic accent words in headings |
