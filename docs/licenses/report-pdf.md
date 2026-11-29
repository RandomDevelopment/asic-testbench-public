# PDF dependencies and font provenance

The application pins `dompdf/dompdf` to `3.1.6` in `composer.json`.
`composer.lock` records the exact source/dist references for Dompdf and its
transitive libraries. Install with the lock using `composer install`; do not
download fonts or render assets at request time. The production image installs
these Composer packages and their notices without changing vendor source.

This small PHP renderer avoids a browser daemon or a handwritten PDF/font engine.
Dompdf and php-font-lib use LGPL licenses, php-svg-lib uses LGPL, Masterminds
HTML5 uses MIT, and Sabberworm CSS parser uses MIT. Retain their distributed
license files and source references. The project's Unlicense does not apply to
these dependencies. Their source and license files remain in the installed
Composer distribution. No vendor binary or firmware is redistributed here.

The template embeds the unmodified `lib/fonts/DejaVuSans.ttf` distributed with
Dompdf. The Composer package also ships the DejaVu Sans Mono and DejaVu Serif
faces, their styles and matching metrics. Their name tables identify version
2.37. The font
copyright and license text, extracted from that font's name table, is retained
in [dejavu-fonts.txt](dejavu-fonts.txt). This covers Bitstream Vera, public-domain
DejaVu changes and the attributed Arev glyphs. Redistribution and embedding
require retaining those notices. Do not rename modified fonts to the protected
Bitstream or Vera names.

The package includes Adobe's Core 14 AFM files for Courier, Helvetica, Times,
Symbol and Zapf Dingbats. These files contain font metrics. The [upstream
Adobe notice](https://github.com/dompdf/dompdf/blob/6d4b4eb8500f7a786da8868ba463a71b725a4005/lib/fonts/mustRead.html)
permits redistribution with the original copyright and readme and requires
marking any modifications. The notice catalog retains that readme. The
[Dompdf font inventory](dompdf-fonts.tsv) records all bundled font and metric
file hashes. The [Cpdf source](https://github.com/dompdf/dompdf/blob/6d4b4eb8500f7a786da8868ba463a71b725a4005/lib/Cpdf.php)
carries Wayne Munro's public domain notice in its file header.

Upstream sources:

- https://github.com/dompdf/dompdf/tree/v3.1.6
- https://dejavu-fonts.github.io/
- https://github.com/dompdf/php-font-lib
- https://github.com/dompdf/php-svg-lib
- https://github.com/Masterminds/html5-php
- https://github.com/MyIntervals/PHP-CSS-Parser

The font file and metrics hashes are recorded below. A changed hash requires a
reviewed dependency/template update and renewed semantic/page tests.

- `DejaVuSans.ttf`: `7da195a74c55bef988d0d48f9508bd5d849425c1770dba5d7bfc6ce9ed848954`
- `DejaVuSans.ufm`: `2bac7acfea072267e034c64c564d701fbd368bd67eb16c10ddd856fd0b5a7845`
