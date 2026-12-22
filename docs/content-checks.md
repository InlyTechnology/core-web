# Content checks

Checks find what is wrong in the site's content that a machine can find,
and where the fix is mechanical, fix it as a draft or a proposal an editor
publishes. They run nightly (`checks.schedule`) or with
`php artisan content:check [check…] [--json]`; each check's latest findings
are kept (`checks.disk`, `checks.path`) for the `content_checks` dashboard
widget and for sources (Core AI) to read without running a check. On Laravel
Cloud they are kept in the private bucket unless the site names a disk. A
site's `checks` block names only the keys it changes; the rest keep the
package's values.

The widget lists each check with findings, a failed run or no run yet, with
the first few findings to open. The checks with nothing to report share one
line, which opens to name them.

| Check | Finds | Fix |
|---|---|---|
| `own-url-links` | Links to the site's own pages typed as URLs, in entries and navigation trees: they break when a slug changes | A Bard link (keeping its query and anchor) or a `link` field becomes an entry reference, in a draft; a menu item picks the entry, in a proposal, where the navigation may hold it ([Proposals](drafts.md#proposals)). Other fields are named for an editor |
| `archived-links` | Links into web archives and search caches instead of the pages themselves, in entries, globals and navigation trees (hosts in [Archived links](#archived-links)) | When the archived address is one of the site's own pages, fixed as `own-url-links` fixes it, and a global's link in a proposal. Another site's page, an own path with no entry, or an address written in text is named for an editor, with the address the archive copied |
| `dead-targets` | Entry and asset references to things that no longer exist, and menu items whose entry is gone | None: which page or file takes their place is an editor's call |
| `seo-gaps` | Published pages without a meta description, or with a title or description longer than a result shows (fields and lengths in `checks.seo`, Peak SEO's by default) | None generic; a source can draft the text |
| `shared-descriptions` | Published pages with the same meta description as another page (the field in `checks.seo.description`). A translation and its original count as one page, and noindexed pages are left out | None: each page needs a text of its own |
| `empty-pages` | Published pages with nothing on them but a title, such as a privacy policy whose text was never filled in ([below](#pages-without-content-or-a-main-heading)) | None |
| `missing-headings` | Published pages none of whose blocks prints a main heading, once the site says which blocks do ([below](#pages-without-content-or-a-main-heading)) | None |

```php
$checks = app(ContentChecks::class);
$checks->latest('own-url-links');                 // the last run's findings
$checks->fix('own-url-links', $findingId, $author); // a draft or a proposal
```

A finding's `id` is stable across runs. A fix finds the finding afresh
first, and fixes everything fixable in the same entry, tree or global at
once. A site adds its own checks (subclasses of `Inly\CoreWeb\Checks\Check`)
to `checks.checks`, or leaves one out.

## Pages without content or a main heading

`shared-descriptions`, `empty-pages` and `missing-headings` read the
published entries with an address, without redirects and the
[page-not-found entry](seo.md#page-not-found). Each takes a list of
`collections` (null: all of them) in its group: `checks.descriptions`,
`checks.body` and `checks.headings`.

```php
'checks' => [
    'body' => ['own_content' => ['contact_form']],
    'headings' => ['blocks' => ['hero' => 'heading']],
],
```

**`empty-pages`** reads what an editor filled in, by the blueprint's
fieldtypes. A text, a picture, a list with items or a form is content. Not
content are the title, the search fields (`seo_*`, `og_*` …), a block's
heading, its settings (a select, a colour, a toggle), a block that is
switched off and, outside the blocks, a reference (the author, the topics).
In a block named in `checks.body.heroes` (`hero` by default) its own lines
of text, the picture or video, a reference and a button's label are not
either. When in doubt a page is not named:

- A block outside a hero with nothing to fill in but a line of text, a
  reference or settings (the latest news, a divider) counts as content: it
  may draw it from elsewhere. A block that does so while its optional text
  is empty is named in `checks.body.own_content`.
- A page with a `template` of its own, a collection's mount and an entry
  whose blueprint has no blocks, Bard or Markdown field are left to their
  templates.

**`missing-headings`** cannot see what a template prints, so the site names
the blocks that print an `<h1>` in `checks.headings.blocks`: `['hero']` when
the block always does, `['hero' => 'heading']` when it does once that field
is filled. Until then it finds nothing. A level-1 heading written in a text
counts too. Entries that cannot hold any of the blocks, or have a `template`
of their own, are left out. A site whose template prints the title as `<h1>`
when no block does needs no list.

## Archived links

Content pasted from an archived copy of a page keeps the archive's links: a
site rebuilt from a Wayback Machine snapshot of its predecessor can serve
them for a year before anyone notices. A link added in the control panel
never passes through a site's CI, and a site that keeps its content in the
database (on Laravel Cloud) has no files to search, so `archived-links` reads
the stored content.

It looks for the Wayback Machine's snapshots under `/web/` on
`web.archive.org`, `wayback.archive.org` and `archive.org` (their other
pages, such as `/save/`, the front page or `/web/` itself, are the archive's
own), and for a value that is a snapshot path saved without its host
(`/web/20250512152946/https://…`), which 404s on the site; inside text only
full addresses are found. It also looks for `archive.today`, `archive.ph`,
`archive.is`, `archive.li`, `archive.vn`, `archive.md` (past their front
page and their own `submit`, `search` and `wip` pages),
`webcache.googleusercontent.com` and `cachedview.nl` (past their front page).
A leading `www.` is ignored, and so is punctuation that ends a sentence after
a link (a closing parenthesis stays when the link opened one). A value that is one link with nothing around it
is that link; any other value is read as text, and each archive link written
in it is a finding of its own. Each finding's `details.original` is the
address the archive copied, read from the archive URL
(`https://web.archive.org/web/20250512152946if_/https://site.se/page/` is
`https://site.se/page/`), and null when the URL does not carry it (an
archive.today short link).

The address is matched to an entry as `own-url-links` matches a typed URL.
An archive keeps the scheme and host the page had then, so an address on one
of the site's hosts, with or without `www.` and on either scheme, is read
again on that site's own scheme and host: an archived
`http://www.site.se/page/` of `https://site.se` is fixed to the entry. A
Bard link whose visible text is the archive URL gives two findings: the
link, which can be fixed, and its text, for an editor. In a global, only a
value under one of the global's blueprint fields can be fixed, since a
proposal holds nothing else.

## Core reads checks and proposes (API v1.2)

With `features.content` on as well, core-web registers the API's v1.2
endpoints itself, under `content.prefix` (`api/core/v1`), each sealed with
Core's key:

| Route | Purpose | With |
|---|---|---|
| `GET checks` | `website.read` | `checks` |
| `GET checks/{check}/findings?site=&subject=` | `website.read` | `checks` |
| `POST checks/{check}/fix` | `website.draft` | `checks` |
| `GET proposal-target?key=` | `website.read` | `drafts` |
| `POST proposals` (`dry_run` to validate only) | `website.draft` | `drafts` |
| `GET proposals/{id}` | `website.draft` | `drafts` |

A fix or a proposal is made for a person in Core: the body names them in
`actor` (`core_user_id`, `name`, `email`), with an optional `summary`,
`core_request_id` and `core_approval_id`. It is written as their CP account
(the one [CMS sign-in](cms-sign-in.md) stamped with their Core user id; a site that keeps
accounts another way binds its own `Inly\CoreWeb\Content\CoreUsers`), marked
`via: core-ai`, and refused with `no_cms_user` when they have none. Nothing
goes live: a fix is a draft, a proposal waits for an editor.
