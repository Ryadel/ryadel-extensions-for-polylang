# Ryadel Extensions for Polylang

A useful set of extensions for the free version of [Polylang](https://wordpress.org/plugins/polylang/):

- **REST API**: `lang` and `translations` fields on the core endpoints of posts and terms, a `lang` filter on
  collections, a post created together with its translations in a single request, and the translation status of the
  site.
- **Inactive languages**: hide a language from visitors while you are still translating it.
- **Per-language blocks**: show a block only in some languages, so that a single header, footer or navigation works
  for every language in block themes.

When Polylang Pro is active, the features it already provides are turned off.

## Idempotent REST requests

`POST /wp-json/ryadel-extensions-for-polylang/v1/posts` optionally accepts an `Idempotency-Key` header. When supplied,
generate a unique key for each translation group and reuse it with the identical request body on retries. Successful
responses are replayed for 30 days. While a request is processing or has a cached success, reusing its key with a
different body returns `409 Conflict`; a concurrent request with the same key also returns `409 Conflict` and should be
retried later. Errors that roll back cleanly release the key, allowing the request to be retried or corrected. A stale
or unexpectedly failed request is blocked for manual reconciliation rather than being run again and potentially
creating duplicates. Requests without the header retain the previous non-idempotent behavior.

This feature was contributed by Bona Fide NGO.

> **Status:** in development, not released yet.

## Requirements

WordPress 6.8 or later, PHP 7.4 or later, Polylang 3.9.2 or later.

## License

[GPLv2 or later](license.txt).

Ryadel Extensions for Polylang is developed by [Ryadel](https://www.ryadel.com/) and is not affiliated with Polylang or
WP SYNTEX.
