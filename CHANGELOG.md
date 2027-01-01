# Changelog

All notable changes to `divoto/cairn` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

From `1.0.0` onward the version number is a promise: the public API — the
`Cairn` facade, the `Divoto\Cairn\Contracts\*` interfaces, the published
config file, the `cairn:*` commands and the shape of the reporting payloads —
will not break within a major version. Anything under `Divoto\Cairn\Support`,
the storage schema and the Blade markup are internal and may change in a minor
release.

## [Unreleased]

### Added

- **A way to support Cairn.** A Buy Me a Coffee link in the README and in the
  package's Composer metadata, so `composer fund` lists it. Nothing is added to
  the dashboard.

## [1.4.0] - 2026-12-26

Any dates you like, a new chart, and three things to put beside the numbers:
annotations, goals and outbound links.

### Added

- **Pick a day or a range of days.** The filter bar has two date fields beside
  the named ranges, and arrows that step back and forward by the length of the
  window on screen. A single day is charted hour by hour and anything longer by
  day, up to 366 days. It is a plain form, so it works without JavaScript and
  every window is a URL: `?from=2026-12-01&to=2026-12-14`. The JSON API takes
  the same `from` and `to`, and refuses a window it would have to adjust.

- **Annotations.** `Cairn::annotate('Deployed v3')` and
  `php artisan cairn:annotate "Deployed v3"` mark a moment on the overview
  chart. The command also takes `--at`, `--list` and `--delete`. The Inertia
  props carry them as `annotations`.

- **Goals.** Name a route to be reached or an event to be fired under `goals`
  in the config, and a Goals panel shows how often each was reached and its
  conversion rate. The rate is measured against sessions, as Cairn's conversion
  rate always has been. The panel is hidden until a goal is configured.

- **Outbound links.** With `CAIRN_OUTBOUND_LINKS=true` the beacon reports
  clicks on links to other sites, and a new panel ranks them. Only the host is
  sent and stored, never the URL. Off by default. Adds
  `EntryType::Outbound`, `Dimension::OutboundHost` and `Metric::OutboundClicks`.

### Changed

- **The overview chart is redrawn.** It has a scale, a filled curve, a line for
  visitors beside pageviews, a label on the high point and a readout that
  follows the pointer. Click a day to open it hour by hour. It is still
  server-rendered SVG that needs no JavaScript, with the same table beneath. The
  line for the current day stops at the current hour instead of dropping to
  zero for the hours still to come.

### Fixed

- **Visitors were under-reported for periods older than the raw data.** Daily
  visitor counts are pruned with the raw entries, after 30 days by default,
  while pageviews are kept. The 90-day and 12-month views added up only the
  counts that were left and showed the result as the whole period's visitors.
  The figure is now left blank with a note saying why, and so is any comparison
  against a period that has lost its counts.

- **Pages reached through a campaign link were never measured.** Such a page is
  recorded with its `utm_` parameters and the beacon reports the path alone, so
  the two never matched and the time on page, scroll depth and Core Web Vitals
  were dropped. Past visits cannot be recovered.

- **A measurement could land on an event instead of its pageview.** When an
  event was recorded on a page after it loaded, the beacon's numbers were
  written to the event. They now only ever go to a pageview.

- **Long names were cut off and wide tables ran off a phone's screen.** Names
  now wrap instead of ending in an ellipsis. On a narrow screen a table with
  more than one figure puts the name on its own line with the labelled figures
  below it.

### Upgrading

Run `php artisan migrate`. It creates one table, `cairn_annotations`.

If your published config lists its widgets, add
`Divoto\Cairn\Widgets\Shipped\Goals::class` and
`Divoto\Cairn\Widgets\Shipped\OutboundLinks::class` to show the new panels. If
you published `cairn-views`, the overview and dashboard templates have changed
and your copies will keep the old chart until you publish them again.

## [1.3.0] - 2026-10-24

The dashboard opens on Today, and two new panels report numbers Cairn was
already recording: how long each route takes to answer, and which pages
fail. Broken pages also adds the one new kind of record in this release, for
links to URLs with no route, which never reached Cairn before. These are kept
apart from pageviews, and their URLs are scrubbed of anything shaped like a
credential.

The JSON API is fixed in several places, found by calling it from a real
application. A limit keeps the top rows, a disabled API is a 404 whatever
auth middleware it sits behind, and a request the endpoint cannot read is
refused instead of being answered as a different question.

### Added

