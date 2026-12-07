<?php

declare(strict_types=1);

/**
 * Calculate PrestaShop version usage from Addons support threads. Without
 * --from, every thread the API returns is counted, however old; --to defaults
 * to the current date.
 *
 * Usage:
 *   PRESTASHOP_ADDONS_API_KEY='...' php prestashop-version-stats.php
 *   php prestashop-version-stats.php --api-key='...' --limit=100
 *   php prestashop-version-stats.php --from=2025-01-01 --to=2025-12-31
 */

const THREADS_ENDPOINT = 'https://api.addons.prestashop.com/request/seller/threads';

/** @return array{apiKey: string, limit: int, maxPages: int, reportStart: ?DateTimeImmutable, reportEnd: DateTimeImmutable} */
function options(array $argv): array
{
    $arguments = getopt('', ['api-key:', 'limit::', 'max-pages::', 'from:', 'to:']);
    $apiKey = $arguments['api-key'] ?? getenv('PRESTASHOP_ADDONS_API_KEY') ?: '';

    if ($apiKey === '') {
        fwrite(STDERR, "Missing API key. Set PRESTASHOP_ADDONS_API_KEY or pass --api-key.\n");
        exit(1);
    }

    $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : 100;
    $maxPages = isset($arguments['max-pages']) ? (int) $arguments['max-pages'] : 10000;

    if ($limit < 1 || $limit > 100 || $maxPages < 1) {
        fwrite(STDERR, "--limit must be between 1 and 100, and --max-pages must be positive.\n");
        exit(1);
    }

    $reportStart = isset($arguments['from'])
        ? dateOption((string) $arguments['from'], '--from', false)
        : null;
    $reportEnd = isset($arguments['to'])
        ? dateOption((string) $arguments['to'], '--to', true)
        : new DateTimeImmutable('now', new DateTimeZone('UTC'));

    if ($reportStart !== null && $reportStart > $reportEnd) {
        fwrite(STDERR, "--from must not be later than --to.\n");
        exit(1);
    }

    return [
        'apiKey' => $apiKey,
        'limit' => $limit,
        'maxPages' => $maxPages,
        'reportStart' => $reportStart,
        'reportEnd' => $reportEnd,
    ];
}

function dateOption(string $value, string $flag, bool $isEndDate): DateTimeImmutable
{
    $timezone = new DateTimeZone('UTC');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        fwrite(STDERR, "{$flag} must use the YYYY-MM-DD format.\n");
        exit(1);
    }

    return $isEndDate ? $date->setTime(23, 59, 59) : $date;
}

/** @return array<string, mixed> */
function apiRequest(string $apiKey, int $page, int $limit): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required. Install or enable php-curl.');
    }

    $url = THREADS_ENDPOINT . '?' . http_build_query([
        'sort' => 'DESC',
        'limit' => $limit,
        'page' => $page,
    ]);

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize cURL.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['api_key' => $apiKey]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
    ]);

    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($body === false) {
        throw new RuntimeException("Request failed: {$error}");
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("Threads API returned HTTP {$status}: " . substr($body, 0, 500));
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Threads API did not return a JSON object or array.');
    }
    if (isset($decoded['error'])) {
        throw new RuntimeException('Threads API error: ' . (is_scalar($decoded['error']) ? $decoded['error'] : json_encode($decoded['error'])));
    }

    return $decoded;
}

