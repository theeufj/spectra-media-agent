<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

interface CloudProvider
{
    public function configured(): bool;

    public function authorize(string $state, string $verifier): string;

    public function exchange(string $code, string $verifier): array;

    public function renew(array $credentials): array;

    /** @return array{items:list<array{id:string,title:string,folder:bool}>,cursor:?string} */
    public function browse(array $credentials, string $query, ?string $folder, ?string $cursor): array;

    /** @return array{filename:string,bytes:string} */
    public function download(array $credentials, string $id): array;
}
