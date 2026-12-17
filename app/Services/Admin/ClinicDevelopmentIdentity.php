<?php

namespace App\Services\Admin;

/** Fictional display names, stable seed identity remains the reserved .invalid email. */
class ClinicDevelopmentIdentity
{
    public static function name(string $identity): string
    {
        $surnames = ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Võ', 'Đặng', 'Bùi', 'Đỗ', 'Hồ', 'Huỳnh', 'Phan', 'Vũ', 'Dương', 'Đinh', 'Trịnh', 'Mai'];
        $middle = ['Ngọc', 'Minh', 'Hoàng', 'Thanh', 'Hoài', 'Thảo', 'Bảo', 'Khánh', 'Nhật', 'Thiên', 'Hà', 'Gia', 'Quỳnh', 'Kim', 'Tú', 'Phương'];
        $given = ['Anh', 'Thư', 'Yến', 'An', 'Vy', 'Linh', 'Hân', 'Khang', 'Nam', 'Châu', 'Nhi', 'Trang', 'Ngân', 'Huy', 'Phúc', 'Trâm'];
        $hash = hash('sha256', $identity);

        return $surnames[hexdec(substr($hash, 0, 2)) % 16].' '.$middle[hexdec(substr($hash, 2, 2)) % 16].' '.$given[hexdec(substr($hash, 4, 2)) % 16];
    }

    public static function generatedEmail(?string $email): bool
    {
        return preg_match('/^clinic-multibranch-v1\.(?:(?:history\.)?(?:customer|technician))\.[0-9]+(?:\.[0-9]+)?@demo\.invalid$/D', $email ?? '') === 1;
    }
}
