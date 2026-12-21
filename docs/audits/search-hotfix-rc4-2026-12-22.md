# Search hotfix audit v1.33.26-rc.4

## Root cause

`SearchController::index()` and `suggest()` passed `Request::input('q')` directly into string APIs. Laravel's `ConvertEmptyStringsToNull` can produce `null` for an empty query. Query arrays also remain arrays. `ProductSearchService::normalizeQuery()` requires `string`, so invalid input reached a strict type boundary and produced HTTP 500.

Evidence is in [SearchController.php](../../app/Http/Controllers/SearchController.php) and [ProductSearchService.php](../../app/Services/Search/ProductSearchService.php). Routes are public GET routes in [routes/web.php](../../routes/web.php). Web middleware includes the normal request transformation stack from the Laravel application bootstrap.

## Fix

Both controller actions now accept only a string query value at the HTTP boundary. `null`, arrays and nested arrays become an empty string. The service contract remains `normalizeQuery(string $q)`, so valid callers and Vietnamese normalization remain unchanged. No database schema, migration, seed, configuration or Production data changed.

## Tests

Targeted command

```text
APP_ENV=testing APP_KEY=<testing-only-key> php artisan test --filter SearchControllerInputContractTest|ProductSearchUxTest|SearchFilterIntegrationTest
```

Result was **8 tests passed, 29 assertions**.

Coverage includes missing `q`, empty `q`, whitespace, array, nested array, valid Vietnamese search, max-length search page, valid autocomplete and overlong autocomplete.

The test database uses SQLite `:memory:` through PHPUnit `RefreshDatabase`. No Production database was used.

## Release status

The hotfix worktree starts at Production SHA `790d1f0b05b4179734108a7fdb0c0d7535af69a4` on branch `hotfix/search-null-q`. The proposed candidate version is `1.33.26-rc.4`. Local hotfix commit is `960d7d7f783e5fc4eb2a886e909fcac306b1f28a`. No tag, push or deployment has been performed.

## Remaining verification

Full PHPUnit passed with 1,002 cases, 1,000 passed and 2 conditional skips. The targeted search contract passed 8 tests and 29 assertions. A dedicated browser search smoke is not present in this RC3 tree, so the HTTP contract tests are the executed coverage for this hotfix. Production Maintenance and worker state must be checked by the operator before applying a tagged release.
