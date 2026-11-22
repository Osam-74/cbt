<?php

namespace EduCBTPro\Services;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The stylesheet of each print design, for the report card and the transcript ("document") and for the broadsheet.
 *
 * Every rule is scoped under `.educbt-tpl-<key>`, so a design only exists on a page that carries that class, and
 * "classic" has no rules here at all: it is the base stylesheet in DocumentBrandingService::print_css(), untouched.
 *
 * What a design may change: colour, type, borders, fills and the letterhead layout. What it must never change: column
 * widths, the subject-count density classes, the watermark layers, @page, and the page-break rules. Those were each
 * written to fix a real printing fault, and a pretty design that brings one back is worse than no design.
 *
 * The designs are ported from the platform's own (templates.css), with the class names translated:
 * doc__x becomes educbt-doc__x, and the platform's doc__crest is this plugin's educbt-doc__logo.
 */
class DocumentTemplateCss {

    /** The CSS for a design on a kind of page: 'document' (report card, transcript) or 'broadsheet'. Classic: ''. */
    public static function for_design( string $key, string $page ): string {
        if ( ! DocumentTemplates::is_valid( $key ) || $key === DocumentTemplates::CLASSIC ) {
            return '';
        }

        $css = $page === 'broadsheet' ? self::broadsheet( $key ) : self::document( $key );

        return "\n" . $css . "\n";
    }

