<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Real-world seed definitions for the spec engine (Arabic labels). A superset of the legacy
 * SpecSchema (every legacy field key and option value is kept, so existing products stay valid).
 *
 * Shape: [categorySlug => ['fields' => [field...], 'types' => [typeKey => ['label','icon','fields'=>[...]]]]]
 * Field: key,label,type,group,required,filter,search,card,unit,min,max,len,help,other,private,when,o(options).
 * Options: list of "value" (label = value) or value => label pairs.
 */
final class SpecSeedData
{
    /**
     * Operating systems (legacy schema and engine seed share this list). win11/win10 stay for existing products;
     * the editions were added in round C.7 and reach an already-seeded engine through the SpecOptionsTopUp migration.
     */
    public const OS_OPTIONS = [
        'win11' => 'Windows 11', 'win11_home' => 'Windows 11 Home', 'win11_pro' => 'Windows 11 Pro',
        'win10' => 'Windows 10', 'win10_home' => 'Windows 10 Home', 'win10_pro' => 'Windows 10 Pro',
        'macos' => 'macOS', 'linux' => 'Linux', 'none' => 'بدون نظام',
    ];

    private static function f(string $key, string $label, string $type, array $o = []): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type] + $o;
    }

    private static function colors(): array
    {
        return ['black' => 'أسود', 'white' => 'أبيض', 'silver' => 'فضي', 'gray' => 'رمادي', 'blue' => 'أزرق',
            'red' => 'أحمر', 'green' => 'أخضر', 'gold' => 'ذهبي', 'pink' => 'وردي', 'purple' => 'بنفسجي'];
    }

    private static function gens(): array
    {
        $o = [];
        for ($i = 4; $i <= 14; $i++) {
            $o[(string) $i] = 'الجيل ' . $i;
        }
        return $o;
    }

    private static function gb(array $values): array
    {
        $o = [];
        foreach ($values as $v) {
            $o[(string) $v] = $v >= 1024 ? ($v / 1024) . ' TB' : $v . ' GB';
        }
        return $o;
    }

    private static function conn(): array
    {
        return ['bluetooth' => 'بلوتوث', 'wired' => 'سلكي', 'wireless_24' => 'لاسلكي 2.4GHz'];
    }

    /** @return array<string,array> */
    public static function all(): array
    {
        $F = static fn (string $k, string $l, string $t, array $o = []): array => self::f($k, $l, $t, $o);

        $laptop = [
            $F('model', 'الموديل', 'text', ['group' => 'basic', 'required' => 1, 'search' => 1, 'len' => 80]),
            $F('cpu_brand', 'ماركة المعالج', 'select', ['group' => 'cpu', 'filter' => 1, 'o' => ['intel' => 'Intel', 'amd' => 'AMD', 'apple' => 'Apple', 'qualcomm' => 'Qualcomm'], 'other' => 1]),
            $F('cpu_family', 'المعالج', 'select', ['group' => 'cpu', 'required' => 1, 'filter' => 1, 'card' => 1, 'other' => 1, 'o' => [
                'i3' => 'Core i3', 'i5' => 'Core i5', 'i7' => 'Core i7', 'i9' => 'Core i9',
                'ryzen3' => 'Ryzen 3', 'ryzen5' => 'Ryzen 5', 'ryzen7' => 'Ryzen 7', 'ryzen9' => 'Ryzen 9',
                'm1' => 'Apple M1', 'm2' => 'Apple M2', 'm3' => 'Apple M3', 'celeron' => 'Celeron', 'pentium' => 'Pentium']]),
            $F('cpu_gen', 'جيل المعالج', 'select', ['group' => 'cpu', 'filter' => 1, 'o' => self::gens(),
                'when' => ['field' => 'cpu_family', 'in' => ['i3', 'i5', 'i7', 'i9', 'ryzen3', 'ryzen5', 'ryzen7', 'ryzen9']]]),
            $F('cpu_model', 'رقم المعالج', 'text', ['group' => 'cpu', 'len' => 20, 'help' => 'مثال: 8350U']),
            $F('ram_gb', 'حجم الرام', 'select', ['group' => 'memory', 'required' => 1, 'filter' => 1, 'card' => 1, 'other' => 1, 'o' => self::gb([4, 8, 16, 32, 64])]),
            $F('ram_type', 'نوع الرام', 'select', ['group' => 'memory', 'filter' => 1, 'o' => ['DDR3' => 'DDR3', 'DDR4' => 'DDR4', 'DDR5' => 'DDR5', 'LPDDR4' => 'LPDDR4', 'LPDDR5' => 'LPDDR5']]),
            $F('storage_gb', 'سعة التخزين', 'select', ['group' => 'memory', 'required' => 1, 'filter' => 1, 'card' => 1, 'other' => 1, 'o' => self::gb([128, 256, 512, 1024, 2048])]),
            $F('storage_type', 'نوع التخزين', 'multiselect', ['group' => 'memory', 'required' => 1, 'filter' => 1, 'card' => 1, 'o' => ['SSD' => 'SSD (SATA)', 'NVMe' => 'SSD (NVMe)', 'HDD' => 'HDD', 'eMMC' => 'eMMC']]),
            $F('screen_inch', 'حجم الشاشة', 'select', ['group' => 'screen', 'required' => 1, 'filter' => 1, 'other' => 1, 'unit' => 'بوصة', 'o' => ['11.6' => '11.6 بوصة', '13.3' => '13.3 بوصة', '14' => '14 بوصة', '15.6' => '15.6 بوصة', '17.3' => '17.3 بوصة']]),
            $F('resolution', 'الدقة', 'select', ['group' => 'screen', 'o' => ['HD' => 'HD', 'FHD' => 'Full HD', 'QHD' => 'QHD', '4K' => '4K'], 'other' => 1]),
            $F('panel', 'نوع الشاشة', 'select', ['group' => 'screen', 'other' => 1, 'o' => ['IPS' => 'IPS', 'TN' => 'TN', 'OLED' => 'OLED']]),
            $F('touch', 'شاشة لمس', 'boolean', ['group' => 'screen']),
            $F('gpu_kind', 'بطاقة الرسوميات', 'select', ['group' => 'gpu', 'required' => 1, 'filter' => 1, 'o' => ['integrated' => 'مدمج', 'dedicated' => 'مخصص']]),
            $F('gpu_model', 'موديل الكرت', 'text', ['group' => 'gpu', 'len' => 40, 'help' => 'مثال: Iris Xe أو GTX 1650']),
            $F('battery_health', 'صحة البطارية', 'number', ['group' => 'extra', 'unit' => '%', 'min' => 1, 'max' => 100]),
            $F('battery_hours', 'البطارية (ساعات تقريباً)', 'number', ['group' => 'extra', 'unit' => 'ساعة', 'min' => 1, 'max' => 24]),
            $F('keyboard_layout', 'لغة الكيبورد', 'multiselect', ['group' => 'extra', 'o' => ['ar' => 'عربي', 'en' => 'إنجليزي']]),
            $F('keyboard_backlit', 'إضاءة الكيبورد', 'boolean', ['group' => 'extra']),
            $F('webcam', 'كاميرا ويب', 'boolean', ['group' => 'extra']),
            $F('ports', 'المنافذ', 'multiselect', ['group' => 'extra', 'other' => 1, 'o' => ['usb_a' => 'USB-A', 'usb_c' => 'USB-C', 'hdmi' => 'HDMI', 'lan' => 'LAN', 'sd' => 'قارئ SD', 'audio' => 'منفذ سماعة']]),
            $F('os', 'نظام التشغيل', 'select', ['group' => 'extra', 'other' => 1, 'o' => self::OS_OPTIONS]),
            $F('weight_kg', 'الوزن', 'number', ['group' => 'extra', 'unit' => 'كجم', 'min' => 0.3, 'max' => 6]),
            $F('color', 'اللون', 'select', ['group' => 'extra', 'other' => 1, 'o' => self::colors()]),
            $F('included_items', 'المرفقات', 'multiselect', ['group' => 'extra', 'other' => 1, 'o' => ['charger' => 'شاحن', 'bag' => 'حقيبة', 'box' => 'كرتونة']]),
        ];

        $phone = [
            $F('model', 'الموديل', 'text', ['group' => 'basic', 'required' => 1, 'search' => 1, 'len' => 80]),
            $F('storage_gb', 'سعة التخزين', 'select', ['group' => 'memory', 'required' => 1, 'filter' => 1, 'card' => 1, 'other' => 1, 'o' => self::gb([32, 64, 128, 256, 512, 1024])]),
            $F('ram_gb', 'حجم الرام', 'select', ['group' => 'memory', 'required' => 1, 'filter' => 1, 'card' => 1, 'other' => 1, 'o' => self::gb([2, 3, 4, 6, 8, 12, 16])]),
            $F('color', 'اللون', 'select', ['group' => 'extra', 'other' => 1, 'o' => self::colors()]),
            $F('screen_inch', 'حجم الشاشة (بوصة)', 'number', ['group' => 'screen', 'unit' => 'بوصة', 'min' => 3, 'max' => 8]),
            $F('camera_mp', 'الكاميرا الرئيسية (ميجابكسل)', 'number', ['group' => 'extra', 'unit' => 'MP', 'min' => 2, 'max' => 250]),
            $F('battery_mah', 'البطارية (mAh)', 'number', ['group' => 'extra', 'unit' => 'mAh', 'min' => 1000, 'max' => 10000]),
            $F('battery_health', 'صحة البطارية', 'number', ['group' => 'extra', 'unit' => '%', 'min' => 1, 'max' => 100]),
            $F('sim_count', 'عدد الشرائح', 'select', ['group' => 'extra', 'o' => ['1' => 'شريحة واحدة', '2' => 'شريحتان']]),
            $F('network', 'الشبكة', 'select', ['group' => 'extra', 'required' => 1, 'filter' => 1, 'card' => 1, 'o' => ['4g' => '4G', '5g' => '5G']]),
            $F('imei', 'IMEI (خاص بالإدارة)', 'text', ['group' => 'private', 'private' => 1, 'len' => 20, 'help' => 'لا يظهر للزبائن أبداً']),
            $F('repaired', 'سبق إصلاحه', 'boolean', ['group' => 'extra']),
            $F('biometric_ok', 'البصمة / الوجه تعمل', 'boolean', ['group' => 'extra']),
            $F('included_items', 'المرفقات', 'multiselect', ['group' => 'extra', 'other' => 1, 'o' => ['charger' => 'شاحن', 'cable' => 'كيبل', 'box' => 'كرتونة', 'case' => 'غطاء', 'earbuds' => 'سماعة']]),
        ];

        $compat = $F('compat', 'التوافق', 'multiselect', ['group' => 'extra', 'other' => 1, 'o' => ['laptop' => 'لابتوب', 'phone' => 'هاتف', 'tablet' => 'تابلت', 'desktop' => 'كمبيوتر مكتبي']]);
        $accessoryCommon = [
            $F('model', 'الموديل', 'text', ['group' => 'basic', 'search' => 1, 'len' => 80]),
            $F('color', 'اللون', 'select', ['group' => 'extra', 'other' => 1, 'o' => self::colors()]),
            $compat,
        ];
        $compatText = $F('compat_models', 'الموديلات المتوافقة', 'text', ['group' => 'basic', 'len' => 160, 'search' => 1, 'help' => 'اكتب الموديلات مفصولة بفاصلة']);

        $types = [
            'mouse' => ['ماوس', 'mouse', [
                $F('connection', 'الاتصال', 'multiselect', ['required' => 1, 'filter' => 1, 'card' => 1, 'o' => self::conn()]),
                $F('dpi', 'الدقة (DPI)', 'number', ['min' => 200, 'max' => 32000, 'unit' => 'DPI']),
                $F('buttons', 'عدد الأزرار', 'number', ['min' => 2, 'max' => 20]),
                $F('battery_type', 'نوع البطارية', 'select', ['other' => 1, 'o' => ['aa' => 'AA', 'aaa' => 'AAA', 'rechargeable' => 'قابلة للشحن']]),
                $F('gaming', 'للألعاب', 'boolean', ['filter' => 1]),
            ]],
            'keyboard' => ['كيبورد', 'keyboard', [
                $F('connection', 'الاتصال', 'multiselect', ['required' => 1, 'filter' => 1, 'card' => 1, 'o' => self::conn()]),
                $F('layout', 'لغة الكيبورد', 'select', ['filter' => 1, 'o' => ['ar_en' => 'عربي + إنجليزي', 'en' => 'إنجليزي']]),
                $F('backlit', 'إضاءة خلفية', 'boolean'),
                $F('switch_type', 'نوع المفاتيح', 'select', ['other' => 1, 'o' => ['membrane' => 'ممبرين', 'mechanical' => 'ميكانيكي', 'scissor' => 'مقص']]),
                $F('kb_size', 'الحجم', 'select', ['other' => 1, 'o' => ['full' => 'كامل', 'tkl' => 'بدون لوحة أرقام', 'compact' => 'صغير']]),
            ]],
            'headphones' => ['سماعات وإيربودز', 'headphones', [
                $F('connection', 'الاتصال', 'multiselect', ['required' => 1, 'filter' => 1, 'card' => 1, 'o' => ['bluetooth' => 'بلوتوث', 'wired_35' => 'سلكي 3.5mm', 'usb' => 'USB', 'wireless_24' => 'لاسلكي 2.4GHz', 'wired' => 'سلكي']]),
                $F('hp_type', 'النوع', 'select', ['filter' => 1, 'o' => ['over_ear' => 'فوق الأذن', 'on_ear' => 'على الأذن', 'in_ear' => 'داخل الأذن']]),
                $F('microphone', 'ميكروفون', 'boolean'),
                $F('noise_cancelling', 'عزل الضوضاء', 'boolean', ['filter' => 1]),
                $F('battery_hours', 'البطارية (ساعات)', 'number', ['min' => 1, 'max' => 200, 'unit' => 'ساعة']),
            ]],
            'speaker' => ['سماعات صوت', 'speaker', [
                $F('connection', 'الاتصال', 'multiselect', ['filter' => 1, 'o' => ['bluetooth' => 'بلوتوث', 'wired' => 'سلكي', 'wired_35' => 'سلكي 3.5mm', 'usb' => 'USB']]),
                $F('power_w', 'القدرة', 'number', ['min' => 1, 'max' => 2000, 'unit' => 'W']),
                $F('battery_hours', 'البطارية (ساعات)', 'number', ['min' => 1, 'max' => 200, 'unit' => 'ساعة']),
                $F('waterproof', 'مقاوم للماء', 'boolean'),
            ]],
            'charger' => ['شواحن ومحولات', 'charger', [
                $F('wattage', 'القدرة', 'number', ['required' => 1, 'min' => 5, 'max' => 300, 'unit' => 'W', 'card' => 1, 'filter' => 1]),
                $F('connector', 'نوع المنفذ', 'select', ['other' => 1, 'filter' => 1, 'o' => ['usb_c' => 'USB-C', 'usb_a' => 'USB-A', 'lightning' => 'Lightning', 'micro_usb' => 'Micro USB', 'magsafe' => 'MagSafe', 'barrel' => 'دائري (لابتوب)']]),
                $F('compat_brands', 'الماركات المتوافقة', 'multiselect', ['other' => 1, 'o' => ['universal' => 'عام', 'apple' => 'Apple', 'samsung' => 'Samsung', 'huawei' => 'Huawei', 'xiaomi' => 'Xiaomi', 'hp' => 'HP', 'dell' => 'Dell', 'lenovo' => 'Lenovo', 'asus' => 'ASUS']]),
            ]],
            'cable' => ['كوابل', 'cable', [
                $F('cable_connector', 'نوع الكيبل', 'select', ['required' => 1, 'other' => 1, 'filter' => 1, 'o' => ['usb_c_usb_c' => 'USB-C إلى USB-C', 'usb_a_usb_c' => 'USB-A إلى USB-C', 'usb_a_lightning' => 'USB-A إلى Lightning', 'usb_c_lightning' => 'USB-C إلى Lightning', 'usb_a_micro' => 'USB-A إلى Micro USB', 'hdmi' => 'HDMI', 'aux' => 'AUX 3.5mm']]),
                $F('length_m', 'الطول', 'number', ['min' => 0.1, 'max' => 20, 'unit' => 'م']),
                $F('wattage', 'أقصى قدرة', 'number', ['min' => 5, 'max' => 300, 'unit' => 'W']),
            ]],
            'power_bank' => ['باور بانك', 'power_bank', [
                $F('capacity_mah', 'السعة', 'number', ['required' => 1, 'min' => 1000, 'max' => 100000, 'unit' => 'mAh', 'card' => 1, 'filter' => 1]),
                $F('output_w', 'قدرة الإخراج', 'number', ['min' => 5, 'max' => 300, 'unit' => 'W']),
                $F('pb_ports', 'المنافذ', 'multiselect', ['other' => 1, 'o' => ['usb_a' => 'USB-A', 'usb_c' => 'USB-C', 'lightning' => 'Lightning', 'micro_usb' => 'Micro USB']]),
            ]],
            'flash_drive' => ['فلاشات وتخزين خارجي', 'storage', [
                $F('capacity_gb', 'السعة', 'select', ['required' => 1, 'other' => 1, 'card' => 1, 'filter' => 1, 'o' => self::gb([16, 32, 64, 128, 256, 512, 1024, 2048, 4096])]),
                $F('interface', 'الواجهة', 'select', ['other' => 1, 'o' => ['usb2' => 'USB 2.0', 'usb3' => 'USB 3.x', 'usb_c' => 'USB-C', 'sata' => 'SATA', 'nvme' => 'NVMe']]),
                $F('speed_mbps', 'السرعة', 'number', ['min' => 1, 'max' => 10000, 'unit' => 'MB/s']),
                $F('drive_kind', 'النوع', 'select', ['o' => ['flash' => 'فلاش', 'ssd' => 'SSD خارجي', 'hdd' => 'هارد خارجي', 'memory_card' => 'كرت ذاكرة']]),
            ]],
            'bag_case' => ['حقائب وأغطية لابتوب', 'bag', [
                $compatText,
                $F('fits_inch', 'مقاس اللابتوب', 'select', ['other' => 1, 'o' => ['13' => '13 بوصة', '14' => '14 بوصة', '15.6' => '15.6 بوصة', '17' => '17 بوصة']]),
                $F('material', 'الخامة', 'text', ['len' => 60]),
            ]],
            'phone_case' => ['أغطية هواتف', 'case', [
                array_merge($compatText, ['required' => 1]),
                $F('material', 'الخامة', 'select', ['other' => 1, 'o' => ['silicone' => 'سيليكون', 'leather' => 'جلد', 'hard' => 'صلب', 'clear' => 'شفاف', 'rugged' => 'مقاوم للصدمات']]),
            ]],
            'screen_protector' => ['لاصقات شاشة', 'shield', [
                array_merge($compatText, ['required' => 1]),
                $F('protector_kind', 'النوع', 'select', ['other' => 1, 'o' => ['tempered_glass' => 'زجاج', 'hydrogel' => 'هيدروجيل', 'privacy' => 'خصوصية', 'matte' => 'مطفي']]),
            ]],
            'webcam' => ['كاميرات ويب', 'webcam', [
                $F('webcam_resolution', 'الدقة', 'select', ['o' => ['720p' => '720p', '1080p' => '1080p', '2k' => '2K', '4k' => '4K']]),
                $F('microphone', 'ميكروفون', 'boolean'),
            ]],
            'router' => ['راوتر وشبكات', 'router', [
                $F('wifi_standard', 'معيار الواي فاي', 'select', ['other' => 1, 'filter' => 1, 'o' => ['wifi4' => 'Wi-Fi 4', 'wifi5' => 'Wi-Fi 5', 'wifi6' => 'Wi-Fi 6', 'wifi6e' => 'Wi-Fi 6E', 'wifi7' => 'Wi-Fi 7']]),
                $F('band', 'النطاق', 'select', ['o' => ['single' => 'أحادي', 'dual' => 'ثنائي', 'tri' => 'ثلاثي']]),
                $F('speed_mbps', 'السرعة', 'number', ['min' => 10, 'max' => 50000, 'unit' => 'Mbps']),
                $F('lan_ports', 'عدد منافذ LAN', 'number', ['min' => 0, 'max' => 48]),
            ]],
            'monitor' => ['شاشات', 'monitor', [
                $F('screen_inch', 'حجم الشاشة', 'number', ['required' => 1, 'min' => 10, 'max' => 100, 'unit' => 'بوصة', 'card' => 1, 'filter' => 1]),
                $F('resolution', 'الدقة', 'select', ['other' => 1, 'filter' => 1, 'o' => ['HD' => 'HD', 'FHD' => 'Full HD', 'QHD' => 'QHD', '4K' => '4K']]),
                $F('refresh_hz', 'معدل التحديث', 'select', ['other' => 1, 'o' => ['60' => '60Hz', '75' => '75Hz', '100' => '100Hz', '144' => '144Hz', '165' => '165Hz', '240' => '240Hz']]),
                $F('panel', 'نوع اللوحة', 'select', ['other' => 1, 'o' => ['IPS' => 'IPS', 'VA' => 'VA', 'TN' => 'TN', 'OLED' => 'OLED']]),
                $F('monitor_ports', 'المنافذ', 'multiselect', ['other' => 1, 'o' => ['hdmi' => 'HDMI', 'displayport' => 'DisplayPort', 'vga' => 'VGA', 'usb_c' => 'USB-C']]),
            ]],
            'printer' => ['طابعات وأحبار', 'printer', [
                $F('print_kind', 'نوع الطابعة', 'select', ['other' => 1, 'o' => ['inkjet' => 'حبر', 'laser' => 'ليزر', 'ink_tank' => 'خزان حبر', 'ink' => 'أحبار وخراطيش']]),
                $F('color_print', 'طباعة ملونة', 'boolean'),
                $F('printer_connection', 'الاتصال', 'multiselect', ['o' => ['usb' => 'USB', 'wifi' => 'Wi-Fi', 'lan' => 'LAN']]),
                $F('ink_model', 'موديل الحبر / الخرطوشة', 'text', ['len' => 60]),
            ]],
            'other' => ['أخرى', 'other', [
                $F('connection', 'الاتصال', 'multiselect', ['filter' => 1, 'o' => ['wired' => 'سلكي', 'bluetooth' => 'بلوتوث', 'wireless_24' => 'لاسلكي 2.4GHz']]),
            ]],
        ];

        $typeDefs = [];
        foreach ($types as $key => [$label, $icon, $fields]) {
            $typeDefs[$key] = ['label' => $label, 'icon' => $icon, 'fields' => $fields];
        }

        return [
            'laptops'     => ['fields' => $laptop, 'types' => []],
            'phones'      => ['fields' => $phone, 'types' => []],
            'accessories' => ['fields' => $accessoryCommon, 'types' => $typeDefs],
        ];
    }
}
