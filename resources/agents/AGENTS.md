# inly/core-web: rules for agents working on a site

This file ships with `inly/core-web` and changes with each release. A site imports it from its own
`CLAUDE.md` (`@vendor/inly/core-web/resources/agents/AGENTS.md`), so `composer update inly/core-web` brings the
rules that match the code. The API reference is the package docs (`vendor/inly/core-web/docs/`, one page per feature);
read a feature's page before wiring it. What the site itself decided (which features, which Core
types, which Core each environment pairs with) is in the site's own `CLAUDE.md` and `inly.yaml`.

## The package

- **Every feature is off until the site's `config/core-web.php` switches it on** (`features.*`), and a feature
  that is off registers nothing. The file holds only the keys the site changes; publish the whole config only
  to change more than that.
- **Static caching is on wherever the app is not `local` or `testing`**: core-web sets `half` when the site names
  no strategy, so a server needs no `STATAMIC_STATIC_CACHING_STRATEGY` line. Delete the skeleton's `=null` line
  from `.env.example`, or a server whose `.env` was copied from it stays uncached. See `docs/static-cache.md`.
- **A save reaches the static cache by core-web's defaults**: pages rendered again in the background in production
  with a queue worker, and `SiteScopedInvalidator` under the `all` rule. Never set
  `background_recache` or `invalidation.class` in `config/statamic/static_caching.php` to get them; turn one off and
  run the worker as `docs/static-cache.md` says.
- **The package is changed in its own repository** (InlyTechnology/core-web), released as a tag and pulled in
  with `composer update inly/core-web`. Never a copy under `packages/`, never an edit in `vendor/`. A site
  needing something core-web almost does: propose the change to core-web.
- **Read `CHANGELOG.md`'s upgrade notes** for every version between the one the site had and the one it moves
  to, and apply each.
- **Env is secrets and what differs per environment** (`CORE_CLIENT_SECRET`, `CORE_MEDIA_KEY`/`_SECRET`; the
  env table in `docs/configuration.md` has the rest, such as `CORE_CMS_SITE` and `CORE_CONTENT_CONNECTOR_ID` for a staging site
  paired with production Core). A value that is the same everywhere (the site's Core in `core.url` /
  `core.client_id`, the live site's `content_sync.remote_url`, the bucket, the CDN) is committed in
  `config/core-web.php`.
- **`CORE_URL` / `CORE_CLIENT_ID` are overrides, not setup.** A server leaves them unset and gets the committed
  `core`; only an environment paired with another Core (a staging Core) sets them, always both. A checkout runs
  with exactly `APP_ENV=local`: any other value gets the committed production Core. **A local checkout never
  points `CORE_URL` at a remote Core**: production data, the CP sign-in and forms come through the live site on
  `content:login`; `CORE_URL` locally names a local backoffice only. `core-web:doctor` fails on a remote one.
- **`php artisan core-web:doctor`** checks what the switched-on features need from the environment: the Core
  client, a real queue, the schedule. Run it after changing features or env, and on every server before launch.

## Core-owned data (`snapshots`)

- **Data Core owns is a snapshot, never content.** No importer, no upserter, no entries mirroring a Core object.
  An editor's own addition to a Core object (an intro, a photo for one page) lives on an entry that references
  the object by its Core id.
- **A wrong value is fixed in Core.** Core pings the site on every change and the next read has it.
- **Pings and offboarding notices need a real queue with a worker** wherever they arrive (`QUEUE_CONNECTION` other than `sync`), or a
  bulk ping's pull runs inside Core's request and is cut off.
- **`core:warm` runs nightly** (the package schedules it, so every server runs `schedule:run`) **and in the
  deploy**, right after `statamic:stache:refresh`, as `php artisan core:warm || true`.
- **Bump a snapshot's `version()`** whenever the document shape it stores changes, or the old shape is served
  until it expires.
- **A field only one record's page shows (a car's images, its equipment) is a snapshot detail**:
  `->details([...])` on the snapshot, read on that page with `SnapshotPage::find()` or
  `SnapshotStore::document()`. Never a second snapshot or a live read of the same object for it. A field a
  listing, card, search, filter or sitemap uses stays on the row.
- Snapshot sitemaps are listed in the robots view with `{{ core_sitemaps }}`.
- **Locally, data comes from the live site, not from production Core**: `content:pull` (with `content_sync`)
  brings the content and `core:pull` the snapshots, on one `content:login`. No developer needs a Core secret.

## Content pull and push (`content_sync`)

