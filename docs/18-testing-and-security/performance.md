# Page performance measurement (Phase 15)

Measured after the owner reported that pages load slowly on the development machine. This records what was measured,
how, and what it shows. **Nothing was changed** because of it: no code, configuration or database setting. The
candidate improvements at the end are proposals awaiting a decision.

## What was measured

| Measurement | When | Where |
|---|---|---|
| Every page without a URL parameter: queries, database time, server time, page-data size, repeated queries | 2026-12-27 evening, while the Phase 15 full suite ran (4 workers on the same MySQL) ("busy"); again 2026-12-28 11:29–11:32 with nothing else running ("quiet") | Test database `sms_saas_p12b_testing` |
| Framework start-up per request: 20 requests to the health route `/up` (no session, no database) | 2026-12-28, quiet | The running development server (`php artisan serve`), read only |
| MySQL round trip and session-shaped writes (50 each, two runs) | 2026-12-28, quiet | Test database `sms_saas_p12b_testing`; the probe deleted its own rows |

The development database was not used: no request that starts a session or writes a row was sent to the development
server.

### Method of the page measurement

- Requests went through the application's HTTP kernel in one PHP process, as Inertia page visits (the request a
  browser makes when you click a link), signed in as the proprietor of the fixture school (school pages) and as a
  Super Admin (platform pages).
- Each page was requested once to warm up, then twice; the faster of the two is recorded.
- Queries were counted with Laravel's query listener. Sessions were kept in memory, so the time for saving the
  session and for starting the framework is **not** included; both are measured separately below.
- Data: the finance test fixture (two schools, a few pupils, invoices, one payment, one stock item). Query counts do
  not depend on the number of rows (`QueryScalingTest` checks the main lists with 3 and 12 rows), but query times with
  large tables were not measured.
- Pages skipped: exports, downloads, PDFs, print views, templates and pages that need a record id.

## Environment

| Item | Value |
|---|---|
| Disk | Seagate ST500VT001, 500 GB laptop hard disk (not an SSD) |
| Processor, memory | 4 logical processors, 7.9 GB |
| PHP | 8.5.10 (thread safe), OPcache on for the web server, no Xdebug |
| Web server | `php artisan serve`: one PHP process, one request at a time |
| Database | MariaDB 10.4.32 (XAMPP): buffer pool 16 MB, redo log 5 MB, log written to disk at every commit |
| Laravel settings | `APP_DEBUG=true`, `LOG_LEVEL=debug`; sessions, cache and queue in the database |
| Frontend | Vite development server (each page's JavaScript is compiled on its first visit) |

## Results: pages

| | School pages, busy | School pages, quiet | Platform pages, busy | Platform pages, quiet |
|---|---|---|---|---|
| Pages measured (200 OK) | 96 (90) | 96 (90) | 32 (31) | 32 (31) |
| Queries per page: median (range) | 11 (8–35) | 11 (8–35) | 5 (2–24) | 5 (2–24) |
| Pages with 15 queries or fewer | 73 | 73 | 30 | 30 |
| Database time: median / 90th percentile / max | 24.5 / 628.6 / 34,591 ms | 8.1 / 30.8 / 186 ms | 13.6 / 43.1 / 146 ms | 3.8 / 13.6 / 68 ms |
| Server time: median / 90th percentile / max | 87.4 / 704.3 / 34,688 ms | 76.3 / 112.3 / 551 ms | 69.7 / 204.7 / 424 ms | 55.1 / 79.3 / 121 ms |
| Pages under 100 ms | 53 | 77 | 25 | 30 |
| Pages under 250 ms | 73 | 88 | 29 | 31 |
| Page data: median / max | 3.9 / 19.6 KB | 3.9 / 19.6 KB | 2.8 / 10.8 KB | 2.8 / 10.8 KB |

The non-200 pages are 4 redirects and 3 portal pages that answer 404 to a user without a portal role; that is the
expected behaviour.

All 121 pages that answered 200 made exactly the same number of queries in both runs. Only the time changed.

### The slow pages of the busy run, measured again

| Page | Busy | Quiet | Queries |
|---|---|---|---|
| School dashboard | 34,688 ms | 112 ms | 35 |
| Finance dashboard | 21,693 ms | 165 ms | 34 |
| Students | 12,328 ms | 100 ms | 21 |
| Subscription | 10,779 ms | 295 ms | 32 |
| Fee structures | 10,203 ms | 84 ms | 16 |
| Access (roles and members) | 5,056 ms | 551 ms | 29 |

In the busy run, single indexed lookups on almost empty tables took seconds (the unread-notification count 9.7 s, a
membership lookup 3.4 s). The cost was waiting for the database, not the queries themselves.

### Slowest pages when quiet

| Page | Server time | Database time | PHP time | Queries | Why |
|---|---|---|---|---|---|
| Access (roles and members) | 551 ms | 37 ms | 514 ms | 29 | Probably the permission checks: for every role, whether the user may assign it (one check per permission of the role), plus every school permission for the grant list; and one member-count query per role. Not profiled per function. |
| Subscription | 295 ms | 186 ms | 109 ms | 32 | Primary-key lookups that normally take under 1 ms took 18–34 ms: disk stalls (see the commit timing below), not costly queries |
| Reports directory | 223 ms | 4 ms | 219 ms | 8 | Probably the permission checks for each report in the catalogue. Not profiled per function. |
| Finance dashboard | 165 ms | 37 ms | 127 ms | 34 | Figures computed on every visit |
| Staff: new | 137 ms | 39 ms | 98 ms | 10 | |
| Classes | 133 ms | 64 ms | 69 ms | 11 | |

Across all pages, time spent in PHP (server time minus database time) had a median of 61 ms.

### Queries on every page and repeated queries

Before a page's own work, every school page runs about 8 queries for the shared page data: the school and its
branding, the membership check, the notification bell (unread count and recent items), unread announcements, the
user's permissions, and the portal check.

The portal check looks up the user's guardian record more than once per page: twice on 83 pages, three times on 1, and
four times on the two account pages. Each lookup is fast (under 1 ms when quiet), so this is waste rather than a
cause of slowness.

## Results: framework start-up per request

20 requests in a row to `/up` on the development server:

| Request | Time |
|---|---|
| 1st (after the machine had been idle) | 6,890 ms |
| 2nd, 3rd | 300 ms, 199 ms |
| 4th–20th | median 55 ms (49–525 ms) |

`/up` touches no database, so the first request's 6.9 s was PHP, OPcache and the project files being read back from
the hard disk after the machine was idle. At the same time Windows had reduced MySQL's memory in use to 12 MB (90 MB
earlier), so the first database work after an idle period also reads from the disk. A warm request costs about 50 ms
before the page's own work starts. A browser request adds this to the server times above, and the session save below.

