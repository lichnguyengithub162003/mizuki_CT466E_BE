<?php

use App\Services\Media\CatalogBatchOperations;
use App\Services\Media\CatalogCloudinaryBatchRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->runnerDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mizuki-runner-'.Str::uuid();
    mkdir($this->runnerDirectory);
    $this->runnerLogDirectory = storage_path('app/catalog-cloudinary-logs');
    if (! is_dir($this->runnerLogDirectory)) {
        mkdir($this->runnerLogDirectory, 0770, true);
    }
    $this->runnerCheckpoint = $this->runnerDirectory.DIRECTORY_SEPARATOR.'checkpoint.json';
    $this->runnerLog = $this->runnerLogDirectory.DIRECTORY_SEPARATOR.'catalog-cloudinary-runner-'.Str::uuid().'.jsonl';
    $this->runnerLock = $this->runnerDirectory.DIRECTORY_SEPARATOR.'global.lock';
});

afterEach(function (): void {
    foreach ([$this->runnerCheckpoint, $this->runnerCheckpoint.'.inflight', $this->runnerLock, $this->runnerLog] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($this->runnerDirectory);
});

function runnerDry(int $products = 1, int $images = 2, int $bytes = 100, int $alreadyCloudinary = 0): array
{
    return [
        'dry_run' => true,
        'products_inspected' => $products,
        'image_records_inspected' => $images,
        'planned_source_bytes' => $bytes,
        'eligible' => $images - $alreadyCloudinary,
        'already_cloudinary' => $alreadyCloudinary,
        'external' => 0,
        'failures' => 0,
        'missing_source' => 0,
        'non_public' => 0,
        'unsupported' => 0,
        'duplicate_sources' => 0,
        'failed_uploads' => 0,
        'unresolved_uploads' => 0,
        'ownership_conflicts' => 0,
        'manual_reconciliation_required' => 0,
        'db_failures' => 0,
    ];
}

function runnerLive(int $products = 1, int $images = 2, int $bytes = 100, int $alreadyCloudinary = 0): array
{
    return array_merge(runnerDry($products, $images, $bytes, $alreadyCloudinary), [
        'dry_run' => false,
        'total_source_bytes_uploaded' => $bytes,
        'compensation_failures' => 0,
    ]);
}

function runnerVerified(int $products = 1, int $images = 2): array
{
    return [
        'products_inspected' => $products,
        'images_inspected' => $images,
        'cloudinary_references' => $images,
        'verified_assets' => $images,
        'stopped_early' => false,
        'missing_assets' => 0,
        'ownership_conflicts' => 0,
        'lookup_errors' => 0,
        'invalid_references' => 0,
        'local_references' => 0,
        'external_references' => 0,
    ];
}

function runCatalogBatch(CatalogCloudinaryBatchRunner $runner, object $test, array $overrides = []): array
{
    return $runner->run(
        fromId: $overrides['from'] ?? 321,
        toId: $overrides['to'] ?? 330,
        batchSize: $overrides['size'] ?? 5,
        dryRunOnly: $overrides['dry'] ?? false,
        maxBatches: $overrides['max_batches'] ?? 1,
        maxBytes: $overrides['max_bytes'] ?? 1000,
        checkpointPath: $test->runnerCheckpoint,
        logPath: $overrides['log'] ?? $test->runnerLog,
        resume: $overrides['resume'] ?? false,
        recoverInflight: $overrides['recover'] ?? false,
        finalizeInflightExpectedImages: $overrides['finalize'] ?? null,
    );
}

function runnerInflight(object $test, int $toId = 330): void
{
    $marker = [
        'version' => 1,
        'from_id' => 321,
        'to_id' => $toId,
        'batch_size' => 5,
        'next_from_id' => 326,
        'state' => 'in_progress',
        'last_from_id' => 326,
        'last_to_id' => 330,
    ];
    $marker['checksum'] = hash('sha256', json_encode($marker, JSON_THROW_ON_ERROR));
    file_put_contents($test->runnerCheckpoint.'.inflight', json_encode($marker, JSON_THROW_ON_ERROR));
}

function runnerFirstInflight(object $test, int $toId = 330): void
{
    $marker = [
        'version' => 1,
        'from_id' => 321,
        'to_id' => $toId,
        'batch_size' => 5,
        'next_from_id' => 321,
        'state' => 'in_progress',
        'last_from_id' => 321,
        'last_to_id' => 325,
    ];
    $marker['checksum'] = hash('sha256', json_encode($marker, JSON_THROW_ON_ERROR));
    file_put_contents($test->runnerCheckpoint.'.inflight', json_encode($marker, JSON_THROW_ON_ERROR));
}

function runnerPartial(): array
{
    return array_merge(runnerVerified(), [
        'cloudinary_references' => 1,
        'verified_assets' => 1,
        'local_references' => 1,
    ]);
}

function runnerPriorBatch(object $test, int $toId = 330): void
{
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry(1, 303, 100));
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive(1, 303, 100));
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303));
    runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $test->runnerLock), $test, ['to' => $toId]);
    runnerInflight($test, $toId);
}

