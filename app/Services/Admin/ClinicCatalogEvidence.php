<?php

namespace App\Services\Admin;

use App\Models\Service;

/** Reviewed technology references, not treatment prescriptions or verified owned inventory. */
class ClinicCatalogEvidence
{
    public const REFERENCES = [
        'ipl' => 'https://www.accessdata.fda.gov/cdrh_docs/pdf13/K131859.pdf',
        'diode' => 'https://www.accessdata.fda.gov/cdrh_docs/pdf19/K193328.pdf',
        'co2' => 'https://www.accessdata.fda.gov/cdrh_docs/pdf26/K262627.pdf',
        'pico' => 'https://www.accessdata.fda.gov/cdrh_docs/pdf25/K252345.pdf',
        'revlite' => 'https://www.cynosure.com/product/revlite-si/',
        'thermage' => 'https://ifu.solta.com/siteassets/pdf/P009418-05B-USER-MANUAL-THERMAGE-FLX-TG-3A-MDR-CLASS-I-ENG.pdf',
        'ultherapy' => 'https://ultherapy.com/app/uploads/2023/02/1015107_Ultherapy_IFU_RevC_2023.pdf',
        'exilis' => 'https://btlaesthetics.com.au/for-providers/exilis-providers/',
        'rf' => 'https://www.thermage.com/',
        'aqua' => 'https://bvdl.org.vn/d-8321.0.26/dich-vu/cham-soc-da-an-toan-bang-cong-nghe-aqua-mesoderm.html',
        'cold' => 'https://imda.moh.gov.vn/documents/10182/62055241/upload_00003358_1733825199986.pdf?fileId=62099707&version=1.0',
    ];

    public function definitions(): array
    {
        return [
            'aqua' => ['Máy điện di Aqua Mesoderm', 'Aqua Mesoderm electroporation system', 'Hệ thống điện di không kim theo mô tả quy trình và tài liệu bệnh viện. Không đồng nhất với mesotherapy tiêm; chưa xác minh model sở hữu.'],
            'cold' => ['Máy điện di lạnh Cool-Relax II', 'Cool-Relax II cryoelectroporation system', 'Kết hợp làm lạnh và electroporation theo tài liệu NPH Global. Không suy đoán thông số hoặc thiết bị thực tế từ tên dịch vụ.'],
            'ipl' => ['Máy ánh sáng xung cường độ cao IPL', 'Intense pulsed light system', 'Ánh sáng xung phổ rộng; không đồng nhất với laser.'],
            'diode' => ['Máy triệt lông laser diode', 'Diode laser hair removal system', 'Năng lượng laser từ nguồn diode; cấu hình cụ thể phụ thuộc model.'],
            'co2' => ['Máy laser CO₂ fractional', 'Fractional carbon dioxide laser', 'Laser CO₂ với đầu phân đoạn theo mô tả dịch vụ; chưa xác minh model.'],
            'pico' => ['Máy laser picosecond', 'Picosecond laser system', 'Laser phát xung picosecond; không suy đoán bước sóng hoặc hãng từ tên Pico Pro.'],
            'revlite' => ['Máy laser Q-switched RevLite', 'RevLite Q-switched laser', 'Họ thiết bị laser Q-switched; tài liệu RevLite SI chỉ là tài liệu họ thiết bị, không xác nhận model sở hữu.'],
            'thermage' => ['Hệ thống RF Thermage FLX', 'Thermage FLX radiofrequency system', 'Hệ thống sử dụng năng lượng sóng cao tần RF theo hướng dẫn nhà sản xuất.'],
            'ultherapy' => ['Hệ thống siêu âm Ultherapy', 'Ulthera ultrasound system', 'Kết hợp hình ảnh siêu âm và năng lượng siêu âm điều trị theo hướng dẫn nhà sản xuất.'],
            'exilis' => ['Hệ thống Exilis Ultra 360', 'Exilis Ultra 360 system', 'Kết hợp sóng cao tần và siêu âm theo tài liệu BTL.'],
            'rf' => ['Máy nâng cơ sóng cao tần RF', 'Radiofrequency skin treatment system', 'Họ thiết bị sử dụng năng lượng sóng cao tần. Chưa xác minh model, cấu hình và thông số.'],
        ];
    }