- **Local content changes reach the live site only through `content:push`**, as drafts and proposals an editor
  publishes in the CP, with the local media files they name. Never copy content to a server another way.
- **Pull before you change content**: `content:pull`, so the push knows which version you changed. A file changed
  on the site since the pull is refused (`base_changed`): keep a copy of your change, delete the file, pull and make
  the change again. Never `--force` over an editor's edit without the user's say.
- **Push exactly the files you changed, never everything.** The checkout may hold other people's unpushed edits,
  and a bare `content:push` sends all of them. An agent's push, in order:
  1. `php artisan content:status --json <paths>`: check that `push` lists exactly your files and nothing else.
  2. `php artisan content:push --json --dry-run <paths>`: every result's `status` is something other than
     `refused`; fix each refusal by its `error` and `message`.
  3. `php artisan content:push --json <paths>`: report each file's `status` and `cp_url` to the user, and that an
     editor makes it live in the CP.
  Name each file you changed as a path (`content/collections/pages/sv/om-oss.md`), or `git add` them and pass
  `--staged` instead. A folder or a quoted `*` pattern is for when the user asked for everything under it.
- **Always `--json` when an agent runs these commands**: one document, no prompts. `ok: false` with a message
  saying to run `content:login` means the person signs in; ask them, never work around it.
- **`--partial` and `--publish` only on the user's say.** `--partial` writes what passes while others are refused,
  and `--publish` makes the push live where the site sets `content_sync.push_publish`; never turn that on for a
  site without the user's say. Dry-run a `--publish` push first.
- **`--take-over` only on the user's say**, when a refusal (`held`) names it: it makes a draft yours that an earlier
  push left and whose account is gone. Dry-run it first and show the user each `took_over`.

## CMS sign-in (`cms_sign_in`)

- **Core is the only way into the control panel.** Access is granted and revoked in Core; never hand-manage a
  Core-provisioned account's access in the CP. Map Core grants to Statamic roles in `cms_sign_in.roles`.
- **CP accounts have no password and are not committed**: keep `users/` out of git and out of
  `statamic.git.paths`. Without a password, Statamic confirms an elevated session (user and role screens) with
  an emailed code, so the site's mailer must work wherever editors sign in.
- **Locally**, the CP signs in through a local Core (`CORE_URL`); without one, through the live site on the
  machine's `content:login`, as a local account mirroring the live one's roles. Offline,
  `cms_sign_in.local_password_sign_in` restores Statamic's own login, only while `APP_ENV` is `local`.
- A site moving off its own SSO code removes that code in the same change (`docs/cms-sign-in.md`).

## Media (`media`)

- **Render pictures and videos with `<x-core-img>`, `<x-core-video>` or `<x-core-media>`**, given the Asset (or
  the field) rather than a URL, so the focal point and alt text come along. Never hand-build CDN query strings.
- **Every picture says which sizes it needs**: `:widths` read off the layout (with a `sizes` that matches it), or
  one fixed `width`. Without them a picture under a CDN origin has no srcset, `sizes` does nothing, and every screen
  downloads it at its uploaded size. Site-ci's gate fails a tag that has neither; `:widths="[]"` marks one that
  needs none, such as an SVG (`docs/site-rules.md`).
- **The asset disks are core-web's** (`media.disks`): remove a site-defined disk of the same name from
  `config/filesystems.php`. Outside production writes land in a layer and production's files cannot be deleted
  or moved; `CORE_MEDIA_LAYER=false` only on a server built before go-live, removed at launch.