/** @return list<array<string, mixed>> */
function threadRows(array $response): array
{
    // The documented response is {"threads": {"data": [ ... ]}}. Keep
    // unwrapping known envelopes so that the rows below are individual
    // threads, not the single pagination object.
    for ($depth = 0; $depth < 3; ++$depth) {
        $unwrapped = false;
        foreach (['threads', 'data', 'results'] as $key) {
            if (isset($response[$key]) && is_array($response[$key])) {
                $response = $response[$key];
                $unwrapped = true;
                break;
            }
        }
        if (!$unwrapped) {
            break;
        }
    }

    $rows = [];
    foreach ($response as $row) {
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/** @return string|null */
function findValue(array $item, array $names): ?string
{
    foreach ($item as $key => $value) {
        if (is_string($key) && in_array(strtolower($key), $names, true) && is_scalar($value)) {
            return trim((string) $value);
        }
        if (is_array($value)) {
            $found = findValue($value, $names);
            if ($found !== null && $found !== '') {
                return $found;
            }
        }
    }
    return null;
}

function threadDate(array $thread): ?DateTimeImmutable
{
    $value = findValue($thread, ['date_add', 'created_at', 'created', 'date_created', 'thread_date', 'date']);
    if ($value === null || $value === '') {
        return null;
    }

    try {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    } catch (Exception) {
        return null;
    }
}

/** @return string|null Major/minor/patch PrestaShop version, for example "1.7.8". */
function normalizeVersion(?string $value): ?string
{
    if ($value === null || !preg_match('/(?:prestashop\s*)?v?(\d+)\.(\d+)(?:\.(\d+))?/i', $value, $matches)) {
        return null;
    }

    return isset($matches[3]) ? $matches[1] . '.' . $matches[2] . '.' . $matches[3] : $matches[1] . '.' . $matches[2];
}

/** @return string PrestaShop release family: 1.7 for legacy versions and 8, 9, etc. for current versions. */
function majorVersion(string $version): string
{
    $parts = explode('.', $version);
    return $parts[0] === '1' && isset($parts[1]) ? $parts[0] . '.' . $parts[1] : $parts[0];
}

$config = options($argv);
$cutoff = $config['reportStart'];
$reportEnd = $config['reportEnd'];
$versions = [];
$processedThreads = 0;
$missingVersion = 0;
$missingDate = 0;
$seenThreadIds = [];

try {
    for ($page = 1; $page <= $config['maxPages']; ++$page) {
        $rows = threadRows(apiRequest($config['apiKey'], $page, $config['limit']));
        if ($rows === []) {
            break;
        }

        $oldestDate = null;
        $newRows = 0;
        foreach ($rows as $thread) {
            $id = findValue($thread, ['id_community_thread', 'id_thread', 'thread_id', 'id']);
            if ($id !== null && isset($seenThreadIds[$id])) {
                continue;
            }
            if ($id !== null) {
                $seenThreadIds[$id] = true;
            }
            ++$newRows;

            $date = threadDate($thread);
            if ($date === null) {
                ++$missingDate;
                continue;
            }
            if ($oldestDate === null || $date < $oldestDate) {
                $oldestDate = $date;
            }
            if (($cutoff !== null && $date < $cutoff) || $date > $reportEnd) {
                continue;
            }

            ++$processedThreads;
            $version = normalizeVersion(findValue($thread, ['versionps', 'version_ps', 'prestashop_version', 'ps_version']));
            if ($version === null) {
                ++$missingVersion;
                continue;
            }
            $versions[$version] = ($versions[$version] ?? 0) + 1;
        }

        // Do not assume a short page is the last page: the Addons API can cap a
        // requested limit. A repeated page, an empty response, or a date older
        // than the reporting window is the reliable stopping condition. Without
        // --from there is no lower bound, so paging runs until the API runs out.
        if ($newRows === 0 || ($cutoff !== null && $oldestDate !== null && $oldestDate < $cutoff)) {
            break;
        }
    }
} catch (RuntimeException $exception) {
    fwrite(STDERR, "Error: {$exception->getMessage()}\n");
    exit(1);
}

$total = array_sum($versions);
if ($total === 0) {
    $window = $cutoff !== null
        ? "created between {$cutoff->format('Y-m-d')} and {$reportEnd->format('Y-m-d')}"
        : "created up to {$reportEnd->format('Y-m-d')}";
    fwrite(STDERR, "No valid versionps values found in threads {$window}.\n");
    exit(0);
}

uksort($versions, static fn (string $left, string $right): int => version_compare($right, $left));
echo "Detailed versions:\n";
foreach ($versions as $version => $count) {
    printf("PS %s: %.1f%% (%d)\n", $version, $count / $total * 100, $count);
}

$majorVersions = [];
foreach ($versions as $version => $count) {
    $major = majorVersion($version);
    $majorVersions[$major] = ($majorVersions[$major] ?? 0) + $count;
}
uksort($majorVersions, static fn (string $left, string $right): int => version_compare($right, $left));

echo "\nMajor versions:\n";
foreach ($majorVersions as $version => $count) {
    printf("PS %s: %.1f%% (%d)\n", $version, $count / $total * 100, $count);
}

fwrite(STDERR, sprintf(
    "\nBased on %d threads with versionps values from %s through %s (%d without versionps, %d without a readable date).\n",
    $total,
    $cutoff?->format('Y-m-d') ?? 'the oldest available thread',
    $reportEnd->format('Y-m-d'),
    $missingVersion,
    $missingDate
));
