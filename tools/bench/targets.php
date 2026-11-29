<?php

declare(strict_types=1);

/*
 * The performance targets, by subject: what each run's table compares the p99 with. They're reported, not
 * gated: a subject over its target at a release needs a line in the release notes.
 */
return [
    'DecisionBench::benchCachedDecision' => ['p99' => 1000, 'requirement' => 'a cached decision, p99 < 1 ms'],
    'DecisionBench::benchUncachedDecision' => ['p99' => 5000, 'requirement' => 'uncached, p99 < 5 ms; measured on role inheritance'],
    'DecisionBench::benchDelegatedDecision' => ['p99' => 5000, 'requirement' => 'uncached under a chain of three delegations, p99 < 5 ms'],
    'SignInBench::benchPasskeySignIn' => ['p99' => 50000, 'requirement' => 'the passkey sign-in endpoints < 50 ms'],
];
