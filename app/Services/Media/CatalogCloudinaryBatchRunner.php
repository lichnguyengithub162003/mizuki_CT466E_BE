<?php

namespace App\Services\Media;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class CatalogCloudinaryBatchRunner
{
    private const LOG_OWNER = 'mizuki_catalog_cloudinary_batch_runner_v1';

    public function __construct(
        private readonly CatalogBatchOperations $operations,
        private readonly ?string $lockPath = null,
    ) {}

    /** @return array{batches: list<array<string, int>>, next_from_id: int, dry_run_only: bool, finalized?: bool} */
    public function run(
        int $fromId,
        int $toId,
        int $batchSize,
        bool $dryRunOnly,
        int $maxBatches,
        int $maxBytes,
        string $checkpointPath,
        string $logPath,
        bool $resume,
        bool $recoverInflight = false,
        ?int $finalizeInflightExpectedImages = null,
    ): array {
        if ($fromId < 1 || $toId < $fromId || $toId >= PHP_INT_MAX - 100 || $batchSize < 1 || $batchSize > 100
            || $maxBatches < 1 || $maxBatches > 10 || $maxBytes < 1 || $maxBytes > 10 * 1024 * 1024 * 1024
            || ($finalizeInflightExpectedImages !== null && $finalizeInflightExpectedImages < 1)) {
            throw new InvalidArgumentException('Invalid range or safety limit (batch-size 1-100, max-batches 1-10, max-bytes 1-10737418240).');
        }

        $checkpointPath = $this->checkedPath($checkpointPath);
        $logPath = $this->checkedLogPath($logPath);
        $lockPath = $this->checkedPath($this->lockPath ?? storage_path('app/catalog-cloudinary-runner.lock'));
        if ($checkpointPath === $logPath || $checkpointPath.'.inflight' === $logPath
            || $lockPath === $logPath || $lockPath === $checkpointPath || $lockPath === $checkpointPath.'.inflight') {
            throw new InvalidArgumentException('Checkpoint and log paths must be distinct.');
        }

        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Runner lock could not be opened.');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another catalog batch runner is active for this checkpoint.');
            }

            return $this->runLocked($fromId, $toId, $batchSize, $dryRunOnly, $maxBatches, $maxBytes, $checkpointPath, $logPath, $resume, $recoverInflight, $finalizeInflightExpectedImages);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{batches: list<array<string, int>>, next_from_id: int, dry_run_only: bool, finalized?: bool} */
    private function runLocked(
        int $fromId,
        int $toId,
        int $batchSize,
        bool $dryRunOnly,
        int $maxBatches,
        int $maxBytes,
        string $checkpointPath,
        string $logPath,
        bool $resume,
        bool $recoverInflight,
        ?int $finalizeInflightExpectedImages,
    ): array {
        $finalizing = $finalizeInflightExpectedImages !== null;
        try {
            $inflight = $this->readCheckpoint($checkpointPath.'.inflight');
        } catch (Throwable $exception) {
            if (! $finalizing) {
                throw $resume
                    ? new RuntimeException('Resume preflight: in-flight marker read or checksum failed.', 0, $exception)
                    : $exception;
            }
            throw new RuntimeException('Finalize preflight: in-flight marker read or checksum failed.', 0, $exception);
        }
        if ($inflight !== null && ! $recoverInflight && ! $finalizing) {
            throw new RuntimeException('An incomplete live batch exists; manual reconciliation is required before resume.');
        }
        if ($recoverInflight && ($inflight === null || ! $resume || $dryRunOnly || $maxBatches !== 1)) {
            throw new RuntimeException('In-flight recovery requires its marker, --resume, --apply and exactly one batch.');
        }
        if ($finalizing && ($inflight === null || ! $resume || ! $dryRunOnly || $recoverInflight || $maxBatches !== 1)) {
            throw new RuntimeException('In-flight finalization requires its marker, --resume, no --apply and exactly one batch.');
        }
        try {
            $checkpoint = $this->readCheckpoint($checkpointPath);
        } catch (Throwable $exception) {
            if (! $finalizing) {
                throw $resume
                    ? new RuntimeException('Resume preflight: checkpoint read or checksum failed.', 0, $exception)
                    : $exception;
            }
            throw new RuntimeException('Finalize preflight: checkpoint read or checksum failed.', 0, $exception);
        }
        $firstBatchRecovery = $recoverInflight && $checkpoint === null;
        if ($resume !== ($checkpoint !== null) && ! $firstBatchRecovery) {
            throw new RuntimeException($resume ? 'No checkpoint exists to resume.' : 'Checkpoint exists; use --resume after reviewing it.');
        }
        if ($checkpoint !== null) {
            if (($checkpoint['from_id'] ?? null) !== $fromId || ($checkpoint['to_id'] ?? null) !== $toId
                || ($checkpoint['batch_size'] ?? null) !== $batchSize || ($checkpoint['state'] ?? null) !== 'completed') {
                throw new RuntimeException('Checkpoint scope differs or a batch is incomplete; manual reconciliation is required.');
            }
            $cursor = $checkpoint['next_from_id'] ?? null;
            if (! is_int($cursor) || $cursor <= $fromId || $cursor > $toId + 1
                || (($cursor - $fromId) % $batchSize !== 0 && $cursor !== $toId + 1)) {
                throw new RuntimeException('Checkpoint cursor is invalid.');
            }
            $lastFrom = $checkpoint['last_from_id'] ?? null;
            $lastTo = $checkpoint['last_to_id'] ?? null;
            if (! is_int($lastFrom) || ! is_int($lastTo) || $lastTo + 1 !== $cursor
                || $lastFrom < $fromId || $lastTo > $toId || $lastTo - $lastFrom >= $batchSize
                || ($lastFrom - $fromId) % $batchSize !== 0) {
                throw new RuntimeException('Checkpoint batch bounds are invalid.');
            }

            // A completed checkpoint is trusted for progress only after its last batch still verifies.
            $previous = [];
            try {
                $previous = $this->operations->verify($batchSize, $lastFrom, $lastTo);
                $this->assertVerification($previous, null);
                if (($previous['products_inspected'] ?? null) !== ($checkpoint['verified_products'] ?? null)
                    || ($previous['images_inspected'] ?? null) !== ($checkpoint['verified_images'] ?? null)
                    || ($previous['cloudinary_references'] ?? null) !== ($checkpoint['verified_cloudinary'] ?? null)) {
                    throw new RuntimeException('Previously completed batch no longer matches its checkpoint.');
                }
            } catch (Throwable $exception) {
                try {
                    $this->log($logPath, 'previous_batch_verification_failed', $lastFrom, $lastTo, $previous, 'previous_batch_verification');
                } catch (Throwable $logException) {
                    throw new RuntimeException('Resume preflight: failure diagnostic log write failed.', 0, $logException);
                }
                if (! $finalizing) {
                    throw new RuntimeException('Resume preflight: previous batch verification failed.', 0, $exception);
                }
                throw new RuntimeException('Finalize preflight: previous batch verification failed.', 0, $exception);
            }
            try {
                $this->log($logPath, 'resume_verified', $lastFrom, $lastTo, $previous);
            } catch (Throwable $exception) {
                if (! $finalizing) {
                    throw new RuntimeException('Resume preflight: resume log write failed.', 0, $exception);
                }
                throw new RuntimeException('Finalize preflight: resume log write failed.', 0, $exception);
            }
        } else {
            $cursor = $fromId;
        }
        if (($recoverInflight || $finalizing) && (($finalizing && $checkpoint === null) || $cursor > $toId
            || ($inflight['from_id'] ?? null) !== $fromId || ($inflight['to_id'] ?? null) !== $toId
            || ($inflight['batch_size'] ?? null) !== $batchSize || ($inflight['state'] ?? null) !== 'in_progress'
            || ($inflight['next_from_id'] ?? null) !== $cursor
            || ($inflight['last_from_id'] ?? null) !== $cursor
            || ($inflight['last_to_id'] ?? null) !== min($toId, $cursor + $batchSize - 1))) {
            throw new RuntimeException('In-flight marker does not match the completed checkpoint and requested batch.');
        }

        if ($finalizing) {
            $batchTo = min($toId, $cursor + $batchSize - 1);
            try {
                $verified = $this->operations->verify($batchSize, $cursor, $batchTo);
                $this->assertVerification($verified, null);
            } catch (Throwable $exception) {
                throw new RuntimeException('Finalize verification: in-flight batch verification failed.', 0, $exception);
            }
            if ($verified['images_inspected'] !== $finalizeInflightExpectedImages) {
                throw new RuntimeException('Verified image count does not match the explicit finalization expectation.');
            }
            try {
                $this->log($logPath, 'finalize_verification_pass', $cursor, $batchTo, $verified);
            } catch (Throwable $exception) {
                throw new RuntimeException('Finalize checkpoint: verification log write failed.', 0, $exception);
            }
            try {
                $this->writeCheckpoint($checkpointPath, $this->checkpoint(
                    $fromId, $toId, $batchSize, $batchTo + 1, 'completed', $cursor, $batchTo,
                    $verified['products_inspected'], $verified['images_inspected'], $verified['cloudinary_references'],
                ));
            } catch (Throwable $exception) {
                throw new RuntimeException('Finalize checkpoint: checkpoint write failed.', 0, $exception);
            }
            if (! unlink($checkpointPath.'.inflight')) {
                throw new RuntimeException('Completed checkpoint saved but in-flight marker could not be cleared.');
            }

            return ['batches' => [], 'next_from_id' => $batchTo + 1, 'dry_run_only' => true, 'finalized' => true];
        }

        $batches = [];
        $plannedBytes = 0;
        for ($number = 0; $number < $maxBatches && $cursor <= $toId; $number++) {
            $batchTo = min($toId, $cursor + $batchSize - 1);
            $stage = 'dry_run';
            $stepResult = [];
            try {
                $dry = $this->operations->migrate($batchSize, $cursor, $batchTo, true);
                $stepResult = $dry;
                $this->assertDryRun($dry, $batchTo - $cursor + 1);
                if ($recoverInflight) {
                    $partial = $this->operations->verify($batchSize, $cursor, $batchTo);
                    $this->assertPartialVerification($partial, $dry);
                    $this->log($logPath, 'recovery_partial_verified', $cursor, $batchTo, $partial);
                }
                $plannedBytes += $dry['planned_source_bytes'];
                if ($plannedBytes > $maxBytes) {
                    throw new RuntimeException('Planned source bytes exceed this run safety limit.');
                }
                $this->log($logPath, 'dry_run_pass', $cursor, $batchTo, $dry);

                if (! $dryRunOnly) {
                    if (! $recoverInflight) {
                        $this->writeCheckpoint($checkpointPath.'.inflight', $this->checkpoint($fromId, $toId, $batchSize, $cursor, 'in_progress', $cursor, $batchTo));
                    }
                    $stage = 'live';
                    $stepResult = [];
                    $live = $this->operations->migrate($batchSize, $cursor, $batchTo, false);
                    $stepResult = $live;
                    $this->assertLive($live, $dry);
                    $this->log($logPath, 'live_pass', $cursor, $batchTo, $live);

                    $stage = 'verification';
                    $stepResult = [];
                    $verified = $this->operations->verify($batchSize, $cursor, $batchTo);
                    $stepResult = $verified;
                    $this->assertVerification($verified, $dry);
                    $this->log($logPath, 'verification_pass', $cursor, $batchTo, $verified);
                    $this->writeCheckpoint($checkpointPath, $this->checkpoint(
                        $fromId, $toId, $batchSize, $batchTo + 1, 'completed', $cursor, $batchTo,
                        $verified['products_inspected'], $verified['images_inspected'], $verified['cloudinary_references'],
                    ));
                    if (! unlink($checkpointPath.'.inflight')) {
                        throw new RuntimeException('Completed checkpoint saved but in-flight marker could not be cleared.');
                    }
                }

                $batches[] = [
                    'from_id' => $cursor,
                    'to_id' => $batchTo,
                    'products_inspected' => $dry['products_inspected'],
                    'images_inspected' => $dry['image_records_inspected'],
                    'planned_source_bytes' => $dry['planned_source_bytes'],
                    'source_bytes_uploaded' => $dryRunOnly ? 0 : $live['total_source_bytes_uploaded'],
                ];
                $cursor = $batchTo + 1;
            } catch (Throwable $exception) {
                try {
                    $this->log($logPath, $stage.'_failed', $cursor, $batchTo, $stepResult);
                } catch (Throwable $logException) {
                    throw new RuntimeException('Batch step: failure log write failed.', 0, $logException);
                }
                $message = match ($stage) {
                    'dry_run' => match ($exception->getMessage()) {
                        'Dry-run failed safety checks.' => 'Batch dry-run: safety checks failed.',
                        'Planned source bytes exceed this run safety limit.' => 'Batch dry-run: planned bytes exceed the session limit.',
                        default => 'Batch dry-run: operation failed.',
                    },
                    'live' => 'Batch live: migration failed.',
                    'verification' => 'Batch verification: asset verification or checkpoint failed.',
                    default => 'Batch step: operation failed.',
                };
                throw new RuntimeException($message, 0, $exception);
            }
        }

        return ['batches' => $batches, 'next_from_id' => $cursor, 'dry_run_only' => $dryRunOnly];
    }

    /** @param array<string, mixed> $result */
    private function assertDryRun(array $result, int $windowSize): void
    {
        if (($result['dry_run'] ?? null) !== true || ! is_int($result['products_inspected'] ?? null)
            || $result['products_inspected'] > $windowSize || $result['products_inspected'] < 0
            || ! is_int($result['image_records_inspected'] ?? null)
            || $result['image_records_inspected'] < 0
            || ! is_int($result['planned_source_bytes'] ?? null) || $result['planned_source_bytes'] < 0
            || $this->nonzero($result, ['failures', 'missing_source', 'non_public', 'external', 'unsupported', 'duplicate_sources',
                'failed_uploads', 'unresolved_uploads', 'ownership_conflicts', 'manual_reconciliation_required', 'db_failures'])) {
            throw new RuntimeException('Dry-run failed safety checks.');
        }
    }

    /** @param array<string, mixed> $live @param array<string, mixed> $dry */
    private function assertLive(array $live, array $dry): void
    {
        if (($live['dry_run'] ?? null) !== false
            || ($live['products_inspected'] ?? null) !== $dry['products_inspected']
            || ($live['image_records_inspected'] ?? null) !== $dry['image_records_inspected']
            || ! is_int($live['total_source_bytes_uploaded'] ?? null)
            || $live['total_source_bytes_uploaded'] < 0
            || $live['total_source_bytes_uploaded'] > $dry['planned_source_bytes']
            || $this->nonzero($live, ['failures', 'failed_uploads', 'unresolved_uploads', 'ownership_conflicts',
                'manual_reconciliation_required', 'db_failures', 'missing_source', 'non_public', 'unsupported',
                'duplicate_sources', 'compensation_failures'])) {
            throw new RuntimeException('Live migration failed safety checks; checkpoint remains incomplete.');
        }
    }

    /** @param array<string, mixed> $verified @param array<string, mixed>|null $dry */
    private function assertVerification(array $verified, ?array $dry): void
    {
        if (($verified['stopped_early'] ?? null) !== false
            || ! is_int($verified['cloudinary_references'] ?? null)
            || ! is_int($verified['verified_assets'] ?? null)
            || ! is_int($verified['products_inspected'] ?? null)
            || ! is_int($verified['images_inspected'] ?? null)
            || $verified['cloudinary_references'] < 0 || $verified['verified_assets'] < 0
            || $verified['products_inspected'] < 0 || $verified['images_inspected'] < 0
            || $verified['cloudinary_references'] !== $verified['images_inspected']
            || ($verified['verified_assets'] ?? null) !== $verified['cloudinary_references']
            || $this->nonzero($verified, ['missing_assets', 'ownership_conflicts', 'lookup_errors', 'invalid_references', 'local_references', 'external_references'])
            || ($dry !== null && (($verified['products_inspected'] ?? null) !== $dry['products_inspected']
                || ($verified['images_inspected'] ?? null) !== $dry['image_records_inspected']))) {
            throw new RuntimeException('Cloudinary verification failed; checkpoint remains incomplete.');
        }
    }

    /** @param array<string, mixed> $verified @param array<string, mixed> $dry */
    private function assertPartialVerification(array $verified, array $dry): void
    {
        if (($verified['stopped_early'] ?? null) !== false
            || ! is_int($verified['cloudinary_references'] ?? null)
            || ! is_int($verified['verified_assets'] ?? null)
            || ! is_int($verified['local_references'] ?? null)
            || ($verified['products_inspected'] ?? null) !== $dry['products_inspected']
            || ($verified['images_inspected'] ?? null) !== $dry['image_records_inspected']
            || $verified['verified_assets'] !== $verified['cloudinary_references']
            || $verified['cloudinary_references'] !== ($dry['already_cloudinary'] ?? null)
            || $verified['local_references'] !== ($dry['eligible'] ?? null)
            || $verified['images_inspected'] !== $verified['cloudinary_references'] + $verified['local_references']
            || $this->nonzero($verified, ['missing_assets', 'ownership_conflicts', 'lookup_errors', 'invalid_references', 'external_references'])) {
            throw new RuntimeException('Partial batch ownership or local reference counts failed recovery checks.');
        }
    }

    /** @param array<string, mixed> $result @param list<string> $keys */
    private function nonzero(array $result, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! is_int($result[$key] ?? null) || $result[$key] !== 0) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int|string> */
    private function checkpoint(
        int $fromId,
        int $toId,
        int $batchSize,
        int $nextFromId,
        string $state,
        int $lastFrom,
        int $lastTo,
        ?int $verifiedProducts = null,
        ?int $verifiedImages = null,
        ?int $verifiedCloudinary = null,
    ): array {
        $checkpoint = [
            'version' => 1,
            'from_id' => $fromId,
            'to_id' => $toId,
            'batch_size' => $batchSize,
            'next_from_id' => $nextFromId,
            'state' => $state,
            'last_from_id' => $lastFrom,
            'last_to_id' => $lastTo,
        ];
        if ($state === 'completed') {
            $checkpoint['verified_products'] = $verifiedProducts;
            $checkpoint['verified_images'] = $verifiedImages;
            $checkpoint['verified_cloudinary'] = $verifiedCloudinary;
        }

        return $checkpoint;
    }

    private function checkedPath(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || ! is_dir(dirname($path))) {
            throw new InvalidArgumentException('Checkpoint/log parent directory must exist.');
        }

        return realpath(dirname($path)).DIRECTORY_SEPARATOR.basename($path);
    }

    private function checkedLogPath(string $path): string
    {
        $directory = storage_path('app/catalog-cloudinary-logs');
        $requested = str_replace('\\', '/', $path);
        $approved = str_replace('\\', '/', $directory);
        $legacyDefault = str_replace('\\', '/', storage_path('logs/catalog-cloudinary-runner.jsonl'));

        if ($requested === '' || str_contains($requested, "\0")
            || preg_match('~(?:^|/)\.\.?(/|$)~', $requested) === 1) {
            throw new InvalidArgumentException('Catalog batch log path is unsafe.');
        }
        if ($requested === $legacyDefault) {
            $requested = $approved.'/catalog-cloudinary-runner.jsonl';
        } elseif (! str_contains($requested, '/') && preg_match('/^[A-Za-z]:/', $requested) !== 1) {
            $requested = $approved.'/'.$requested;
        }

        $parent = str_replace('\\', '/', dirname($requested));
        if (strcasecmp($parent, $approved) !== 0
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}\.jsonl$/', basename($requested)) !== 1) {
            throw new InvalidArgumentException('Catalog batch log path must be inside the dedicated log directory.');
        }
        if (is_link($directory)) {
            throw new InvalidArgumentException('Catalog batch log directory must not be a symlink.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0770, true) && ! is_dir($directory)) {
            throw new InvalidArgumentException('Catalog batch log directory is unavailable.');
        }
        $realDirectory = realpath($directory);
        if ($realDirectory === false || strcasecmp(str_replace('\\', '/', $realDirectory), $approved) !== 0) {
            throw new InvalidArgumentException('Catalog batch log directory is unsafe.');
        }

        $resolved = $realDirectory.DIRECTORY_SEPARATOR.basename($requested);
        if (is_link($resolved) || (file_exists($resolved) && ! is_file($resolved))) {
            throw new InvalidArgumentException('Catalog batch log target is unsafe.');
        }
        if (file_exists($resolved)) {
            $handle = @fopen($resolved, 'rb');
            if ($handle === false) {
                throw new InvalidArgumentException('Catalog batch log cannot be read.');
            }
            try {
                $this->assertOwnedLog($resolved, $handle);
            } finally {
                fclose($handle);
            }
        }

        return $resolved;
    }

    /** @param resource $handle */
    private function assertOwnedLog(string $path, $handle): void
    {
        $stat = fstat($handle);
        if (is_link($path) || ! is_file($path) || $stat === false
            || ($stat['mode'] & 0170000) !== 0100000
            || strcasecmp(str_replace('\\', '/', dirname((string) realpath($path))), str_replace('\\', '/', storage_path('app/catalog-cloudinary-logs'))) !== 0) {
            throw new InvalidArgumentException('Catalog batch log target is unsafe.');
        }
        rewind($handle);
        $first = fgets($handle, 1024);
        $entry = is_string($first) ? json_decode($first, true) : null;
        if (! is_array($entry) || ($entry['owner'] ?? null) !== self::LOG_OWNER) {
            throw new InvalidArgumentException('Catalog batch log is not runner-owned.');
        }
    }

    /** @return array<string, mixed>|null */
    private function readCheckpoint(string $path): ?array
    {
        if (! file_exists($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        $document = is_string($contents) ? json_decode($contents, true) : null;
        if (! is_array($document) || ($document['version'] ?? null) !== 1 || ! is_string($document['checksum'] ?? null)) {
            throw new RuntimeException('Checkpoint is malformed.');
        }
        $checksum = $document['checksum'];
        unset($document['checksum']);
        if (! hash_equals(hash('sha256', json_encode($document, JSON_THROW_ON_ERROR)), $checksum)) {
            throw new RuntimeException('Checkpoint checksum does not match.');
        }

        return $document;
    }

    /** @param array<string, int|string> $checkpoint */
    private function writeCheckpoint(string $path, array $checkpoint): void
    {
        $checkpoint['checksum'] = hash('sha256', json_encode($checkpoint, JSON_THROW_ON_ERROR));
        $temporary = tempnam(dirname($path), 'catalog-checkpoint-');
        if ($temporary === false) {
            throw new RuntimeException('Checkpoint temporary file could not be created.');
        }
        try {
            $json = json_encode($checkpoint, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || ! rename($temporary, $path)) {
                throw new RuntimeException('Checkpoint could not be saved.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @param array<string, mixed> $result */
    private function log(string $path, string $event, int $fromId, int $toId, array $result, ?string $stage = null): void
    {
        $safe = [];
        foreach (['products_inspected', 'image_records_inspected', 'images_inspected', 'planned_source_bytes',
            'total_source_bytes_uploaded', 'successful_uploads', 'db_updates', 'cloudinary_references',
            'verified_assets', 'local_references', 'external_references', 'missing_assets',
            'ownership_conflicts', 'lookup_errors', 'rate_limit_errors', 'network_timeout_errors',
            'server_errors', 'general_api_errors', 'invalid_references', 'failures',
            'manual_reconciliation_required'] as $key) {
            if (is_int($result[$key] ?? null)) {
                $safe[$key] = $result[$key];
            }
        }
        if ($stage !== null) {
            foreach (['images_inspected', 'cloudinary_references', 'verified_assets', 'local_references',
                'missing_assets', 'ownership_conflicts', 'lookup_errors', 'invalid_references'] as $key) {
                $safe[$key] = is_int($result[$key] ?? null) ? $result[$key] : null;
            }
        }
        $entry = json_encode(array_filter([
            'owner' => self::LOG_OWNER,
            'time' => gmdate('c'),
            'event' => $event,
            'stage' => $stage,
            'from_id' => $fromId,
            'to_id' => $toId,
            'failure_kind' => $stage === null ? null : $this->verificationFailureKind($result),
            'counters' => $safe,
        ], fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR).PHP_EOL;
        $existing = file_exists($path) || is_link($path);
        $handle = @fopen($path, $existing ? 'r+b' : 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Runner log could not be opened safely.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('Runner log could not be locked.');
            }
            if ($existing) {
                $this->assertOwnedLog($path, $handle);
            } elseif (is_link($path) || ! is_file($path)
                || strcasecmp(str_replace('\\', '/', dirname((string) realpath($path))), str_replace('\\', '/', storage_path('app/catalog-cloudinary-logs'))) !== 0) {
                throw new RuntimeException('Runner log target changed before writing.');
            }
            if (fseek($handle, 0, SEEK_END) !== 0 || fwrite($handle, $entry) !== strlen($entry) || ! fflush($handle)) {
                throw new RuntimeException('Runner log could not be written.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $result */
    private function verificationFailureKind(array $result): string
    {
        if (($result['lookup_errors'] ?? 0) > 0) {
            if (($result['rate_limit_errors'] ?? 0) > 0) {
                return 'rate_limit';
            }
            if (($result['network_timeout_errors'] ?? 0) > 0) {
                return 'network_timeout';
            }
            if (($result['server_errors'] ?? 0) > 0) {
                return 'transient_server_error';
            }
            if (($result['general_api_errors'] ?? 0) > 0) {
                return 'general_api_error';
            }

            return 'lookup_error';
        }
        if (($result['missing_assets'] ?? 0) > 0) {
            return 'missing_asset';
        }
        if (($result['ownership_conflicts'] ?? 0) > 0) {
            return 'ownership_conflict';
        }
        if (($result['invalid_references'] ?? 0) > 0 || ($result['local_references'] ?? 0) > 0) {
            return 'invalid_or_local_reference';
        }

        return $result === [] ? 'verification_exception' : 'counter_or_checkpoint_mismatch';
    }
}
