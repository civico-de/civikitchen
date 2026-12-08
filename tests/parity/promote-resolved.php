<?php

declare(strict_types=1);

/**
 * Every moving tag points at a tested, resolved digest of its own candidates,
 * and the scan reports on that digest without gating it. Every promote job
 *  - runs only on success (no always(), cancelled() or failure() in its `if`);
 *  - directly needs the merge-manifest.yml call of its chain and promotes
 *    `fromJSON(needs.<merge>.outputs.digests)[matrix.<key>]` over its tags;
 *  - never names the candidate tag (github.sha), which another run can overwrite;
 *  - does not wait for a scan-images.yml call, directly or transitively;
 *  - has its candidates scanned: a scan-images.yml call needs that merge, with
 *    the same `tags`, `prefix` and `package` and the merge's `digests`.
 *
 * Usage: php promote-resolved.php <workflow.yml> [<workflow.yml> ...]
 */

require_once __DIR__ . '/workflow-jobs.php';

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "usage: promote-resolved.php <workflow.yml> ...\n");
    exit(2);
}

/** @return list<string> */
function ck_needs(array $job): array
{
    return array_values(array_map('strval', (array) ($job['needs'] ?? [])));
}

function ck_calls(array $job, string $workflow): bool
{
    return is_string($job['uses'] ?? null) && str_ends_with($job['uses'], '/' . $workflow);
}

/**
 * One spelling per tag list: a YAML list or JSON literal becomes its JSON, an
 * expression its context path without the fromJSON/toJSON wrappers.
 */
function ck_tag_list(mixed $value): string
{
    if (is_array($value)) {
        return json_encode(array_values($value), JSON_THROW_ON_ERROR);
    }
    $text = trim((string) $value);
    if (preg_match('/^\$\{\{(.*)\}\}$/s', $text, $m) === 1) {
        return (string) preg_replace('/\s+|fromJSON|toJSON|[()]/', '', $m[1]);
    }
    $decoded = json_decode($text, true);

    return is_array($decoded) ? json_encode(array_values($decoded), JSON_THROW_ON_ERROR) : $text;
}

/** @return array{string, string, string} tags, prefix and GHCR package */
function ck_call_set(array $job): array
{
    $with = (array) ($job['with'] ?? []);

    return [ck_tag_list($with['tags'] ?? ''), (string) ($with['prefix'] ?? ''), (string) ($with['package'] ?? 'civikitchen')];
}

$problems = [];
foreach ($files as $file) {
    $jobs = ck_jobs_parsed($file);
    $promotes = array_filter(array_keys($jobs), static fn (string $id): bool => str_starts_with($id, 'promote'));
    if ($promotes === []) {
        $problems[] = "$file: no promote job found";
    }
    foreach ($promotes as $promote) {
        $job = $jobs[$promote];
        $fail = static function (string $why) use (&$problems, $file, $promote): void {
            $problems[] = "$file: job '$promote' $why";
        };

        if (preg_match('/\b(always|cancelled|failure)\s*\(/', ck_scalar_text($job['if'] ?? '')) === 1) {
            $fail('can run after a failed test (its `if` uses always(), cancelled() or failure())');
        }

        $seen = [];
        $queue = ck_needs($job);
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id]) || !isset($jobs[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (ck_calls($jobs[$id], 'scan-images.yml')) {
                $fail("waits for the scan '$id'; the scan reports and does not gate");
            }
            array_push($queue, ...ck_needs($jobs[$id]));
        }

        $text = ck_job_text($job);
        if (preg_match('/github\.sha|GITHUB_SHA/', $text) === 1) {
            $fail('names the candidate tag (github.sha) instead of the resolved digest');
        }
        $lookup = '/fromJSON\(needs\.([A-Za-z0-9_-]+)\.outputs\.digests\)\[matrix\.([A-Za-z0-9_-]+)\]/';
        if (preg_match_all($lookup, $text, $m, PREG_SET_ORDER) === 0) {
            $fail('does not promote the digests its merge resolved');
            continue;
        }
        $matrix = (array) ($job['strategy']['matrix'] ?? []);
        foreach ($m as [, $merge, $key]) {
            if (!in_array($merge, ck_needs($job), true) || !isset($jobs[$merge]) || !ck_calls($jobs[$merge], 'merge-manifest.yml')) {
                $fail("reads digests from '$merge', which is not a merge-manifest.yml call it directly needs");
                continue;
            }
            if (ck_tag_list($matrix[$key] ?? '') !== ck_call_set($jobs[$merge])[0]) {
                $fail("iterates matrix.$key, which is not the tag list '$merge' merged");
            }
            $scanned = false;
            foreach ($jobs as $scan) {
                $digests = trim(ck_scalar_text(((array) ($scan['with'] ?? []))['digests'] ?? ''));
                $scanned = $scanned || (ck_calls($scan, 'scan-images.yml')
                    && in_array($merge, ck_needs($scan), true)
                    && ck_call_set($scan) === ck_call_set($jobs[$merge])
                    && preg_match('/^\$\{\{\s*needs\.' . preg_quote($merge, '/') . '\.outputs\.digests\s*\}\}$/', $digests) === 1);
            }
            if (!$scanned) {
                $fail("promotes candidates of '$merge' that no scan reports on");
            }
        }
    }
}

foreach ($problems as $problem) {
    fwrite(STDERR, "$problem\n");
}
exit($problems === [] ? 0 : 1);
