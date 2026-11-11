<?php

namespace App\Console\Commands;

use App\Services\Media\CatalogCloudinaryBatchRunner;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

class RunCatalogCloudinaryBatches extends Command
{
    protected $signature = 'media:run-catalog-cloudinary-batches
        {--from-id= : Required inclusive first Product ID}
        {--to-id= : Required inclusive last Product ID}
        {--batch-size=50 : Product ID window size (1-100)}
        {--max-batches=1 : Maximum windows this invocation may process (1-10)}
        {--max-bytes=104857600 : Maximum planned source bytes this invocation may upload}
        {--dry-run-only : Explicitly perform planning only (also the default)}
        {--apply : Explicitly allow live migration and verification}
        {--resume : Continue a validated completed checkpoint}
        {--recover-inflight : Explicitly reconcile the one incomplete batch at the checkpoint cursor}
        {--finalize-inflight= : Finalize an already verified in-flight batch with exactly this many images; no upload}
        {--checkpoint= : Checkpoint JSON path; defaults under storage/app}
        {--log= : JSONL log path; defaults under storage/logs}';

    protected $description = 'Sequential guarded dry-run, migration, verification and checkpoint for bounded catalog ID windows';

    public function handle(CatalogCloudinaryBatchRunner $runner): int
    {
        try {
            if ($this->option('apply') && $this->option('dry-run-only')) {
                throw new InvalidArgumentException('--apply and --dry-run-only cannot be combined.');
            }
            if ($this->option('finalize-inflight') !== null && ($this->option('apply') || $this->option('recover-inflight'))) {
                throw new InvalidArgumentException('--finalize-inflight cannot be combined with --apply or --recover-inflight.');
            }
            $fromId = $this->requiredInteger('from-id');
            $toId = $this->requiredInteger('to-id');
            $result = $runner->run(
                fromId: $fromId,
                toId: $toId,
                batchSize: $this->requiredInteger('batch-size'),
                dryRunOnly: ! $this->option('apply'),
                maxBatches: $this->requiredInteger('max-batches'),
                maxBytes: $this->requiredInteger('max-bytes'),
                checkpointPath: (string) ($this->option('checkpoint') ?: storage_path('app/catalog-cloudinary-runner.json')),
                logPath: (string) ($this->option('log') ?: storage_path('logs/catalog-cloudinary-runner.jsonl')),
                resume: (bool) $this->option('resume'),
                recoverInflight: (bool) $this->option('recover-inflight'),
                finalizeInflightExpectedImages: $this->option('finalize-inflight') === null
                    ? null : $this->requiredInteger('finalize-inflight'),
            );
        } catch (Throwable $exception) {
            $this->error($this->safeFailureMessage($exception));

            return self::FAILURE;
        }

        if ($result['finalized'] ?? false) {
            $this->info('Verified in-flight batch finalized without upload or database updates.');
            $this->line('Next Product ID window starts at '.$result['next_from_id'].'.');

            return self::SUCCESS;
        }

        $this->table(['From', 'To', 'Products', 'Images', 'Planned bytes', 'Uploaded bytes'], array_map(
            fn (array $batch): array => [
                $batch['from_id'], $batch['to_id'], $batch['products_inspected'], $batch['images_inspected'],
                $batch['planned_source_bytes'], $batch['source_bytes_uploaded'],
            ],
            $result['batches'],
        ));
        $this->info($result['dry_run_only'] ? 'Dry-run only; no catalog media was changed.' : 'Completed batches were verified and checkpointed.');
        $this->line('Next Product ID window starts at '.$result['next_from_id'].'.');

        return self::SUCCESS;
    }

    private function requiredInteger(string $name): int
    {
        $value = $this->option($name);
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException("--{$name} must be an integer.");
        }

        return (int) $value;
    }

    private function safeFailureMessage(Throwable $exception): string
    {
        $stage = match ($exception->getMessage()) {
            '--apply and --dry-run-only cannot be combined.',
            '--finalize-inflight cannot be combined with --apply or --recover-inflight.',
            '--from-id must be an integer.', '--to-id must be an integer.',
            '--batch-size must be an integer.', '--max-batches must be an integer.',
            '--max-bytes must be an integer.', '--finalize-inflight must be an integer.',
            'Invalid range or safety limit (batch-size 1-100, max-batches 1-10, max-bytes 1-10737418240).',
            'Checkpoint/log parent directory must exist.', 'Checkpoint and log paths must be distinct.' => 'options',
            'Runner lock could not be opened.', 'Another catalog batch runner is active for this checkpoint.' => 'lock',
            'Finalize preflight: in-flight marker read or checksum failed.',
            'Finalize preflight: checkpoint read or checksum failed.',
            'Resume preflight: in-flight marker read or checksum failed.',
            'Resume preflight: checkpoint read or checksum failed.',
            'Checkpoint is malformed.', 'Checkpoint checksum does not match.',
            'No checkpoint exists to resume.', 'Checkpoint exists; use --resume after reviewing it.',
            'Checkpoint scope differs or a batch is incomplete; manual reconciliation is required.',
            'Checkpoint cursor is invalid.', 'Checkpoint batch bounds are invalid.',
            'An incomplete live batch exists; manual reconciliation is required before resume.',
            'In-flight recovery requires its marker, --resume, --apply and exactly one batch.',
            'In-flight finalization requires its marker, --resume, no --apply and exactly one batch.',
            'In-flight marker does not match the completed checkpoint and requested batch.' => 'checkpoint/marker',
            'Finalize preflight: previous batch verification failed.',
            'Resume preflight: previous batch verification failed.',
            'Previously completed batch no longer matches its checkpoint.' => 'previous-batch verification',
            'Finalize preflight: resume log write failed.',
            'Resume preflight: resume log write failed.' => 'resume log',
            'Resume preflight: failure diagnostic log write failed.' => 'previous-batch diagnostic log',
            'Finalize verification: in-flight batch verification failed.',
            'Verified image count does not match the explicit finalization expectation.' => 'in-flight verification',
            'Finalize checkpoint: verification log write failed.' => 'finalize log',
            'Finalize checkpoint: checkpoint write failed.',
            'Completed checkpoint saved but in-flight marker could not be cleared.' => 'checkpoint finalize',
            'Batch dry-run: safety checks failed.',
            'Batch dry-run: planned bytes exceed the session limit.',
            'Batch dry-run: operation failed.' => 'dry-run',
            'Batch live: migration failed.' => 'live migration',
            'Batch verification: asset verification or checkpoint failed.' => 'verification/checkpoint',
            'Batch step: failure log write failed.', 'Batch step: operation failed.' => 'batch log',
            default => null,
        };

        return $stage === null
            ? 'Batch runner stopped [type='.class_basename($exception).'; stage=unknown]: details suppressed; review checkpoint and JSONL.'
            : 'Batch runner stopped [type='.class_basename($exception).'; stage='.$stage.']: '.$exception->getMessage();
    }
}