- **Slowest routes.** Every pageview has carried its server response time
  since 1.0, and the rollup has stored it per route, but no panel read it. A
  new panel ranks routes by average response time, next to Core Web Vitals, so
  "the server is slow" and "the page is slow" read as two separate answers.
  Routes with fewer than five pageviews in the period are left out, because an
  average of one request is mostly noise. Nothing new is recorded. If your
  published config lists its widgets, add
  `Divoto\Cairn\Widgets\Shipped\SlowestRoutes::class` to show it.

- **Broken pages.** A new panel lists the requests answered with a 4xx or 5xx
  status. Each row is a status, a URL and the site that linked to it, so a
  404 with a referrer is a dead link someone else is hosting, and a 5xx row
  names the page with the bug. If your published config lists its widgets, add
  `Divoto\Cairn\Widgets\Shipped\BrokenPages::class` to show it.

- **Requests that match no route are recorded.** The pageview middleware sits
  on the `web` group, which never runs for a URL with no route, and that is
  the most common broken link. A global middleware now records those, and only
  those: a GET answered 404 that is not asking for JSON. They are stored as a
  new entry type, `not_found`, and are not pageviews. They start no session,
  count toward no visitor figure, and leave the route empty, so a scanner
  working through a list of paths moves no number except Broken pages. The
  privacy gate applies as it does to a pageview: Do Not Track, Global Privacy
  Control, opt-out, consent, bots and sampling. A path passed to
  `Cairn::ignore()` is skipped here too.

  Their URLs are scrubbed harder than a pageview's, because nothing vouches
  for a path no route matched, and a mistyped reset link is still a
  credential. Numeric ids, UUIDs, ULIDs and any segment shaped like a token
  become `{id}`, and the whole query string is dropped, UTM parameters
  included. Set `recorders.PageViews::class.not_found` to `false` to record
  none of them. A published config without the key has them on.

- **`Metric::Errors`**, the number of requests answered 4xx or 5xx. It is
  measured for every entry dimension, so the errors on a route are a real
  number. It is the only metric measured for `Dimension::ErrorPage`.

- **`Dimension::Status`** and **`Dimension::ErrorPage`**, both rolled up.
  ErrorPage keeps the hundred most frequent status, URL and referrer
  combinations in each bucket, because failed URLs come from whatever a
  stranger types and would otherwise grow the rollup without limit. Its key is
  a JSON array, `[404, "/old-pricing", "blog.example.com"]`. The JSON API
  decodes it, so a client reads
  `{"status": 404, "url": "/old-pricing", "referrer": "blog.example.com"}`
  rather than a string to parse.

- **`Report::minimum()`** leaves out rows where a metric is below a floor. It
  applies before ordering and the limit, so a ranked table still fills to its
  limit from the rows that qualify.

### Fixed

- **The API's `limit` kept whichever rows came first, not the top ones.** A
  grouped report was never ranked, so `group_by=language&limit=5` returned
  five rows in storage order and could leave out the busiest. Grouped rows
  are now ranked by the first metric in `metrics`, highest first, before the
  limit is applied.
- **A disabled API answered before its 404.** The availability check ran
  after the configured middleware, so with the default `auth:sanctum` an
  application without Sanctum got a 500 and one with it got a 401, which
  tells an anonymous caller that something is there. The check now runs
  first, and a disabled endpoint is a 404 whatever it sits behind.
- **The API read dimension filters and then ignored them.** `route`,
  `country`, `channel`, `language`, `screen_class` and `entry_url` now narrow
  the report the way they narrow the dashboard, so a dashboard link's query
  string works against the API unchanged. Two at once, or one alongside a
  different `group_by`, is refused with the same 422 as any other combination
  that was never rolled up.
- **The API's `meta.interval` named the range's default interval** even when
  `interval` asked for another one. It now names the interval the rows were
  charted at.

### Changed

- **The dashboard opens on Today.** It used to open on the last 30 days. With
  no `range` in the URL — and for a range it does not recognise — every
  dashboard driver now shows the current day, charted hour by hour. The other
  ranges are unchanged and still one click away, and a link or bookmark that
  names a range keeps opening on it.

- **The API refuses what it cannot read.** An unknown parameter, or a value
  it does not recognise for `range`, `compare`, `interval`, `group_by`,
  `metrics`, `limit` or `timeseries`, is a 422 naming the parameter in
  `source.parameter` and listing the accepted values. Before, `period=7d` was
  answered with Today, `group_by=bogus` with the site-wide total, and an
  unknown metric with pageviews, all as a 200. A `limit` above 1,000 is still
  capped rather than refused.

### Upgrading

There is no migration. Two steps are worth taking:

- **Backfill Broken pages and errors per route.** A routed page answered 4xx
  or 5xx has been stored with its status since 1.0, so re-running the rollup
  over your retained raw entries gives the new panel history rather than
  starting from the upgrade. Links to URLs with no route were never recorded
  before, so those fill from now on regardless. Slowest routes needs nothing:
  it reads figures the rollup has always stored.

  ```bash
  php artisan cairn:rollup --from=2026-09-24 --to=2026-10-24 --period=all
  ```

