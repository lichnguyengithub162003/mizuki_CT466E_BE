<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CategoryHierarchyLock
{
    /** @template T @param Closure(): T $callback @return T */
    public function run(Closure $callback): mixed
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite' && app()->environment('testing')) {
            return $callback();
        }
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Category hierarchy locking is unsupported for this database driver.');
        }

        $lockName = 'category-hierarchy-'.sha1($connection->getDatabaseName());
        $acquired = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName], false);
        if ((int) ($acquired->acquired ?? 0) !== 1) {
            throw new ConflictHttpException('Không thể khóa cây danh mục để cập nhật. Vui lòng thử lại.');
        }

        try {
            return $callback();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
        }
    }
}
