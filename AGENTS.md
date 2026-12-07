# Repository rules

The rules of this repository: a change that breaks one of them is not done.

## Size of source files

- No source file over about 600 lines. A file that reaches the limit is decomposed along its
  responsibilities, not cut in two. An exception is allowed only where justified, and the
  justification is stated in a comment at the top of the file.
- Generated files (`src/Schema/`) and the vendored schema (`resources/schema/`) are exempt.
- Two files predate this rule and are over the limit, to be decomposed rather than extended:
  `tools/generate-schema.php` and `tests/Unit/Transport/ProcessTransportTest.php`.

## Gates

- `make ci-stable` and `make ci-lowest` are both green before anything is pushed. Each runs
  Composer, PHP-CS-Fixer, PHPStan, PHPUnit, Deptrac and the generated-schema check on one
  dependency set, the highest then the lowest. `make cs` rewrites files: commit what it changes.

## Generated code

- Nothing under `src/Schema/` is edited by hand. Change `tools/generate-schema.php`, run `make
  generate`, and keep `make check-generated` green: the code is generated from the vendored schema.

## Tests

- Tests are deterministic: no sleeps, no polling of the clock or the file system. They wait through
  futures and log records (`tests/Support/`) for what a process or a peer still has to write. The
  waits left in `StreamTransportTest`, `ConnectionTest` and `flooding.php` are removed when touched.

## Layers

- Declared in `deptrac.yaml`, checked by `make deptrac`: `Schema`, `JsonRpc`, `Transport`, `Agent`,
  `Client`, and the external `Amp` and `PsrLog`. `Agent` and `Client` are independent: neither
  depends on the other. What both need goes into `JsonRpc` or a layer below it.

## Commits

- Commits are signed. If the passphrase prompt fails twice, stop and report: never commit unsigned.