- **Add the panels to a published widgets list.** If your published config
  lists its widgets, Slowest routes and Broken pages appear only once you add
  them. If you ran `config:cache`, run it again.

If you call the JSON API, check what your client sends. A parameter the API
did not read, such as a cache-busting `_=…`, used to be ignored and is now a
422.

## [1.2.2] - 2026-09-16

The dashboard's cost no longer grows with the amount of traffic it is
describing. Nothing about what is measured, stored or reported changes —
these are the same numbers, read a different way — with one exception, noted
under Fixed, where a chart was reporting the wrong ones.

Measured on MySQL 8, through the package's own reporting layer, against
thirty days of forty routes rolled up at both day and hour detail, with
246,000 visitor-day rows:

| | Before | After |
| --- | --- | --- |
| Overview totals | 31 queries, 9.6ms | 2 queries, 4.8ms |
| Overview chart, 30 days | 90 queries, 30.9ms | 2 queries, 8.6ms |
| Chart at hourly detail | 720 queries, 260.6ms | 1 query, 65.9ms |
| Ranked table with visitors | 1,201 queries, 359.5ms | 2 queries, 142.8ms |

The index change was measured separately, and on a larger table: ninety days
of fifteen materialised dimensions, 748,000 aggregate rows. One dashboard's
worth of aggregate reads — sixteen queries — goes from 0.68s to 0.04s.

The query counts matter more than the milliseconds. All of this was measured
against a database on the same machine, where a round trip is about a fifth
of a millisecond; against a managed database a millisecond or two away, the
two thousand queries a dashboard used to run were seconds of waiting before
any of the work started.

The ranked table is the one figure still worth reading twice. Its remaining
142.8ms is almost entirely the exact `COUNT(*)` over `cairn_visitor_days` —
the same report without unique visitors takes 22.3ms — and that count scales
with how much traffic the site has, because the table holds a row per visitor
per dimension per day. Batching turned thousands of those counts into one; it
did not make the counting itself cheaper.

### Fixed

- **Every point on a visitor chart counted the following day as well.** The
  window handed to the unique counter is inclusive at both ends, like every
  other window in the report builder, but a bucket's natural end is the start
  of the next one — so each bucket summed its own day and its successor. A
  daily chart reported each day's visitors plus tomorrow's, roughly doubling
  the line, and only the final point was right. The same bound also flagged
  every daily bucket as approximate when a single day's count is exact.
  Totals, which use the window the caller actually asked for, were never
  affected, so the chart disagreed with the headline figure above it.

### Changed

- **The dashboard reads a chart in one query instead of one per point.** The
  report builder asked storage once per bucket, so a thirty-day chart was
  thirty queries and the same range at hourly detail was seven hundred and
  twenty — the cost of a chart grew with how finely it was cut. It now reads
  the range once and splits it into buckets in PHP.
- **Unique visitors are counted for a whole report in one request.** The
  counter was read once per row per day, which on a ranked table over a month
  is the number of rows times thirty. The reporting layer now asks for the
  whole grid at once — one grouped query on the database driver, one pipeline
  of `PFCOUNT`s on the Redis driver, which cannot be collapsed into a single
  command because `PFCOUNT` over several keys returns the cardinality of their
  union rather than the sum this metric is defined as.

  The bulk read lives on an internal interface the shipped drivers implement,
  not on the `UniqueCounter` contract, so the contract is unchanged and a
  counter you have written yourself keeps working. It is read the way every
  counter was before this release, one day and one key at a time: the same
  numbers, without the speedup.
- **`cairn_aggregates` is indexed for the query the dashboard actually
  runs.** The read index covered `(period, type, bucket)` and left out
  `tenant_id` and `aggregate`, so every panel narrowed to a period and a
  metric and then discarded most of what it had read. On the site-wide panels
  MySQL costed that index above a table scan and took the scan — 748,000 rows
  read to return 90. A new migration replaces it with
  `(tenant_id, aggregate, period, type, bucket)`: the equality columns first,
  the bucket range last.

### Upgrading

Run the migration, which replaces one index on `cairn_aggregates` and changes
no data:

```bash
php artisan migrate
```

Nothing else is required, and skipping it loses nothing but the index
speedup. Building the index takes time in proportion to the size of
`cairn_aggregates`. If you call `CairnServiceProvider::ignoreMigrations()`,
publish the new migration with `--tag=cairn-migrations` first.

## [1.2.1] - 2026-09-08