    private static function document( string $key ): string {
        switch ( $key ) {
            case 'heritage':
                return <<<'CSS'
/* ═══ 1. HERITAGE — navy & gold, double-ruled, traditional grammar school ═══ */
.educbt-tpl-heritage {
  --t-ink: #14213d;
  --t-accent: #14213d;
  --t-gold: #b08d2f;
  --t-muted: #5a6275;
  --t-tint: #f4efe0;
  --t-rule: #14213d;
}
.educbt-tpl-heritage .educbt-doc__sheet {
  font-family: "Times New Roman", Times, "Liberation Serif", serif;
  color: var(--t-ink);
}
.educbt-tpl-heritage .educbt-doc__head {
  border-bottom: 0;
  padding-bottom: 3mm;
  position: relative;
}
.educbt-tpl-heritage .educbt-doc__head::after {
  content: "";
  display: block;
  margin-top: 3mm;
  height: 1.2mm;
  border-top: 1.2pt solid var(--t-gold);
  border-bottom: .5pt solid var(--t-gold);
}
.educbt-tpl-heritage .educbt-doc__school {
  color: var(--t-accent);
  letter-spacing: 1.5px;
  font-size: 18pt;
}
.educbt-tpl-heritage .educbt-doc__address, .educbt-tpl-heritage .educbt-doc__contact {
  color: var(--t-muted);
  font-style: italic;
}
.educbt-tpl-heritage .educbt-doc__title {
  color: var(--t-gold);
  letter-spacing: 5px;
  font-size: 12.5pt;
}
.educbt-tpl-heritage .educbt-doc__title::before, .educbt-tpl-heritage .educbt-doc__title::after {
  content: "  ◆  ";
  font-size: 7pt;
  vertical-align: middle;
}
.educbt-tpl-heritage .educbt-doc__bio td {
  border-bottom: .75pt solid #cfc6a8;
}
.educbt-tpl-heritage .educbt-doc__bio .label {
  color: var(--t-gold);
  font-variant: small-caps;
  letter-spacing: .5px;
  font-weight: bold;
}
.educbt-tpl-heritage .educbt-doc__photo {
  border: 1.5pt solid var(--t-gold);
  padding: .6mm;
  background: #fff;
}
.educbt-tpl-heritage .educbt-doc__table thead th {
  background: var(--t-accent);
  color: #fff;
  letter-spacing: .4px;
}
.educbt-tpl-heritage .educbt-doc__table tbody tr:nth-child(even) td {
  background: var(--t-tint);
}
.educbt-tpl-heritage .educbt-doc__stat {
  border-color: var(--t-gold);
  background: var(--t-tint);
  border-radius: 0;
}
.educbt-tpl-heritage .educbt-doc__stat b {
  color: var(--t-accent);
}
.educbt-tpl-heritage .educbt-doc__stat {
  border-color: var(--t-gold);
  background: var(--t-tint);
  border-radius: 0;
}
.educbt-tpl-heritage .educbt-doc__stat b {
  color: var(--t-accent);
}
.educbt-tpl-heritage .educbt-doc__sig-line {
  border-top-color: var(--t-accent);
}
.educbt-tpl-heritage .educbt-doc__sig-role {
  color: var(--t-gold);
  font-weight: bold;
}
.educbt-tpl-heritage .educbt-doc__session h2 {
  color: var(--t-accent);
  border-bottom: .5pt solid var(--t-gold);
  padding-bottom: 1mm;
}
@media print {
  .educbt-tpl-heritage .educbt-doc__table th, .educbt-tpl-heritage .educbt-doc__table td {
    border: .6pt solid #8d8466 !important;
  }
  .educbt-tpl-heritage .educbt-doc__table thead th {
    background: #14213d !important;
    color: #fff !important;
    border-color: #14213d !important;
  }
  .educbt-tpl-heritage .educbt-doc__table tbody tr:nth-child(even) td {
    background: #f4efe0 !important;
  }
  .educbt-tpl-heritage .educbt-doc__stat {
    border: 1pt solid #b08d2f !important;
  }
  .educbt-tpl-heritage .educbt-doc__head {
    border-bottom: 0 !important;
  }
  .educbt-tpl-heritage .educbt-doc__bio td {
    border-bottom: .75pt solid #cfc6a8 !important;
  }
  .educbt-tpl-heritage .educbt-doc__photo {
    border: 1.5pt solid #b08d2f !important;
  }
  .educbt-tpl-heritage .educbt-doc__sig-line {
    border-top: 1pt solid #14213d !important;
  }
}
CSS;

            case 'metro':
                return <<<'CSS'
/* ═══ 2. METRO — contemporary, left-aligned letterhead, teal accent bar ═════ */
.educbt-tpl-metro {
  --t-ink: #1f2933;
  --t-accent: #0f766e;
  --t-accent-dark: #115e59;
  --t-muted: #64748b;
  --t-tint: #ecfdf5;
  --t-line: #cbd5e1;
}
.educbt-tpl-metro .educbt-doc__sheet {
  font-family: Helvetica, Arial, "Liberation Sans", sans-serif;
  color: var(--t-ink);
  font-size: 10.5pt;
}
.educbt-tpl-metro .educbt-doc__head {
  text-align: left;
  border-bottom: 0;
  padding-bottom: 4mm;
  overflow: visible;
}
.educbt-tpl-metro .educbt-doc__head::after {
  content: "";
  display: block;
  clear: both;
  height: 2.2mm;
  margin-top: 3mm;
  background: linear-gradient(90deg, #0f766e 0 70%, #f59e0b 70% 100%);
}
.educbt-tpl-metro .educbt-doc__logo {
  float: left;
  margin: 0 5mm 0 0;
  width: 22mm;
  height: 22mm;
}
.educbt-tpl-metro .educbt-doc__school {
  color: var(--t-accent-dark);
  font-size: 16pt;
  letter-spacing: 0;
  padding-top: 2mm;
}
.educbt-tpl-metro .educbt-doc__address, .educbt-tpl-metro .educbt-doc__contact {
  color: var(--t-muted);
  font-size: 9pt;
  margin: .6mm 0 0;
}
.educbt-tpl-metro .educbt-doc__title {
  text-align: left;
  font-size: 11pt;
  letter-spacing: 3px;
  color: var(--t-accent);
  margin: 4mm 0 3mm;
  padding-left: 3mm;
  border-left: 1.6mm solid #f59e0b;
}
.educbt-tpl-metro .educbt-doc__bio {
  background: var(--t-tint);
}
.educbt-tpl-metro .educbt-doc__bio td {
  border-bottom: .5pt solid #a7f3d0;
}
.educbt-tpl-metro .educbt-doc__bio .label {
  color: var(--t-accent-dark);
  font-weight: bold;
  font-size: 8.5pt;
  text-transform: uppercase;
  letter-spacing: .4px;
}
.educbt-tpl-metro .educbt-doc__photo {
  border: 0;
  border-radius: 2mm;
}
.educbt-tpl-metro .educbt-doc__table {
  font-size: 9pt;
}
.educbt-tpl-metro .educbt-doc__table thead th {
  background: var(--t-accent);
  color: #fff;
  font-size: 7.8pt;
  letter-spacing: 0;
}
.educbt-tpl-metro .educbt-doc__table tbody tr:nth-child(even) td {
  background: #f1f5f9;
}
.educbt-tpl-metro .educbt-doc__stat {
  border: 0;
  border-top: 2mm solid var(--t-accent);
  background: var(--t-tint);
  border-radius: 0 0 2mm 2mm;
}
.educbt-tpl-metro .educbt-doc__stat b {
  color: var(--t-accent-dark);
  font-size: 15pt;
}
.educbt-tpl-metro .educbt-doc__stat {
  border: 0;
  border-top: 2mm solid var(--t-accent);
  background: var(--t-tint);
  border-radius: 0 0 2mm 2mm;
}
.educbt-tpl-metro .educbt-doc__sig-line {
  border-top-color: var(--t-accent);
}
.educbt-tpl-metro .educbt-doc__session h2 {
  color: var(--t-accent-dark);
}
.educbt-tpl-metro .educbt-doc__key {
  color: var(--t-muted);
}
@media print {
  .educbt-tpl-metro .educbt-doc__table th, .educbt-tpl-metro .educbt-doc__table td {
    border: .5pt solid #cbd5e1 !important;
  }
  .educbt-tpl-metro .educbt-doc__table thead th {
    background: #0f766e !important;
    color: #fff !important;
    border-color: #0f766e !important;
  }
  .educbt-tpl-metro .educbt-doc__table tbody tr:nth-child(even) td {
    background: #f1f5f9 !important;
  }
  .educbt-tpl-metro .educbt-doc__stat {
    border: 0 !important;
    border-top: 2mm solid #0f766e !important;
  }
  .educbt-tpl-metro .educbt-doc__head {
    border-bottom: 0 !important;
  }
  .educbt-tpl-metro .educbt-doc__bio td {
    border-bottom: .5pt solid #a7f3d0 !important;
  }
  .educbt-tpl-metro .educbt-doc__photo {
    border: 0 !important;
  }
  .educbt-tpl-metro .educbt-doc__sig-line {
    border-top: 1pt solid #0f766e !important;
  }
}
CSS;

            case 'ledger':
                return <<<'CSS'
/* ═══ 3. LEDGER — monochrome, hairline rules, no fills (photocopy-safe) ═════ */
.educbt-tpl-ledger {
  --t-ink: #111;
  --t-muted: #555;
}
.educbt-tpl-ledger .educbt-doc__sheet {
  font-family: "Times New Roman", Times, serif;
  color: var(--t-ink);
}
.educbt-tpl-ledger .educbt-doc__head {
  border-bottom: 0;
  padding-bottom: 2mm;
}
.educbt-tpl-ledger .educbt-doc__school {
  color: #000;
  font-variant: small-caps;
  text-transform: none;
  letter-spacing: 3px;
  font-size: 19pt;
  font-weight: normal;
}
.educbt-tpl-ledger .educbt-doc__logo {
  width: 20mm;
  height: 20mm;
  filter: grayscale(1);
}
.educbt-tpl-ledger .educbt-doc__address, .educbt-tpl-ledger .educbt-doc__contact {
  letter-spacing: .6px;
}
.educbt-tpl-ledger .educbt-doc__title {
  font-weight: normal;
  letter-spacing: 6px;
  border-top: .5pt solid #000;
  border-bottom: .5pt solid #000;
  padding: 1.6mm 0;
  margin: 3mm 0 5mm;
}
.educbt-tpl-ledger .educbt-doc__bio td {
  border-bottom: .4pt solid #888;
}
.educbt-tpl-ledger .educbt-doc__bio .label {
  color: #000;
  font-style: italic;
}
.educbt-tpl-ledger .educbt-doc__photo {
  border: .5pt solid #000;
}
.educbt-tpl-ledger .educbt-doc__table thead th {
  background: transparent;
  color: #000;
  font-weight: bold;
  letter-spacing: .6px;
  border-top: 1.2pt solid #000;
  border-bottom: .8pt solid #000;
}
.educbt-tpl-ledger .educbt-doc__stat {
  border: 0;
  border-top: .5pt solid #000;
  border-bottom: .5pt solid #000;
  border-radius: 0;
  background: transparent;
}
.educbt-tpl-ledger .educbt-doc__stat span {
  color: #000;
  letter-spacing: 1px;
}
.educbt-tpl-ledger .educbt-doc__sign-box .educbt-doc__sig-line {
  border-top-width: .5pt;
}
.educbt-tpl-ledger .educbt-doc__session h2 {
  font-weight: normal;
  font-variant: small-caps;
  letter-spacing: 1.5px;
  border-bottom: .4pt solid #000;
  padding-bottom: 1mm;
}
@media print {
  .educbt-tpl-ledger .educbt-doc__table th, .educbt-tpl-ledger .educbt-doc__table td {
    border: 0 !important;
    border-bottom: .3pt solid #999 !important;
  }
  .educbt-tpl-ledger .educbt-doc__table thead th {
    background: transparent !important;
    border-top: 1.2pt solid #000 !important;
    border-bottom: .8pt solid #000 !important;
  }
  .educbt-tpl-ledger .educbt-doc__table tbody tr:last-child td {
    border-bottom: 1pt solid #000 !important;
  }
  .educbt-tpl-ledger .educbt-doc__stat {
    border: 0 !important;
    border-top: .5pt solid #000 !important;
    border-bottom: .5pt solid #000 !important;
  }
  .educbt-tpl-ledger .educbt-doc__head {
    border-bottom: 0 !important;
  }
  .educbt-tpl-ledger .educbt-doc__bio td {
    border-bottom: .4pt solid #888 !important;
  }
  .educbt-tpl-ledger .educbt-doc__photo {
    border: .5pt solid #000 !important;
  }
  .educbt-tpl-ledger .educbt-doc__sig-line {
    border-top: .5pt solid #000 !important;
  }
  .educbt-tpl-ledger .educbt-doc__table tbody tr, .educbt-tpl-ledger .educbt-doc__table tbody tr td {
    border-bottom-color: #999 !important;
  }
}
CSS;

            case 'royal':
                return <<<'CSS'
/* ═══ 4. ROYAL — burgundy, framed page border, certificate feel ═════════════ */
.educbt-tpl-royal {
  --t-ink: #2a1215;
  --t-accent: #7a1f2b;
  --t-accent-dark: #5b1620;
  --t-gold: #a8822b;
  --t-muted: #6b4a4e;
  --t-tint: #fbf3f3;
}
.educbt-tpl-royal .educbt-doc__sheet {
  font-family: "Times New Roman", Times, "Liberation Serif", serif;
  color: var(--t-ink);
  border: 2.2pt solid var(--t-accent);
  outline: .6pt solid var(--t-gold);
  outline-offset: -2.6mm;
  padding: 2mm 4mm !important;
  box-sizing: border-box;
  -webkit-box-decoration-break: clone;
  box-decoration-break: clone;
}
.educbt-tpl-royal .educbt-doc__head {
  border-bottom: 0;
  padding-bottom: 1.5mm;
}
.educbt-tpl-royal .educbt-doc__logo {
  width: 21mm;
  height: 21mm;
}
.educbt-tpl-royal .educbt-doc__school {
  color: var(--t-accent);
  font-size: 18pt;
  letter-spacing: 2px;
}
.educbt-tpl-royal .educbt-doc__address, .educbt-tpl-royal .educbt-doc__contact {
  color: var(--t-muted);
}
.educbt-tpl-royal .educbt-doc__title {
  background: var(--t-accent);
  color: #fff;
  letter-spacing: 4px;
  font-size: 11.5pt;
  padding: 1.5mm 0;
  margin: 2.5mm 12mm 4mm;
  border-radius: 0;
  border-top: .6pt solid var(--t-gold);
  border-bottom: .6pt solid var(--t-gold);
}
.educbt-tpl-royal .educbt-doc__bio td {
  border-bottom: .6pt dotted var(--t-accent);
}
.educbt-tpl-royal .educbt-doc__bio .label {
  color: var(--t-accent);
  font-weight: bold;
}
.educbt-tpl-royal .educbt-doc__photo {
  border: 1.2pt solid var(--t-accent);
}
.educbt-tpl-royal .educbt-doc__table thead th {
  background: var(--t-tint);
  color: var(--t-accent-dark);
  border-bottom: 1.4pt solid var(--t-accent);
  letter-spacing: .3px;
}
.educbt-tpl-royal .educbt-doc__table tbody tr:nth-child(even) td {
  background: #fdf9f9;
}
.educbt-tpl-royal .educbt-doc__stat {
  border: .8pt solid var(--t-accent);
  background: var(--t-tint);
}
.educbt-tpl-royal .educbt-doc__stat b {
  color: var(--t-accent);
}
.educbt-tpl-royal .educbt-doc__stat {
  border: .8pt solid var(--t-accent);
  background: var(--t-tint);
  border-radius: 0;
}
.educbt-tpl-royal .educbt-doc__stat b {
  color: var(--t-accent);
}
.educbt-tpl-royal .educbt-doc__sig-line {
  border-top-color: var(--t-accent);
}
.educbt-tpl-royal .educbt-doc__sig-role {
  color: var(--t-accent);
  font-weight: bold;
}
.educbt-tpl-royal .educbt-doc__session h2 {
  color: var(--t-accent);
  font-variant: small-caps;
  letter-spacing: 1px;
}
@media screen {
  .educbt-tpl-royal .educbt-doc__sheet {
    padding: 14mm 15mm !important;
  }
}
@media print {
  .educbt-tpl-royal .educbt-doc__table th, .educbt-tpl-royal .educbt-doc__table td {
    border: .5pt solid #c9a9ac !important;
  }
  .educbt-tpl-royal .educbt-doc__table thead th {
    background: #fbf3f3 !important;
    border-bottom: 1.4pt solid #7a1f2b !important;
  }
  .educbt-tpl-royal .educbt-doc__table tbody tr:nth-child(even) td {
    background: #fdf9f9 !important;
  }
  .educbt-tpl-royal .educbt-doc__stat {
    border: .8pt solid #7a1f2b !important;
  }
  .educbt-tpl-royal .educbt-doc__head {
    border-bottom: 0 !important;
  }
  .educbt-tpl-royal .educbt-doc__bio td {
    border-bottom: .6pt dotted #7a1f2b !important;
  }
  .educbt-tpl-royal .educbt-doc__photo {
    border: 1.2pt solid #7a1f2b !important;
  }
  .educbt-tpl-royal .educbt-doc__sig-line {
    border-top: 1pt solid #7a1f2b !important;
  }
}
CSS;

            case 'bright':
                return <<<'CSS'
/* ═══ 5. BRIGHT — friendly, rounded, colourful (nursery / primary) ══════════ */
.educbt-tpl-bright {
  --t-ink: #23303f;
  --t-blue: #2563eb;
  --t-orange: #f97316;
  --t-green: #16a34a;
  --t-sky: #eff6ff;
  --t-muted: #64748b;
}
.educbt-tpl-bright .educbt-doc__sheet {
  font-family: Verdana, "DejaVu Sans", Arial, sans-serif;
  color: var(--t-ink);
  font-size: 10pt;
}
.educbt-tpl-bright .educbt-doc__head {
  border-bottom: 0;
  padding: 3mm 4mm 4mm;
  background: var(--t-sky);
  border-radius: 4mm;
  border: 1.4pt solid var(--t-blue);
}
.educbt-tpl-bright .educbt-doc__school {
  color: var(--t-blue);
  font-size: 15.5pt;
  letter-spacing: 0;
}
.educbt-tpl-bright .educbt-doc__address, .educbt-tpl-bright .educbt-doc__contact {
  color: var(--t-muted);
  font-size: 8.5pt;
}
.educbt-tpl-bright .educbt-doc__title {
  display: block;
  width: 70mm;
  margin: 4mm auto 4mm;
  padding: 1.6mm 0;
  background: var(--t-orange);
  color: #fff;
  border-radius: 6mm;
  font-size: 10.5pt;
  letter-spacing: 1.5px;
}
.educbt-tpl-bright .educbt-doc__bio {
  border: 1.2pt solid #bfdbfe;
  border-radius: 3mm;
  border-collapse: separate;
  border-spacing: 0;
}
.educbt-tpl-bright .educbt-doc__bio td {
  border-bottom: .5pt dashed #bfdbfe;
}
.educbt-tpl-bright .educbt-doc__bio .label {
  color: var(--t-blue);
  font-weight: bold;
}
.educbt-tpl-bright .educbt-doc__photo {
  border: 1.6pt solid var(--t-orange);
  border-radius: 3mm;
}
.educbt-tpl-bright .educbt-doc__table {
  font-size: 8.4pt;
}
.educbt-tpl-bright .educbt-doc__table thead th {
  background: var(--t-blue);
  color: #fff;
  font-size: 7.2pt;
}
.educbt-tpl-bright .educbt-doc__table tbody tr:nth-child(odd) td {
  background: #f8fbff;
}
.educbt-tpl-bright .educbt-doc__table tbody tr:nth-child(even) td {
  background: #fff7ed;
}
.educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(1) {
  background: #dbeafe;
  border-color: var(--t-blue);
}
.educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(2) {
  background: #dcfce7;
  border-color: var(--t-green);
}
.educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(3) {
  background: #ffedd5;
  border-color: var(--t-orange);
}
.educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(4) {
  background: #fce7f3;
  border-color: #db2777;
}
.educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(5) {
  background: #ede9fe;
  border-color: #7c3aed;
}
.educbt-tpl-bright .educbt-doc__stat {
  border-radius: 4mm;
  border-width: 1.2pt;
  border-style: solid;
}
.educbt-tpl-bright .educbt-doc__stat b {
  font-size: 14pt;
}
.educbt-tpl-bright .educbt-doc__sig-line {
  border-top-style: dashed;
}
.educbt-tpl-bright .educbt-doc__session h2 {
  color: var(--t-blue);
}
@media print {
  .educbt-tpl-bright .educbt-doc__table th, .educbt-tpl-bright .educbt-doc__table td {
    border: .5pt solid #bfdbfe !important;
  }
  .educbt-tpl-bright .educbt-doc__table thead th {
    background: #2563eb !important;
    color: #fff !important;
    border-color: #2563eb !important;
  }
  .educbt-tpl-bright .educbt-doc__table tbody tr:nth-child(odd) td {
    background: #f8fbff !important;
  }
  .educbt-tpl-bright .educbt-doc__table tbody tr:nth-child(even) td {
    background: #fff7ed !important;
  }
  .educbt-tpl-bright .educbt-doc__stat {
    border-width: 1.2pt !important;
    border-style: solid !important;
  }
  .educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(1) {
    border-color: #2563eb !important;
  }
  .educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(2) {
    border-color: #16a34a !important;
  }
  .educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(3) {
    border-color: #f97316 !important;
  }
  .educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(4) {
    border-color: #db2777 !important;
  }
  .educbt-tpl-bright .educbt-doc__summary .educbt-doc__stat:nth-child(5) {
    border-color: #7c3aed !important;
  }
  .educbt-tpl-bright .educbt-doc__head {
    border: 1.4pt solid #2563eb !important;
  }
  .educbt-tpl-bright .educbt-doc__bio td {
    border-bottom: .5pt dashed #bfdbfe !important;
  }
  .educbt-tpl-bright .educbt-doc__photo {
    border: 1.6pt solid #f97316 !important;
  }
  .educbt-tpl-bright .educbt-doc__sig-line {
    border-top: 1pt dashed #2563eb !important;
  }
}
CSS;

            default:
                return '';
        }
    }

    /**
     * The broadsheet is not drawn by DocumentBrandingService: it is a portal page, laid out with the educbt-print-doc
     * classes and printed by assets/css/educbt-print.css. Each design is therefore scoped to that one wrapper
     * (`.educbt-print-doc.educbt-tpl-<key>`), so the timetable and the other pages that share those classes are never
     * touched. The print block of the base stylesheet forces its header rule with !important, so each design repeats its
     * own rules inside @media print with !important too.
     */
    private static function broadsheet( string $key ): string {
        switch ( $key ) {
            case 'heritage':
                return <<<'CSS'
.educbt-print-doc.educbt-tpl-heritage { font-family: "Times New Roman", Times, "Liberation Serif", serif; color: #14213d; border-radius: 0; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__header { border-bottom:0; flex-wrap: wrap; justify-content:center; text-align:center; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__header{ margin-bottom: 4px; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__header::after{ content:""; flex-basis:100%; height:0; border-top:1.2pt solid #b08d2f; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__school { color: #14213d; letter-spacing: .5px; text-transform:uppercase; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__title { color: #b08d2f; letter-spacing: 4px; font-weight: 700; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__meta { color: #5a6275; }
.educbt-print-doc.educbt-tpl-heritage table th, .educbt-print-doc.educbt-tpl-heritage table td { border-color: #8d8466; }
.educbt-print-doc.educbt-tpl-heritage thead th { background:#14213d; color:#fff; }
.educbt-print-doc.educbt-tpl-heritage tbody tr:nth-child(even) td { background: #f4efe0; }
.educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__footer { border-top-color: #b08d2f; color: #5a6275; }
@media print {
  .educbt-print-doc.educbt-tpl-heritage .educbt-print-doc__header { border-bottom:0 !important; }
  .educbt-print-doc.educbt-tpl-heritage thead th { background:#14213d !important; color:#fff !important; }
  .educbt-print-doc.educbt-tpl-heritage tbody tr:nth-child(even) td { background: #f4efe0 !important; }
  .educbt-print-doc.educbt-tpl-heritage table th, .educbt-print-doc.educbt-tpl-heritage table td { border-color: #8d8466 !important; }
}
/* On screen the portal theme forces its own colours on every .educbt-table, so the design says its own again, above it. */
body.educbt-portal .educbt-print-doc.educbt-tpl-heritage .educbt-table th { background: #14213d !important; color: #fff !important; border-color: #8d8466 !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-heritage .educbt-table td { border-color: #8d8466 !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-heritage .educbt-table tbody tr:nth-child(even) td { background: #f4efe0 !important; }
CSS;
            case 'metro':
                return <<<'CSS'
.educbt-print-doc.educbt-tpl-metro { font-family: "Helvetica Neue", Arial, "Liberation Sans", sans-serif; color: #1f2933; border-radius: 4px; }
.educbt-print-doc.educbt-tpl-metro .educbt-print-doc__header { border-bottom:3pt solid #0f766e;   }
.educbt-print-doc.educbt-tpl-metro .educbt-print-doc__school { color: #0f766e; letter-spacing: .5px; text-transform:uppercase; }
.educbt-print-doc.educbt-tpl-metro .educbt-print-doc__title { color: #115e59; letter-spacing: 1px; font-weight: 700; }
.educbt-print-doc.educbt-tpl-metro .educbt-print-doc__meta { color: #64748b; }
.educbt-print-doc.educbt-tpl-metro table th, .educbt-print-doc.educbt-tpl-metro table td { border-color: #cbd5e1; }
.educbt-print-doc.educbt-tpl-metro thead th { background:#0f766e; color:#fff; }
.educbt-print-doc.educbt-tpl-metro tbody tr:nth-child(even) td { background: #ecfdf5; }
.educbt-print-doc.educbt-tpl-metro .educbt-print-doc__footer { border-top-color: #0f766e; color: #64748b; }
@media print {
  .educbt-print-doc.educbt-tpl-metro .educbt-print-doc__header { border-bottom:3pt solid #0f766e !important; }
  .educbt-print-doc.educbt-tpl-metro thead th { background:#0f766e !important; color:#fff !important; }
  .educbt-print-doc.educbt-tpl-metro tbody tr:nth-child(even) td { background: #ecfdf5 !important; }
  .educbt-print-doc.educbt-tpl-metro table th, .educbt-print-doc.educbt-tpl-metro table td { border-color: #cbd5e1 !important; }
}
/* On screen the portal theme forces its own colours on every .educbt-table, so the design says its own again, above it. */
body.educbt-portal .educbt-print-doc.educbt-tpl-metro .educbt-table th { background: #0f766e !important; color: #fff !important; border-color: #cbd5e1 !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-metro .educbt-table td { border-color: #cbd5e1 !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-metro .educbt-table tbody tr:nth-child(even) td { background: #ecfdf5 !important; }
CSS;
            case 'ledger':
                return <<<'CSS'
.educbt-print-doc.educbt-tpl-ledger { font-family: Georgia, "Times New Roman", serif; color: #111; border-radius: 0; }
.educbt-print-doc.educbt-tpl-ledger .educbt-print-doc__header { border-bottom:.75pt solid #111;   }
.educbt-print-doc.educbt-tpl-ledger .educbt-print-doc__school { color: #111; letter-spacing: .5px; text-transform:uppercase; }
.educbt-print-doc.educbt-tpl-ledger .educbt-print-doc__title { color: #111; letter-spacing: 2px; font-weight: 700; }
.educbt-print-doc.educbt-tpl-ledger .educbt-print-doc__meta { color: #555; }
.educbt-print-doc.educbt-tpl-ledger table th, .educbt-print-doc.educbt-tpl-ledger table td { border-color: #999; }
.educbt-print-doc.educbt-tpl-ledger thead th { background:#fff; color:#111; border-bottom:1.2pt solid #111; }
.educbt-print-doc.educbt-tpl-ledger tbody tr:nth-child(even) td { background: #fff; }
.educbt-print-doc.educbt-tpl-ledger .educbt-print-doc__footer { border-top-color: #555; color: #555; }
@media print {
  .educbt-print-doc.educbt-tpl-ledger .educbt-print-doc__header { border-bottom:.75pt solid #111 !important; }
  .educbt-print-doc.educbt-tpl-ledger thead th { background:#fff !important; color:#111 !important; border-bottom:1.2pt solid #111 !important; }
  .educbt-print-doc.educbt-tpl-ledger tbody tr:nth-child(even) td { background: #fff !important; }
  .educbt-print-doc.educbt-tpl-ledger table th, .educbt-print-doc.educbt-tpl-ledger table td { border-color: #999 !important; }
}
/* On screen the portal theme forces its own colours on every .educbt-table, so the design says its own again, above it. */
body.educbt-portal .educbt-print-doc.educbt-tpl-ledger .educbt-table th { background: #fff !important; color: #111 !important; border-color: #999 !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-ledger .educbt-table td { border-color: #999 !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-ledger .educbt-table tbody tr:nth-child(even) td { background: #fff !important; }
CSS;
            case 'royal':
                return <<<'CSS'
.educbt-print-doc.educbt-tpl-royal { font-family: Georgia, "Times New Roman", serif; color: #2a1215; border-radius: 0; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__header { border-bottom:0; flex-wrap: wrap; justify-content:center; text-align:center; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__header{ margin-bottom: 4px; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__header::after{ content:""; flex-basis:100%; height:0; border-top:1.2pt solid #a8822b; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__school { color: #7a1f2b; letter-spacing: .5px; text-transform:uppercase; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__title { color: #a8822b; letter-spacing: 4px; font-weight: 700; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__meta { color: #6b4a4e; }
.educbt-print-doc.educbt-tpl-royal table th, .educbt-print-doc.educbt-tpl-royal table td { border-color: #c9a9ad; }
.educbt-print-doc.educbt-tpl-royal thead th { background:#7a1f2b; color:#fff; }
.educbt-print-doc.educbt-tpl-royal tbody tr:nth-child(even) td { background: #fbf3f3; }
.educbt-print-doc.educbt-tpl-royal .educbt-print-doc__footer { border-top-color: #a8822b; color: #6b4a4e; }
@media print {
  .educbt-print-doc.educbt-tpl-royal .educbt-print-doc__header { border-bottom:0 !important; }
  .educbt-print-doc.educbt-tpl-royal thead th { background:#7a1f2b !important; color:#fff !important; }
  .educbt-print-doc.educbt-tpl-royal tbody tr:nth-child(even) td { background: #fbf3f3 !important; }
  .educbt-print-doc.educbt-tpl-royal table th, .educbt-print-doc.educbt-tpl-royal table td { border-color: #c9a9ad !important; }
}
/* On screen the portal theme forces its own colours on every .educbt-table, so the design says its own again, above it. */
body.educbt-portal .educbt-print-doc.educbt-tpl-royal .educbt-table th { background: #7a1f2b !important; color: #fff !important; border-color: #c9a9ad !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-royal .educbt-table td { border-color: #c9a9ad !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-royal .educbt-table tbody tr:nth-child(even) td { background: #fbf3f3 !important; }
CSS;
            case 'bright':
                return <<<'CSS'
.educbt-print-doc.educbt-tpl-bright { font-family: "Trebuchet MS", "Segoe UI", Arial, sans-serif; color: #23303f; border-radius: 10px; }
.educbt-print-doc.educbt-tpl-bright .educbt-print-doc__header { border-bottom:3pt solid #f97316;   }
.educbt-print-doc.educbt-tpl-bright .educbt-print-doc__school { color: #2563eb; letter-spacing: .5px;  }
.educbt-print-doc.educbt-tpl-bright .educbt-print-doc__title { color: #f97316; letter-spacing: 1px; font-weight: 700; }
.educbt-print-doc.educbt-tpl-bright .educbt-print-doc__meta { color: #64748b; }
.educbt-print-doc.educbt-tpl-bright table th, .educbt-print-doc.educbt-tpl-bright table td { border-color: #bfdbfe; }
.educbt-print-doc.educbt-tpl-bright thead th { background:#2563eb; color:#fff; }
.educbt-print-doc.educbt-tpl-bright tbody tr:nth-child(even) td { background: #eff6ff; }
.educbt-print-doc.educbt-tpl-bright .educbt-print-doc__footer { border-top-color: #2563eb; color: #64748b; }
@media print {
  .educbt-print-doc.educbt-tpl-bright .educbt-print-doc__header { border-bottom:3pt solid #f97316 !important; }
  .educbt-print-doc.educbt-tpl-bright thead th { background:#2563eb !important; color:#fff !important; }
  .educbt-print-doc.educbt-tpl-bright tbody tr:nth-child(even) td { background: #eff6ff !important; }
  .educbt-print-doc.educbt-tpl-bright table th, .educbt-print-doc.educbt-tpl-bright table td { border-color: #bfdbfe !important; }
}
/* On screen the portal theme forces its own colours on every .educbt-table, so the design says its own again, above it. */
body.educbt-portal .educbt-print-doc.educbt-tpl-bright .educbt-table th { background: #2563eb !important; color: #fff !important; border-color: #bfdbfe !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-bright .educbt-table td { border-color: #bfdbfe !important; }
body.educbt-portal .educbt-print-doc.educbt-tpl-bright .educbt-table tbody tr:nth-child(even) td { background: #eff6ff !important; }
CSS;
            default:
                return '';
        }
    }
}
