# pdf-handler
Adds support to generate pdf files from html in awesome enterprise

### Fonts
The `fonts` folder holds the fonts for TCPDF 7, which does not include any: `core` (helvetica, times, courier), `dejavu`, `freefont`, `pdfa` and `cid0`. The license is in each folder. To use your own set, define `K_PATH_FONTS` before the first PDF is generated.

The folders are built from `tecnickcom/tc-lib-pdf-font` with `php vendor/tecnickcom/tc-lib-pdf-font/util/build_fonts.php`.

### Changelog

##### 1.0.5
* Fixed: PDF generation failed with "unable to read file: helvetica.json" since 1.0.4. The fonts are now part of the handler.
* Improved: Updated dependencies
* Note: TCPDF 7 (since 1.0.4) lays out HTML differently: `<th>` is bold and centered, and table columns fit their content. The `aealarabiya` and `aefurat` fonts no longer exist, use `dejavusans` or `freeserif` for Arabic.
