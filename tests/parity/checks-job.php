<?php

declare(strict_types=1);

/**
 * The scans of the extension CI's `checks` job run although an earlier check
 * failed, but not without their checkout or tool.
 *
 * Usage: php checks-job.php <workflow.yml>
 */

require_once __DIR__ . '/workflow-jobs.php';

$file = $argv[1] ?? '';
$steps = ck_jobs_parsed($file)['checks']['steps'] ?? [];
$required = [
    'Install osv-scanner' => 'toolbelt',
    'Scan lockfiles for known vulnerabilities (osv-scanner)' => 'install-osv',
    'Install trivy' => 'toolbelt',
    'Scan repository source for secrets (trivy)' => 'install-trivy',
];

$problems = [];
$earlier = [];
$found = [];
foreach ($steps as $step) {
    $name = (string) ($step['name'] ?? '');
    if (isset($required[$name])) {
        $found[$name] = true;
        $needs = $required[$name];
        if (($step['if'] ?? '') !== "\${{ !cancelled() && steps.$needs.outcome == 'success' }}") {
            $problems[] = "step '$name' does not run whenever '$needs' succeeded";
        }
        if (!in_array($needs, $earlier, true)) {
            $problems[] = "step '$name' has no earlier step with the id '$needs'";
        }
        if (($step['continue-on-error'] ?? false) !== false) {
            $problems[] = "step '$name' cannot fail the job";
        }
    }
    $earlier[] = (string) ($step['id'] ?? '');
}
foreach (array_diff_key($required, $found) as $name => $needs) {
    $problems[] = "step '$name' is missing";
}

foreach ($problems as $problem) {
    fwrite(STDERR, "$file: $problem\n");
}
exit($problems === [] ? 0 : 1);