A patch release for anyone running the beacon on Laravel 13, where it has
been silently rejected since the framework renamed its CSRF middleware. The
collect endpoint also gains a check on where a submission came from, and the
panels that depend on the beacon now say whether it is off or merely quiet.

### Fixed

- **The beacon was rejected with a 419 on Laravel 13.** The framework renamed
  its CSRF middleware to `PreventRequestForgery` and made `ValidateCsrfToken` a
  subclass of it. The collect route lifted the check by naming the subclass,
  which the router does not match against the parent, so every measurement
  the beacon sent on Laravel 13 was answered with "Page Expired" and no time
  on page, scroll depth, screen size or Core Web Vital was ever stored. The
  route now names both classes. Laravel 12 is unaffected.

### Security

- **The collect endpoint checks where a submission came from.** It runs
  without the CSRF check because `sendBeacon()` cannot carry a token, so it
  now reads the two headers a browser sets and a page cannot forge:
  `Sec-Fetch-Site` must be `same-origin` when present, and otherwise the
  `Origin` host must be the site's own. A POST that a browser attributes to
  another site is dropped before anything else runs. A request carrying
  neither header, which no browser sends on a POST, is left to the checks
  that already bound what a script can do: a matching recent pageview for
  the same visitor, one submission per pageview, and the per-visitor rate
  limit.

### Changed

- **An empty beacon panel says which of two things it means.** Core Web
  Vitals, time on page, scroll depth and screen sizes all showed "This needs
  the optional JavaScript beacon, which is not enabled" whenever they had no
  rows for the selected period, including when the beacon was enabled and
  had simply not been reported to yet, or the visitor's own browser was
  sending Do Not Track. The panel now says the beacon is enabled and no
  browser has reported in the period, and keeps the old wording for when it
  is actually off.

## [1.2.0] - 2026-09-07

Four things Cairn already recorded and never showed, and one check that
follows from them. Every panel here is a rollup on top of data that was being
collected before this release; nothing new is asked of a visitor anywhere in
it.

### Added

- **Languages and screen sizes.** Both columns have been written on every
  pageview since 1.0 and neither was ever reported. A language is shown as it
  was recorded — the recorder keeps the first tag of `Accept-Language` and
  nothing else, so `pt-BR` stays `pt-BR`. Screen sizes come from the optional
  beacon only, and the panel says so rather than showing a zero; its unknown
  bucket is left out, being a fact about measurement rather than about screens.
  Neither panel is in the default list: fifteen panels was already a long page,
  and the config file names both as opt-in.

- **Core Web Vitals.** The beacon has measured LCP, INP and CLS since 1.0 and
  put all three in every payload; the collect endpoint validated four other
  fields and dropped these. They are now stored and reported per route, led by
  the share of page views that met Google's thresholds — an average hides its
  own tail, and one slow render in ten is exactly the experience worth knowing
  about. Only Chromium has all three observers; a browser missing one
  contributes no sample for that vital rather than a misleading zero, which
  matters most for CLS, where zero is the best score rather than the absence
  of one.

- **Landing and exit pages.** The first dimensions measured from
  `cairn_sessions` rather than `cairn_entries`, and therefore the first that
  report a **bounce rate per page** — the question people actually ask of this
  data, and one no other panel can answer. Clicking a landing page narrows the
  headline sessions and bounce rate, which no filter could do before. Exit
  pages ships opt-in: every visit ends somewhere, and a page at the top of that
  table is not a fault by itself.

- **Top content.** `trackView()` has written a subject type and id on every
  entry since 1.0 and nothing read them back. Models are now ranked by views
  and shown by name, and a model can name itself with `analyticsLabel()`. New
  read helpers on `HasAnalytics`: `views()`, `analyticsEvents()` and
  `analyticsConversions()`, each reading the rollup rather than raw entries.

- **`cairn:doctor` reports views recorded against your user model.** Tracking
  views of content is what the subject dimension is for. Tracking views of
  people puts user ids into aggregate keys, which outlive raw retention and are
  not covered by `cairn:forget`.

### Changed

- **A published config file now picks up settings added by later releases.**
  Laravel merges top-level keys only, so a deployer who published
  `config/cairn.php` at 1.0 never saw a key added inside `privacy` or
  `dashboard` — their nested array won whole and the new setting read as null.
  That is why `dashboard.widgets` needed a hard-coded fallback in 1.1, and
  every future nested key would have needed its own. Cairn now merges its
  defaults underneath a published file recursively, with one rule: **named
  settings fill in, lists stay exactly as written.** Removing a widget or an
  ignore pattern is still permanent, and `'widgets' => []` still means no
  panels. Turn a setting off by writing `false` rather than by deleting it — a
  deleted key is one you have expressed no opinion about, so it returns at its
  default.

