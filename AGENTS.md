# Repository rules

The rules of this repository: a change that breaks one of them is not done.

## Size of source files

- No source file over about 600 lines. A file that reaches the limit is decomposed along its
  responsibilities, not cut in two. An exception is allowed only where justified, and the
  justification is stated in a comment at the top of the file.
- Generated files (`src/Schema/`) and the vendored schema (`resources/schema/`) are exempt.

## Gates

- `make ci-stable` and `make ci-lowest` are both green before anything is pushed. Each runs
  Composer, PHP-CS-Fixer, PHPStan, PHPUnit, Deptrac and the generated-schema check on one
  dependency set, the highest then the lowest. `make cs` rewrites files: commit what it changes.

## Generated code

- Nothing under `src/Schema/` is edited by hand. Change the generator under `tools/Generator/`, run
  `make generate`, and keep `make check-generated` green: the code is generated from the vendored schema.

## Tests

- Tests are deterministic: no sleeps, no polling of the clock or the file system. They wait through
  futures and log records (`tests/Support/`) for what a process or a peer still has to write. The
  waits left in `StreamTransportTest`, `ConnectionTest` and `flooding.php` are removed when touched.
- Any scratch, fuzz, differential or benchmark script runs with a hard memory cap and a time cap: `php -d memory_limit=1G`
  (raised only on the user's word), under `timeout`, cases streamed and not accumulated, never unattended without both caps.

## Examples

- `examples/` is checked by hand, not by the gates, and is exempt from the rule that every sample of the docs is executed
  by a test; the gates must not come to need its dependencies.

## Layers

- Declared in `deptrac.yaml`, checked by `make deptrac`: `JsonNull`, `Schema`, `JsonRpc`, `Transport`, `Agent`,
  `Client`, and the external `Amp`, `PsrLog` and `OpisJsonSchema`. `JsonNull` is the marker of an explicit null on
  the wire, which only `Schema` uses. `Agent` and `Client` are independent: neither depends on the other. What both
  need goes into `JsonRpc` or a layer below it.
- The schema generator under `tools/Generator/` has `GeneratorSupport`, `GeneratorModel`,
  `GeneratorInterpret` and `GeneratorRender`, and `Generator` for the run and its input and output.
  `GeneratorRender` depends on the model, on nothing that interprets the schema.
- `WireFixtures`, the tool that fetches the wire fixtures under `tests/Fixtures/wire/`, uses the generator's
  support and its `Writer`, the external `OpisJsonSchema`, and nothing else under `tools/`.

## Commits

- Commits are signed. If the passphrase prompt fails twice, stop and report: never commit unsigned.