## Results: database round trip and session-shaped writes

| Operation (50 each) | Run 1: median / 90th percentile / max | Run 2: median / 90th percentile / max |
|---|---|---|
| `SELECT 1` | 0.07 / 0.15 / 0.21 ms | 0.09 / 0.10 / 0.16 ms |
| One session-shaped write, own commit (what the database session driver does on every request) | 0.30 / 111 / 862 ms | 0.18 / 17.8 / 204 ms |
| The same 50 writes in one commit | 13.8 ms in all | 6.8 ms in all |

Most commits are fast, but the slowest tenth took 18 ms or more in one run and 111 ms or more in the other, and the
worst took 0.2 s and 0.9 s. Reads were never slow. Commit
stalls of this kind fit a 16 MB buffer pool and a 5 MB redo log on a laptop hard disk. Every request here saves
its session with such a commit.

## Frontend (from the production build; not timed)

311 JavaScript chunks, 2,594 KB in all. Pages load lazily, one chunk per page. The shared application chunk is 681 KB.
The chart library chunk is 382 KB and is loaded by the 37 dashboard and report pages. In development, Vite serves the
code uncompiled and compiles each page on its first visit, so the first visit to a page costs more than later ones.
Browser load and render times were not measured (no browser tooling).

## Conclusions

- **The application's own cost is modest.** On a quiet machine, 77 of 90 school pages and 30 of 31 platform pages take
  under 100 ms on the server, with about 11 and 5 queries and small page data. Lists are paginated, and their query
  counts do not grow with the number of rows.
- **The slowness felt on this machine comes mainly from the environment.** In order of effect seen:
  1. test suites running against the same MySQL (pages 10–35 s instead of 0.1–0.3 s);
  2. the first request after an idle period (6.9 s), because the disk is a hard disk;
  3. commit stalls of 0.1–0.9 s from the minimal MySQL settings, hit by every request's session save;
  4. a web server that handles one request at a time, so a slow request holds up the next;
  5. first visits to a page compiling its JavaScript in the Vite development server.
- **Application-side items worth improving:**
  - the access page (about 0.5 s of PHP);
  - the reports directory (about 0.2 s of PHP);
  - dashboards recomputing about 35 queries on every visit;
  - the repeated guardian lookup;
  - the shared bell and announcement counts computed on every navigation.