- **A session's `entry_url` and `exit_url` now hold a collapsed path.**
  Identifiers become `{id}`, so every order's invoice stops being its own
  landing page with one session against it, and the query string is dropped —
  campaigns have columns of their own, and keeping them here would split one
  landing page across every campaign that pointed at it. Rows written before
  this upgrade are left as they are and age out with retention.

- **Tested on PHP 8.5.** The suite now runs on PHP 8.2 through 8.5 against
  Laravel 12 and 13, at both the lowest and the highest dependency versions
  the package allows.

### Fixed

- **A model event no longer fails the host's request.** `trackView()`,
  `trackEvent()` and `trackConversion()` build their entry inside the host
  application's own request, and building one reads the session table. With
  Cairn's storage unreachable that read threw straight into the page, where
  the pageview middleware, running after the response has gone out, would
  have contained it. The trait now guards itself the same way: the failure
  is reported and the page is served.

- **Placing the beacon is documented.** The only mention of the `@cairn`
  directive was a comment in the config file, which also described an
  `auto_inject` switch that nothing reads. The installation guide now shows
  where the tag goes, and the comment says what the switch is: reserved, and
  not yet wired to anything.

### Upgrading

Run the migration, which adds three nullable columns to `cairn_entries`:

```bash
php artisan migrate
```

Then re-run the rollup over your retained raw entries, so the new panels have
history rather than starting from the moment you upgraded:

```bash
php artisan cairn:rollup --from=2026-08-07 --to=2026-09-06 --period=all
```

`--period=all` rebuilds the hour, day and month buckets, which is what the
dashboard's ranges read; the default of `day` alone would leave the "Today"
and "Last 12 months" views without the new panels. Skip the step and the new
panels are still correct, only empty until traffic accumulates. How far back
it is worth going is bounded by `cairn.retention.entries` — the rollup can
only aggregate raw entries that have not been pruned. Core Web Vitals are the
exception either way: nothing before the upgrade stored them, so that panel
fills from now on regardless.

If you have published `config/cairn.php` **with a `dashboard.widgets` list**,
the three new default panels — Web vitals, Landing pages and Top content —
will not appear until you add them to it. That list is yours and Cairn will
not add to it; every other new setting fills in on its own, as described under
Changed.

If you ran `config:cache` before upgrading, run it again. A cached
configuration skips the merge entirely, so it is still the array your previous
version built.

## [1.1.0] - 2026-08-31

### Fixed

- **Selecting a country now narrows the numbers.** Clicking a row in the
  Countries, Top routes or Channels panel added `?country=SG` to the URL and
  raised a filter chip, but the headline totals and the chart went on showing
  site-wide figures — the filter reached only the panel it was clicked in.
  `Overview` never passed the filter to its report at all. It does now, so the
  totals and the timeseries answer for the selected value. Metrics the rollup
  never measured at that grain — sessions and bounce rate, which come from a
  table carrying no dimension columns — render as `—` rather than as a
  site-wide figure wearing the filter's label. Unique visitors are counted per
  route as traffic arrives, so a route filter reports them and a country
  filter withholds them. Panels grouped
  by another dimension still cannot be narrowed (v1 rolls up one dimension at
  a time) and now say so beneath their heading instead of leaving the chip to
  imply otherwise.

- **`filter()` without `groupBy()` returned zero instead of the answer.**
  `Cairn::report()->filter(Dimension::Country, 'DE')->total()` read the
  dimensionless "overall" rollup, filtered every row of it out in PHP and
  reported `0` — a plausible number, and the wrong one. The builder now reads
  the rollup for the filtered dimension and collapses it, and `timeseries()`
  applies filters it was previously ignoring outright. Two filters at once
  throw `UnavailableDimensionException` like every other unmaterialised
  combination, rather than silently honouring one.

### Changed

- **A filter now replaces the previous one rather than stacking.** Selecting a
  country while a route was selected produced a URL naming both, describing an
  intersection that was never rolled up. Dimension filters are one at a time,
  in the UI and in `Filters::with()`; a hand-written URL naming two is read as
  the first rather than half-honoured, and links written back carry only the
  filter that was applied.

- **A narrowed report omits metrics it cannot measure, where it used to report
  zero.** `ReportRow::metric()` returns `null` for sessions, bounce rate and —
  outside a route filter — unique visitors, so `toArray()` and the CSV export
  drop those columns for a filtered report rather than carrying a `0` that was
  never measured. Unfiltered reports are unchanged.

### Upgrading

