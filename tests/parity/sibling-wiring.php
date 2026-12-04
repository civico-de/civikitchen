<?php

declare(strict_types=1);

/**
 * Every compose-booting job of the shared extension CI layers the sibling
 * override onto its `up` and runs the private-deps steps that produce it. A job
 * reading `sibling_repo` checks out through that action, which names the
 * directory after the extension key where ArchitectureTest and the bootstrap look.
 *
 * Usage: php sibling-wiring.php <workflow.yml> [<workflow.yml> ...]
 */

require_once __DIR__ . '/workflow-jobs.php';

/** The paths the action's sibling-build steps read from its own checkout. */
const CK_SIBLING_BUILD_PATHS = ['toolbelt/bin', 'toolbelt/lib', 'toolbelt/ckconform/bin', 'toolbelt/ckconform/src', 'packages'];

/**
 * What a private-deps job lacks for the siblings' declared builds: the policy
 * reader in its civikitchen checkout and the Node the build runs on.
 *
 * @return list<string>
 */
function ck_sibling_build_gaps(array $job): array
{
    $gaps = [];
    $sparse = null;
    foreach ($job['steps'] ?? [] as $step) {
        if (!is_array($step)) {
            continue;
        }
        $uses = (string) ($step['uses'] ?? '');
        if (str_starts_with($uses, 'actions/checkout@') && ($step['with']['path'] ?? '') === '.civikitchen-siblings/ci') {
            $sparse = preg_split('/\s+/', trim((string) ($step['with']['sparse-checkout'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (str_contains($uses, '/private-deps') && trim((string) ($step['with']['node_version'] ?? '')) === '') {
            $gaps[] = 'runs the private-dependency steps without node_version';
        }
    }
    if ($sparse !== null && $sparse !== [] && array_diff(CK_SIBLING_BUILD_PATHS, $sparse) !== []) {
        $gaps[] = 'checks civikitchen out without ' . implode(', ', array_diff(CK_SIBLING_BUILD_PATHS, $sparse));
    }

    return $gaps;
}

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "usage: sibling-wiring.php <workflow.yml> ...\n");
    exit(2);
}

$problems = [];
foreach ($files as $file) {
    foreach (ck_jobs_parsed($file) as $job => $definition) {
        $text = ck_job_text($definition);
        // The private-deps steps are recognized by the action they run, not by
        // the job text: a comment naming the action is not a step that uses it.
        $usesPrivateDeps = false;
        foreach (ck_job_uses($definition) as $uses) {
            if (str_contains($uses, '/private-deps')) {
                $usesPrivateDeps = true;
                break;
            }
        }

        if ($usesPrivateDeps) {
            foreach (ck_sibling_build_gaps($definition) as $gap) {
                $problems[] = "$file: job '$job' $gap";
            }
        }

        if (str_contains($text, 'inputs.sibling_repo') && !$usesPrivateDeps) {
            $problems[] = "$file: job '$job' uses sibling_repo without the private-dependency steps";
        }

        // Only a job that brings a stack UP installs the extension.
        if (!ck_job_boots($definition)) {
            continue;
        }
        if (!$usesPrivateDeps) {
            $problems[] = "$file: job '$job' boots a stack without the private-dependency steps";
        }
        // The release pins it stages are read from civikitchen.yaml at run time,
        // so no expression over the inputs can know whether the step is needed.
        foreach (ck_action_steps($definition, 'private-deps') as $step) {
            if (array_key_exists('if', $step)) {
                $problems[] = "$file: job '$job' gates the private-dependency steps with if:";
            }
        }
        // A stack-up step takes the override among its `overrides`; a raw boot
        // layers it itself. Later raw `up`s reuse the stack-up's file list.
        $stackUps = ck_action_steps($definition, 'stack-up');
        foreach ($stackUps as $step) {
            if (!ck_expression_reads(ck_scalar_text($step['with']['overrides'] ?? null), 'steps.deps.outputs.sibling_override')) {
                $problems[] = "$file: job '$job' runs stack-up without the sibling override";
            }
        }
        if ($stackUps === [] && !str_contains($text, 'CK_SIBLING_OVERRIDE')) {
            $problems[] = "$file: job '$job' boots a stack without layering CK_SIBLING_OVERRIDE";
        }
    }
}

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "$problem\n");
    }
    exit(1);
}

exit(0);