test('successful batch is checkpointed only after verification and resume advances across ID gaps', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);

    $first = runCatalogBatch($runner, $this);
    expect($first['next_from_id'])->toBe(326);
    $firstLogEntries = file($this->runnerLog, FILE_IGNORE_NEW_LINES);
    expect($firstLogEntries)->toHaveCount(3)
        ->and(json_decode($firstLogEntries[0], true)['owner'])->toBe('mizuki_catalog_cloudinary_batch_runner_v1');
    $checkpoint = json_decode(file_get_contents($this->runnerCheckpoint), true);
    expect($checkpoint['state'])->toBe('completed')
        ->and($checkpoint['next_from_id'])->toBe(326)
        ->and($checkpoint['verified_images'])->toBe(2);
    expect(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();

    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified())->ordered();

    $second = runCatalogBatch($runner, $this, ['resume' => true]);
    expect($second['next_from_id'])->toBe(331)
        ->and($second['batches'][0]['products_inspected'])->toBe(1)
        ->and(file($this->runnerLog, FILE_IGNORE_NEW_LINES))->toHaveCount(7);
});

/** Reject unsafe log locations before any migration or verification call. */
function expectUnsafeRunnerLog(object $test, string $path): void
{
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate', 'verify');

    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $test->runnerLock), $test, ['log' => $path]))
        ->toThrow(InvalidArgumentException::class, 'Catalog batch log');
    expect(is_file($test->runnerCheckpoint))->toBeFalse();
}

test('batch log rejects an environment file without changing it', function (): void {
    $environment = $this->runnerDirectory.DIRECTORY_SEPARATOR.'.env';
    file_put_contents($environment, 'PRIVATE_KEY=keep-this-value');
    try {
        expectUnsafeRunnerLog($this, $environment);
        expect(file_get_contents($environment))->toBe('PRIVATE_KEY=keep-this-value');
    } finally {
        unlink($environment);
    }
});

test('batch log rejects path traversal and an absolute path outside its dedicated directory', function (): void {
    expectUnsafeRunnerLog($this, $this->runnerLogDirectory.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'escape.jsonl');
    expectUnsafeRunnerLog($this, $this->runnerDirectory.DIRECTORY_SEPARATOR.'outside.jsonl');
});

test('batch log rejects an existing unrelated file inside its dedicated directory', function (): void {
    file_put_contents($this->runnerLog, 'unrelated log content');

    expectUnsafeRunnerLog($this, $this->runnerLog);
    expect(file_get_contents($this->runnerLog))->toBe('unrelated log content');
});

test('batch log rejects an existing non-regular target', function (): void {
    mkdir($this->runnerLog);
    try {
        expectUnsafeRunnerLog($this, $this->runnerLog);
    } finally {
        rmdir($this->runnerLog);
    }
});

