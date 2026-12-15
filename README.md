AltLangRelLinks extension for MediaWiki
=======================================

This extension adds a `<link rel="alternate" hreflang="xx">` element for each
language version of a page, per
[Google's recommendations](https://developers.google.com/search/docs/specialty/international/localized-versions),
and a `<link rel="canonical">` to wiki pages that lack one.

## Installation

```php
wfLoadExtension( 'WikiRights/AltLangRelLinks' );
```

## What it does

### hreflang alternates

On a page in an alternate namespace (the content namespaces by default), viewed
at its current revision, the extension adds one alternate per language version,
including the page itself, plus `x-default`:

```html
<link rel="alternate" hreflang="he" href="https://example.org/he/Page">
<link rel="alternate" hreflang="ar" href="https://example.org/ar/Page_in_Arabic">
<link rel="alternate" hreflang="ru" href="https://example.org/ru/Page_in_Russian">
<link rel="alternate" hreflang="x-default" href="https://example.org/he/Page">
```

The language set comes from a **hub** wiki. The hub page links to every other
language version. A page on another language wiki finds its hub page through
its own interlanguage link to the hub language, and takes the rest of the set
from the hub page's links. An Arabic page that links only to Hebrew therefore
still gets its Russian alternate. The hub page is read from the hub wiki's
database through the load balancer, following one redirect. The result is held
in the WAN cache for an hour, under a key that also names the site (its
canonical server), and the hub wiki clears an entry when that page's links are
updated or the page is deleted.

### Namespace names of the other wikis

A link such as `he:Project:About` has to be read, and printed, with the hub
wiki's namespace names, and so does an alternate for any other language. A
`Language` object for `he` built on the Arabic wiki cannot do that: it carries
the Arabic wiki's own `$wgMetaNamespace` and `$wgExtraNamespaces`. The extension
therefore combines what every wiki of the farm has in common, the language's
localised names and aliases from the LocalisationCache and the canonical names,
with each wiki's configuration-dependent names from
`$wgAltLangRelLinksNamespaceNames`. Every alternate is printed with its own
wiki's name for the namespace, so `Project:X`, `כל זכות:X` and `כל-זכות:X` all
become `/he/כל-זכות:X`.

When the page has no link to the hub, its own interlanguage links are used. When
the hub page does not exist, its own links are used without the dead hub link.
Only the languages in `$wgAltLangRelLinksWikis` get an alternate, so a link to a
language the farm does not run (an old `en:` link, say) never becomes one.
`x-default` points at the hub page.

Each other language's version is then looked up on its own wiki, and it gets an
alternate only when the page exists and is not a redirect to another wiki. A
language wiki holds an untranslated page as a redirect to the hub page, which
MediaWiki answers with a 302, and a missing page answers 404: neither belongs in
an hreflang set. A redirect within the target wiki is kept when the page it
leads to is in one of the alternate namespaces (`$wgAltLangRelLinksNamespaces`),
since that wiki serves the redirect as that page. A redirect into any other
namespace is dropped: the page it serves is outside the alternates, and may be
noindex, as main's limbo namespace is. The namespace is judged by this wiki's
setting, since every wiki of a farm shares it. The status is held in the WAN cache for an hour, and each wiki clears
the entry for one of its own pages when the page is edited, moved or deleted. If
the target wiki cannot be read, the alternate is kept.

### Canonical link

Every page with a wiki page behind it (not special pages) gets a
`<link rel="canonical">` with the page's canonical URL, computed the way core
does when `$wgEnableCanonicalServerLink` is on: the redirect target when the
page was reached through a redirect, no query string (so `?rdfrom=` and
`?oldid=` views point at the page), `action=` kept only for `history` and
`info`, and the language variant when the page language has one. A canonical
URL that someone else already set is kept. Nothing happens when core itself is
configured to add the link.

## Configuration

| Setting | Default | Meaning |
|---|---|---|
| `$wgAltLangRelLinksWikis` | `[]` | Language code => wiki ID (database domain) for each language wiki of the farm. Only these languages get an alternate. Empty keeps the old behaviour: every interlanguage link, unfiltered, no hub. |
| `$wgAltLangRelLinksHubLanguage` | `null` | The hub language. Must be a key of `$wgAltLangRelLinksWikis`. |
| `$wgAltLangRelLinksNamespaceNames` | `[]` | Language => [ namespace ID => name ] for the names each wiki takes from its configuration: NS_PROJECT's `$wgMetaNamespace` and any `$wgExtraNamespaces`. |
| `$wgAltLangRelLinksNamespaces` | `null` | Namespaces that get alternates. `null` means `$wgContentNamespaces`. |
| `$wgAltLangRelLinksXDefault` | `true` | Add `hreflang="x-default"` pointing at the hub page. |
| `$wgAltLangRelLinksCanonical` | `true` | Add the canonical link. |

Example for a farm with one database per language:

```php
$wgAltLangRelLinksWikis = [ 'he' => 'kz_he', 'ar' => 'kz_ar', 'ru' => 'kz_ru' ];
$wgAltLangRelLinksHubLanguage = 'he';
$wgAltLangRelLinksNamespaceNames = [
	'he' => [ NS_PROJECT => 'כל-זכות' ],
	'ar' => [ NS_PROJECT => 'كل_الحق' ],
	'ru' => [ NS_PROJECT => 'Коль_Зхут' ],
];
```

Every wiki in the farm must share one WAN cache for the hub wiki's
invalidation to reach the others; otherwise entries simply expire after an hour.

## Tests

```sh
# from the MediaWiki root
vendor/bin/phpunit extensions/WikiRights/AltLangRelLinks/tests/phpunit/unit
vendor/bin/phpunit extensions/WikiRights/AltLangRelLinks/tests/phpunit/integration
```

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for version history and release notes.
