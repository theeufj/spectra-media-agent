<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;

interface RunnableAgent extends AgentRole
{
    /** Collect evidence outside the transaction. Only the worker publishes results.
     * @return array{title: string, summary: string, metrics: list<array{label:string,value:string}>, findings: list<array{title:string,detail:string,recommendation:string,severity:string}>}
     */
    public function run(AgentHire $hire, AgentWorkItem $item): array;
}