test('batch log rejects a symlink escape when the platform supports symlinks', function (): void {
    $outside = $this->runnerDirectory.DIRECTORY_SEPARATOR.'outside.jsonl';
    file_put_contents($outside, 'outside remains unchanged');
    if (! @symlink($outside, $this->runnerLog)) {
        unlink($outside);
        $this->markTestSkipped('Symlink creation is unavailable on this platform.');
    }
    try {
        expectUnsafeRunnerLog($this, $this->runnerLog);
        expect(file_get_contents($outside))->toBe('outside remains unchanged');
    } finally {
        unlink($this->runnerLog);
        unlink($outside);
    }
});

test('dry-run safety failure stops before live and leaves no checkpoint', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $dry = runnerDry();
    $dry['missing_source'] = 1;
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn($dry);
    $operations->shouldNotReceive('verify');

    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this))->toThrow(RuntimeException::class);
    expect(is_file($this->runnerCheckpoint))->toBeFalse();
});

test('upload failure leaves an in-flight marker without advancing checkpoint and resume refuses replay', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $live = runnerLive();
    $live['failed_uploads'] = 1;
    $live['failures'] = 1;
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn($live);
    $operations->shouldNotReceive('verify');
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);

    expect(fn () => runCatalogBatch($runner, $this))->toThrow(RuntimeException::class);
    expect(is_file($this->runnerCheckpoint))->toBeFalse();
    expect(json_decode(file_get_contents($this->runnerCheckpoint.'.inflight'), true)['state'])->toBe('in_progress');
    expect(fn () => runCatalogBatch($runner, $this, ['resume' => true]))->toThrow(RuntimeException::class);
});

test('verification failure never advances checkpoint', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive());
    $verification = runnerVerified();
    $verification['verified_assets'] = 1;
    $verification['missing_assets'] = 1;
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn($verification);

    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this))->toThrow(RuntimeException::class);
    expect(is_file($this->runnerCheckpoint))->toBeFalse();
    expect(json_decode(file_get_contents($this->runnerCheckpoint.'.inflight'), true)['state'])->toBe('in_progress');
});

test('verification cannot checkpoint a batch with non-Cloudinary references', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive());
    $verification = runnerVerified();
    $verification['cloudinary_references'] = 1;
    $verification['verified_assets'] = 1;
    $verification['external_references'] = 1;
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn($verification);

    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this))->toThrow(RuntimeException::class);
    expect(is_file($this->runnerCheckpoint))->toBeFalse()
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('resume refuses a previously completed batch whose asset count changed', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive());
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified());
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this);

    $changed = runnerVerified(1, 1);
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn($changed);
    expect(fn () => runCatalogBatch($runner, $this, ['resume' => true]))->toThrow(RuntimeException::class);
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326);
});

test('dry-run-only does not perform live or verification and does not checkpoint', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $operations->shouldNotReceive('verify');

    $result = runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, ['dry' => true]);
    expect($result['dry_run_only'])->toBeTrue()
        ->and(is_file($this->runnerCheckpoint))->toBeFalse();
});

test('Artisan command defaults to dry-run-only without an apply flag', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $operations->shouldNotReceive('verify');
    app()->instance(CatalogCloudinaryBatchRunner::class, new CatalogCloudinaryBatchRunner($operations, $this->runnerLock));

    $this->artisan('media:run-catalog-cloudinary-batches', [
        '--from-id' => 321,
        '--to-id' => 325,
        '--batch-size' => 5,
        '--checkpoint' => $this->runnerCheckpoint,
        '--log' => $this->runnerLog,
    ])->expectsOutputToContain('Dry-run only')->assertExitCode(0);
    expect(is_file($this->runnerCheckpoint))->toBeFalse();
});

test('planned byte cap stops before live', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry());
    $operations->shouldNotReceive('verify');

    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, ['max_bytes' => 99]))
        ->toThrow(RuntimeException::class);
    expect(is_file($this->runnerCheckpoint))->toBeFalse();
});

