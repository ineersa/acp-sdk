# Schema and wire fixtures

The value objects under `src/Schema/` are generated, and the tests also read what upstream wrote. Both start from
the vendored schema.

## Generated code

`src/Schema/` is generated; never edit it by hand.

| Command | Purpose |
| --- | --- |
| `php tools/generate-schema.php` or `make generate` | regenerate `src/Schema/` from `resources/schema/v1/schema.json` |
| `php tools/generate-schema.php --check` or `make check-generated` | exit with 1 when the generated code is stale (run in CI) |
| `php tools/fetch-schema.php schema-vX.Y.Z` or `make fetch-schema tag=schema-vX.Y.Z` | vendor another schema release |

That the committed code is what the generator gives is `GeneratedCodeTest::testGeneratedCodeIsUpToDate`, and that
the check mode fails on a stale file is `GeneratedCodeTest::testCheckModeFailsOnStaleFile`. Each DTO carries the
name and the side of its method (`GeneratedCodeTest::testMethodDtosCarryTheNameAndTheSideOfTheirMethod`).

The vendored schema lives in `resources/schema/v1/` (`schema.json`, `meta.json`
and the upstream `LICENSE`); `source.json` next to them records the tag, the
commit and the SHA-256 of each file (`VendoredSchemaTest::testVendoredFilesMatchRecordedChecksums`,
`VendoredSchemaTest::testSourceRecordsAnUpstreamRelease`). Generation works offline from this copy.

The generator lives under `tools/Generator/`: `Model/` is what the schema says, `Interpret/` turns a
schema document into the model and `Render/` turns the model into PHP. `tools/generate-schema.php`
only runs it; it needs the development dependencies installed (`composer install`), because its
classes are autoloaded through the `autoload-dev` section of `composer.json`.

The generator handles the patterns the schema uses and refuses the rest by name: a document it cannot read ends
the run with a `RuntimeException` naming the definition (`GeneratorRejectionTest`), and a definition that refers
back to itself through a reference is refused instead of recursing until the memory is gone
(`GeneratorCycleTest`). The model keeps apart what the schema keeps apart, requiredness, nullability and the
tolerance of a property (`GeneratorModelTest`), and what a union's members are and in which order
(`UnionDispatchTest::testTheUnionsOfEachKindAreTheOnesPinned`).

To upgrade: run `make fetch-schema tag=schema-vX.Y.Z`, then `make generate`, review
the diff and commit the schema and the generated code together.

## Wire fixtures

`tests/Fixtures/wire/` holds the messages and values of the
Agent Client Protocol's documentation, of the schema crate's v1 tests and of its schema tests, taken from
the commit `resources/schema/v1/source.json` names and not edited. Two manifests say of each where it
comes from, what upstream states of it and what the vendored schema says; `NOTICE` says how they were
taken.

- `manifest.json` is written by the fetch tool. It holds the fixtures of the documentation pages
  (`docs/`) and of the schema tests' scope table (`scope/`).
- `frozen.json` is kept by hand. It holds those of the schema crate's tests (`rust/` and `dispatch/`),
  which were taken once at commit `065b579`. A later schema update adds or corrects them by hand,
  against upstream; no tool writes there.
- The `scope/` fixtures are constants restated by hand from one table of the Node schema tests. The
  fetch refuses to write when upstream's lines of that table have changed (`Scope::AS_READ`).

That each fixture is listed once and hashes as recorded, that each manifest names the commit the schema is pinned
to, and that the counts are the ones read at this pin, is `WireFixtureSetTest::testEveryFixtureIsListedOnceAndHashesAsRecorded`,
`WireFixtureSetTest::testEachManifestNamesTheCommitTheSchemaIsPinnedTo` and
`WireFixtureSetTest::testTheCountsAreTheOnesReadAtThisPin`; that the vendored schema gives each the verdict the
manifest records is `WireFixtureSchemaTest`.

`tests/Support/WireDifferences.php` lists every fixture the SDK reads differently today, with its
cause, to be fixed by a later change or by design, and with every difference: what the SDK writes back
differs from what went in exactly where the list says, and nowhere else. When a fix makes one of its
entries false, a test fails until the entry is deleted. That a fixture is read as upstream and the schema say it
is, and that every listed fixture shows exactly its differences, is
`WireFixtureReadTest::testAValueIsReadAsUpstreamAndTheSchemaSayItIs`.

After a re-pin, run `php tools/fetch-wire-fixtures.php` or `make fetch-wire-fixtures`; it needs the
network. It refreshes `docs/` and `scope/` and leaves everything else alone. It stops before writing
anything when the tree lacks a source (the documentation pages or the licence), when the tree is not
the pinned commit's where the pin is a hash, or when the Node scope table it reads is not the one it
read.
