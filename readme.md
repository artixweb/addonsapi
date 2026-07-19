# Generate PrestaShop version usage stats

## Usage

`prestashop-version-stats.php` requests every page of seller threads in descending
date order, considers threads created from 1 January 2024 through the current date, reads their
`versionps` values, and prints two summaries: a detailed major/minor/patch
breakdown (for example, `1.7.1` and `1.7.2` are separate), followed by release
families. The family summary groups legacy `1.x` releases as `1.7`, `1.6`, etc.,
and current releases as `8`, `9`, etc. It sends the API key in the POST body as
required by the Seller API.

Store the API key outside this repository and run:

```sh
PRESTASHOP_ADDONS_API_KEY='your-new-api-key' php prestashop-version-stats.php
```

The default period is 1 January 2024 through the current date. Override either
boundary with UTC calendar-date flags, for example:

```sh
PRESTASHOP_ADDONS_API_KEY='your-new-api-key' php prestashop-version-stats.php --from=2025-01-01 --to=2025-12-31
```

The script also accepts `--limit=100` and `--max-pages=10000` if needed. It
reports threads missing a readable date or `versionps` value on standard error,
and includes the number of threads behind each percentage on standard output.