test('a concurrent runner cannot start even with a different checkpoint', function (): void {
    $lock = fopen($this->runnerLock, 'c');
    flock($lock, LOCK_EX | LOCK_NB);
    try {
        $operations = Mockery::mock(CatalogBatchOperations::class);
        $operations->shouldNotReceive('migrate', 'verify');

        expect(fn () => (new CatalogCloudinaryBatchRunner($operations, $this->runnerLock))->run(
            fromId: 321,
            toId: 325,
            batchSize: 5,
            dryRunOnly: false,
            maxBatches: 1,
            maxBytes: 1000,
            checkpointPath: $this->runnerDirectory.DIRECTORY_SEPARATOR.'different-checkpoint.json',
            logPath: $this->runnerLog,
            resume: false,
        ))->toThrow(RuntimeException::class);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
});

test('first-batch recovery verifies 69 existing assets and migrates 188 local images before checkpointing', function (): void {
    runnerFirstInflight($this);
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)
        ->andReturn(runnerDry(1, 257, 500, 69))->ordered();
    $partial = runnerVerified(1, 257);
    $partial['cloudinary_references'] = 69;
    $partial['verified_assets'] = 69;
    $partial['local_references'] = 188;
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)
        ->andReturnUsing(function () use ($partial): array {
            expect(is_file($this->runnerCheckpoint))->toBeFalse();

            return $partial;
        })->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)
        ->andReturn(runnerLive(1, 257, 500, 69))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)
        ->andReturnUsing(function (): array {
            expect(is_file($this->runnerCheckpoint))->toBeFalse()
                ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();

            return runnerVerified(1, 257);
        })->ordered();

    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    expect(fn () => runCatalogBatch($runner, $this, ['resume' => true]))
        ->toThrow(RuntimeException::class, 'An incomplete live batch exists');
    $result = runCatalogBatch($runner, $this, ['resume' => true, 'recover' => true]);
    $checkpoint = json_decode(file_get_contents($this->runnerCheckpoint), true);
    expect($result['next_from_id'])->toBe(326)
        ->and($checkpoint['state'])->toBe('completed')
        ->and($checkpoint['next_from_id'])->toBe(326)
        ->and($checkpoint['verified_images'])->toBe(257)
        ->and($checkpoint['verified_cloudinary'])->toBe(257)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('first-batch recovery rejects invalid marker checksum, version and range before operations', function (): void {
    foreach (['checksum', 'version', 'range'] as $case) {
        runnerFirstInflight($this);
        $marker = json_decode(file_get_contents($this->runnerCheckpoint.'.inflight'), true);
        if ($case === 'checksum') {
            $marker['last_to_id'] = 324;
        } else {
            $marker[$case === 'version' ? 'version' : 'last_from_id'] = $case === 'version' ? 2 : 322;
            unset($marker['checksum']);
            $marker['checksum'] = hash('sha256', json_encode($marker, JSON_THROW_ON_ERROR));
        }
        file_put_contents($this->runnerCheckpoint.'.inflight', json_encode($marker, JSON_THROW_ON_ERROR));
        $operations = Mockery::mock(CatalogBatchOperations::class);
        $operations->shouldNotReceive('migrate', 'verify');

        expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, [
            'resume' => true, 'recover' => true,
        ]))->toThrow(RuntimeException::class);
        expect(is_file($this->runnerCheckpoint))->toBeFalse()
            ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
    }
});

