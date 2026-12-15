<?php
defined('ABSPATH') || exit;
final class CFW_Shipping extends WC_Shipping_Method {
    public function __construct($instance_id = 0) {
        $this->id = 'cdek_flex'; $this->instance_id = absint($instance_id); $this->method_title = 'CDEK Flex';
        $this->method_description = 'Все доступные тарифы СДЭК или выбранные коды. ПВЗ, постаматы и курьер. Цена покупателю задаётся отдельно от цены СДЭК.';
        $this->supports = ['shipping-zones', 'instance-settings', 'instance-settings-modal'];
        $this->instance_form_fields = self::fields(); $this->init_settings(); $this->init_instance_settings();
        $this->title = $this->get_option('title', 'СДЭК'); $this->tax_status = $this->get_option('tax_status', 'none');
        add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
    }
    public static function fields(): array {
        $fields = [];
        foreach ([
            'title' => ['Название', 'СДЭК'], 'tariffs' => ['Коды тарифов через запятую (пусто — все доступные)', ''],
            'fee' => ['Наценка, руб. (отрицательное число — скидка)', '0'], 'percent' => ['Наценка, % (отрицательное число — скидка)', '0'],
            'fixed' => ['Фиксированная цена, руб. (пусто — расчёт API)', ''], 'free_min' => ['Порог бесплатной доставки, руб.', ''],
            'free_title' => ['Название бесплатной доставки', 'СДЭК — бесплатно'],
            'min_total' => ['Минимальная стоимость товаров, руб.', ''], 'max_total' => ['Максимальная стоимость товаров, руб.', ''],
            'min_weight' => ['Минимальный вес, г', ''], 'max_weight' => ['Максимальный вес, г', ''],
            'exclude_classes' => ['Исключённые ID классов доставки через запятую', ''],
            'sender_city' => ['Код города склада (пусто — общие настройки)', ''],
            'sender_point' => ['ПВЗ склада (пусто — общие настройки)', ''], 'sender_address' => ['Адрес склада (пусто — общие настройки)', ''],
            'services' => ['Дополнительные услуги: JSON-массив code/parameter', '[]'],
        ] as $key => [$title, $default]) { $fields[$key] = ['title' => $title, 'default' => $default, 'type' => $key === 'services' ? 'textarea' : 'text']; }
        $fields['show'] = ['title' => 'Показывать тарифы', 'type' => 'select', 'default' => 'all', 'options' => ['all' => 'Все доступные', 'cheapest' => 'Самый дешёвый', 'first' => 'Первый доступный в порядке кодов']];
        $fields['delivery'] = ['title' => 'Получение', 'type' => 'select', 'default' => 'all', 'options' => ['all' => 'ПВЗ и курьер', 'point' => 'ПВЗ / постамат', 'door' => 'Курьер']];
        $fields['free_rule'] = ['title' => 'Бесплатная доставка', 'type' => 'select', 'default' => '', 'options' => ['' => 'Выключена', 'always' => 'Всегда', 'minimum' => 'По сумме', 'coupon' => 'По купону бесплатной доставки', 'either' => 'Сумма ИЛИ купон', 'both' => 'Сумма И купон']];
        $fields['before_discount'] = ['title' => 'Порог бесплатной доставки до скидки', 'type' => 'checkbox', 'default' => 'no'];
        $fields['tax_status'] = ['title' => 'Налог на доставку', 'type' => 'select', 'default' => 'none', 'options' => ['none' => 'Не начислять', 'taxable' => 'Начислять по настройкам WooCommerce']];
        return $fields;
    }
    public function warehouse(): array {
        $config = CFW_Settings::config();
        foreach (['sender_city', 'sender_point', 'sender_address'] as $key) {
            if ($this->get_option($key, '') !== '') { $config[$key] = $this->get_option($key); }
        }
        return $config;
    }
    public static function rows(array $contents): array {
        $rows = [];
        foreach ($contents as $key => $line) {
            $product = $line['data'];
            if (!$product || !$product->needs_shipping()) { continue; }
            $row = ['key' => $key, 'product_id' => $product->get_id(), 'name' => $product->get_name(), 'sku' => $product->get_sku() ?: (string) $product->get_id(), 'quantity' => $line['quantity'], 'total' => (float) ($line['line_total'] ?? 0) + (float) ($line['line_tax'] ?? 0)];
            $row['weight'] = wc_get_weight((float) $product->get_weight(), 'g');
            foreach (['length', 'width', 'height'] as $dimension) { $row[$dimension] = wc_get_dimension((float) $product->{'get_' . $dimension}(), 'cm'); }
            $rows[] = $row;
        }
        return $rows;
    }
    public function calculate_shipping($package = []) {
        if (get_woocommerce_currency() !== 'RUB') { return; }
        try {
            $config = $this->warehouse(); $rows = self::rows($package['contents']);
            $boxes = CFW_Domain::packages($rows, $config); $weight = array_sum(array_column($boxes, 'weight'));
            $total = (float) ($package['contents_cost'] ?? 0);
            foreach (['min_total' => [$total, true], 'max_total' => [$total, false], 'min_weight' => [$weight, true], 'max_weight' => [$weight, false]] as $key => [$value, $min]) {
                $limit = $this->get_option($key, '');
                if ($limit !== '' && ($min ? $value < (float) $limit : $value > (float) $limit)) { return; }
            }
            $excluded = array_filter(array_map('absint', explode(',', $this->get_option('exclude_classes', ''))));
            foreach ($package['contents'] as $line) { if (in_array($line['data']->get_shipping_class_id(), $excluded, true)) { return; } }
            $api = new CFW_API();
            $destination = CFW_Checkout::destination($package, $api);
            if (empty($config['sender_city'])) { return; }
            $payload = ['type' => 1, 'currency' => 1, 'from_location' => ['code' => (int) $config['sender_city']], 'to_location' => ['code' => $destination['city']], 'packages' => array_map(static function ($box) { unset($box['_row'], $box['_unit'], $box['number']); return $box; }, $boxes)];
            $services = json_decode($this->get_option('services', '[]'), true);
            if (!is_array($services)) { throw new RuntimeException('Некорректный JSON дополнительных услуг.'); }
            if ($services) { $payload['services'] = $services; }
            $result = $api->request('POST', 'calculator/tarifflist', $payload, 300);
            $codes = array_values(array_filter(array_map('absint', explode(',', $this->get_option('tariffs', '')))));
            $rates = array_values(array_filter($result['tariff_codes'] ?? [], function ($rate) use ($codes, $config) {
                $mode = (int) ($rate['delivery_mode'] ?? 0); $point = CFW_Domain::point_mode($mode);
                if (!in_array($mode, [1, 2, 3, 4, 6, 7], true) || !isset($rate['delivery_sum'])) { return false; }
                if ($codes && !in_array((int) $rate['tariff_code'], $codes, true)) { return false; }
                if (CFW_Domain::sender_point_mode($mode) && empty($config['sender_point'])) { return false; }
                if (!CFW_Domain::sender_point_mode($mode) && empty($config['sender_address'])) { return false; }
                return !($this->get_option('delivery') === 'point' && !$point) && !($this->get_option('delivery') === 'door' && $point);
            }));
            if ($services) {
                foreach ($rates as $index => &$candidate) {
                    try {
                        $detail = $api->request('POST', 'calculator/tariff', array_merge($payload, ['tariff_code' => (int) $candidate['tariff_code']]), 300);
                        if (!isset($detail['total_sum'])) { unset($rates[$index]); continue; }
                        $candidate['delivery_sum'] = $detail['total_sum'];
                    } catch (Throwable $e) { unset($rates[$index]); }
                }
                unset($candidate); $rates = array_values($rates);
            }
            if ($this->get_option('show') === 'first' && $codes) {
                usort($rates, static fn($a, $b) => array_search((int) $a['tariff_code'], $codes, true) <=> array_search((int) $b['tariff_code'], $codes, true));
            } else { usort($rates, static fn($a, $b) => $a['delivery_sum'] <=> $b['delivery_sum']); }
            if (in_array($this->get_option('show'), ['first', 'cheapest'], true)) { $rates = array_slice($rates, 0, 1); }
            $coupon = false;
            foreach (WC()->cart ? WC()->cart->get_coupons() : [] as $c) { if ($c->is_valid() && $c->get_free_shipping()) { $coupon = true; } }
            $subtotal = $total;
            if ($this->get_option('before_discount') === 'yes') { $subtotal = array_sum(array_column($package['contents'], 'line_subtotal')); }
            foreach ($rates as $rate) {
                $cost = CFW_Domain::price((float) $rate['delivery_sum'], $this->instance_settings, $subtotal, $coupon);
                $code = (int) $rate['tariff_code'];
                $label = ($cost === 0.0 ? $this->get_option('free_title', $this->title) : $this->title) . ': ' . $rate['tariff_name'];
                if (isset($rate['period_min'], $rate['period_max'])) { $label .= ' (' . (int) $rate['period_min'] . '–' . (int) $rate['period_max'] . ' раб. дн.)'; }
                $this->add_rate(['id' => $this->get_rate_id($code), 'label' => $label, 'cost' => $cost, 'package' => $package, 'meta_data' => [
                    '_cfw_tariff' => $code, '_cfw_mode' => (int) $rate['delivery_mode'], '_cfw_city' => $destination['city'],
                    '_cfw_api_price' => (float) $rate['delivery_sum'], '_cfw_rows' => $rows, '_cfw_packages' => $boxes,
                    '_cfw_origin' => array_intersect_key($config, array_flip(['sender_city', 'sender_point', 'sender_address'])),
                    '_cfw_services' => $services, '_cfw_address_hash' => CFW_Domain::fingerprint($package['destination']),
                ]]);
            }
        } catch (Throwable $e) {
            // No requests, addresses, tokens or API response bodies are logged.
            if (WC()->session) { WC()->session->set('cfw_calculation_error', $e->getMessage()); }
        }
    }
}
