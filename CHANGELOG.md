# Changelog — waffle-commons/serializer

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-B1-04 (LOW, serializer).
- S-B2-03 (LOW, serializer).
- M-api-async-03 (LOW, serializer).
- M-api-async-01 (MEDIUM, serializer).
- S-B1-01 (LOW, serializer).
- M-api-async-04 (LOW, serializer).
- S-B1-05 (LOW, serializer).
- S-B2-10 (LOW, serializer).
- M-api-async-10 (LOW, serializer).
- S-A03-04 (LOW, serializer).
- S-A08-02 (serializer).
- Second audit, M-api-async-02 (LOW, serializer).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Added
- The interpreted provider now reads each DTO it reaches and each enum it reads once per lookup (through an internal `Normalizer\ShapeGraph`), instead of once per nested value or list element, and only what the payload or the object reaches.

### Fixed
- `JsonCodec`'s `$maxBytes` and `$maxDepth` carry `#[WorkerSafe]`: a validating hook cannot be
  `readonly`, and a container's dev-mode compliance scan (DIAG-02, live on every boot since D-076)
  refused a codec registered as a shared instance. Both limits are set once, at construction.

### Changed
- `CompiledNormalizerLoader` refuses, by default, a compiled build that the running process can write, or that is group- or world-writable, and the interpreted provider serves instead: `requireWriteProtected` is now true by default. Compile the normalizers at image build, into a directory the workers cannot write; pass `requireWriteProtected: false` in development only.
- M-api-async-06 (LOW, L): internal split, no behaviour change: the compiler emits each normalizer through an encode and a decode emitter (`Compiler\EncoderEmitter`, `Compiler\DecoderEmitter`, a per-class `Compiler\ClassContext` instead of by-reference accumulators, `Compiler\PhpSource` for the source text), and `ShapeNormalizer` delegates to `Normalizer\ShapeEncoder` and `Normalizer\ShapeDecoder`; all `@internal`.
- M-api-async-15 (INFO, S): the compiler names the classes the generated code imports with `::class`, so the analyzer follows a rename.
- M-api-async-09 (LOW, S): `serializer:compile` skips, and names, a `#[Dto]` enum instead of failing the whole tree, as the interpreted provider ignores it; a `#[Dto]` class it cannot build (abstract, a private constructor) still fails both paths with its reason.
- `serializer:compile` refuses a `--namespace` that is not a PHP qualified name (exit 64), and writes each file through utils' `AtomicFile`, a generated PHP file linted (`PhpLint`) before it replaces the last one.
- **Rebuild the compiled normalizers.** `serializer:compile` writes `serializer-manifest.json` (each generated file's SHA-256), and `CompiledNormalizerLoader` requires only the files it names, each matching its digest and carrying `NormalizerCompiler::GENERATED_MARKER`; a build without a manifest falls back to the interpreted path with a warning. The output directory is created with mode 0755.
- `JsonCodec` checks its limits when it is built (`maxBytes` at least 1, `maxDepth` from 1 to `MAX_DEPTH`): an `InvalidArgumentException` there, where a depth of 0 made the first request fail with a `ValueError`. It is a `final class` now, its properties still read-only from outside.
- A list a DTO holds is checked against its `#[ListOf]` when it is written, on the compiled and the interpreted path alike (`Payload::outputList()` / `outputObjectList()`): an element of another kind, `null` included, is a `NormalizerException` naming the field and index, where the compiled path emitted it or failed with a `TypeError`. An int in a float list is written as a float. Regenerate compiled normalizers to pick it up.
- Every parameter of the decode chain that holds the body is a `#[\SensitiveParameter]`, and `serializer:compile` emits it on the generated `denormalize()`, `fromArray()` and list helpers: regenerate compiled normalizers to pick it up.
- A `set` hook or a DTO constructor that throws a plain `InvalidArgumentException` now gives a generic 422 message; only a `ValidationExceptionInterface` (RFC-011) gives the client its own message. The original stays its previous exception.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.

## [0.1.0-beta7] — 2026-11

**Theme: first release — compiled DTO normalizers and content negotiation (API-02).**

### Added
- Initial scaffold from `waffle-commons/component-template`: CI pipeline (Mago, Igor, PHPUnit,
  TruffleHog, SBOM, Psalm taint analysis), Dependabot, Mago zero-baseline configuration.
- **DTO normalizers (API-02, RFC-016).** `Serializer` turns `#[Dto]` objects into JSON and JSON request bodies
  into `#[Dto]` objects, always through the constructor so `set` hooks validate every value. It honours property
  hooks and asymmetric visibility, and handles backed enums, nested DTOs and `#[ListOf]` lists. It reads DTOs
  through `waffle-commons/utils`' `DtoShapeReader`, the reader the OpenAPI generator shares.
- `Compiler\NormalizerCompiler` — generates one reflection-free normalizer class per DTO plus an index
  (`NormalizerProviderInterface`), deterministic and Mago-clean. `Normalizer\ShapeNormalizerProvider` interprets
  the shapes by reflection for development; both run every check through `Normalizer\Payload` and agree byte
  for byte.
- `Json\JsonCodec` — bounded decoding (1 MiB and depth 64 by default) and UTF-8 encoding that keeps float fractions.
- Exceptions mapped by the error handler: `InvalidPayloadException` (422, with the field path such as
  `lines[2].quantity`), `MalformedPayloadException` (400), `PayloadTooLargeException` (413),
  `NormalizerException` (500), `NotAcceptableException` (406).
- `Command\CompileCommand` — `serializer:compile [--source=…] [--output=…] [--namespace=…]` scans for `#[Dto]`
  classes and writes their compiled normalizers atomically; it removes only the files a previous run generated.
- `Normalizer\CompiledNormalizerLoader` — the `WAFFLE_AOT=1` fast path: the compiled index, backed by the
  interpreted provider (`Normalizer\FallbackNormalizerProvider`) for any DTO the build did not cover; the
  interpreted provider, with a logged reason, whenever the flag is off or the build is missing or broken.
- `Middleware\ContentNegotiationMiddleware` — `Accept` negotiation for a JSON API (RFC 9110 precedence and
  weights): a request that rules JSON out gets a 406, every other response varies on `Accept`.
- `Serializer` implements the contracts' `DtoSerializerInterface`, through which the framework's argument
  resolver and response converter, and a queue driver, use it; every exception implements
  `SerializerExceptionInterface`. `serialize()` reports a value JSON cannot encode as a `NormalizerException`
  instead of a raw `JsonException`.

### Dependencies
- Requires `waffle-commons/utils` (the DTO-shape reader); the `mago guard` perimeter permits it.
- `psr/log`, `psr/http-message`, `psr/http-server-middleware` and `psr/http-server-handler` are direct
  requirements; `nyholm/psr7` is a development dependency for the component's own tests.
