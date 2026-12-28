<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;

interface ExecutionChannel
{
    /** No provider writes. Return a complete, owner-visible preview and a frozen, credential-free payload. */
    public function prepare(Customer $business, array $binding, array $input): array;

    /** Recheck the snapshot, call $beforeWrite immediately before each mutation, then return a verified reference and safe summary. */
    public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array;
}
