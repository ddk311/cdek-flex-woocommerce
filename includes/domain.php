<?php
defined('ABSPATH') || exit;
/** Pure business rules shared by checkout and shipment creation. */
final class CFW_Domain {
    public static function price(float $base, array $rules, float $subtotal, bool $coupon): float {
        $minimum = ($rules['free_min'] ?? '') !== '' && $subtotal >= (float) $rules['free_min'];
        $free = match ($rules['free_rule'] ?? '') {
            'always' => true, 'minimum' => $minimum, 'coupon' => $coupon,
            'either' => $minimum || $coupon, 'both' => $minimum && $coupon, default => false,
        };
        if ($free) { return 0.0; }
        if (($rules['fixed'] ?? '') !== '') { return max(0, (float) $rules['fixed']); }
        return round(max(0, $base * (1 + (float) ($rules['percent'] ?? 0) / 100) + (float) ($rules['fee'] ?? 0)), 2);
    }
    public static function point_mode(int $mode): bool { return in_array($mode, [2, 4, 6, 7], true); }
    public static function sender_point_mode(int $mode): bool { return in_array($mode, [3, 4, 7], true); }
    public static function fingerprint(array $address): string {
        $normalized = [];
        foreach (['country', 'state', 'city', 'postcode'] as $key) {
            $normalized[$key] = mb_strtolower(trim((string) ($address[$key] ?? '')));
        }
        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE));
    }
    /** Exact kopeck allocation: quantity > 1 may require two API lines. */
    public static function money_lines(array $item, int $cents, int $quantity): array {
        if ($quantity < 1 || $cents < 0) { throw new RuntimeException('Некорректная сумма или количество товара.'); }
        $low = intdiv($cents, $quantity); $extra = $cents % $quantity; $lines = [];
        foreach ([[$quantity - $extra, $low], [$extra, $low + 1]] as [$count, $price]) {
            if ($count) { $lines[] = array_merge($item, ['amount' => $count, 'payment' => ['value' => $price / 100]]); }
        }
        return $lines;
    }
    public static function packages(array $rows, array $settings): array {
        $packages = [];
        foreach ($rows as $i => $row) {
            $qty = (int) $row['quantity'];
            if ($qty <= 0 || (float) $row['quantity'] !== (float) $qty) { throw new RuntimeException('СДЭК: количество должно быть целым положительным числом.'); }
            $weight = (int) ceil((float) ($row['weight'] ?: ($settings['weight'] ?? 0)));
            $dimensions = [];
            foreach (['length', 'width', 'height'] as $dimension) {
                $dimensions[$dimension] = (int) ceil((float) ($row[$dimension] ?: ($settings[$dimension] ?? 0)));
                if ($dimensions[$dimension] < 1) { throw new RuntimeException('Укажите габариты товаров или значения по умолчанию в настройках СДЭК.'); }
            }
            if ($weight < 1) { throw new RuntimeException('Укажите вес товаров или значение по умолчанию в настройках СДЭК.'); }
            // Each unit is an independent place; an operator can replace this packing before submission.
            for ($unit = 0; $unit < $qty; $unit++) {
                $packages[] = array_merge(['number' => (string) (count($packages) + 1), 'weight' => $weight, '_row' => $i, '_unit' => $unit], $dimensions);
            }
        }
        if (!$packages) { throw new RuntimeException('В отправлении нет физических товаров.'); }
        return $packages;
    }
    public static function validate_packages(array $packages): array {
        if (!$packages) { throw new RuntimeException('Нужно хотя бы одно грузовое место.'); }
        $numbers = [];
        foreach ($packages as $package) {
            $number = (string) ($package['number'] ?? '');
            if ($number === '' || isset($numbers[$number])) { throw new RuntimeException('Номера грузовых мест должны быть уникальны.'); }
            $numbers[$number] = true;
            foreach (['weight', 'length', 'width', 'height'] as $field) {
                if (!isset($package[$field]) || !is_numeric($package[$field]) || $package[$field] < 1 || floor($package[$field]) != $package[$field]) {
                    throw new RuntimeException('Вес (г) и размеры (см) должны быть целыми положительными числами.');
                }
            }
        }
        return $packages;
    }
}