- **The bucket key lives on servers only** (`CORE_MEDIA_KEY`/`_SECRET`, or Laravel Cloud's attached bucket).
  A checkout has none: with `content_sync` on, `php artisan content:pull --only=assets` (or a plain
  `content:pull`) brings the live site's asset index and `.meta` into `storage/core-web/remote-assets/`, and the
  CP and pages load the files from their public URLs. Never ask a developer for a bucket key, and remove a
  stale one from a local `.env`: any key there makes the disk try the bucket instead of the index.
- **Moving a site onto these disks** keeps its bucket paths: commit the bucket and CDN `url` in `media.bucket`
  (and `root` for any prefix above the folder), map the container's disk to the folder its files already sit in
  (`media.disks`), point the container's `disk:` at it, delete the old disk and its env vars from `.env.example`, and set
  `CORE_MEDIA_KEY`/`_SECRET` on every server before the deploy that switches.
- **A file uploaded locally stays local** (`public/media-layer/`, never committed) until `content:push` sends it
  with the content that names it, at the same path and never over another file. Content that names a local-only
  file and is not pushed renders a missing image in production.
- **Files in a checkout that are not in git reach a live site's bucket with `php artisan media:push <folder>`**,
  signed in with `content:login` (`--dry-run` first). Never copy a checkout's files into a site's bucket with a key
  or a tool such as rclone.
- `php artisan media:check` checks the disks, the bucket's headers and a CDN rendition, and says on a checkout
  whether the asset index has been pulled.

## Content, drafts and checks (`content`, `drafts`, `checks`)

- **Nothing Core sends goes live by itself**: a fix is a draft, a proposal waits for an editor, and both are
  written as the person's own CP account.
- **Links to the site's own pages are entry references**, never typed URLs; `content:check own-url-links` finds
  the ones that are not; fixing a finding writes the draft.
- **Core AI's drafts are core-web's endpoints** (`drafts` + `content`): a site never keeps its own drafts controller
  or writer. What is site-specific goes in bindings: `DraftValueNormaliser` for its field shapes.
- **The pages Core keeps a copy of come from core-web's content feed** (`content.feed`): a new site never writes
  its own content projection, feed controller or ping job. A Dictionary of its own that picks Core objects is named
  in `content.feed.dictionaries`, and a status rule of its own binds `PageStatus`.
- **What Core AI builds a draft from is read from the blueprints** (`blocks`, `StatamicContentSchema`): never a
  hand-written block list. Guide the AI in the blueprints (`instructions`, `ai_instructions`, `guide`; `ai_fillable`
  and `draft_validate` only inform it unless the site's normaliser enforces them, `draft_recommend` for a size or
  shape it aims for and may fall short of), a site fieldtype's stored shape in `drafts.schema.value_formats`, a Dictionary's keys with
  `DescribesStoredValue`; a `ContentSchema` subclass only for what none of these can say.
- **Name the blocks that print the `<h1>` in `checks.headings.blocks`**, or `missing-headings` finds nothing, and the
  blocks that show content nobody typed in (a form, a listing with an optional text) in `checks.body.own_content`.
- A site's own checks subclass `Inly\CoreWeb\Checks\Check` and are listed in `checks.checks`.

## Forms, chat and live reads

- **A form renders Core's embed**; a `CoreForm` (Livewire, needs `snapshots`) only when the form needs the
  site's own markup. It still posts to the Core form and reads Core's definition: never copy the field list into
  the site. The component appends any required field the view leaves out.
- **An embed takes `CoreForms::embedBaseUrl()` as its Core address**, never `CORE_URL` read directly, so a local
  checkout without a Core relays it through the live site; place `<x-core-web::forms.relay-notice />` beside it,
  since a relayed entry is a real one.
- **Chat and live reads go through the site**, never from the browser to Core: the site's client token reads more
  than any page should show, so each live read is a named `LiveRead` and there is no pass-through.
- **A snapshot when data makes pages, a live read when it fills part of one** (a price, a quote, stock on a
  cached page).
- **A live read of a figure Core works out runs a Core function** (`LiveRequest::function()`), never a site
  route of the Core app's own: the function is the one read the site, Core AI and MCP share.

## Search (`search`)

- **A listing visitors search and filter is `Search::for($name)->search(request()->query(), facets: [...])`**
  over an object named in `search.objects`, never a query, synonym list, accent folding or filter rules of the
  site's own, and never a search route of the Core app's own. Synonyms, values in use and facets are declared
  on the object in Core; the site reads them from its `/schema`.
- **Give the search a snapshot made with `Snapshot::fromObject()`** for an object of up to `search.local_limit`
  rows, registered on Core's ping for it: a search then runs locally, with only the object's description read
  from Core every `schema_ttl`. Never filter or partition that snapshot; which rows the site sees is Core's
  `access()` for its client. The object's default sort must be on its rows (a number or a date, never Core's
  `created_at`), or every listing without a `sort` goes to Core.
- **A filter the local engine cannot run goes to Core by itself** (`filter_custom`, a field not on the rows):
  never force `engine` to `local` to avoid that.
- **Render what the result says**: `stale` still shows the rows, `unavailable` says the listing cannot be
  searched right now, `invalid` shows no rows. Page links come from `SearchQuery::toUrl()`, never hand-built.

## Cookie consent (`consent`)

- **Every script that sets an optional cookie is held back** with `@consentScript('<category>')` or
  `type="text/plain" data-consent`, and every embed that does sits in `<x-core-web::consent.gate>`. Google Tag
  Manager renders through `<x-core-web::consent.google-tag-manager>`, never through Peak SEO's tracker setting.