No data, schema or rollup changes. Every fix is on the read path, existing
`cairn_aggregates` rows are read as they stand, and there is no migration to
run. Two things to know: a dashboard URL naming two dimension filters now
honours the first rather than both, and a filtered report omits the metrics
listed above instead of reporting them as zero.

## [1.0.0] - 2026-08-09

### Changed

- **The version number is now a promise.** `1.0.0` carries no code changes over
  `0.4.0`; it is the commitment the `0.x` line deferred. The contracts a host
  application binds to, the facade its controllers call, the config keys it
  publishes and the commands its scheduler runs are fixed for the life of the
  major version, and the pre-release warnings in the README, the installation
  guide and the security policy have been retracted rather than left to
  contradict the tag. Everything the `0.x` releases shipped is unchanged —
  upgrading from `0.4.0` is a Composer constraint change and nothing else.

## [0.4.0] - 2026-08-08

### Changed

- **Countries are named, not coded.** The dashboard printed what the geo
  database returns — `PK`, `AE`, `AU` — which is a lookup exercise rather than
  a reading. `Dimension::Country->display()` now resolves the ISO 3166-1
  alpha-2 code through `Support\CountryNames`, an inlined CLDR table, and the
  filter chips read the same way so a chip cannot say `country PK` above a row
  that says `Pakistan`. The table is inlined rather than read from `ext-intl`:
  a label is not worth an extension requirement. An unknown code still shows
  itself, which is more use to a reader than a dash. Stored values, filter
  links and the API are untouched — this is presentation only.

- **Top routes takes the full width of the grid, and sits with the activity
  feed at the end of it.** A route name or a path is the longest value on the
  dashboard and was being ellipsised in a third of a row. Panels now declare
  their width through `WidgetSchema::$wide`, which `DimensionWidget` exposes as
  a `wide()` hook, and the renderers ask `isWide()` instead of testing for the
  feed layout. The two wide panels close the page because a wide panel placed
  mid-grid leaves a hole beside whatever narrow panel precedes it. The Inertia
  payload gained a `wide` flag so a custom front end can lay out the same way.

### Fixed

- **Livewire's asset tags leaked between tests.** "A component has been
  rendered" is a static flag, and Livewire injects its `<script>` into any 200
  HTML response once it is set; Testbench rebuilds the application between
  tests but not that static. A test rendering a Livewire component therefore
  put Livewire's script into the *next* test's plain server-rendered page,
  which the no-JavaScript assertion reads as a second script — a failure that
  appeared and vanished with the random ordering seed. The base test case now
  flushes Livewire state on teardown.

## [0.3.0] - 2026-08-07

### Fixed

- **Selecting the Livewire or Inertia dashboard did nothing.**
  `routes/dashboard.php` named the Blade controller outright, and the provider
  only ever branched on `none`, so `CAIRN_DASHBOARD=livewire` and
  `CAIRN_DASHBOARD=inertia` both served the Blade dashboard and answered 200 —
  a driver doing nothing at all was indistinguishable from one that worked. The
  adapters had been written but never routed: the Inertia controller was
  reachable from nothing but its own test. The route now asks
  `Integrations::dashboardController()`, which selects by driver and falls back
  to Blade when the optional package is not installed. Livewire gains a page
  controller, since the component carries no document of its own — it is also
  meant to be dropped into a host application's layout, and still can be.

  The adapters were covered from the day they were written, by a
  `Livewire::test()` on the component and a direct `props()` call on the
  Inertia controller. Neither ever requested the dashboard URL, which is how
  the gap between "the adapter works" and "selecting the adapter works" stayed
  invisible. The new tests assert the route.

- **The Today chart was hourly but labelled by date.** The series was already
  bucketed by hour; every label was rendered with `toFormattedDateString()`,
  so all 24 points — both axis ends and every row of the data table — read as
  today's date. `Format::bucket()` now labels a bucket at the granularity it
  was measured at: `09:00` for an hour, `Mar 14, 2026` for a day, `Mar 2026`
  for a month.

- **Today reported the whole day's visitors against every hour.** `Report`'s
  visitor count always iterated *day* buckets regardless of the charting
  interval, so a one-hour window returned the entire day's figure — a flat
  line that read as a real hourly measurement. There is no hourly number to
  report: uniqueness is counted per calendar day because the salt rotates
  every 24 hours, so a day is the smallest set there is anything to
  deduplicate within. The metric is now omitted from hourly rows rather than
  misreported, rendering as an em dash with the reason given under the table.
  Window totals are unchanged — a "today" total is still today's visitors,
  because that window *is* a day.

### Added

- **Hover readouts on the overview chart.** Each point carries an invisible
  full-height target and a native SVG `<title>` giving the bucket and its
  figures. No JavaScript: the values survive with scripting disabled, are
  announced by a screen reader, and the data table underneath remains the
  accessible path.

