[![Discord](https://img.shields.io/discord/755288001592033391?logo=discord)](https://discord.gg/eKgywnfXr2)
[![PHP Version Require](http://poser.pugx.org/waffle-commons/serializer/require/php)](https://packagist.org/packages/waffle-commons/serializer)
[![PHP CI](https://github.com/waffle-commons/serializer/actions/workflows/main.yml/badge.svg)](https://github.com/waffle-commons/serializer/actions/workflows/main.yml)
[![codecov](https://codecov.io/gh/waffle-commons/serializer/graph/badge.svg)](https://codecov.io/gh/waffle-commons/serializer)
[![Latest Stable Version](http://poser.pugx.org/waffle-commons/serializer/v)](https://packagist.org/packages/waffle-commons/serializer)
[![Latest Unstable Version](http://poser.pugx.org/waffle-commons/serializer/v/unstable)](https://packagist.org/packages/waffle-commons/serializer)
[![Total Downloads](https://img.shields.io/packagist/dt/waffle-commons/serializer.svg)](https://packagist.org/packages/waffle-commons/serializer)
[![Packagist License](https://img.shields.io/packagist/l/waffle-commons/serializer)](https://github.com/waffle-commons/serializer/blob/main/LICENSE.md)

Waffle Serializer Component
==========================

> **Release:** `0.1.0-beta7` &nbsp;|&nbsp; [`CHANGELOG.md`](./CHANGELOG.md)
> **Status:** First released in `0.1.0-beta7` — roadmap `[API-02]` (RFC-016). In: the DTO normalizers (compiled per DTO at build time, or interpreted in development), `serializer:compile`, the `Accept` negotiation middleware, and the contracts' `DtoSerializerInterface`, through which the framework kernel hydrates `#[Dto]` arguments and writes the DTOs a controller returns. `data/`'s Hydrator stays DB-only.

Compiled, reflection-free DTO serialization and Accept-header content negotiation for the Waffle framework.

## 🧩 What it does

It turns `#[Dto]` objects into JSON and JSON request bodies into `#[Dto]` objects, at the HTTP boundary. It is
**not** a general-purpose serializer: it handles exactly the DTO shapes that `waffle-commons/utils`'
`DtoShapeReader` reads, the same shapes the OpenAPI generator describes.

```php
use Waffle\Commons\Serializer\Serializer;

$serializer = new Serializer($normalizers);           // a NormalizerProviderInterface, see below

$order = $serializer->deserialize($body, OrderInput::class); // JSON → DTO, through the constructor
$json = $serializer->serialize($receipt);                     // DTO → JSON
```

- **Hydration always goes through the constructor**, with named arguments, so `set` hooks validate every value.
  Nothing writes a property directly.
- **Out:** every readable property (`get` hooks run, write-only virtual properties are skipped). **In:** the
  constructor parameters. So a credential never sits in a public property: a `password` that comes in is kept in a
  private property, or out of the DTO altogether, and no public `get` hook computes anything from it (a hooked
  property is written too). When what comes in and what goes out differ, give each its own DTO.
- **Types:** `int`, `float` (an integer is accepted), `string`, `bool`, backed enums (as their backing value),
  nested `#[Dto]`s and lists declared with `#[ListOf]`, each optionally nullable.
- **Keys** are the property and parameter names, unchanged. An unknown key is ignored. An absent key takes the
  parameter's default, `null` for a nullable parameter without one, and is an error otherwise. `null` values are
  written out; a DTO without readable properties is `{}`; floats keep their fraction (`2.0`).

## ⚙️ Compiled and interpreted normalizers

| Provider | When | How |
| :--- | :--- | :--- |
| The generated index (`NormalizerCompiler`) | production | One generated `final readonly` class per DTO: plain property reads out, a plain constructor call in. No reflection at request time. |
| `Normalizer\ShapeNormalizerProvider` | development | Reads the DTO shape on demand, each DTO and enum a lookup reaches once, and normalizes by reflection. No build step. |

Both run every check through `Normalizer\Payload`, so they accept, reject and word errors identically. The test
suite holds them to it on every case. `NormalizerCompiler::compile()` returns the generated files (file name →
source), one class per file, deterministic, and written to pass Mago's linter and analyzer like hand-written code.

**Build and load.** `bin/waffle serializer:compile` (`Command\CompileCommand`, registered in `bin/waffle` next to the
console commands) scans `--source` (default `src`) for `#[Dto]` classes and writes their normalizers, one file per
class and each atomically, to `--output` (default `var/cache/serializer`); a file a previous run generated for a
DTO that no longer exists is removed, any other file is left alone.

`bin/waffle serializer:compile` also writes `serializer-manifest.json`, the SHA-256 of each generated file, and the
loader requires only the files the manifest names, each matching its digest and carrying the generated marker: a stray
PHP file next to them never runs, and a build without a manifest (one compiled before beta8) is not loaded until it is
rebuilt. The manifest is a checksum list in the same directory, not a signature: whoever can write the directory can
rewrite it too. So compile at build time into a directory the running workers cannot write, and point the loader at
it; the default `var/cache/serializer` is writable by the workers in the skeleton's production image, so override
`--output` there. The command creates a missing directory with mode 0755; it leaves an existing one as it is.

Run `serializer:compile` (like the Maker) with the `php` CLI: each generated file is linted with `php -l`, and the
lint refuses `frankenphp php-cli`, whose `-l` runs the file instead of checking it, so the command would fail closed.

At boot, `Normalizer\CompiledNormalizerLoader::load()` returns the compiled index when `WAFFLE_AOT=1` and the files load,
backed by the interpreted provider for any DTO the build did not cover (`Normalizer\FallbackNormalizerProvider`);
otherwise — the flag off, the files missing or broken, or a build the running process can write — the interpreted
provider, with a log line saying why. In development, where one user compiles and serves, pass
`requireWriteProtected: false` to load the build anyway.
Every successful load also logs that the build is not checked against the current code: re-run the command after
any change to a DTO, as for `container:compile`.

## 🤝 Content negotiation

`Middleware\ContentNegotiationMiddleware` answers the one question a JSON-only API has to settle: does the client
accept `application/json`? It reads the `Accept` header as RFC 9110 defines it — the most specific matching range
decides (`application/json`, then `application/*`, then `*/*`), a weight of 0 excludes — and refuses a request that
rules JSON out with a 406 before any controller runs. Every response that passes varies on `Accept`. No header
accepts anything. Mount it inside the error-handler middleware, and only in front of JSON routes: it refuses a
request that asks for another type, such as a `text/event-stream` subscription or an HTML page. Other
representations are post-v1.

## 🚦 Errors

| Exception | Status | When |
| :--- | :--- | :--- |
| `Exception\InvalidPayloadException` | 422 | A field is missing, mistyped, not one of an enum's values, or rejected by a `set` hook. `getField()` is its path from the root: `email`, `shipping.city`, `lines[2].quantity`. |
| `Exception\MalformedPayloadException` | 400 | The body is not JSON, or nests deeper than the codec's limit (64 by default). |
| `Exception\PayloadTooLargeException` | 413 | The body is longer than the codec's limit (1 MiB by default); it is not parsed. |
| `Exception\NormalizerException` | 500 | A class has no normalizer, or is a `#[Dto]` the serializer cannot represent (a wiring mistake), or a DTO the application built holds a list element of another kind than its `#[ListOf]`, `null` included. |
| `Exception\NotAcceptableException` | 406 | The request's `Accept` header rules JSON out (`ContentNegotiationMiddleware`). |

The error handler renders them; a 422 shows the message and the field, as for any validation failure. A `set` hook or a constructor that throws a `ValidationExceptionInterface` (RFC-011) gives the 422 its message; a plain `InvalidArgumentException` gives a generic one (`Field "owner" is invalid.`, `The payload is invalid.` at the root) and stays its previous exception: the error handler's log line shows the generic message, and a logger that reads the previous chain sees the original.

## 📦 Installation

```bash
composer require waffle-commons/serializer
```

## 🧭 Architectural boundary (`mago guard`)

`Waffle\Commons\Serializer` depends only on `waffle-commons/contracts`, `waffle-commons/utils` (the
DTO-shape reader it shares with the OpenAPI generator) and the PSR interfaces — never on a sibling component's
concrete classes. An interface another component consumes lands in `waffle-commons/contracts` first;
`DtoNormalizerInterface` and `NormalizerProviderInterface` are this component's own seam between its runtime and
the code it generates.

## 🧵 Worker safety

Services are resident in FrankenPHP worker mode: no mutable state may survive a request. Anything that
holds per-request state implements `ResettableInterface` directly; `composer igor` must report 0 KO.

## 🧪 Testing

```bash
composer mago    # formatter, linter, analyzer, guard — clean means zero output
composer tests   # PHPUnit 12.5, line coverage ≥ 95 %
composer igor    # worker-safety audit
```

`tests/compiled/` holds the compiler's output for the fixture matrix (golden files). The test suite compares it
byte for byte, and Mago lints and analyzes it with no test-only exception. After a deliberate change to the
compiler, regenerate it with `WAFFLE_UPDATE_GOLDEN=1 composer tests` and review the diff.

## 📚 Documentation

Full documentation tree: [waffle-commons/documentation](https://github.com/waffle-commons/documentation)

## 📄 License

MIT — see [`LICENSE.md`](./LICENSE.md).
