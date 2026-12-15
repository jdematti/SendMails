# PDF.js local viewer

Mozilla PDF.js, version **6.5.438**, from the npm package `pdfjs-dist@6.5.438`.
Source: https://github.com/mozilla/pdf.js
License: Apache-2.0; see `6.5.438/LICENSE` and resource license files.

The minified `pdf`, `pdf.worker` and `pdf.renderer` build modules are included under their unminified filenames, together with cmaps, standard fonts, WASM decoders and ICC profiles. No CDN, package installation or Node.js is required in production. Apache must serve `.mjs` as JavaScript and `.wasm` as `application/wasm` (standard XAMPP MIME types).

The inbox loads this library only when opening a received PDF. It renders pages to canvas without running PDF document JavaScript or exposing the Meta token. Backend access and MIME/content checks remain mandatory before returning bytes. Keep the library and worker at the same version when upgrading.