## [0.2.0] - 2026-08-05

### Added

- **`recorders.PageViews::class.group_by` chooses how a request becomes a row in
  the routes table.** Grouping by route name is what an external analytics tag
  cannot do, and it stays the default — but it assumes routes are mostly
  distinct pages. An application that serves its whole catalogue from one
  parameterised route (`/{page}`, `/docs/{slug}`) has a single route name for
  every page, so the entire site collapsed into one row and there was no way to
  change it: `RouteNameGrouper` is `final`, so it could not be swapped either.

  `'name'` (default) is the previous behaviour, `'uri'` groups by the route's URI
  pattern, and `'path'` groups by the requested path with numeric ids, UUIDs and
  ULIDs still collapsed to `{id}`. An unrecognised value falls back to `'name'`
  rather than throwing, because a config typo must not stop pageviews being
  recorded. The Top routes caption reads the setting rather than asserting a
  grouping the deployment may not be using, and `cairn:doctor` reports `'path'`,
  whose row count is bounded by what visitors request rather than by the route
  table.

## [0.1.2] - 2026-08-04

Fixes deployment on any application that installed Cairn without Pulse.

### Fixed

- **`php artisan view:cache` failed with `Unable to locate a class or view for
  component [pulse::card-header]`.** Cairn's two Pulse cards use Pulse's own
  `<x-pulse::card>` components, and they lived in `resources/views`, which is
  registered as the `cairn::` view namespace unconditionally. `view:cache`
  compiles every Blade file under every registered view path with no regard for
  configuration or class existence, so the cards were compiled in applications
  that had never installed Pulse and the command threw. Nothing was broken at
  runtime — the integration was correctly guarded and never reached — but
  `view:cache` is in Forge's default deploy script and in most Dockerfiles, so
  the deployment failed.

  The cards now live in `resources/pulse-views` under their own `cairn-pulse::`
  namespace, registered inside the same guard that registers the components:
  only when Pulse is installed *and* `cairn.pulse.enabled` is true. Setting that
  flag to `false` did not help before this release, because compilation never
  consulted it.

### Changed

- The Pulse cards publish under a new `cairn-pulse-views` tag rather than with
  `cairn-views`. Publishing them into an application without Pulse would put
  them back on a compiled path — the application's own — and break the same
  deploy from the other direction.

### Added

- `tests/Deployment/`, which runs `view:cache` and `config:cache` against an
  application holding Cairn and nothing else, and asserts that every view in the
  unconditionally registered namespace compiles with no optional package
  present. Four of its five tests fail without the fix above.

### Upgrading

Nothing to do. If you published the views with `--tag=cairn-views` before this
release, delete `resources/views/vendor/cairn/pulse/` — those two files are the
ones that break `view:cache`, and they are no longer part of that tag.

## [0.1.1] - 2026-08-04

Fixes PostgreSQL, on which no release before this one recorded anything.

### Fixed

- **PostgreSQL recorded nothing at all.** Cairn stores visitor, session and
  dimension identity as raw 16-byte hashes. Laravel binds every string
  parameter as `PDO::PARAM_STR`, and PostgreSQL validates text parameters
  against the database encoding — so a raw hash, which is almost never valid
  UTF-8, was rejected with `SQLSTATE[22021]` rather than stored. Because every
  driver on the request path swallows its own exceptions so that analytics can
  never break a response, the failure appeared only in the application log and
  all five tables stayed empty. MySQL, MariaDB and SQLite accept the identical
  parameter, which is why three engines hid it.

  Binary values are now emitted as `'\x…'::bytea` literals on PostgreSQL and
  bound as before on every other engine — see `Divoto\Cairn\Support\Binary`.
  This covers the entry writer, the session resolver, the database unique
  counter, the database presence driver, the beacon endpoint and the
  data-subject erase and export paths.

- **Rollups failed on PostgreSQL.** `sum(case when is_bounce = 1 …)` compared a
  real boolean against an integer, which PostgreSQL rejects as a type error
  rather than treating as false. Bounce and session-duration rollups now test
  the column for truth, which is portable across all four engines.

- **Subject-access exports were malformed on PostgreSQL.** `cairn:export` read
  binary columns without decoding them; PostgreSQL returns `bytea` as a stream
  resource, which `json_encode` cannot represent.

### Added

- `tests/Feature/BinaryColumnsTest.php`, which asserts that each write
  *landed* rather than that it did not throw — the distinction that let this
  ship. Nine of its ten tests fail against PostgreSQL without the fixes above.

### Note for existing PostgreSQL installations

