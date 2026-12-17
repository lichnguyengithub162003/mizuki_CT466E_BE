<?php

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('Clinic migrations compile MySQL identifiers within the server limit without opening a connection', function (): void {
    $connection = new class(fn () => throw new LogicException('Schema compilation must not connect to a database.'), 'clinic_schema_compilation_only', '', ['driver' => 'mysql', 'engine' => 'InnoDB']) extends MySqlConnection
    {
        public function isMaria()
        {
            return false;
        }

        public function getServerVersion(): string
        {
            return '8.2.0';
        }
    };
    $original = Schema::getFacadeRoot();
    $originalDb = DB::getFacadeRoot();
    $queries = [];

    try {
        Schema::swap($connection->getSchemaBuilder());
        DB::swap($connection);
        $queries = $connection->pretend(function (): void {
            foreach (glob(database_path('migrations/2026_12_1[35]_00000*.php')) as $path) {
                (require $path)->up();
            }
        });
    } finally {
        Schema::swap($original);
        DB::swap($originalDb);
    }

    $identifiers = [];
    foreach ($queries as $query) {
        preg_match_all('/(?:constraint|index|key|unique)\s+`([^`]+)`/i', $query['query'], $matches);
        $identifiers = [...$identifiers, ...$matches[1]];
    }
    expect($identifiers)->not->toBeEmpty();
    foreach ($identifiers as $identifier) {
        expect(strlen($identifier), $identifier)->toBeLessThanOrEqual(64);
    }
});
