<?php

namespace App\Services\Media;

class CatalogBatchOperations
{
    public function __construct(
        private readonly CatalogMediaMigrationService $migration,
        private readonly CatalogCloudinaryVerificationService $verification,
    ) {}

    /** @return array<string, mixed> */
    public function migrate(int $limit, int $fromId, int $toId, bool $dryRun): array
    {
        return $this->migration->execute(limit: $limit, fromId: $fromId, toId: $toId, dryRun: $dryRun);
    }

    /** @return array<string, mixed> */
    public function verify(int $limit, int $fromId, int $toId): array
    {
        return $this->verification->execute(limit: $limit, fromId: $fromId, toId: $toId);
    }
}