- **A new vendor is declared in the same change**: its key (or its own definition) in `consent.vendors`, and
  `consent.policy_version` raised so visitors are asked again. There is no scanner to catch a missed one.
- **A preview is no visit**: Core's frame and Live Preview get no banner or trackers by themselves; a preview
  route of the site's own calls `Inly\CoreWeb\Preview\Preview::mark()` before it answers, which also keeps the
  response out of every cache, and a tracker of the site's own outside the consent components checks `Preview::active()`.
- A site that must have a certified CMP (it shows Google's ads, or a contract names Cookiebot) keeps Cookiebot.

## SEO (`seo`)

- **The head is `<x-core-web::seo.head :page="$page ?? null" />`**, robots.txt, the sitemaps, the redirects and
  the page-not-found entry are the feature's routes and hooks: never Peak SEO beside it (boot fails), a
  `public/robots.txt`, a sitemap route or a social-card class of the site's own.
- **SEO fields come from the `core-web::seo_*` fieldsets**, and markup for the head goes in `@push('core-web.seo')`.
- **The company, website and article schema is `seo.structured_data`** (`docs/seo.md#structured-data`), never written
  in a layout or an article view: a site that still has its own removes it in the change that switches this on. Name
  only fields whose values the site shows, and an article's byline in its collection's `author`. Schema for a block
  or another type (`FAQPage`, `Product`, `Event`, `JobPosting`) stays in the view that renders it.
- **A collection's social card is a row in `seo.social.collections`**, not code.
- **The skip link is `<x-core-web::skip-link />`**, the first thing in `<body>`, pointing at the main content's
  id (`target`, `main-content` by default, falling back to `<main>`); the site imports `core-skip-link.css`. Never
  drop it with Peak Tools, and fix the id when the local console warns it is missing.

## Favicons (`favicons`)

- **Icons are one PNG on the `favicons` global**, rendered by `<x-core-web::favicons.head />`; every size is cut
  from it on request. Never generated icon files, a `public/favicon.ico`, a hand-written manifest or Peak Tools'
  favicon fields beside it.

## Buttons (`buttons`)

- **Buttons are the `core-web::button` / `core-web::buttons` fieldsets**, each resolved with
  `Button::resolve()`: never a site copy of the button fieldset or a resolver of its own. Variants, link types, icons and the inline type are `buttons`
  config; a link to a Core object's page is a `buttons.core_links` entry naming its snapshot type. A site
  switching from the agency base's fieldset runs `php artisan buttons:migrate` once (`style` becomes `variant`).
- **The look is the site's**: its button component takes the row (`<x-ui.button :button="$set['cta']" />`),
  resolves it, renders nothing when `resolve()` returns null, and merges `attrs` onto its `<a>`; its row
  component (`<x-buttons>`) loops a `buttons` field through it.
- Override the fieldset (`resources/fieldsets/vendor/core-web/button.yaml`) only for a field config cannot
  express; the override then owns every field.

## Domains

- **A site on a domain of its own reads it with `Inly\CoreWeb\Cloud\CoreDomains::url()`** in a config file
  `resources/sites.yaml` names, and a host's `www` or bare variant is redirected by `hosts.redirect_variants`:
  never a domain helper or a variant-redirect middleware of the site's own (`docs/domains.md`).

## Statamic helpers

- **Normalise a field's shape with `Inly\CoreWeb\Support\Values`**, an asset's meta with `Assets`, a link with
  `Links` (`docs/statamic-helpers.md`), never a copy of them in the site; a site's short global helper only wraps one.
- **A language switcher links `Inly\CoreWeb\Support\Alternates::for($page)`**, never a loop over `Site::all()` of
  the site's own; sites that are versions of one another share an `identifier` attribute in `resources/sites.yaml`
  (`docs/statamic-helpers.md#language-versions`).
- **Native Statamic first**: a tag, a modifier or the object's own method (`mount_url`, `->url()`, a global by its
  handle in a view) before a helper, and a new helper only where Statamic has no single call for it.
- **An icon is a name typed in** (`car`), drawn by the site's own icon library or font. `icons.reference` links the
  page to look one up (the Font Awesome search); never a picker or SVG set of the site's own for it.

## Testing

- Use `Inly\CoreWeb\Testing\FakesCore` for a fake Core and signed pings, and
  `config(['core-web.snapshots.store' => null])` in the base `TestCase`. Tests never call a real Core.