test('first-batch recovery rejects a conflicting completed checkpoint', function (): void {
    $initial = Mockery::mock(CatalogBatchOperations::class);
    $initial->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $initial->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $initial->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($initial, $this->runnerLock), $this);
    runnerFirstInflight($this);

    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate');
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified());
    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, [
        'resume' => true, 'recover' => true,
    ]))->toThrow(RuntimeException::class, 'In-flight marker does not match');
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('first-batch recovery keeps the marker and no checkpoint when final verification fails', function (): void {
    runnerFirstInflight($this);
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)
        ->andReturn(runnerDry(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerPartial())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)
        ->andReturn(runnerLive(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerPartial())->ordered();

    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, [
        'resume' => true, 'recover' => true,
    ]))->toThrow(RuntimeException::class, 'Batch verification: asset verification or checkpoint failed.');
    expect(is_file($this->runnerCheckpoint))->toBeFalse()
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('explicit recovery rechecks completed and partial batches before advancing checkpoint', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this, ['to' => 330]);
    runnerInflight($this);

    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, true)->andReturn(runnerDry(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerPartial())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, false)->andReturn(runnerLive(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified())->ordered();

    expect(fn () => runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true]))->toThrow(RuntimeException::class);
    $result = runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true, 'recover' => true]);
    expect($result['next_from_id'])->toBe(331)
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['verified_images'])->toBe(2)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('recovery refuses ownership conflict and keeps the incomplete marker and prior checkpoint', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this, ['to' => 330]);
    runnerInflight($this);

    $partial = runnerPartial();
    $partial['ownership_conflicts'] = 1;
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, true)->andReturn(runnerDry(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn($partial)->ordered();
    expect(fn () => runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true, 'recover' => true]))->toThrow(RuntimeException::class);
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('recovery refuses a stale in-flight marker without running migration', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this, ['to' => 330]);
    runnerInflight($this);
    $marker = json_decode(file_get_contents($this->runnerCheckpoint.'.inflight'), true);
    $marker['last_to_id'] = 329;
    unset($marker['checksum']);
    $marker['checksum'] = hash('sha256', json_encode($marker, JSON_THROW_ON_ERROR));
    file_put_contents($this->runnerCheckpoint.'.inflight', json_encode($marker, JSON_THROW_ON_ERROR));

    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    expect(fn () => runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true, 'recover' => true]))->toThrow(RuntimeException::class);
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('recovery live failure preserves the old checkpoint and in-flight marker', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this, ['to' => 330]);
    runnerInflight($this);

    $failed = runnerLive(1, 2, 100, 1);
    $failed['db_failures'] = 1;
    $failed['manual_reconciliation_required'] = 1;
    $failed['failures'] = 1;
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, true)->andReturn(runnerDry(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerPartial())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, false)->andReturn($failed)->ordered();
    expect(fn () => runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true, 'recover' => true]))->toThrow(RuntimeException::class);
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('recovery cannot complete a checkpoint while a local reference remains', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this, ['to' => 330]);
    runnerInflight($this);

    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, true)->andReturn(runnerDry(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerPartial())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 326, 330, false)->andReturn(runnerLive(1, 2, 100, 1))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerPartial())->ordered();
    expect(fn () => runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true, 'recover' => true]))->toThrow(RuntimeException::class);
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('in-flight marker cannot be bypassed without explicit single-batch recovery flags', function (): void {
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, true)->andReturn(runnerDry())->ordered();
    $operations->shouldReceive('migrate')->once()->with(5, 321, 325, false)->andReturn(runnerLive())->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified())->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    runCatalogBatch($runner, $this, ['to' => 330]);
    runnerInflight($this);

    foreach ([
        ['resume' => true],
        ['recover' => true],
        ['resume' => true, 'recover' => true, 'dry' => true],
        ['resume' => true, 'recover' => true, 'max_batches' => 2],
    ] as $flags) {
        expect(fn () => runCatalogBatch($runner, $this, array_merge(['to' => 330], $flags)))->toThrow(RuntimeException::class);
    }
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('finalize-only verifies 301 assets and advances checkpoint without migration', function (): void {
    runnerPriorBatch($this);
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate');
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    app()->instance(CatalogCloudinaryBatchRunner::class, new CatalogCloudinaryBatchRunner($operations, $this->runnerLock));

    $this->artisan('media:run-catalog-cloudinary-batches', [
        '--from-id' => 321,
        '--to-id' => 330,
        '--batch-size' => 5,
        '--max-batches' => 1,
        '--resume' => true,
        '--finalize-inflight' => 301,
        '--checkpoint' => $this->runnerCheckpoint,
        '--log' => $this->runnerLog,
    ])->expectsOutputToContain('finalized without upload or database updates')->assertExitCode(0);

    $checkpoint = json_decode(file_get_contents($this->runnerCheckpoint), true);
    expect($checkpoint['next_from_id'])->toBe(331)
        ->and($checkpoint['verified_images'])->toBe(301)
        ->and($checkpoint['verified_cloudinary'])->toBe(301)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('finalize-only rejects local, missing and ownership conflict results without moving checkpoint', function (): void {
    runnerPriorBatch($this);
    foreach (['local', 'missing', 'conflict'] as $case) {
        $verified = runnerVerified(1, 301);
        if ($case === 'local') {
            $verified['cloudinary_references'] = 300;
            $verified['verified_assets'] = 300;
            $verified['local_references'] = 1;
        } elseif ($case === 'missing') {
            $verified['verified_assets'] = 300;
            $verified['missing_assets'] = 1;
        } else {
            $verified['verified_assets'] = 300;
            $verified['ownership_conflicts'] = 1;
        }
        $operations = Mockery::mock(CatalogBatchOperations::class);
        $operations->shouldNotReceive('migrate');
        $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
        $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn($verified)->ordered();
        expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, [
            'to' => 330, 'resume' => true, 'dry' => true, 'finalize' => 301,
        ]))->toThrow(RuntimeException::class, 'Finalize verification: in-flight batch verification failed.');
        expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
            ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
    }
});

