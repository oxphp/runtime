# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

- `composer install` — install dev deps
- `vendor/bin/phpunit` — full test suite (config: `phpunit.xml.dist`, bootstrap: `tests/bootstrap.php`)
- `vendor/bin/phpunit --filter MethodName tests/Unit/Path/To/File.php` — single test
- `vendor/bin/php-cs-fixer fix` — apply formatting (rules in `.php-cs-fixer.dist.php`)
- `vendor/bin/php-cs-fixer fix --dry-run --diff` — check formatting without writing

PHPUnit is configured with `failOnWarning`, `failOnNotice`, and `failOnRisky` all true — warnings are failures.

## Public API surface

Only four classes are public:
- `OxPHP\Runtime\Runtime` — the runtime entry point (referenced from `APP_RUNTIME` and `composer.json`'s `extra.runtime.class`).
- `OxPHP\Runtime\Resetter\ResetterInterface` — for user-written worker-mode resetters.
- `OxPHP\Runtime\Symfony\OxPHPBundle` — opt-in Symfony bundle (one line in `config/bundles.php`) that isolates per-request services between overlapping requests. Its container parameters `oxphp_runtime.fiber_isolation` and `oxphp_runtime.fiber_isolation_reason` are public too.
- `OxPHP\Runtime\Yii\OxPHPApplicationRunner` — the Yii 3 runner, constructed in the app's `public/index.php` in place of `HttpApplicationRunner`.

Everything under `OxPHP\Runtime\Internal\` is `@internal` and may change without a major version bump. Don't add cross-package imports of `Internal\` symbols and don't expose them in public docs.

## Architecture

`Runtime` extends `Symfony\Component\Runtime\SymfonyRuntime`. It overrides `getRunner()` and dispatches by the type of object returned from `index.php`:

| Returned object | Runner |
|---|---|
| `Psr\Http\Server\RequestHandlerInterface` | `Psr15Runner` |
| `Illuminate\Contracts\Http\Kernel` | `LaravelRunner` |
| `Symfony\Component\HttpKernel\HttpKernelInterface` | `HttpKernelRunner` |
| `Symfony\Component\HttpFoundation\Response` | `HttpFoundationResponseRunner` (one-shot) |
| `Psr\Http\Message\ResponseInterface` | `Psr7ResponseRunner` (one-shot) |
| anything else | `LogicException` |

When `oxphp_server_info()` is not declared (i.e. not running under the OxPHP SAPI — local dev with PHP-FPM, the built-in server, or CI), `Runtime::getRunner()` falls back to `parent::getRunner()`. **This fallback path is load-bearing** — don't introduce code in `Runtime` that touches OxPHP extension functions before the fallback check.

### One-shot vs worker loop

`AbstractHttpRunner::run()` chooses based on `oxphp_is_worker()`:
- **Traditional**: one call to `handleRequest()`, return.
- **Worker**: `oxphp_worker(fn)` is called once and loops internally; each iteration registers the request's shutdown close, opens a request scope (`RequestScopes::enterRequest($ticket)`), calls `handleRequest()` inside `try/catch(\Throwable)`, then runs the resetter chain and closes the scope (`leaveRequest($ticket)`) in `finally`. A broken handler must never poison the worker — preserve this invariant.

Both paths answer a throw with `emitFallback500()`. Before the headers are sent, it drops the queued headers and sends a plain-text 500. Once `headers_sent()` is true, it only logs: the status can't change, and any text would land in the body the client is receiving. PHP's `headers_sent()` turns true at the first byte that reaches the SAPI, not at OxPHP's first stream flush, so the runtime must not flush a failed response (see Streaming).

`onWorkerBoot()`/`onWorkerShutdown()` hooks exist on the abstract for subclasses, currently unused.

**Boot-time `$_SERVER` carry-over.** OxPHP rebuilds `$_SERVER` for every worker request, but the boot (dotenv inside `SymfonyRuntime::__construct()`, `APP_ENV`/`APP_DEBUG`, the `index.php` callable) runs once. `Runtime` snapshots `$_SERVER` *before* `parent::__construct()` and passes the diff (`bootServerVars()`) to the worker runners, which do `$_SERVER += $bootServer` at the top of each iteration — the request's own values always win. It is a diff on purpose: the boot's `$_SERVER` is a synthetic request (`REQUEST_URI=/`, `REMOTE_ADDR=127.0.0.1`) that would otherwise leak into requests lacking those keys (`SUPERGLOBALS_ENABLED=false`). `$_ENV` is not touched — OxPHP 0.11.0+ pins it for the worker's life.

### Bridge

`Internal\Bridge\OxPHP` is the only place that calls `oxphp_*()` functions for the runtime's own use (the runners still call a few directly — `oxphp_worker`, `oxphp_request_id`). When you need a new SAPI function, add a method here rather than scattering global function calls across runners.

### Request building

`HttpFoundationRequestBuilder` constructs a Symfony `Request` from `OxPHP\Http\RequestInterface` without reading `$_SERVER` — OxPHP can be configured with `SUPERGLOBALS_ENABLED=false`. `LaravelRunner` then wraps it via `IlluminateRequest::createFromBase()`. `Psr15Runner` builds PSR-7 directly via the resolved PSR-17 factory.

Uploaded files are the one exception: both builders read `$_FILES`, which OxPHP builds even with `SUPERGLOBALS_ENABLED=false` and keeps per request across fiber switches. `RequestInterface::files()` is a flat list, and `UploadedFileInterface::name()` is the client's filename, so the request API can't give the form's field names (`photos[]`, `user[avatar]`). `HttpFoundationRequestBuilder` hands `$_FILES` to Symfony's `FileBag`, as `Request::createFromGlobals()` does (an empty file input becomes `null`). `Psr15Runner` walks PHP's parallel `tmp_name`/`size`/`error`/`name`/`type` trees and gives an upload that isn't `UPLOAD_ERR_OK` an empty stream. Go back to the request API only if OxPHP adds the field name to `UploadedFileInterface`.

`Internal\Yii\ServerRequestBuilder` builds the Yii request from `oxphp_http_request()` too, and takes uploads from `$_FILES` as well; the comment above its `$_FILES` read says why.

### PSR-17 factory discovery

`Internal\Emitter\Psr17FactoryLocator` probes installed factories in order: Nyholm → Guzzle → HttpSoft → Laminas. HttpSoft and Laminas split factories across four classes; the locator wraps both shapes into a `Psr17Factories` quad so runners see one interface. An explicit FQCN or instance via the `psr17_factory` runtime option overrides discovery.

### Streaming

`ResponseEmitter::emit()` accepts `iterable<string>|string`. For iterables it calls `oxphp_stream_flush()` after each chunk so OxPHP writes to the wire immediately (SSE, chunked transfer).

`ResponseEmitter::emitCallback()` drives a Symfony `StreamedResponse` callback without collecting its output: a chunk-size-1 pass-through `ob_start` handler lets the engine write each `echo` straight to the SAPI, and `ob_implicit_flush(true)` makes the engine hit OxPHP's flush hook after every write, so user code need not call `flush()`. OxPHP sends anything from that hook only in stream mode. An SSE `Content-Type` turns stream mode on at `header()` time without sending anything; otherwise only `oxphp_stream_flush()` turns it on, and it sends the headers at once. So an SSE callback streams as it writes, while any other callback's output waits on the server until the callback calls `oxphp_stream_flush()` itself (the README tells users to, after the first write) or returns (issue #17). Don't fix that with an `oxphp_stream_flush()` before the callback: a callback that throws before writing would lose its 500 and its `header()` calls. The fix waits for an OxPHP call that turns stream mode on without sending (TODO.md). The handler must **not** call `oxphp_stream_flush()` itself (OxPHP raises "Cannot use output buffering in output buffering display handlers"); the single bridge flush happens after the callback returns, in main context, and never after a throw: OxPHP's first `oxphp_stream_flush()` sends the headers without PHP's `headers_sent()` knowing, so the runner's fallback 500 would go out as the body of a 200. A throw mid-callback closes every buffer opened at or above ours before rethrowing, so the worker's buffer stack stays balanced. If you change response handling, preserve these contracts.

`Internal\Runner\HttpFoundationResponseEmitter` is the one place that maps Symfony response shapes onto emitter calls; `HttpKernelRunner`, `LaravelRunner`, and `HttpFoundationResponseRunner` all delegate to it rather than duplicating the streamed/non-streamed branch.

**Headers PHP already queued** (the app's `header()` calls, the session cache limiter) meet the response's in `sendHeaders()`. `Psr15Runner` and `Psr7ResponseRunner` build the emitter with `replaceHeaders: true`, as Laminas' `SapiEmitter` and Slim's emitter work: each header's first value replaces the queued one, the others are added, and `Set-Cookie` never replaces. That keeps the native session cookie, so don't `header_remove()` there. HttpFoundation responses add every value (the default), as Symfony's `Response::sendHeaders()` does for all but `Content-Type`. The Yii runner calls `header_remove()` first, as Yii's `SapiEmitter` does.

### Resetters

`ResetterChain` runs each resetter in a try/catch — a faulty resetter is logged via `error_log()` but never aborts the chain (workers must always reach a clean state). User resetters come from the `resetters` runtime option and run after every request, even while other requests are in flight. `HttpKernelRunner` automatically prepends `SymfonyContainerResetter` to the chain when the kernel is a full `Symfony\Component\HttpKernel\Kernel`. Laravel users get no built-in resetters — Octane-style flush of singletons/DB connections is up to user code.

`SymfonyContainerResetter` reads the `oxphp_runtime.fiber_isolation` container parameter lazily on each call (the container only exists after the first `handle()`):
- **Marker `true`, worker not degraded:** no-op. No teardown — Symfony's own `services_resetter` (guarded, see below) resets `kernel.reset` services at the start of the next request on an idle worker. Except once a request bailed out (`RequestScopes::hasBailedOut()`): a bailout inside `Kernel::handle()` leaves Symfony's private request depth raised, so `Kernel::boot()` never resets again, and the resetter calls `services_resetter` itself at the end of every request while `inFlight() <= 1` and Symfony never reached the guard during it (`AbstractGuardedServicesResetter::reachedInCurrentRequest()`, a flag in the request's scope). A bailout outside `handle()` (a streamed body) leaves Symfony resetting at each start, and the flag keeps the end-of-request reset from doubling it. No log line (a client leaving is normal), no reflection on Symfony privates.
- **Marker `true`, worker degraded:** teardown (`Container::reset()`: resets `ResetInterface` services, drops every instance), plus the degraded hint.
- **Marker absent or `false`:** the same teardown. If a request ends while another is in flight (`inFlight() > 1`; the resetters run before the scope closes, so the caller counts as one), it logs a hint via `error_log()`: no bundle, or bundle withheld with the recorded reason.

Each hint is logged at most once per resetter instance (one per worker). Don't drop the teardown for the marker-absent case — apps without the bundle keep today's behaviour.

### Fiber isolation (Symfony)

OxPHP runs overlapping requests in separate fibers on one worker. Symfony's per-request services are shared, so `OxPHPBundle` swaps them for per-request versions (issue #5). Rules to preserve:

- **`Internal\Fiber\RequestScopes`** is a static registry (static so the runner, outside the container, can open scopes and a container rebuild can't lose in-flight ones). `AbstractHttpRunner::runWorker()` creates a `Ticket`, registers its shutdown close, then calls `enterRequest($ticket)` (before `$_SERVER += $bootServer`), and calls `leaveRequest($ticket)` last, in the `finally` after the resetter chain (nested `finally`, so a throwing resetter still closes it). It does this for every `AbstractHttpRunner` subclass (`HttpKernelRunner`, `LaravelRunner`, `Psr15Runner`); the one-shot runners never open a scope.
- **Tickets and the shutdown close.** A fatal error, a time limit, `exit()`, a cancel, or a client gone mid-stream without `ignore_user_abort(true)` skips every `finally` of the request, but OxPHP still runs that request's own shutdown functions. So before `enterRequest($ticket)` the runner registers `leaveRequest($ticket, atShutdown: true)` through `Bridge\OxPHP::registerRequestShutdown()` (the only `register_shutdown_function()` call; it must stay the iteration's first callback and write nothing). Registering first leaves no window: a request ended before the enter is never counted, one ended after is always closed. The registry counts the tickets it entered and hasn't closed (a `WeakMap`, so a ticket nobody holds stops counting), and `enterRequest()` makes no call after it starts writing, so a time limit can't land between the count and the ticket. A ticket closes at most once, so the `finally` and the shutdown close can't count twice; one never entered closes nothing. Closing doesn't unmap the fiber. A ticket still open at shutdown marks the registry bailed out for the worker's life (`hasBailedOut()`). Don't detect bailouts from `\Fiber` state: OxPHP recycles fibers.
- **OxPHP reuses `\Fiber` objects** across requests, so `enterRequest()` always mints a fresh `RequestScope` for the current fiber and replaces any stale mapping. Never key per-request state on the fiber alone, and never on `oxphp_request_id()` (client-controlled via `X-Request-ID`).
- `RequestScopes::current()`: `enterRequest()` never called (FPM, CLI, tests, traditional mode) → one shared scope, i.e. stock behaviour, including inside user fibers; worker mode and no fiber → shared scope; a fiber a request was entered on → that request's scope, also after it closed, until the fiber's next request (OxPHP runs the request's shutdown functions there, also after a fatal error); any other fiber that a request fiber is running, directly or through other fibers (the app's, a scheduler's, the one PHP 8.4+'s garbage collector runs destructors in, which is reused across collections) → a private empty scope of that fiber under that request (`RequestScope::fiberScope()`; fails closed: never a request's own state, nor what the fiber kept while it ran for another request); any other fiber with no request fiber running it → the shared scope. The running request is found by `\Fiber::isRunning()`, true also for a fiber that resumed the caller; OxPHP runs one request fiber at a time and never resumes one from another. Never give a fiber one private scope for its whole life: long-lived fibers run for many requests.
- **Degraded worker.** If `enterRequest()` finds no current fiber (OxPHP before 0.15.0 can return `null` from `Fiber::getCurrent()` after a fatal error inside a fiber), the registry marks itself degraded for the worker's life and `SymfonyContainerResetter` goes back to the teardown. This detects the symptom directly — no version check, no `oxphp_*()` call.
- **Never call `oxphp_*()` functions or `OxPHP\Server\*` from the bundle or the scoped services.** The container compiles under CLI (`cache:clear`, `cache:warmup`) where they don't exist. They may use only `\Fiber::getCurrent()` and `RequestScopes`. The `Runtime::getRunner()` fallback stays untouched.
- **Scoped services** live in `Internal\Symfony\FiberScoped*`: `request_stack`, `router.request_context` (decorated), `security.untracked_token_storage`, `security.token_storage` (`FiberScopedUsageTrackingTokenStorage` — the usage-tracking flag is per request too), `security.logout_url_generator`, the translator (`translator.default`, decorated, `kernel.locale_aware` tag moved to the decorator) and `translation.locale_switcher`. Each delegates to a stock Symfony object held per scope via `RequestScopes::current()->get($token, fn)`, keyed by a private token object rather than `$this` so `clone` works (Symfony clones the request stack and router context). SecurityBundle's context listeners stay stock: the pass only checks each carries the static `kernel.response` listener tag.
- **`FiberIsolationPass` is all-or-nothing.** It collects every reason a present service can't be scoped (custom class that `setClass()` would clobber, a listed id that is an alias (except `security.token_storage` aliased to `security.untracked_token_storage`, which is scoped itself), a public parent method the scoped class doesn't declare or a scoped constructor that doesn't take the stock parameters (same position, name, type, optionality; added ones optional, since `setClass()` keeps the definition's arguments) — both checked by reflection via `OverrideCheck` at compile time, a context listener without the static tag, a `router.request_context` other than `RequestContext` or a `translator.default` other than FrameworkBundle's or the component's `Translator` (both are decorated, and a decorator would hide a subclass), a `translator.default` without a class or with a missing one, a `translator` that isn't an alias of `translator.default`, a `services_resetter` class implementing neither `ServicesResetterInterface`, http-kernel < 7.3). With any reason it changes nothing, sets the marker `false` and records the reasons (parameter and `ContainerBuilder::log()`); otherwise it installs everything and sets the marker `true`. It withholds instead of throwing for anything it detects, so `cache:warmup` keeps working after a Symfony upgrade. Absent service ids are skipped (routing, SecurityBundle, translator are optional). The first check must stay first: it withholds when `Kernel::VERSION_ID < 70300` (read from the version, since DependencyInjection 8.1 installs alongside any http-kernel from 6.4) or when neither `ServicesResetterInterface` exists (DependencyInjection's checked before HttpKernel's). Scoped classes can't even be loaded against an older parent, and autoloading HttpKernel's interface on 8.1 triggers a deprecation.
- **The `services_resetter` guard** (`AbstractGuardedServicesResetter`) is picked by the interface the `services_resetter` class implements (`is_a()`, which doesn't autoload the interface): HttpKernel's, checked first (7.3+; on 8.1 it extends DependencyInjection's, and HttpKernel's 8.1 `ServicesResetter` implements both) → `LegacyGuardedServicesResetter`, unless HttpKernel's name is only an alias of DependencyInjection's (which DependencyInjection sets up from the later 8.1 patch releases on, so every class passes `is_a()` for both); otherwise DependencyInjection's (8.1+, where `ServicesResetterInterface` moved) → `GuardedServicesResetter`. Not by which interfaces exist: FrameworkBundle 8.0 with DependencyInjection 8.1 still registers HttpKernel's. It decorates `services_resetter`, records in the calling request's scope that it was reached, and calls the inner reset only when `inFlight() <= 1`; Symfony reaches it at almost every request start, so there is no pending flag. A shutdown reset (`reset(true)`, symfony/service-contracts' `ShutdownInterface`, which `ServicesResetterInterface` extends from 8.2; `Kernel::shutdown()` sends it through `Container::reset(true)`) follows the same rule and reaches the inner resetter as `reset(true)` only when it implements `ShutdownInterface`. Under continuous overlap shared `kernel.reset` services wait for an idle worker.
- Adding a scoped service: extend the pass's lists (and `OverrideCheck` exemptions for methods that keep no per-request state), cover it in a unit test with `RequestFiber` and in the integration test, and keep it stock outside worker mode.

### Yii 3 (outside symfony/runtime)

Yii apps don't return anything from `index.php`; they construct `OxPHPApplicationRunner` and call `run()`, so `Runtime` is not involved. Off the OxPHP SAPI (the same `\PHP_SAPI === 'cli' || !\function_exists('oxphp_server_info')` check, made before any `oxphp_*()` call, the bridge's constructor included) `run()` builds a `HttpApplicationRunner` from the same arguments and runs it — nothing else. Under OxPHP, once per worker: `Internal\Yii\ContainerBlueprint` flattens the DI config, `Internal\Yii\SharedServices` builds the `sharedServices` list in a guarded container, a boot container serves the error handler, the events check and `Application::start()`/`shutdown()`, and `Internal\Yii\YiiRunner` (an `AbstractHttpRunner`) runs the loop. Invariants:
- Every request gets a new container from the blueprint, built inside its fiber; overlapping requests never share a non-listed service.
- A request container is never reused, and `StateResetter` is never called — resetting under overlap would clear another request's in-flight state.
- Shared services are guarded at boot: a listed id with a `reset` definition, one that depends on a per-request service, or one that holds a container or an `Injector` fails the worker before any request. So does a provider extension keyed on an alias of a listed id (a string or `Reference` definition, followed through other aliases; `ContainerBlueprint::extendedAliasesOf()`): request containers drop only the extensions keyed on a listed id, so one on an alias would run on the shared instance in every request. Call `withSharedInstances()` once, only with `SharedServices::resolve()`'s result.

## Tests

- `tests/bootstrap.php` declares polyfills only when the real `oxphp_sapi` extension isn't loaded.
- `tests/polyfill/oxphp_http_interfaces.php` mirrors `oxphp.stub.php` from the oxphp server repo. **These signatures are duplicated, not generated — when the upstream stub changes, update this file in lockstep.**
- `tests/Stub/OxPHPHarness` is a singleton that backs every `oxphp_*()` polyfill function. Tests `OxPHPHarness::reset()` between cases, then `setWorker()`/`pushRequest()`/`setCurrentRequest()` to script the SAPI behaviour, and read `flushCount()`/`finishCount()`/`capturedOutputs()`/`capturedStatuses()` for assertions. `driveWorker()` simulates the SAPI soft reset (each request starts at status 200; captures stdout and the final HTTP status per iteration; with `setRequestServer()`, each request also starts with that exact `$_SERVER`, and the real one is put back afterwards; each request runs with the `$_FILES` passed to `pushRequest($req, $files)`, `[]` by default). `tests/Stub/UploadedFilesFixture` builds `$_FILES` arrays in the shape OxPHP produces, backed by real temp files; one-shot tests set `$_FILES` themselves and reset it in `tearDown()`.
- `driveWorker()` runs each iteration in a fresh `\Fiber` (as OxPHP does), so fiber-keyed code sees a current fiber; a handler that suspends outside a `RequestFiber` scenario throws `LogicException`. With `setBailoutMode(true)` a suspend scripts a bailout instead: the iteration ends without its `finally`, its fiber is parked (`bailouts()` counts them) and `reset()` releases parked fibers quietly. Callbacks registered with `registerShutdown()` run at the end of their own iteration, on its fiber (outside it after a bailout); `tests/bootstrap.php` routes the bridge's `registerRequestShutdown()` there via `OxPHP::replaceShutdownRegistrarForTests()`.
- `tests/Stub/RequestFiber` plays an OxPHP request fiber for overlap tests: `RequestFiber::start($body)` calls `RequestScopes::enterRequest()` with a ticket of its own on entry and `leaveRequest()` with its ticket when the body ends; bodies pause with `\Fiber::suspend()`, and the test drives `resume()`, `isTerminated()` and `result()`.
- `RequestScopes` is static, so every test class that touches it or a scoped service calls `RequestScopes::resetForTests()` in `setUp()` **and** `tearDown()` — otherwise worker mode leaks into later tests. Tests that go through the locale switcher also save and restore `\Locale::getDefault()`.
- The `default` suite includes `tests/Integration`: `FiberIsolationKernelTest` boots a real FrameworkBundle + SecurityBundle kernel (`Integration/Symfony/App/TestKernel`) with `OxPHPBundle`, overlaps requests with `RequestFiber` (routes suspend on `?suspend=1`), and checks request stack, locale, login persistence, `logout_path()`, `kernel.reset` timing (also after a bailout, through `HttpKernelRunner` and the harness), a fiber the app creates inside a request, and stock behaviour outside worker mode. On http-kernel < 7.3 only the withholding and stock-behaviour tests run. Extend it, rather than the unit stubs, for anything that depends on how Symfony wires its services.
- Header behaviour (what PHP's header list holds, the status CGI sends) is tested through php-cgi subprocesses with `tests/Stub/RunsUnderPhpCgi`, since the CLI SAPI stores no headers. The scenario is a public static method of the test class; these tests skip when php-cgi is absent. php-cgi runs with `output_buffering=0`, as OxPHP's images do, so `headers_sent()` turns true at the first byte. In the test process it stays false (the harness captures each request's output, and PHPUnit prints with `fwrite()`), so anything that depends on it is tested under php-cgi; a worker scenario calls `setPassOutputThrough(true)` so its requests write straight into the one CGI response.
- Test stubs in `tests/Stub/Apps/` (`FakeSymfonyKernel`, `FakeLaravelKernel`, `FakePsr15Handler`) are minimal — extend rather than replace when a runner test needs new behaviour.
- `tests/Stub/Yii/` holds the Yii fixtures. `YiiFixture::config()` is a minimal web app as config groups (fed through `withConfig()`, no merge plan); `EventLog` is its event dispatcher and records every event by short class name, across all containers; `ErrorHandlerStack` puts PHPUnit's error and exception handlers (and `display_errors`) back after a test registers a Yii `ErrorHandler`, whose `unregister()` leaves its closures on the stack — without it the test is risky.

## Coding style

- PHP **8.4+** required; constructor property promotion, readonly, asymmetric visibility are all in play.
- `declare(strict_types=1);` everywhere.
- Rules: `@PER-CS2.0` + `@PER-CS2.0:risky`, `@PSR12`, `@PHP84Migration`, `@PHP83Migration`, `@PhpCsFixer:risky`.
- `native_function_invocation` is set to `strict` with scope `all` — prefix every PHP built-in call with `\` (e.g. `\sprintf`, `\is_array`, `\headers_sent`). Same for native constants (`\PHP_INT_MAX`, etc.) via `native_constant_invocation`.

## Out of scope (see TODO.md)

Console apps, Closure/string/int returns from the index callable, populating superglobals, and ReactPHP/Swoole/RoadRunner compatibility are explicit non-goals. If a feature request matches one of these, point at TODO.md rather than implementing.
