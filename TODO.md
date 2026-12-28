# TODO — code review findings

A full review of the repository (`app/`, `src/`, `config/`, `database/`, `resources/`, `tests/`,
Docker, Helm chart, GitHub workflows and dependencies), done on 2026-12-15.

| Tag    | Meaning                                                                    |
| ------ | -------------------------------------------------------------------------- |
| **P0** | Security hole, data loss or users locked out. Fix immediately.             |
| **P1** | Broken feature, a crash on normal input, or a serious bug.                 |
| **P2** | Important improvement: hardening, performance, maintainability.           |
| **P3** | Cleanup, modernisation, nice to have.                                      |

✅ marks findings that were reproduced rather than only read. They were tested with small scripts run against a scratch copy of the app (installed from
`composer.lock`), `artisan route:list`, PHPStan, Rector, `composer audit` and `npm audit`. The other findings come
from reading the code. Line numbers refer to the revision that was reviewed.

## Contents

1. [Fix first](#1-fix-first)
2. [Security](#2-security)
3. [Data integrity and data loss](#3-data-integrity-and-data-loss)
4. [Broken features (runtime errors)](#4-broken-features-runtime-errors)
5. [API](#5-api)
6. [Logic bugs and inconsistencies](#6-logic-bugs-and-inconsistencies)
7. [Database schema and migrations](#7-database-schema-and-migrations)
8. [Performance and scalability](#8-performance-and-scalability)
9. [Dependencies and framework modernisation](#9-dependencies-and-framework-modernisation)
10. [Configuration and environment](#10-configuration-and-environment)
11. [Dead code and leftovers](#11-dead-code-and-leftovers)
12. [Frontend](#12-frontend)
13. [Tests](#13-tests)
14. [CI/CD, Docker and Helm](#14-cicd-docker-and-helm)
15. [Static analysis and tooling](#15-static-analysis-and-tooling)
16. [Code quality, consistency and i18n](#16-code-quality-consistency-and-i18n)

---

## 1. Fix first

The most urgent items. Details are in the linked sections.

1. **P0 ✅ Existing users get locked out after their first login**, because passwords are hashed twice on rehash ([2.1](#21-authentication-and-sessions)).
2. **P0 ✅ Stored XSS through the spoiler markdown syntax** ([2.2](#22-xss-and-html-injection)).
3. **P0 Stored XSS through group names**, which are printed raw in the settings pages and flash messages ([2.2](#22-xss-and-html-injection)).
4. **P0 ✅ Arbitrary file read (`/../.env`) through the catch-all static-file route** ([2.4](#24-ssrf-file-handling-and-dos)).
5. **P0 Insecure direct object reference (IDOR) on folders**: any user can edit or delete anyone's folders ([2.3](#23-access-control)).
6. **P0 ✅ Deleting a reply deletes replies of an unrelated comment or entry, or recurses forever** ([3](#3-data-integrity-and-data-loss)).
7. **P0 HTTP Basic authentication is accepted on every request with no throttling**, which allows brute force and skips the activation and ban checks ([2.1](#21-authentication-and-sessions)).
8. **P0 Hard-coded fallback `APP_KEY` and Hashids salt** ([2.5](#25-secrets)).
9. **P0 Server-side request forgery (SSRF) in thumbnail downloads and URL fetching** ([2.4](#24-ssrf-file-handling-and-dos)).
10. **P0 ✅ 142 security advisories in `composer.lock`** (Laravel, CommonMark, Twig, Guzzle, Passport…) **and 52 in `package-lock.json`** ([9](#9-dependencies-and-framework-modernisation)).
11. **P1 ✅ Any post with a heading (`# x`, or `text` followed by `---`) crashes the markdown renderer** ([4](#4-broken-features-runtime-errors)).
12. **P1 Banned and removed users can still log in**: the columns the check reads do not exist ([2.1](#21-authentication-and-sessions)).
13. **P1 ✅ The hourly `lara:updatestats` job wipes and corrupts ranking statistics** ([3](#3-data-integrity-and-data-loss)).
14. **P1 Private groups can be read by anyone** ([2.3](#23-access-control)).
15. **P1 The production deploy workflow never pushes the manifest change**, so production is never updated ([14](#14-cicd-docker-and-helm)).

---

## 2. Security

### 2.1 Authentication and sessions

- [ ] **P0 ✅ Legacy password hashes are hashed again on login, which locks users out.**
  `app/Models/User.php:95-98` always runs `bcrypt($value)` in `setPasswordAttribute()`. Laravel 12 enables
  `hashing.rehash_on_login` by default (the app has no `config/hashing.php`) and uses bcrypt cost 12. Every stored
  `$2y$10$…` hash (all legacy accounts, see `tests/_data/dump.sql`) therefore gets rehashed through
  `EloquentUserProvider::rehashPasswordIfRequired()` → `forceFill(['password' => Hash::make(...)])`, which
  goes through the mutator again and stores a hash of a hash. Reproduced: first login `true`, second login `false`.
  *Fix:* drop the mutator and use the `'password' => 'hashed'` cast, which skips values that are already hashed.
  As a stop-gap, set `BCRYPT_ROUNDS=10` or `HASHING_REHASH_ON_LOGIN=false` in production. Accounts already affected
  need a forced password reset.
- [ ] **P0 Unthrottled HTTP Basic authentication runs on every request.** `app/Providers/EventsServiceProvider.php:22-26`
  calls `Auth::onceBasic('name')` for any web or API request that has an `Authorization: Basic` header. The result is
  ignored, nothing is rate-limited, and `is_activated` and ban checks are skipped. It works as a credential-stuffing
  oracle. *Fix:* remove it and give the API real token auth (Sanctum) with throttling.
- [ ] **P1 No rate limiting on login, registration, password reminder or activation** (`app/Http/routes.php:10-37`).
  The `throttle` alias is not registered in `app/Http/Kernel.php:51` (`$routeMiddleware`), so the `api` group's
  `throttle:60,1` and Passport's `/oauth/token` and `/oauth/device/code` routes would fail with "Target class
  [throttle] does not exist". `app/Http/Middleware/RateLimit.php` is never registered, and its `is('ajax/vote/')`
  pattern is wrong anyway. *Fix:* use `RateLimiter::for()` and `throttle:` middleware, and configure `throttle` on
  the password broker in `config/auth.php`.
- [ ] **P1 Banned and removed accounts can log in.** `app/Http/Controllers/AuthController.php:32` and
  `app/Api/Controllers/AuthController.php:17` read `removed_at` and `blocked_at`, but neither column exists in
  `users` (migration `2015_03_15_000000`). `users.type = 'banned'` is never checked anywhere. Remember-me sessions are
  not covered either. *Fix:* add the columns or use a `type` enum, and enforce the check in middleware.
- [ ] **P1 The activation link is a permanent magic-login link.** `Auth/RegistrationController::activateAccount`
  (`:54-70`) never clears `activation_token`, logs the user in, and doesn't check for banned or deleted accounts. It
  also blocks the whole IP for a week with `abort(500)` after one activation. *Fix:* use signed, expiring URLs
  (`URL::temporarySignedRoute`) or `MustVerifyEmail`, and clear the token.
- [ ] **P2** Logout (`AuthController::logout`, `:44`) doesn't invalidate the session or regenerate the CSRF token.
- [ ] **P2** `remindPassword` reveals whether an e-mail address is registered (the `INVALID_USER` message), and its
  GET route has side effects (`routes.php:36-37`, `UserController.php:90-106`).
- [ ] **P2** The password policy is only `min:6`, and the reset form has none. The custom `strong_password` rule
  (`ValidatorServiceProvider.php:121`) is unused. *Fix:* use `Password::defaults()` (length plus `uncompromised()`).
- [ ] **P2** The `user_password` rule (`ValidatorServiceProvider.php:143`) dereferences `Auth::user()` and crashes for
  guests. Use the built-in `current_password` rule.
- [ ] **P2** Sessions: `SESSION_SECURE_COOKIE` defaults to `null` (`config/session.php:164`), the driver defaults to
  `file` (`:19`, which breaks with more than one replica) and `encrypt` is `false`. Default to secure cookies in
  production and use Redis or the database for sessions.
- [ ] **P2** `ChangePassword` takes the new password as a CLI argument, so it ends up in shell history and `ps`.
  `CreateUser` sets the password to the username (`app/Console/Commands/CreateUser.php:25`). Prompt with `secret()`.
- [ ] **P3** Passport is installed but unused. Its `/oauth/*` routes are still registered publicly, and `User` uses
  `HasApiTokens` without implementing `OAuthenticatable`. Remove `laravel/passport`, `config/passport.php`, the
  `api` passport guard and `resources/views/oauth/*`, or call `Passport::ignoreRoutes()`.

### 2.2 XSS and HTML injection

- [ ] **P0 ✅ Stored XSS through spoilers.** `app/Markdown/Inline/Renderer/SpoilerRenderer.php:20` passes
  `$spoiler->getLiteral()` raw into `HtmlElement`, which does not escape its contents. `! <img src=x onerror=alert(1)>`
  renders a live `<img onerror>`. The rendered HTML is stored in the `text` columns and printed with `{!! !!}` in
  contents, comments, entries, replies, conversations and group sidebars (`Group::setSidebarAttribute`).
  *Fix:* escape with `Xml::escape()` or render child nodes. Then re-render all stored HTML from the `*_source`
  columns with a one-off command.
- [ ] **P1 ✅ Spoilers start mid-sentence.** The condition in `SpoilerParser.php:21`
  (`peek(-1) !== null && peek(1) !== ' '`) is inverted, so `Hello! world` becomes a spoiler. Only start a spoiler at
  the start of a line, or after whitespace when followed by a space.
- [ ] **P0 Stored XSS through group names.** `groupname` and `name` are only length-validated
  (`GroupController.php:107,208`). They are printed raw in
  `resources/views/user/settings/{subscribed_groups,blocked_groups,moderated_groups,bans}.blade.php:17`
  (`{!! $group->name !!}`), and in the flash message from `GroupController.php:226`, which
  `resources/views/global/parts/alerts.blade.php:3-24` prints with `{!! Session::get(...) !!}`. Escape them and
  restrict the character set.
- [ ] **P1 Audit all ~120 `{!! !!}` in `resources/views`.** Several print user data raw: user names in
  `user/profile.blade.php:117,121,150`, `user/widgets/*.blade.php` (`alt="{!! ...->user->name !!}"`),
  `user/settings/blocked_users.blade.php:17-19`, `folders/sidebar/group_list.blade.php:20` and
  `emails/auth/email_change.blade.php:10`, plus labels and names in `global/form/*.blade.php`. Keep `{!! !!}` only for
  pre-rendered markdown HTML. `User::getColoredName()` (`User.php:38`) also builds HTML without escaping.
- [ ] **P1 `app/Helpers/OEmbed.php` builds HTML by concatenating untrusted URLs** (`:152-165`,
  `'<img src="' . $href . '">'`; `embedVideo` also closes with `</audio>`). It returns the third-party `html`
  verbatim (`:120-121`), and `resources/assets/js/lara.js:161,384` inserts it into the page. Escape attributes, and
  sandbox provider HTML (`<iframe sandbox>`) or allowlist providers.
- [ ] **P1 Group custom CSS is stored and served verbatim from the same origin** (`GroupController::saveStyle` `:172`,
  `Group::setStyle` `:125`). That allows CSS injection: attribute-selector exfiltration of CSRF tokens and page data,
  `@import` of remote CSS, and phishing overlays. Sanitise with an allowlist of properties, block `@import` and
  external `url()`, and add a CSP.
- [ ] **P2 Frontend builds HTML with string concatenation**: `resources/assets/js/modules/notifications.js:69-75`
  (push payload), `modules/contents.js:57-58` (lodash `<%= %>` does not escape), `lara.js:80,345`. Use `textContent`,
  `<%- %>` or DOM APIs.
- [ ] **P2 No security headers.** Add a Content-Security-Policy, `frame-ancestors`/`X-Frame-Options`,
  `Referrer-Policy`, `X-Content-Type-Options` and HSTS, in middleware or in Caddy.
- [ ] **P3** Markdown images (`![](http://…)`) are hot-linked, which leaks readers' IPs and allows tracking pixels.
  Proxy them (Glide or camo) or restrict them to uploads.

### 2.3 Access control

- [ ] **P0 IDOR on folders.** `FolderController::editFolder`, `removeFolder`, `addToFolder` and `removeFromFolder`
  (`app/Http/Controllers/FolderController.php:35-110`) load `Folder::findOrFail($request->get('folder'))` by
  sequential numeric ID with no ownership check. Any logged-in user can rename, publish, delete or modify anyone's
  folders. *Fix:* add a `FolderPolicy` with `$this->authorize()` and query through `user()->folders()`.
- [ ] **P1 Private groups are readable by anyone.** The guest checks use `$group->isPrivate`
  (`ContentController.php:45`, `CommentController.php:30`, `EntryController.php:30`), which only exists on fake
  folders. Real `Group` models return `null`, so the check never fires. `Group::checkAccess()` (`Group.php:93`) is
  only called on write paths. As a result, `/c/{content}`, `/c/{content}/frame`, the embed endpoint (`routes.php:118`),
  entry and comment pages, search, RSS, `/ajax/group/{group}/sidebar`, user profiles and the API all leak
  private-group content. *Fix:* add `GroupPolicy::view` and a global scope that hides private groups from
  non-members.
- [ ] **P1 Routes missing `auth`**: `GET|POST /account/remove` (`routes.php:42-43`),
  `GET /account/change_email/{token}` (`:52`) and `GET /ajax/groups/subscribed` (`:186`). For guests these crash,
  because `user()` returns `(object)[]` and `user_password` reads `Auth::user()->password`.
- [ ] **P1 Moderation hierarchy is not enforced.** `BanController::addBan` (`:27-52`) lets a moderator ban other
  moderators, admins, the group creator or themselves. With `everywhere=1` the loop overwrites `$group`, so the
  redirect goes to the wrong group. `ModeratorController::removeModerator` (`:80`) lets any admin remove other
  admins. Encode the hierarchy in a policy.
- [ ] **P2 Policy issues.** Policies use `$model->user->id` (lazy-loaded and null-unsafe) instead of `$model->user_id`.
  `ContentPolicy` lets authors `forceDelete` at any time, and its `before()` duplicates `Gate::before` in
  `AuthServiceProvider`. There are no policies for Folder, Conversation, Group, GroupBan or GroupModerator. Messages
  mix Polish and English.
- [ ] **P2 Public enumeration endpoints**: `GET /users.json` (`UserController::showJSONList`, `:26`, returns
  `User::all()`), `POST /ajax/vote/get_voters` (public, unlimited, N+1) and `GET /groups.json`. Paginate, cache and
  rate-limit them.
- [ ] **P2 Debugbar ships in the production image.** The `Dockerfile` runs `composer install` without `--no-dev`, and
  the package is auto-discovered (no `dont-discover`). If `APP_DEBUG` is ever on, `/_debugbar/open` exposes
  requests, queries and session data.

### 2.4 SSRF, file handling and DoS

- [ ] **P0 ✅ Arbitrary file read through the fallback route.** `Route::fallback('StaticFileController@getStaticFile')`
  (`routes.php:266`) does `public_path($request->path())` plus `is_readable()` (`StaticFileController.php:19-23`)
  with no `realpath()` containment. A raw request line `GET /../.env` or `GET /static/../../.env` returns `.env`
  (reproduced through the HTTP kernel). Whether it is exploitable in production depends on whether the front proxy
  normalises `..`. Directories also pass `is_readable()` and cause a 500. *Fix:* check that `realpath()` stays under
  `public_path()`, or remove the route and let Caddy serve `public/`.
- [ ] **P0 SSRF in thumbnail downloads.** `HasThumbnail::setThumbnail()` (`app/Models/Traits/HasThumbnail.php:48-63`)
  calls `file_get_contents($url)` on user-supplied URLs: content links and the `save_thumbnail` POST. Any scheme or
  host is accepted (`file://`, `http://169.254.169.254/`, internal services), with no timeout or size limit, and
  `//host` is rewritten to `http:`. *Fix:* fetch with Guzzle, allow only `http`/`https`, block private and
  link-local IP ranges after DNS resolution, set timeouts and a maximum size, and verify the image type. Apply the
  same rules to `UtilsController::getURLTitle` and the OEmbed fetches.
- [ ] **P1 The image resize endpoint can fill the cache.** `/i/{width}x{height}/{folder}/{filename}.{format}`
  (`ImageController::resizeImage`, `:32`) accepts any size up to 1000×1000, which is about a million variants per
  image, cached forever in `/tmp/strimoid/glide/`. Use presets or Glide URL signatures. Flysystem's
  `PathTraversalDetected` is not caught (500), and the source `storage_path('uploads')` ignores `UPLOADS_PATH`.
- [ ] **P1 Markdown can be used for DoS.** Mention parsing runs one DB query per mention (`UserMentionParser.php:37`,
  `GroupMentionParser.php:39`, `app/utils.php:30-60` `parse_usernames()`), and league/commonmark 2.8.0 has several
  quadratic-time advisories. One post with thousands of `@x` or crafted delimiters can tie up a worker. Batch the
  lookups (`whereIn`), cap input length, upgrade CommonMark, and set `max_nesting_level` and
  `max_delimiters_per_line`.
- [ ] **P2 Vote flood protection relies on `apcu_add`** (`VoteController.php:45`). That is per node, disabled in the
  CLI, and doesn't stop concurrent double votes, since `votes` has no unique index. Use cache locks and a DB unique
  constraint.

### 2.5 Secrets

- [ ] **P0 Public fallback `APP_KEY`.** `config/app.php:111` falls back to the public value
  `'iovahh7OoG6Phahrei7jouVufaemooF9'`. Any deployment missing `APP_KEY` encrypts cookies and sessions with a known
  key. Remove the default so the app fails fast. The `.env.sample` value is not a valid key either; document
  `php artisan key:generate`.
- [ ] **P1** The Hashids salt defaults to `'your-salt-string'` (`config/hashids.php:32`). Require it from the
  environment.
- [ ] **P2** `app.env` defaults to `local` (`config/app.php:16`), and then `AppServiceProvider` registers IdeHelper and
  Debugbar. Default to `production`.
- [ ] **P2** `TrustProxies` hard-codes `10.0.0.0/8` (`app/Http/Middleware/TrustProxies.php:9`). Make it configurable.
- [ ] **P2** The Helm chart defaults to DB password `strimoid` and Redis without auth (`chart/values.yaml`).

---

## 3. Data integrity and data loss

- [ ] **P0 ✅ Deleting a reply deletes replies of an unrelated comment or entry.** `CommentReply extends Comment` and
  `EntryReply extends Entry`, so they inherit `delete()` (`Comment.php:54-62`, `Entry.php:35-43`). That method
  iterates `$this->replies` (`hasMany(..., 'parent_id')`), keyed by the reply's own ID. Reproduced: deleting reply #1
  of comment #3 also deleted reply #5 of comment #1. When the IDs form a cycle it recurses until the request times
  out. *Fix:* override `delete()` in the reply models (or cascade only from the parent classes, in `deleting`
  events), and add FK `ON DELETE CASCADE`.
- [ ] **P1 `Content::__construct()` registers a new `static::deleted` listener on every instantiation**
  (`Content.php:37-49`). ✅ Listeners pile up: loading 2 rows registered 5. Each one runs
  `Notification::where('content_id', …)->delete()`, but `notifications` has no `content_id` column. On PostgreSQL
  every content deletion therefore throws after the row is already (soft-)deleted. The
  `foreach ($this->comments() …)` loop iterates a relation object and does nothing. *Fix:* move this to `booted()`,
  delete by `element_type`/`element_id`, and wrap it in a transaction.
- [ ] **P1 ✅ `lara:updatestats` (hourly, `Console/Kernel.php:26`) corrupts the ranking data.** Carbon 3's
  `diffInDays()` is signed: `$weekAgo->diffInDays($firstDay)` is about −5089 (`UpdateStats.php:35-36`), so
  `DELETE … WHERE day >= -5089` wipes all history and only the last week is re-aggregated. The `day` values at `:45`
  are negative too. Other bugs: `uv` is incremented by `dv` (`:60`), `decrement('points', <negative>)` (`:66`), and
  `!$x % 100` has a precedence bug (`:87`). The `daily_actions` table has no migration, and the schedule has no
  `withoutOverlapping()`. Fix and add tests.
- [ ] **P1 Counters are maintained ad hoc** (`uv`/`dv`/`score`, `comments_count`, `replies_count`,
  `subscribers_count`), with no constraints and no transactions, so they drift. Every `increment()` fires `updated`,
  so every vote also runs the "edit" notification handlers and re-parses mentions.
- [ ] **P1 `ContentController::removeContent` uses `forceDelete()`.** `comments.content_id` has no cascade, so this
  fails (or leaves orphans) when the content has comments. Prefer soft delete with a background purge.
- [ ] **P2 Account deletion keeps personal data** (see [4](#4-broken-features-runtime-errors) for the crash).
  Implement GDPR-compliant anonymisation of e-mail, IPs, avatar, sessions and notifications.
- [ ] **P2 No transactions around multi-step writes**: `createGroup` (group plus admin moderator), `addModerator`,
  `ConversationController::createConversation`, `addContent` (content, thumbnail, notifications) and votes (vote row
  plus counters).
- [ ] **P2 Duplicate rows are possible** because there are no unique indexes (votes, saves, subscriptions, blocks,
  follows, folder groups, moderators, bans, conversation users, settings; see [7](#7-database-schema-and-migrations)).

---

## 4. Broken features (runtime errors)

Each of these fails on normal use in the current code.

- [ ] **P1 ✅ Markdown headings crash the renderer.** `app/Markdown/CoreExtension.php:34` registers
  `HeadingStartParser` but no `Heading` renderer, so `# title` and setext headings (`text` followed by `---` or
  `===`) throw `NoMatchingRendererException` and posting returns 500. Register the renderer. Better: use
  CommonMark's own core extension with configuration instead of a copied core.
- [ ] **P1 ✅ Adding link content crashes.** `Content::setUrlAttribute()` calls `->getRegistrableDomain()`
  (`Content.php:106`), which doesn't exist in php-domain-parser 6 (use `registrableDomain()->toString()`). The `pdp`
  binding loads `resources/public-suffix-list.dat` (`AppServiceProvider.php:42-43`), but the file is
  `resources/public_suffix_list.dat`. Bind it as a singleton and refresh the PSL on a schedule.
- [ ] **P1 ✅ Avatars and thumbnails are broken with Intervention Image 3.** `HasAvatar.php:20` uses the v2 API
  (`Image::make()->fit()->encode()`). `HasThumbnail.php:7` imports `Intervention\Image\Facades\Image`, which no longer
  exists. `config/image.php:18` sets `driver => 'imagick'`, which image-laravel rejects (it expects a driver class),
  and `ImageController` reuses the same key for Glide (`'gd'|'imagick'`). Port to
  `ImageManager::read()->cover()->toJpeg()` and split the config keys.
- [ ] **P1 ✅ User folder pages crash.** `Folder.php:32,43,58` call `Comment::newQuery()` and friends statically, which
  throws `Error: Non-static method … cannot be called statically`. Use `::query()`.
- [ ] **P1 ✅ The `real_email` rule crashes on input without `@`.** It reads `$domain[1]` outside any guard
  (`ValidatorServiceProvider.php:111-112`), giving 500 on registration and e-mail change. Its blocklist contains public
  suffixes, so it rejects `john@example.co.uk` and `co.za` (`:55`). `unique_email` (`:16-30`) strips dots from the
  whole address, domain included. *Fix:* use `email:rfc,dns`, a maintained disposable-domain list, and normalise only
  Gmail local parts.
- [ ] **P1 Password reminder and reset crash.** `UserController.php:99,101,155` call `Translator::trans()`, which
  doesn't exist (Translator has `get()` and `choice()`, and the macro `__call` throws). That gives a 500 after the
  reset e-mail has already been sent. ✅ `redirector->back('/')` (`:152`) throws a `TypeError` after a successful
  reset. The `unset()` calls (`:84,141`) are MongoDB-only.
- [ ] **P1 E-mail change is broken.** `changeEmail` (`:56-76`) saves `new_email` and `email_change_token`, which are not
  columns in `users`. `confirmEmailChange` (`:77-88`) calls `user()->unset()` and has no `auth`.
- [ ] **P1 Account removal crashes.** `removeAccount` (`:169-183`) sets `removed_at`, which doesn't exist, and
  `type = 'deleted'`, which the enum (`user|banned|admin`) doesn't allow.
- [ ] **P1 Domain blocking is dead MongoDB code.** `blockDomain` (`:269`) uses `push('_blocked_domains', …)`, which is a
  no-op in Eloquent, and `unblockDomain` (`:285`) calls `pull()`, which doesn't exist. The `user_blocked_domains`
  table is read (`User::blockedDomains()`) but never written. The settings view uses an AngularJS `ng-init` over
  `_blocked_domains` (`resources/views/user/settings/blocked_domains.blade.php:1`).
- [ ] **P1 Group management is broken.**
  - `saveProfile`, `saveSettings` and `wizard` use columns that don't exist: `nsfw`, `tags`, `settings`, `labels`
    and `subscribers` (`GroupController.php:122-127,157-162,277`).
  - The create and settings views use the `Form::` facade, but LaravelCollective isn't installed, so they fail with
    `Class "Form" not found` (`resources/views/group/create.blade.php:34-48`,
    `group/settings.blade.php:53,61`).
  - The create form offers type `moderated`, which the enum doesn't allow.
  - `createGroup` validates `desc` but saves `description` without validation.
- [ ] **P1 Moderation is broken.** `ModeratorController::addModerator` calls `$this->sendNotifications()`, which
  doesn't exist in any controller. Both add and remove write to `moderator_actions`, which has no migration. Both
  fail with 500 after the change is already saved. `removeModerator` logs the `GroupModerator` as `target` instead of
  the user. `Group::banUser()` (`Group.php:152`) never sets `group_bans.expires_at`, which is `NOT NULL`, so every ban
  fails on PostgreSQL.
- [ ] **P1 `GroupController::unblockGroup` calls `blockedGroups()->detach()` with no argument** (`:263`), which unblocks
  **all** groups.
- [ ] **P1 `NotificationController` is broken.** `showJSONCount` casts a `Builder` to `int` (`:45`, missing
  `->count()`). `showJSONList` calls `getThumbnailPath()`, which doesn't exist (`:34`). `registerGCM`,
  `listNotifications` and `edit` use MongoDB's `_targets`.
- [ ] **P1 `SearchController::search` breaks on many inputs.** Its `match ($key)` has no `default` (`:74`), so any
  `foo:bar` query throws `UnhandledMatchError`. Filters reference columns
  that don't exist; the keyword-strip regex differs from the argument regex; the `PT` interval only handles h/m/s;
  OR precedence is wrong for groups; `LIKE` wildcards aren't escaped; and results include private-group content.
- [ ] **P1 `RankingController` returns 404 or wrong data.** On `/g/{group}/ranking` the bound `Group` arrives in a
  `string $group` parameter, is cast to JSON, and the page always 404s. Carbon 3's negative `diffInDays()` breaks the
  period filter, and the `daily_actions` table has no migration.
- [ ] **P1 `FolderController` create and copy are broken.** `createFolder` calls `Group::findOrFail($groupname)` with a
  string against an integer primary key (SQL error on PostgreSQL). `copyFolder` (`:52-82`) looks up `Folder::find`
  with a slug and re-inserts the same primary key. `displayFolder()` is empty.
- [ ] **P1 Redirects build URLs from raw IDs** although route binding expects Hashids: `route('content_comments',
  $content->getKey())` in `ContentController.php:154,223`, `Content/ThumbnailController.php:27,55`,
  `PollController.php:22,28,51,64`, `ConversationController.php:97` (`conversation`) and `ContentRelated.php:54`.
  These redirect to 404s. Pass the model instead.
- [ ] **P1 Polls are MongoDB code** (`PollController`: `_id`, `elemmatch`, `push('poll.votes')`). Remove or rewrite
  them.
- [ ] **P1 YouTube embeds throw** a `ReferenceError` (`lara.js:371-372`): they create `<video-yt>` and call
  `riot.mount()`, but riot is neither installed nor imported.
- [ ] **P1 `RelatedController::removeRelated` permission check always passes** (`:48-60`): a `?:` bug makes it return
  `true`. Use the policy.
- [ ] **P2** `ConversationController::showConversation` crashes when a conversation has no `lastMessage`, and
  `Conversation::target(): User` returns `null` for deleted users.
- [ ] **P2 Fake folders are broken.** `Upvoted`, `Downvoted` and `Notvoted` use `votes.*` columns without a join (SQL
  error). `Banned` discards its `redirect()` and crashes for guests. `Blocked` has an OR-precedence bug.
- [ ] **P2** The `NotificationsHandler::on*Edit` handlers receive `null` notifications (`TypeError`) when the original
  had no mentions.
- [ ] **P2 Broken or unregistered artisan commands.** `BlockUser` (nonexistent `blocked_at`), `DeleteUser` (`unset()`),
  `GenerateSitemap` (missing sitemap package, `modified_at`, `!$x % 100`), `GroupActivity` (`activity` column, no date
  filter), `UpdateThresholds` (`take(50)->count()`, `sort(Collection)` `TypeError`), `UpdateUserPoints` (missing
  `stats` connection), and `FacebookPost`/`TwitterPost` (Guzzle 5 API, `config('social.*')` missing). Register what
  is needed and delete the rest.
- [ ] **P2 `ImageController` builds the Glide server in its constructor** ✅. Anything that instantiates controllers,
  `artisan route:list` included, fails without the imagick extension. Build it lazily.

---

## 5. API

- [ ] **P1 ✅ API routes are registered without the `api` middleware group** (`RouteServiceProvider.php:85-90`).
  `route:list` shows only `Authenticate` on them. The consequences:
  - No `SubstituteBindings`, so typed model parameters receive empty models.
  - No throttling.
  - `auth` uses the session guard without a session, so only the Basic-auth hack works, and `POST /api/login`
    returns no token.
- [ ] **P1 Individual API endpoints are broken.**
  - `DELETE /api/contents/{content}` points to `removeContent`, which doesn't exist (`app/Api/routes.php:20`).
  - `POST /api/comment` has no `{comment}` parameter, although `storeReply` expects one (`:28`), and it saves the
    comment into its own replies.
  - `EntryController` uses `User` without importing it and calls `Folder::findUserFolderOrFail()`, which doesn't
    exist. It also checks `class_exists('Folders\\…')`, which is the wrong namespace.
  - `UserController::getInfo` loads every content, comment and entry just to count them, uses
    `current($user->created_at)`, and `getUserData` returns Relation objects.
  - `GroupController::show` sums a `comments` column and reads `subscribers`, neither of which exists.
  - `ContentController` reads `thumbnail_loading`.
- [ ] **P2 Rebuild or remove the API.** Rebuilding means Sanctum tokens, API Resources, Form Requests, versioning
  (`/api/v1`), pagination and an OpenAPI description. `app/Api` is also excluded from PHPStan (`phpstan.neon`).

---

## 6. Logic bugs and inconsistencies

- [ ] **P1** `last_login` and `last_ip` are never updated. The listener is on the legacy string event `'auth.login'`
  (`EventsServiceProvider.php:28`), which hasn't been fired since Laravel 5.2. Listen to
  `Illuminate\Auth\Events\Login`.
- [ ] **P1** Announcement groups aren't enforced. `$group->type === 'announcements'` (`ContentController.php:186`,
  `EntryController.php:108`, API) can never be true, because the enum is `public|private`.
- [ ] **P1** Cache invalidation is inconsistent. Tags are named `users.*` but flushed as `user.*`, and are keyed by the
  viewer's ID (`BaseModel::scopeUserCache`, `:86`). With `CACHE_DRIVER` unset the store is `array`, so nothing is
  cached at all (and the `file` store doesn't support tags).
- [ ] **P2 `User` model issues.** `isObservingUser()` always returns `false` (`User.php:238`). The custom
  `notifications()` (`:135`) collides with the `Notifiable` trait. `scopeName()` is case-sensitive, and on PostgreSQL
  the unique indexes on `name` and `email` are case-sensitive too, so `Admin` and `admin` can both register.
- [ ] **P2 `Group` model issues.** `$visible` lists `subscribers` (the column is `subscribers_count`). `scopeName()` is
  case-sensitive (`Group.php:190`). Blocked users are queried on every call.
- [ ] **P2 `ContentController` issues.**
  - The sort whitelist uses `comments_count` while the folders use `comments`.
  - Content lists use the `entries_per_page` setting instead of `contents_per_page`.
  - `nsfw` and `eng` are not validated.
  - RSS is served as `text/xml` instead of `application/rss+xml; charset=UTF-8`.
  - `showComments` assigns to `$content->comments` (`:130`); use `setRelation()`.
- [ ] **P2 Folder listings.** `CommentController` and `EntryController` pass a `User` model or an integer to
  `FolderRepository::getByName(string $ownerName…)` and skip `canBrowse()`. The `type` parameter means different
  things in different places, and `showEntry(Entry $entry)` is also bound to `/er/{entry_reply}`.
- [ ] **P2** `ThumbnailController` keeps its choices under one global session key `thumbnails`, not one per content,
  and hard-codes a bitpixels URL that contains an account code.
- [ ] **P2 Duplicates and self-actions.** `SaveController`, `blockUser`/`observeUser` and `blockGroup` allow
  duplicates, and users can block or observe themselves.
- [ ] **P2** `VoteController` declares `string` parameters, so missing input throws a `TypeError`, and votes race.
- [ ] **P2 `NotificationsHandler` issues.**
  - It creates and broadcasts a notification row for every comment, entry, reply and message, even when nobody was
    mentioned (`sendNotifications`, `:160-174`).
  - Its mention regex also matches e-mail addresses (`:194`).
  - `Notification::setTitle()` strips tags from already-escaped HTML, so `{{ $notification->title }}` shows
    double-escaped entities.
- [ ] **P2 Mention parsing.**
  - The `GroupMentionParser.php:24` guard `$nextChar !== '/'` is always true, so `xg/foo` matches mid-word.
  - Handles are ASCII only, and `UserMentionParser` only matches after a space.
  - In `parse_usernames()` the lookahead `(?=$|\s|:|.)` is meaningless (`.` matches anything), and the group
    character class `_-ż` is used without the `/u` flag.
  - `hashids_decode()` returns `false`, and `findOrFail(false)` then throws a 500.
- [ ] **P2** `ImageLinkProcessor` calls `pathinfo(null)`.
- [ ] **P2 Settings (`src/Settings`).** One query per key (`SettingsService.php:21`), warnings on undefined keys, and
  the string default `'false'` (`settings.php:13`) is truthy. Values are stored as `varchar(2048)`. Replace with a
  JSON column and casts.
- [ ] **P2 Middleware.**
  - `Authenticate` checks `$request->ajax()` instead of `expectsJson()` (`Authenticate.php:18`).
  - `Locale` runs a settings query on every request through the abandoned `jenssegers/agent`.
  - `MercureBroadcasterAuthorizationCookie` is unregistered, crashes for guests and uses mismatched topics.
  - The `VerifyCsrfToken::$except` patterns (`'api/'`) never match sub-paths.
- [ ] **P2 Exceptions.** `app/Exceptions/Handler.php:30` calls `Log::error($e)` and also `parent::report()`, so errors
  are logged twice. Whoops is configured for Sublime (`:53`), and there is commented-out OAuth code.
- [ ] **P3** `createGroup` uses a 30-minute limit although the comment says 15, and with Carbon 3 floats it shows
  fractional minutes. `saveProfile` validates age with `max:2020`.

---

## 7. Database schema and migrations

- [ ] **P1 Missing tables used by code**: `daily_actions` (ranking, `UpdateStats`) and `moderator_actions`. Also
  `jobs`/`job_batches` if the database queue is used, `cache` and `cache_locks` if the database cache is used, and
  Passport's `oauth_*` while Passport stays.
- [ ] **P1 Missing columns used by code**: `users.blocked_at`, `users.removed_at`, `users.new_email`,
  `users.email_change_token`, `groups.nsfw`, `groups.tags`, `groups.settings`, `groups.labels`,
  `notifications.content_id`, `notifications.type`, `contents.thumbnail_loading` and `contents/entries.modified_at`.
  Either add migrations or remove the code.
- [ ] **P1 No unique constraints** on `votes(user_id, element_type, element_id)`, `saves(...)`,
  `user_subscribed_groups(user_id, group_id)`, `user_blocked_groups`, `user_blocked_users(source_id, target_id)`,
  `user_followed_users`, `folder_groups`, `group_moderators(group_id, user_id)`, `group_bans(group_id, user_id)`,
  `conversation_users`, `notification_targets(notification_id, user_id)` or `user_settings(user_id, key)`, which has no
  primary key at all. `groups.urlname` is neither unique nor indexed, although every group page looks it up.
- [ ] **P1** `group_bans.expires_at` is `NOT NULL`, yet bans are permanent by default and the code never sets it.
  Make it nullable.
- [ ] **P2 Indexes for hot queries**: polymorphic `(element_type, element_id)` on `votes`, `saves`, `notifications`
  and `user_actions`; `contents(group_id, created_at)`, `contents(frontpage_at)`, `contents(score)`,
  `comments(content_id, created_at)`, `entries(group_id, created_at)`, `notification_targets(user_id, read)` (queried
  on every page by `MasterComposer`), `sessions(last_activity)` and `user_actions(user_id, created_at)`.
- [ ] **P2 Case-insensitive uniqueness** for `users.name`, `users.email`, `groups.urlname` and `groups.name`, using
  `citext` or unique indexes on `lower(...)`.
- [ ] **P2 Foreign keys and soft deletes.** FKs have no `ON DELETE` rules (contents, comments, entries and replies
  reference users, groups and contents), so deletions are blocked or leave orphans. Define a cascade or restrict
  policy and apply soft deletes consistently; only `users`, `groups` and `contents` have `deleted_at`.
- [ ] **P2 `users` column types.** `last_ip` is `NOT NULL` with no default. `password` is `varchar(60)`, too short for
  argon2id. The `type` enum doesn't match the code (`deleted`). Use PHP backed enums with casts.
- [ ] **P2 Outdated framework tables.** `failed_jobs` uses the pre-Laravel-8 schema (no `uuid`), and failed jobs go to
  the `mysql` connection (`config/queue.php:72`) although the app uses PostgreSQL. `sessions` has no indexes.
- [ ] **P3 No primary keys** on `votes`, `saves`, `user_actions` or the pivot tables, which complicates replication
  and Eloquent updates.
- [ ] **P3** `entry_replies.replies_count` is unused.
- [ ] **P3** Squash the 2015-era migrations (`php artisan schema:dump --prune`) once the schema is fixed.
- [ ] **P3 Seeders.** Move `database/seeds` to namespaced `database/seeders` and add model factories (there is no
  `database/factories`). `MockSeeder` creates `admin/admin` and `user/user` accounts, so make sure it can never run
  in production.
- [ ] **P3 `tests/_data/dump.sql` is unusable.** It is a broken MariaDB-to-PostgreSQL conversion that mixes
  `CREATE SEQUENCE`, `enum()`, `ENGINE=InnoDB` and `INSERT IGNORE … SELECT (…)`, and neither database accepts it.
  Replace it with factories.

---

## 8. Performance and scalability

- [ ] **P1 Synchronous external HTTP inside requests**: OEmbed (iframely) calls, thumbnail downloads, URL title
  fetches and the Hubot webhooks (`EventsServiceProvider.php:39,58`). The `DownloadThumbnail` queue handler uses the
  legacy `fire($job, $data)` signature and runs inline, because `QUEUE_DRIVER` defaults to `sync`. Move these to
  queued jobs and add a worker deployment, optionally with Horizon.
- [ ] **P2 Queries on every page from view composers and middleware**: `MasterComposer` (2 notification queries),
  `GroupBarComposer` (3), the `Locale` settings query, and `JavascriptComposer`. Cache them per user.
- [ ] **P2 N+1 queries**:
  - the `vote_state` append on every votable (`HasVotes`);
  - `Notification` appends (`thumbnail_path`, `type`, `url`);
  - `CommentReply::isLast()` and `EntryReply::isLast()` run one query per reply;
  - `GroupController::showJSONList` counts;
  - `getVoters`;
  - 5 count queries on the profile page (`resources/views/user/profile.blade.php:177-197`);
  - `UpdateStats`.
- [ ] **P2 Whole tables loaded into memory**: `User::all()` (`users.json`), `groups.json`, every conversation loaded and
  sorted in PHP (`ConversationController`), `Conversation::lastMessage` (a `hasOne` with `orderBy` loads all
  messages), and the API's `getInfo`.
- [ ] **P2 Search scans with `LIKE '%…%'`.** Use PostgreSQL full-text search (`tsvector` with a GIN index) or
  Scout with Meilisearch. `config/scout.php` exists, but the package isn't installed.
- [ ] **P2 OEmbed results are cached with `Cache::rememberForever`**: unbounded, with no negative caching, and the
  default store is `array`.
- [ ] **P2 Glide's cache lives in `/tmp` per pod**, so it is lost on restart and not shared. Put a CDN in front of it.
  `pdp` is bound with `bind()`, so the PSL file is parsed on every resolution.
- [ ] **P2 `/health` runs through the `web` group** and starts a session on every probe (`routes.php:7`). Use Laravel's
  `health:` route (`/up`) with DB and Redis checks.
- [ ] **P3 Hard-coded popular groups.** The `Popular` folder hard-codes about 95 group names, with duplicates such as
  `MetaSecurity`/`metasecurity` (`app/Models/Folders/Popular.php`). Move the list to config or the database.
- [ ] **P3 Production caching.** Run `config:cache`, `route:cache`, `view:cache` and `event:cache` at deploy time, and
  consider OPcache preloading and FrankenPHP worker mode (audit static state first).

---

## 9. Dependencies and framework modernisation

- [ ] **P0 ✅ `composer audit` reports 142 advisories across 21 packages in `composer.lock`.** Update at least:

  | Package | Locked | Notable advisories |
  | --- | --- | --- |
  | `laravel/framework` | 12.40.2 | Token-guard auth bypass (critical, CVE-2026-114509), PostgreSQL grammar SQL injection (CVE-2026-142650), CRLF in the `email` rule, JSON-body DoS, signed-URL bypasses. Needs ≥ 12.77. |
  | `league/commonmark` | 2.8.0 | Many quadratic-time DoS issues on user-supplied markdown. Needs ≥ 2.10.8. |
  | `twig/twig` | 3.22.1 | Critical `{% use %}` code injection. Needs ≥ 3.31.1, or drop Twig (see [11](#11-dead-code-and-leftovers)). |
  | `guzzlehttp/guzzle` / `guzzlehttp/psr7` | 7.10.0 / 2.8.0 | Host confusion, CRLF injection, cookie scoping. |
  | `laravel/passport` | 13.4.1 | TokenGuard authenticates an unrelated user (high). Needs ≥ 13.7.1, or remove it. |

  Also affected: `nesbot/carbon`, `phpseclib/phpseclib`, `symfony/*` (`http-foundation`, `http-kernel`, `routing`,
  `mime`, `mailer`, `http-client`), `league/flysystem`, `paragonie/sodium_compat`, `firebase/php-jwt` and
  `lcobucci/jwt`. Run `composer audit` in CI.
- [ ] **P1 ✅ `npm audit`: 52 vulnerabilities (5 critical, 25 high).** These ship in the browser bundle: `lodash` (code
  injection in `_.template`, which the app uses), `axios`, `js-cookie`, `handlebars` (critical) and `bootbox` (XSS,
  no fix; replace it with Bootstrap modals). The rest are build-time and dev-server packages.
- [ ] **P1 The PHP constraint is wrong.** `composer.json` says `"php": ">=8.2"`, but the lock contains Symfony 8
  packages that need PHP ≥ 8.4, and the Docker image runs 8.5. Use `"php": "^8.4"` and set `config.platform.php`.
- [ ] **P2** `minimum-stability: dev` plus `league/glide-symfony: dev-allow-glide-3`, a fork branch. Pin a tagged
  release or replace it, and add `prefer-stable: true`.
- [ ] **P2** `post-autoload-dump` runs `ide-helper:generate -M`, which fails on `--no-dev` installs. Run it only in
  development, and declare `extra.laravel.dont-discover` for the dev providers.
- [ ] **P2 Abandoned or unused packages.**
  - `jenssegers/agent` is abandoned since 2020. Use `$request->getPreferredLanguage()`.
  - `danielstjules/stringy` is abandoned since 2017 (`s()`/`strans()` in `app/utils.php`). Use `Str`/`Stringable`.
  - `syholloway/mrcolor` 0.0.1 (2013) is only used by `DuckController`.
  - Unused: `msurguy/honeypot`, `pda/pheanstalk`, `guzzlehttp/oauth-subscriber`, `laravel/socialite`.
  - There are two broadcasters (Pusher and Mercure). Pick one, for example Laravel Reverb.
  - `ext-apcu` is required only for the vote lock.
- [ ] **P2 Move to the Laravel 11/12 application structure.**
  - `bootstrap/app.php` with `withRouting()`, `withMiddleware()` and `withExceptions()`.
  - Remove `app/Http/Kernel.php`, `app/Console/Kernel.php` (scheduling moves to `routes/console.php`) and
    `RouteServiceProvider`.
  - Replace the explicit provider list in `config/app.php` (which lacks `ConcurrencyServiceProvider`) with
    `bootstrap/providers.php`.
  - Move routes to `routes/web.php` and `routes/api.php` with `[Controller::class, 'method']` syntax.
  - Rename `$routeMiddleware` to `$middlewareAliases`, `resources/lang` to `lang`, and drop `server.php`.
  - Then plan the Laravel 13 upgrade.
- [ ] **P2 PHP 8.4/8.5 deprecations.** Implicit nullable parameters (`int $width = null`) in `Group::getAvatarPath`,
  `FakeFolder` and controllers; Rector's `ExplicitNullableParamTypeRector` handles them. Dynamic properties
  (`FakeFolder::$name`, `MarkdownParserCest::$parser`). Also `\GuzzleHttp\json_decode` (`OEmbed.php:113`).
- [ ] **P3** Use `booted()` instead of overriding `boot()` in models, `casts()` methods, PHP enums for
  `users.type`, `groups.type` and moderator types, and typed relations with return types.

---

## 10. Configuration and environment

- [ ] **P1 `config/filesystems.php:57,62` builds the env key by concatenation**: `env('UPLOADS_PATH'.'/thumbnails', …)`
  looks up a variable literally named `UPLOADS_PATH/thumbnails`. The thumbnails and styles disks therefore ignore
  `UPLOADS_PATH`. The `cloud => s3` disk isn't defined either.
- [ ] **P1 Production defaults are unsafe.** Cache defaults to `array` (`config/cache.php:16`) and the queue to `sync`
  (`config/queue.php:19`), so production silently runs without a cache or queue if the env vars are missing. Tags and
  locks need Redis.
- [ ] **P2** `config/queue.php` still uses the legacy `expire` key (`:42,55`; now `retry_after`), and `failed.database`
  is `mysql` (`:72`).
- [ ] **P2** Legacy env names: `BASE_URL` → `APP_URL`, `EMAIL_DRIVER` → `MAIL_MAILER`, `CACHE_DRIVER` →
  `CACHE_STORE`, `QUEUE_DRIVER` → `QUEUE_CONNECTION`, `DATABASE_URL` → `DB_URL`. `config/strimoid.php` uses `ENV(…)`
  in upper case.
- [ ] **P2** `config/mail.php` uses the legacy single-driver format with a hard-coded from address.
  `config/services.php` still contains raven, mandrill, sparkpost, facebook and twitter.
- [ ] **P2 Logging.** `config/logging.php` defaults to `stderr` with no level, and Bugsnag is only in the `stack`
  channel, which is not the default.
- [ ] **P2** `config/app.php` `url` defaults to `http://strimoid.dev`, and the timezone is `Europe/Warsaw`. Store UTC
  and convert for display. The aliases include the legacy `Input`, which views still use as `Input::get()`.
- [ ] **P3** `config/cors.php` is dead (HandleCors isn't registered). `config/twigbridge.php` calls `config()` inside
  config and registers the removed `elixir` function. `config/view.php` uses `realpath()`.
- [ ] **P3** `.env.sample` has an invalid `APP_KEY` and legacy names. Document every required variable.

---

## 11. Dead code and leftovers

- [ ] **P2 MongoDB-era code**: `unset()`, `push()` and `pull()` calls (`UserController.php:84,141,280,287`,
  `PollController.php:87`, `ProcessLink.php:33`, `DeleteUser.php:22`), `_id`, `_targets`, `_blocked_domains`,
  `_replies`, `->sec` (`resources/views/global/vote_list.blade.php:14`) and `elemmatch`.
- [ ] **P2 TwigBridge renders only one partial**, `resources/views/global/parts/groupbar.twig`, which also contains a
  stray `∂` character after `{% if subscriptions is empty %}`. Convert it to Blade and remove `rcrowe/twigbridge`,
  which also removes the Twig advisories.
- [ ] **P2 OAuth leftovers**: `app/Models/OAuth/Client.php`, `app/Facades/OAuth.php`, `resources/views/oauth/*` (they
  reference the nonexistent `OAuthController`), the commented `oauth2` routes, and `config/passport.php`.
- [ ] **P2 Dead handlers and classes**: `app/Handlers/ProcessLink.php` (undefined `WS`, `->json()`),
  `src/Content/Events/ContentCreated.php` (unused), `ContentRepository` (unused, with an empty method),
  `Repository::paginate` (wrong Builder type), `Repository::getByName` (missing), and `UserRepository` (doesn't
  extend the base class). `GroupRepository` maps user input to `Strimoid\Models\Folders\…` with `class_exists`; use
  an explicit allowlist.
- [ ] **P2 Unused middleware**: `Pjax`, `RateLimit`, `MercureBroadcasterAuthorizationCookie`.
  `AppServiceProvider.php:25` registers `Jenssegers\Raven\RavenServiceProvider`, which isn't installed.
- [ ] **P3** The `FacebookPost` and `TwitterPost` commands, `config/docker/nginx` (stale, `/src` paths), the
  `.travis.yml` entry in `.gitattributes`, the README badges (Semaphore, CodeClimate) and the freenode IRC link.
- [ ] **P3 Committed generated test files**: `tests/_support/_generated` and the huge `tests/api/ApiTester.php` and
  `tests/functional/FunctionalTester.php`.

---

## 12. Frontend

- [ ] **P1 Broken JS.**
  - `resources/assets/js/modules/contents.js:56` declares `var last = last(...)`, which shadows the imported lodash
    `last` and throws a `TypeError`, so the duplicate-link hint never shows. It also reads MongoDB's `_id`.
  - `riot.mount` is undefined (`lara.js:372`).
  - `webpack.dev.js` uses the webpack-merge v5 API wrongly and `devServer` options that were removed.
  - `jquery` is used through `expose-loader` and `ProvidePlugin` but isn't declared in `package.json`.
- [ ] **P1 Bootstrap 5 is used with Bootstrap 3/4 markup**: `pull-right` (26 files), `pull-left` (11 files), `panel-*`, `btn-xs`,
  `help-block`, `control-label`, `form-horizontal`, `glyphicon` and `data-toggle=` (BS5 uses `data-bs-*`). Styling and
  behaviour are broken. Migrate the markup.
- [ ] **P2 Remove legacy or unused packages**: `popper.js` v1 (BS5 uses `@popperjs/core`), `tether`, `pjax`, `timeago`
  (use `Intl.RelativeTimeFormat`), `corejs-typeahead`, `bootbox`, `image-picker`, and `font-awesome` 4. React,
  react-dom, react-player, `@babel/preset-react`, `react-refresh` and the react-refresh webpack plugin are unused
  (their imports are commented out).
- [ ] **P2 Build setup.** Sass `@import` and `~` imports are deprecated (Dart Sass 3 removes them); use `@use`. Replace
  `[hash:8]` with `[contenthash:8]`, drop the `css-loader?modules` query syntax, and stop shipping full source maps
  in production. Consider switching to Vite, Laravel's default, instead of webpack emulating `mix-manifest.json`.
- [ ] **P2** `standard` is installed, but no script or CI step runs it. Add lint and format steps.
- [ ] **P3** Move to laravel-echo 2.x. Polish strings are hard-coded in JS; move them to translations. Long term, drop
  jQuery.

---

## 13. Tests

- [ ] **P1 The test suite cannot run.**
  - Neither Codeception nor PHPUnit is in `require-dev`.
  - The suites use the `Laravel5` module (Codeception 2/3 era), and `.env.test` doesn't exist.
  - The `Db` module points to MySQL (`mysql:host=mariadb`) and the broken dump.
  - `tests/unit/MarkdownParserCest.php` uses the removed `League\CommonMark\Converter` and calls `assertContains` on
    strings.
  - Several test bodies are empty.
- [ ] **P1 Move to Pest or PHPUnit feature tests** using `RefreshDatabase` on PostgreSQL (a service container in CI)
  and model factories.
- [ ] **P1 Add regression tests for every P0/P1 item above**: password rehash, spoiler XSS, heading rendering, reply
  deletion, folder IDOR, static-file traversal, private groups, `UpdateStats`, validators, private API access.
- [ ] **P2** Add JS unit tests for modules that build HTML, plus a smoke E2E test with Playwright.

---

## 14. CI/CD, Docker and Helm

- [ ] **P1 `deploy-prod.yaml` commits the manifest change but never runs `git push`**, unlike `deploy-qa.yaml`, so
  production is never updated. Add the push, or use Argo CD Image Updater.
- [ ] **P1 No CI quality gates.** There are no test, lint, PHPStan, `composer audit` or `npm audit` jobs. `build.yml`
  calls the removed `docker-compose` v1 CLI with `actions/checkout@v2`.
- [ ] **P2 Outdated actions.** The deploy workflows use `docker/setup-qemu-action@v1`, `setup-buildx-action@v1` and
  `build-push-action@v2` (deprecated Node runtimes); update them and pin by SHA. Use `docker/login-action` instead of
  writing `config.json` from a secret. `K8S_CONFIG` is written to disk but never used; remove it. Add
  `permissions:`, `concurrency:` and a buildx cache (`type=gha`).
- [ ] **P2 Dockerfile.**
  - `node:alpine` is unpinned, and `npm install` ignores the lockfile; use `npm ci`.
  - The assets stage copies the whole repository (cache busting).
  - `composer install` runs without `--no-dev --optimize-autoloader --classmap-authoritative`.
  - `.dockerignore` doesn't exclude `.git`, `tests`, `chart` or `.github`, so they end up in the image.
  - There is no non-root `USER` and no `HEALTHCHECK`.
  - It uses the legacy `ENV key value` syntax.
  - Config, route, view and event caches are never built.
- [ ] **P1 Helm paths point to `/src`, but the app lives in `/app`** (`chart/templates/deployment-web.yaml`,
  `deployment-cron.yaml`). The cron container runs `php /src/artisan schedule:work`, which doesn't exist. The uploads
  PVC is mounted at `/src/storage/uploads`, so uploads go to ephemeral storage.
- [ ] **P2 Helm chart gaps.**
  - No liveness or readiness probes, no resources, and `image.tag: latest`.
  - The Bitnami subchart values use keys from older chart versions (`postgresUser`, `postgresPassword`,
    `postgresDatabase`, `service.port`, `usePassword`, `master.port`). They don't match the pinned postgresql 11.x
    and redis 17.x schemas (`auth.*`, `primary.service.ports.postgresql`, `master.service.ports.redis`), and
    Bitnami's public images have been deprecated.
  - `SESSION_DRIVER`, `QUEUE_CONNECTION` and `REDIS_PASSWORD` aren't wired up.
  - No queue-worker deployment, migration Job, HPA, PDB or `securityContext`.
  - The `ReadWriteOnce` PVC blocks multiple replicas; move uploads to object storage (S3 or R2).
- [ ] **P2** The `php-init` service in `docker-compose.override.yml` runs `migrate:fresh --seed` on every start,
  which wipes local data.
- [ ] **P3** The Dependabot ignore lists pin specific versions from 2021. Clean them up, group updates, and add the
  `github-actions` ecosystem.

---

## 15. Static analysis and tooling

- [ ] **P1 ✅ `phpstan.neon` is invalid for PHPStan 2.** `checkMissingIterableValueType` was removed, so PHPStan
  currently refuses to run. With that line removed, level 4 reports about 140 errors, many of them real bugs listed
  above:
  - undefined methods: `Translator::trans`, `Folder::findUserFolderOrFail`, `Repository::getByName`, Guzzle
    `getEmitter`, `Notification::getThumbnailPath`;
  - static `newQuery()` calls and the Intervention Image v2 API;
  - undefined properties such as `blocked_at`, `removed_at`, `subscribers`, `thumbnail_loading`, `modified_at` and
    `activity`;
  - comparisons that are always false (`'announcements'`) and the `match` without a default.

  Fix the config, add a baseline, run it in CI, and raise the level step by step. Stop excluding `app/Api`.
- [ ] **P2** Add return types to relations so Larastan recognises them; this removes the false "relation not found"
  errors.
- [ ] **P2 Rector.** `rector.php` uses `LaravelSetList::LARAVEL_100`; switch to
  `LaravelLevelSetList::UP_TO_LARAVEL_120` and add `withPreparedSets(deadCode: true, codeQuality: true,
  typeDeclarations: true)`. The current dry run proposes only 5 changes.
- [ ] **P3** ECS only applies PSR-12 and unused imports. Consider Laravel Pint. Remove `.codeclimate.yml` if
  CodeClimate is no longer used, and add pre-commit hooks.

---

## 16. Code quality, consistency and i18n

- [ ] **P2 Hard-coded user-facing strings.** Polish and English strings are hard-coded in controllers, validators,
  policies, markdown (`'Pokaż ukrytą treść'`) and JS. Move them to `lang/pl/*.php` and `lang/en/*.php` and use `__()`.
- [ ] **P2 Thin out controllers.** For example, `UserController` injects 9 dependencies. Use Form Requests for
  validation, Actions or Services for business logic, and API Resources for JSON. Prefer `$request->validate()` over
  `$this->validate()`.
- [ ] **P2 Global helpers in `app/utils.php`.** `user()` returns `(object)[]` for guests, which hides null errors; use
  `auth()->user()` with explicit checks. `shadow_email`, `s()` and `strans()` belong in proper classes.
- [ ] **P2 Event wiring.** Subscriptions are built from strings (`NotificationsHandler::addHandlers`) and some handlers
  use legacy queue signatures. Use event classes or discovery and queued listeners.
- [ ] **P3** Remove facades from views (`Input::get()`, `Session::get()`, `Lang::get()`, `Carbon::` in Blade) and
  logic in templates (counts in `user/profile.blade.php`).
- [ ] **P3** `BaseModel` adds a Hashid to `toArray()` and `scopeUserCache` puts the viewer in cache keys; revisit both.
  Remove the leftover `$hidden` MongoDB fields (`_replies`, `entry_id`).
- [ ] **P3 Documentation.** The README is outdated. Add setup docs (Docker Compose, required env vars, how to run
  tests), architecture notes and a CONTRIBUTING guide.