No data migration is needed, and no schema changed: the tables were correct all
along and are simply empty. Historical traffic from before this release was
never written and cannot be recovered. `cairn:doctor` and the dashboard will
begin reporting as soon as the first request is recorded.

## [0.1.0] - 2026-08-03

First public release.

### Added

- **Recording.** Cookieless pageview, session, event and conversion tracking.
  A `TrackPageView` middleware records from `terminate()`, so nothing runs
  before the response. `Cairn::event()`, `Cairn::conversion()` and a
  `HasAnalytics` trait for Eloquent models.
- **Identity.** `VisitorHasher` derives an HMAC-SHA256 visitor hash from a
  32-byte salt that lives only in the cache and rotates every 24 hours. Salt
  rotation is clamped to at most 24 hours: configuration may tighten it, never
  loosen it.
- **The privacy gate.** Do Not Track, Global Privacy Control, a per-visitor
  opt-out and a consent resolver are all evaluated before bot detection,
  ignore rules and sampling, so no configuration can record against a
  visitor's expressed wish. Prefetches are declined.
- **Drivers.** Database and Redis families for ingest, unique counting and
  presence, covered by one shared test suite — 44 assertions run identically
  against both.
- **Schema.** Five tables, portable across MySQL, MariaDB, PostgreSQL and
  SQLite, with no column anywhere that can hold an IP address. Optional
  monthly partitioning via `cairn:partition`.
- **Rollups.** `cairn:rollup` rebuilds a window rather than incrementing it,
  making it both idempotent and a repair path. `cairn:prune` drops partitions
  where available. Both are scheduled automatically, and skipped if already
  scheduled by the application.
- **The report builder.** One query layer for every surface. Derived metrics
  are recomputed from their stored components at the level they are displayed
  at; combinations that were never materialised throw rather than silently
  scanning raw entries.
- **The dashboard.** Server-rendered Blade at `/cairn`, behind a `viewCairn`
  gate that denies everybody outside the local environment by default. Fully
  readable with JavaScript disabled, dark mode, every chart backed by a table.
  Fifteen widgets, extensible in one class.
- **Country reporting.** Optional and off by default. Lookups run against a
  local MaxMind database — never a third-party request per pageview — with the
  address masked before the resolver sees it and the result reduced to the
  configured precision before an entry is built. `cairn:geoip` downloads the
  database, verifies it against MaxMind's published checksum and installs it,
  replacing a working database only once a new one is known good. Any class
  implementing `GeoResolver` can be used instead.
- **Data-subject tooling.** `cairn:forget` erases a subject and rebuilds the
  aggregates their rows contributed to. `cairn:export` produces a subject
  access request as JSON. `cairn:doctor` reports what an installation stores
  and exposes, without asserting any legal conclusion. Publishable
  privacy-notice template and opt-out controller stub.
- Repository scaffold: Composer package definition, PSR-4 autoloading, package
  discovery, and the publish tags.
- Quality gates: Laravel Pint (`laravel` preset), PHPStan level 9 via Larastan
  with an empty baseline, Rector targeting PHP 8.2, and Pest with Orchestra
  Testbench.
- Architecture tests enforcing the project's architecture invariants: strict types
  throughout `src/`, no debugging helpers, no `env()` outside the config file,
  no facades outside `Divoto\Cairn\Facades`, and optional-package references
  confined to `Divoto\Cairn\Integrations`.
- Continuous integration across PHP 8.2–8.4 and Laravel 12–13, plus a database
  matrix covering SQLite, MySQL 8, MariaDB 11 and PostgreSQL 16.

[Unreleased]: https://github.com/divoto/cairn/commits/main

[1.4.0]: https://github.com/divoto/cairn/releases/tag/v1.4.0

[1.3.0]: https://github.com/divoto/cairn/releases/tag/v1.3.0

[1.2.2]: https://github.com/divoto/cairn/releases/tag/v1.2.2

[1.2.1]: https://github.com/divoto/cairn/releases/tag/v1.2.1

[1.2.0]: https://github.com/divoto/cairn/releases/tag/v1.2.0

[1.1.0]: https://github.com/divoto/cairn/releases/tag/v1.1.0

[1.0.0]: https://github.com/divoto/cairn/releases/tag/v1.0.0

[0.4.0]: https://github.com/divoto/cairn/releases/tag/v0.4.0

[0.3.0]: https://github.com/divoto/cairn/releases/tag/v0.3.0

[0.2.0]: https://github.com/divoto/cairn/releases/tag/v0.2.0

[0.1.2]: https://github.com/divoto/cairn/releases/tag/v0.1.2

[0.1.1]: https://github.com/divoto/cairn/releases/tag/v0.1.1

[0.1.0]: https://github.com/divoto/cairn/releases/tag/v0.1.0