    public function classify(Service $service): array
    {
        $name = mb_strtolower($service->name);
        $description = mb_strtolower(html_entity_decode(strip_tags($service->description ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $start = mb_strpos($description, 'bước 1');
        $steps = $start === false ? '' : mb_substr($description, $start);
        $end = mb_strpos($steps, 'chọn hasaki');
        if ($end !== false) {
            $steps = mb_substr($steps, 0, $end);
        }
        // A named primary procedure is evidence; cross-selling mentions in prose are not.
        $key = match (true) {
            (str_contains($name, 'mesoderm') || str_contains($name, 'meso'))
                && str_contains($description, 'aqua mesoderm') && (str_contains($description, 'electroporation') || str_contains($description, 'máy aqua mesoderm')) => 'aqua',
            str_contains($name, 'điện di lạnh') && preg_match('/cool[ -]?relax/u', $description) === 1 => 'cold',
            str_contains($name, 'thermage flx') => 'thermage',
            str_contains($name, 'ultherapy') => 'ultherapy',
            str_contains($name, 'exilis') => 'exilis',
            str_contains($name, 'revlite') => 'revlite',
            (str_contains($name, 'laser pico') || str_contains($name, 'toning pico')) && (str_contains($description, 'pico') || str_contains($name, 'laser pico')) => 'pico',
            str_contains($name, 'laser co2') && str_contains($description, 'fractional') => 'co2',
            str_contains($name, 'ipl') => 'ipl',
            str_contains($name, 'diode laser')
                || (str_contains($name, 'triệt lông') && str_contains(mb_substr($description, 0, 600), 'diode laser')) => 'diode',
            preg_match('/\\brf\\b/u', $name) === 1 => 'rf',
            default => null,
        };
        if ($key !== null) {
            return ['classification' => 'required', 'equipment' => $key, 'quantity' => 1,
                'evidence' => 'Tên quy trình chính và mô tả dịch vụ hiện có; một hệ thống cho một lịch. Không suy đoán model/thông số.',
                'source' => self::REFERENCES[$key],
                // The cold procedure names its own primary machine in the steps; this is not a second dependency.
                'completeness' => $key === 'cold' && $steps !== ''
                    ? (preg_match('/xông|hút dầu|hút mụn|assh|tia tím|điện tím|laser|ipl|máy (?!cool\s*[- ]?\s*relax)/u', $steps) === 1 ? 'partial' : 'primary_verified')
                    : (preg_match('/xông|hút dầu|hút mụn|assh|tia tím|điện di lạnh/u', $description) === 1 ? 'partial' : 'primary_verified'),
                'limitation' => 'Xác nhận thiết bị chính; không tự gán thêm máy từ bước phụ, không thay thế hồ sơ quy trình tại cơ sở.'];
        }
        // Inspect the actual procedural section, excluding marketing/cross-selling copy.
        $manualFamily = (str_contains($name, 'bha 20%') && ! str_contains($name, 'combo'))
            || (str_contains($name, 'tca') && str_contains($name, 'nửa lưng'))
            || str_contains($name, 'bằng intimate')
            || str_contains($name, 'ủ trắng vùng')
            || str_contains($name, 'chăm sóc chuyên sâu vùng mắt')
            || str_contains($name, 'thư giãn toàn thân với đá nóng');
        if ($manualFamily && $steps !== '' && ! preg_match('/xông|hút dầu|hút mụn|máy|thiết bị|laser|ipl|assh|phi thuyền|electroporation/u', $steps)) {
            return ['classification' => 'zero', 'equipment' => null, 'quantity' => 0,
                'evidence' => 'Đã đọc các bước thực hiện: thoa sản phẩm, làm sạch, khăn/đá và thao tác thủ công. Không có máy quản lý công suất; không coi vật tư, camera/soi da tư vấn là tài nguyên đặt lịch.',
                'source' => str_contains($name, 'bha') || str_contains($name, 'tca') || str_contains($name, 'intimate') ? 'https://www.aad.org/public/cosmetic/younger-looking/chemical-peels-faqs' : null];
        }
        if ((str_contains($name, 'kem biotone') || str_contains($name, 'với tinh dầu'))
            && str_contains($description, 'massage') && ! preg_match('/máy|thiết bị|laser|\\brf\\b|ipl/u', $description)) {
            return ['classification' => 'zero', 'equipment' => null, 'quantity' => 0,
                'evidence' => 'Mô tả quy trình massage thủ công; không yêu cầu máy công nghệ trong nội dung hiện có. Vật tư và giường không thuộc pool này.',
                'source' => null];
        }

        $reason = match (true) {
            str_contains($description, 'phi thuyền') || preg_match('/máy (vòm|vòng)/u', $description) === 1 => 'Quy trình nêu máy vòm/phi thuyền nhưng chưa có định danh, nguyên lý hoặc hướng dẫn model. Không mặc định là hồng ngoại hay gộp hai máy thành một.',
            str_contains($description, 'assh') || str_contains($name, 'assh') => 'Quy trình có chiếu ánh sáng sinh học ASSH nhưng chưa xác định hệ thống/model, số lượng hoặc công nghệ thay thế. Không mặc định LED.',
            str_contains($description, 'xông') || str_contains($description, 'hút dầu') => 'Đã xác minh thao tác chính thoa sản phẩm/tẩy da chết; quy trình còn xông/hút chưa rõ là máy dùng chung hay công cụ phụ. Không tự coi toàn bộ quy trình là không dùng máy.',
            $steps === '' => 'Catalog chưa mô tả đầy đủ các bước thực hiện và thiết bị; tên chăm sóc/mặt nạ không đủ để xác nhận zero equipment.',
            default => 'Chưa đủ bằng chứng cho toàn bộ thiết bị bắt buộc hoặc quy trình không dùng máy; cần hồ sơ thao tác/model tại cơ sở.',
        };

        return ['classification' => 'unresolved', 'equipment' => null, 'quantity' => null,
            'evidence' => $reason,
            'source' => null];
    }
}