test('finalize-only rejects wrong expected count and a corrupt marker', function (): void {
    runnerPriorBatch($this);
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate');
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    $runner = new CatalogCloudinaryBatchRunner($operations, $this->runnerLock);
    expect(fn () => runCatalogBatch($runner, $this, ['to' => 330, 'resume' => true, 'dry' => true, 'finalize' => 300]))
        ->toThrow(RuntimeException::class, 'Verified image count does not match the explicit finalization expectation.');
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();

    $marker = json_decode(file_get_contents($this->runnerCheckpoint.'.inflight'), true);
    $marker['last_to_id'] = 329;
    file_put_contents($this->runnerCheckpoint.'.inflight', json_encode($marker, JSON_THROW_ON_ERROR));
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate', 'verify');
    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, [
        'to' => 330, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]))->toThrow(RuntimeException::class);
    expect(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('finalize command identifies previous-batch verification failure without exposing provider details', function (): void {
    runnerPriorBatch($this);
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate');
    $operations->shouldReceive('verify')->once()->with(5, 321, 325)
        ->andThrow(new RuntimeException('private-cloudinary-token-must-not-print'));
    app()->instance(CatalogCloudinaryBatchRunner::class, new CatalogCloudinaryBatchRunner($operations, $this->runnerLock));
    $exit = Artisan::call('media:run-catalog-cloudinary-batches', [
        '--from-id' => 321, '--to-id' => 330, '--batch-size' => 5,
        '--max-batches' => 1, '--resume' => true, '--dry-run-only' => true,
        '--finalize-inflight' => 301,
        '--checkpoint' => $this->runnerCheckpoint, '--log' => $this->runnerLog,
    ]);
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('stage=previous-batch verification')
        ->not->toContain('private-cloudinary-token-must-not-print')
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
    $events = array_filter(explode("\n", trim(file_get_contents($this->runnerLog))));
    $failure = json_decode(end($events), true);
    expect($failure['event'])->toBe('previous_batch_verification_failed')
        ->and($failure['stage'])->toBe('previous_batch_verification')
        ->and($failure['failure_kind'])->toBe('verification_exception')
        ->and($failure['counters']['lookup_errors'])->toBeNull()
        ->and(file_get_contents($this->runnerLog))->not->toContain('private-cloudinary-token-must-not-print');
});

test('finalize command reports marker checksum stage without verification or mutation', function (): void {
    runnerPriorBatch($this);
    $marker = json_decode(file_get_contents($this->runnerCheckpoint.'.inflight'), true);
    $marker['last_to_id'] = 329;
    file_put_contents($this->runnerCheckpoint.'.inflight', json_encode($marker, JSON_THROW_ON_ERROR));
    $operations = Mockery::mock(CatalogBatchOperations::class);
    $operations->shouldNotReceive('migrate', 'verify');
    app()->instance(CatalogCloudinaryBatchRunner::class, new CatalogCloudinaryBatchRunner($operations, $this->runnerLock));

    $exit = Artisan::call('media:run-catalog-cloudinary-batches', [
        '--from-id' => 321, '--to-id' => 330, '--batch-size' => 5,
        '--max-batches' => 1, '--resume' => true, '--dry-run-only' => true,
        '--finalize-inflight' => 301,
        '--checkpoint' => $this->runnerCheckpoint, '--log' => $this->runnerLog,
    ]);
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('stage=checkpoint/marker')
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(326)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeTrue();
});

test('resume after finalized checkpoint reaches the next batch dry-run without live migration', function (): void {
    runnerPriorBatch($this, 335);
    $finalizeOperations = Mockery::mock(CatalogBatchOperations::class);
    $finalizeOperations->shouldNotReceive('migrate');
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    $finalized = runCatalogBatch(new CatalogCloudinaryBatchRunner($finalizeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]);
    expect($finalized['next_from_id'])->toBe(331)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();

    $resumeOperations = Mockery::mock(CatalogBatchOperations::class);
    $resumeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    $resumeOperations->shouldReceive('migrate')->once()->with(5, 331, 335, true)->andReturn(runnerDry(1, 4, 500))->ordered();
    $result = runCatalogBatch(new CatalogCloudinaryBatchRunner($resumeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true,
    ]);
    expect($result['next_from_id'])->toBe(336)
        ->and($result['batches'][0]['from_id'])->toBe(331)
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(331)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('resume after finalize still rejects an invalid checkpoint checksum before verification', function (): void {
    runnerPriorBatch($this, 335);
    $finalizeOperations = Mockery::mock(CatalogBatchOperations::class);
    $finalizeOperations->shouldNotReceive('migrate');
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($finalizeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]);

    $checkpoint = json_decode(file_get_contents($this->runnerCheckpoint), true);
    $checkpoint['next_from_id'] = 332;
    file_put_contents($this->runnerCheckpoint, json_encode($checkpoint, JSON_THROW_ON_ERROR));
    $resumeOperations = Mockery::mock(CatalogBatchOperations::class);
    $resumeOperations->shouldNotReceive('verify', 'migrate');
    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($resumeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true,
    ]))->toThrow(RuntimeException::class);
    expect(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('resume command reports previous-batch verification failure without leaking provider exception', function (): void {
    runnerPriorBatch($this, 335);
    $finalizeOperations = Mockery::mock(CatalogBatchOperations::class);
    $finalizeOperations->shouldNotReceive('migrate');
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($finalizeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]);

    $resumeOperations = Mockery::mock(CatalogBatchOperations::class);
    $resumeOperations->shouldNotReceive('migrate');
    $resumeOperations->shouldReceive('verify')->once()->with(5, 326, 330)
        ->andThrow(new RuntimeException('secret-provider-response-must-not-print'));
    app()->instance(CatalogCloudinaryBatchRunner::class, new CatalogCloudinaryBatchRunner($resumeOperations, $this->runnerLock));
    $exit = Artisan::call('media:run-catalog-cloudinary-batches', [
        '--from-id' => 321, '--to-id' => 335, '--batch-size' => 5,
        '--resume' => true, '--apply' => true,
        '--checkpoint' => $this->runnerCheckpoint, '--log' => $this->runnerLog,
    ]);
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('stage=previous-batch verification')
        ->not->toContain('secret-provider-response-must-not-print')
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(331)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('resume dry-run byte cap reports dry-run stage without advancing checkpoint', function (): void {
    runnerPriorBatch($this, 335);
    $finalizeOperations = Mockery::mock(CatalogBatchOperations::class);
    $finalizeOperations->shouldNotReceive('migrate');
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($finalizeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]);

    $resumeOperations = Mockery::mock(CatalogBatchOperations::class);
    $resumeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    $resumeOperations->shouldReceive('migrate')->once()->with(5, 331, 335, true)->andReturn(runnerDry(1, 4, 500))->ordered();
    app()->instance(CatalogCloudinaryBatchRunner::class, new CatalogCloudinaryBatchRunner($resumeOperations, $this->runnerLock));
    $exit = Artisan::call('media:run-catalog-cloudinary-batches', [
        '--from-id' => 321, '--to-id' => 335, '--batch-size' => 5,
        '--max-bytes' => 100, '--resume' => true, '--apply' => true,
        '--checkpoint' => $this->runnerCheckpoint, '--log' => $this->runnerLog,
    ]);
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('stage=dry-run', 'planned bytes exceed the session limit')
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(331)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('a previously passing batch logs rate-limit counters on the next resume without bypassing verification', function (): void {
    runnerPriorBatch($this, 335);
    $finalizeOperations = Mockery::mock(CatalogBatchOperations::class);
    $finalizeOperations->shouldNotReceive('migrate');
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($finalizeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]);

    $passOperations = Mockery::mock(CatalogBatchOperations::class);
    $passOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    $passOperations->shouldReceive('migrate')->once()->with(5, 331, 335, true)->andReturn(runnerDry(1, 4, 500))->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($passOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true,
    ]);

    $failed = runnerVerified(1, 124);
    $failed['verified_assets'] = 123;
    $failed['lookup_errors'] = 1;
    $failed['rate_limit_errors'] = 1;
    $failed['stopped_early'] = true;
    $failureOperations = Mockery::mock(CatalogBatchOperations::class);
    $failureOperations->shouldNotReceive('migrate');
    $failureOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn($failed);
    expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($failureOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true,
    ]))->toThrow(RuntimeException::class, 'Resume preflight: previous batch verification failed.');

    $events = array_filter(explode("\n", trim(file_get_contents($this->runnerLog))));
    $failure = json_decode(end($events), true);
    expect($failure['event'])->toBe('previous_batch_verification_failed')
        ->and($failure['stage'])->toBe('previous_batch_verification')
        ->and($failure['failure_kind'])->toBe('rate_limit')
        ->and($failure['counters']['images_inspected'])->toBe(124)
        ->and($failure['counters']['cloudinary_references'])->toBe(124)
        ->and($failure['counters']['verified_assets'])->toBe(123)
        ->and($failure['counters']['local_references'])->toBe(0)
        ->and($failure['counters']['missing_assets'])->toBe(0)
        ->and($failure['counters']['ownership_conflicts'])->toBe(0)
        ->and($failure['counters']['lookup_errors'])->toBe(1)
        ->and($failure['counters']['rate_limit_errors'])->toBe(1)
        ->and($failure['counters']['invalid_references'])->toBe(0)
        ->and(json_decode(file_get_contents($this->runnerCheckpoint), true)['next_from_id'])->toBe(331)
        ->and(is_file($this->runnerCheckpoint.'.inflight'))->toBeFalse();
});

test('previous-batch failure event distinguishes missing asset from ownership conflict', function (): void {
    runnerPriorBatch($this, 335);
    $finalizeOperations = Mockery::mock(CatalogBatchOperations::class);
    $finalizeOperations->shouldNotReceive('migrate');
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 321, 325)->andReturn(runnerVerified(1, 303))->ordered();
    $finalizeOperations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn(runnerVerified(1, 301))->ordered();
    runCatalogBatch(new CatalogCloudinaryBatchRunner($finalizeOperations, $this->runnerLock), $this, [
        'to' => 335, 'resume' => true, 'dry' => true, 'finalize' => 301,
    ]);

    foreach (['missing_assets' => 'missing_asset', 'ownership_conflicts' => 'ownership_conflict'] as $counter => $kind) {
        $failed = runnerVerified(1, 301);
        $failed['verified_assets'] = 300;
        $failed[$counter] = 1;
        $operations = Mockery::mock(CatalogBatchOperations::class);
        $operations->shouldNotReceive('migrate');
        $operations->shouldReceive('verify')->once()->with(5, 326, 330)->andReturn($failed);
        expect(fn () => runCatalogBatch(new CatalogCloudinaryBatchRunner($operations, $this->runnerLock), $this, [
            'to' => 335, 'resume' => true, 'dry' => true,
        ]))->toThrow(RuntimeException::class);
        $events = array_filter(explode("\n", trim(file_get_contents($this->runnerLog))));
        $failure = json_decode(end($events), true);
        expect($failure['failure_kind'])->toBe($kind)
            ->and($failure['counters'][$counter])->toBe(1)
            ->and($failure['counters']['lookup_errors'])->toBe(0);
    }
});
