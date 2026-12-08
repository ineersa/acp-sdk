# Upgrading

## Unreleased

### A nullable property can hold `JsonNull::VALUE`

A generated class types a property that the schema lets be omitted and be `null` as
`T|JsonNull|null`. `null` is an omitted member, as before. `JsonNull::VALUE` is a `null` the peer
wrote: `fromArray()` keeps it, and `jsonSerialize()` writes it as `null` again. Before, such a
`null` was read as an omitted member and went back out as no member at all.

This breaks code that reads values built by `fromArray()`:

- `null !== $value->title` no longer means "there is a title". It holds for a `null` the peer wrote
  as well. Ask for what the property holds instead: `$value->title instanceof SomeClass` or
  `\is_string($value->title)` for a value, and `$value->wasNull('title')` for a `null` the peer wrote.
- a nullable property used as a string, a list or a map without such a check fails at run time
  when a peer writes `null` where it did not before.
- under PHPStan, every read of one of these properties sees `JsonNull` in its type.

Code that builds values itself is not affected unless it chooses to be: `new X(title: null)` still
omits the member, and `new X(title: JsonNull::VALUE)` writes `"title": null`.

`CancelRequestNotification::$requestId` is required now, as the schema requires it:
`new CancelRequestNotification()` without the argument is an `ArgumentCountError` (it wrote `{}`),
`new CancelRequestNotification(requestId: null)` writes `{"requestId": null}`, and
`CancelRequestNotification::fromArray([])` throws.

The README says more, under "Omitted and null".