## Not measured

- Load and throughput: many users at once; the race checks in [concurrency.md](concurrency.md) test correctness, not
  speed.
- Production-like servers: PHP-FPM with workers, Redis, an SSD database with production settings.
- Large data volumes (query times on big tables).
- Browser rendering and asset loading.

## Applied on 2026-12-28: pages show first and load their slower parts afterwards

Done at the user's request after this measurement. No environment setting was changed.

### 1. Deferred data on the three heaviest pages

These pages now appear with their light data. The rest follows in one second request, which the browser makes once
the page is shown (Inertia deferred props); grey placeholders mark where it will appear meanwhile. The second request
passes the same route, middleware and permission checks as the page.

| Page | Before: queries in one response | Now: first response | Now: second request | Moved to the second request |
|---|---|---|---|---|
| School dashboard | 35 | 11 | 26 | Today's attendance, coming dates, the summary (people, classes, staff attendance, fees, activity), announcements |
| Finance dashboard | 34 | 11 | 25 | All figures; the period filter shows at once |
| Subscription | 32 | 18 | 19 | Student capacity, SMS credits, periods, add-ons, history |

Measured with the same fixture and method as above, sessions in memory, so each request also has its session read and
save. In total the server does slightly more work (the second request repeats the middleware and the session), but the
page switches sooner. On the subscription page the overview, plan changes, payment requests and plans stay in the first
response, because they decide which actions the page offers. The platform's subscription page is unchanged.

### 2. Page JavaScript loaded before it is needed

Each page is its own JavaScript file. Starting 1.5 s after a page is shown, the files of the pages in the member's menu
are loaded one at a time while the browser is idle. A page's file is also loaded when its menu link is pointed at,
focused or pressed. Only static files are fetched: no page data and no server work. Nothing is preloaded while idle
when the connection asks to save data (Save-Data, or a 2G connection). In development, this also makes Vite compile
those pages before their first visit.

### 3. Selective data prefetch from the menu

- Menu links start loading the next page's data when the mouse button goes down (or Enter, from the keyboard) rather
  than after the click. The answer is kept for 5 seconds.
- Five main links also start after a short hover (75 ms), and keep the answer for 10 seconds: the platform dashboard
  and schools list, the school dashboard and students list, and the portal home.
- The prefetch cache is emptied when a form is sent and again when its answer arrives. No prefetch starts while a form
  is being sent. The cache is also emptied when the signed-in member or the school changes.
- 14 GET routes that record something when opened refuse prefetches with status 409 (`RefusePrefetch` middleware,
  alias `no.prefetch`): announcement views (they mark the announcement read), onboarding steps (they record progress),
  the platform's school page (it audits the view of private details), the three payment return pages (they check the
  payment) and the seven exports (they are audited). If such a link is then used, the page opens with a normal
  request, so the action happens only on a real visit.

### Size of the JavaScript

Built the same way before and after: the shared application chunk grew by about 5 KB (697,145 to 702,250 bytes) and
all JavaScript by about 8 KB; there is one more chunk (the placeholders). The 681 KB given above is the same chunk in
KiB.

### Not measured

No browser test was run, so load and render times in the browser were not measured. On the development server, which
handles one request at a time, a hover prefetch can queue ahead of a click. That is why most links prefetch only when
pressed.

## Candidate improvements (not applied; awaiting a decision)

| Area | Change | Expected effect |
|---|---|---|
| Development machine | MySQL buffer pool about 1 GB, larger redo log; for development only, write the log to disk about once a second instead of at every commit | Removes most commit stalls |
| Development machine | Sessions and cache in files instead of MySQL (`.env`, local only) | No database commit per request |
| Development machine | Built assets instead of the Vite development server when not editing JavaScript; project and database on an SSD | Faster first visits; no multi-second idle stalls |
| Working practice | Do not browse the development site while a test suite runs | Removes the 10–35 s pages |
| Application | Load the bell and announcement counts after the page appears; look the guardian record up once per request | Fewer queries on every page. Not applied: deferring the counts would add a second request to every page |
| Application | Dashboard figures loaded after the page appears or cached briefly per school; fewer permission checks on the access page and reports directory | Faster heavy pages. Loading after the page appears is applied to three pages (see above); caching and the access page and reports directory are not |
| Production | PHP-FPM with config and route caching, Redis for sessions, cache and queue, S3-compatible file storage, MySQL on SSD; a load test on staging before launch | Required for more than one server and for real traffic |
