<?php

namespace App\Console\Commands;

use App\Services\Media\CatalogCloudinaryVerificationService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

class VerifyCatalogCloudinary extends Command
{
    protected $signature = 'media:verify-catalog-cloudinary
        {--limit=50 : Maximum products to inspect (1-100)}
        {--from-id= : Inclusive first product ID}
        {--to-id= : Inclusive last product ID}';

    protected $description = 'Read-only verification of catalog Cloudinary references and ownership metadata';

    public function handle(CatalogCloudinaryVerificationService $service): int
    {
        try {
            $result = $service->execute(
                limit: $this->integerOption('limit') ?? 50,
                fromId: $this->integerOption('from-id'),
                toId: $this->integerOption('to-id'),
            );
        } catch (Throwable $exception) {
            // Database and SDK exception messages may contain sensitive configuration.
            $this->error($exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'Catalog verification could not complete. No data was changed.');

            return self::FAILURE;
        }

        $this->table(['Metric', 'Count'], collect($result)
            ->except(['items', 'stopped_early'])
            ->map(fn (int $value, string $key): array => [$key, $value])
            ->values()
            ->all());
        if ($result['items'] !== []) {
            $this->table(['Image', 'Product', 'Status'], collect($result['items'])
                ->map(fn (array $item): array => [$item['image_id'], $item['product_id'], $item['status']])
                ->all());
        }
        if ($result['stopped_early']) {
            $this->warn('Stopped after a lookup error; references were counted, but remaining assets were not verified.');
        }

        return $result['missing_assets'] + $result['ownership_conflicts'] + $result['lookup_errors'] + $result['invalid_references'] === 0
            ? self::SUCCESS
            : self::FAILURE;
    }

    private function integerOption(string $name): ?int
    {
        $value = $this->option($name);
        if ($value === null || $value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException("--{$name} must be an integer.");
        }

        return (int) $value;
    }
}
