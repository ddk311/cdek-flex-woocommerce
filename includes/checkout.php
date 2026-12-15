<?php
defined('ABSPATH') || exit;
final class CFW_Checkout {
    public static function boot(): void {
        add_filter('woocommerce_cart_shipping_packages', static function ($packages) {
            foreach ($packages as $key => &$package) { $package['cfw_key'] = $key; $package['cfw_selection'] = WC()->session ? WC()->session->get('cfw_selection_' . $key, []) : []; }
            return $packages;
        });
        add_action('woocommerce_review_order_before_payment', [self::class, 'render']);
        add_action('wp_enqueue_scripts', [self::class, 'scripts']);
        foreach (['wp_ajax_cfw_checkout', 'wp_ajax_nopriv_cfw_checkout'] as $hook) { add_action($hook, [self::class, 'ajax']); }
        add_action('woocommerce_after_checkout_validation', static function ($data, $errors) {
            try { self::validate(($data['payment_method'] ?? '') === 'cod'); self::validate_phone($data['shipping_phone'] ?? $data['billing_phone'] ?? ''); } catch (Throwable $e) { $errors->add('cfw', $e->getMessage()); }
        }, 10, 2);
        add_action('woocommerce_store_api_checkout_update_order_meta', static function ($order) {
            try { self::validate($order->get_payment_method() === 'cod'); self::validate_phone($order->get_shipping_phone() ?: $order->get_billing_phone()); } catch (Throwable $e) { throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('cfw', $e->getMessage(), 400); }
        });
        add_action('woocommerce_checkout_create_order_shipping_item', [self::class, 'save_item'], 10, 4);
        add_action('woocommerce_blocks_loaded', static function () {
            if (function_exists('woocommerce_store_api_register_update_callback')) {
                woocommerce_store_api_register_update_callback(['namespace' => 'cdek-flex', 'callback' => [self::class, 'select']]);
            }
        });
        add_action('woocommerce_blocks_checkout_block_registration', static function ($registry) {
            require_once CFW_DIR . 'includes/blocks.php'; $registry->register(new CFW_Blocks());
        });
    }
    public static function destination(array $package, CFW_API $api): array {
        $address = $package['destination']; $hash = CFW_Domain::fingerprint($address);
        $selected = WC()->session ? WC()->session->get('cfw_selection_' . ($package['cfw_key'] ?? 0), []) : [];
        if (($selected['hash'] ?? '') === $hash && !empty($selected['city'])) { return $selected; }
        if (empty($address['country']) || empty($address['city'])) { throw new RuntimeException('Укажите страну и город доставки.'); }
        $cities = $api->cities($address['country'], $address['city'], $address['postcode'] ?? '');
        if (count($cities) !== 1) { throw new RuntimeException('Уточните населённый пункт в блоке «Доставка СДЭК».'); }
        return ['city' => (int) $cities[0]['code'], 'hash' => $hash, 'point' => ''];
    }
    private static function package(int $key): array {
        $packages = WC()->cart->get_shipping_packages();
        if (!isset($packages[$key])) { throw new RuntimeException('Корзина изменилась. Обновите оформление заказа.'); }
        return $packages[$key];
    }
    public static function lookup(int $key, int $city = 0): array {
        $package = self::package($key); $address = $package['destination']; $api = new CFW_API();
        if (empty($address['city']) || empty($address['country'])) { throw new RuntimeException('Сначала заполните страну и город доставки.'); }
        $cities = $api->cities($address['country'], $address['city'], $address['postcode'] ?? '');
        if (!$city && count($cities) === 1) { $city = (int) $cities[0]['code']; }
        if ($city && !in_array($city, array_map('intval', array_column($cities, 'code')), true)) { throw new RuntimeException('Город не соответствует адресу доставки.'); }
        $points = [];
        foreach ($city ? $api->points($city) : [] as $point) {
            if (empty($point['is_handout']) || (int) ($point['location']['city_code'] ?? 0) !== $city) { continue; }
            $points[] = [
                'code' => $point['code'], 'type' => $point['type'] ?? 'PVZ',
                'label' => $point['code'] . ' — ' . ($point['location']['address'] ?? '') . ' · ' . ($point['work_time'] ?? ''),
                'lat' => (float) ($point['location']['latitude'] ?? 0), 'lon' => (float) ($point['location']['longitude'] ?? 0),
            ];
        }
        return ['hash' => CFW_Domain::fingerprint($address), 'city' => $city,
            'cities' => array_map(static fn($row) => ['code' => (int) $row['code'], 'label' => implode(', ', array_filter([$row['city'], $row['sub_region'] ?? '', $row['region'] ?? '']))], $cities), 'points' => $points];
    }
    public static function select(array $data): void {
        $key = absint($data['package'] ?? 0); $city = absint($data['city'] ?? 0);
        $lookup = self::lookup($key, $city);
        if (!$city || !hash_equals($lookup['hash'], (string) ($data['hash'] ?? ''))) { throw new RuntimeException('Адрес изменился. Выберите город и ПВЗ заново.'); }
        $point = sanitize_text_field($data['point'] ?? '');
        if ($point !== '' && !in_array($point, array_column($lookup['points'], 'code'), true)) { throw new RuntimeException('ПВЗ не относится к выбранному городу.'); }
        WC()->session->set('cfw_selection_' . $key, ['city' => $city, 'hash' => $lookup['hash'], 'point' => $point]);
        WC()->session->__unset('shipping_for_package_' . $key);
    }
    public static function check_point(array $point, int $city, int $mode, array $boxes, bool $cod): void {
        if (empty($point['is_handout']) || (int) ($point['location']['city_code'] ?? 0) !== $city) { throw new RuntimeException('Выбранный ПВЗ недоступен. Выберите другой.'); }
        $type = $point['type'] ?? 'PVZ';
        if (in_array($mode, [6, 7], true) && $type !== 'POSTAMAT') { throw new RuntimeException('Этот тариф требует выбора постамата.'); }
        if (in_array($mode, [2, 4], true) && $type !== 'PVZ') { throw new RuntimeException('Этот тариф требует выбора ПВЗ.'); }
        if ($cod && empty($point['have_cashless']) && empty($point['have_cash'])) { throw new RuntimeException('В выбранном пункте нельзя оплатить заказ при получении.'); }
        foreach ($boxes as $box) {
            if (!empty($point['weight_max']) && $box['weight'] / 1000 > (float) $point['weight_max']) { throw new RuntimeException('Груз тяжелее лимита выбранного ПВЗ.'); }
            if (!empty($point['weight_min']) && $box['weight'] / 1000 < (float) $point['weight_min']) { throw new RuntimeException('Вес груза ниже минимума выбранного ПВЗ.'); }
            if (!empty($point['dimensions'])) {
                $fits = false; $size = [$box['length'], $box['width'], $box['height']]; sort($size);
                foreach ($point['dimensions'] as $cell) { $limit = [(float) ($cell['width'] ?? 0), (float) ($cell['height'] ?? 0), (float) ($cell['depth'] ?? 0)]; sort($limit); if ($size[0] <= $limit[0] && $size[1] <= $limit[1] && $size[2] <= $limit[2]) { $fits = true; break; } }
                if (!$fits) { throw new RuntimeException('Груз не помещается в ячейку постамата.'); }
            }
        }
    }
    private static function validate_phone(string $phone): void {
        foreach (WC()->session->get('chosen_shipping_methods', []) as $method) {
            if (str_starts_with($method, 'cdek_flex:') && strlen(preg_replace('/\D/', '', $phone)) < 7) { throw new RuntimeException('Для доставки СДЭК укажите телефон получателя.'); }
        }
    }
    public static function validate(bool $cod = false): void {
        $chosen = WC()->session->get('chosen_shipping_methods', []); $api = new CFW_API();
        foreach (WC()->shipping()->get_packages() as $key => $package) {
            $rate = $package['rates'][$chosen[$key] ?? ''] ?? null;
            if (!$rate || $rate->get_method_id() !== 'cdek_flex') { continue; }
            $meta = $rate->get_meta_data();
            if (($meta['_cfw_address_hash'] ?? '') !== CFW_Domain::fingerprint($package['destination'])) { throw new RuntimeException('Адрес СДЭК изменился. Пересчитайте доставку.'); }
            if (!CFW_Domain::point_mode((int) $meta['_cfw_mode'])) { continue; }
            $selected = WC()->session->get('cfw_selection_' . $key, []);
            if (($selected['hash'] ?? '') !== $meta['_cfw_address_hash'] || empty($selected['point']) || (int) $selected['city'] !== (int) $meta['_cfw_city']) { throw new RuntimeException('Выберите пункт выдачи СДЭК для посылки ' . ($key + 1) . '.'); }
            $points = array_column($api->points((int) $meta['_cfw_city']), null, 'code');
            self::check_point($points[$selected['point']] ?? [], (int) $meta['_cfw_city'], (int) $meta['_cfw_mode'], $meta['_cfw_packages'], $cod);
        }
    }
    public static function save_item($item, $key, $package, $order): void {
        if ($item->get_method_id() !== 'cdek_flex') { return; }
        $selected = WC()->session->get('cfw_selection_' . $key, []);
        if (CFW_Domain::point_mode((int) $item->get_meta('_cfw_mode')) && ($selected['hash'] ?? '') === CFW_Domain::fingerprint($package['destination'])) {
            $item->add_meta_data('_cfw_point', $selected['point'] ?? '', true);
            $item->add_meta_data('ПВЗ СДЭК', $selected['point'] ?? '', true);
        }
    }
    public static function ajax(): void {
        check_ajax_referer('cfw_checkout', 'nonce');
        try {
            if (!WC()->cart) { wc_load_cart(); }
            if (!WC()->session) { throw new RuntimeException('Сессия истекла. Обновите страницу.'); }
            $bucket = 'cfw_rate_' . hash('sha256', WC()->session->get_customer_id());
            $count = (int) get_transient($bucket);
            if ($count >= 60) { throw new RuntimeException('Слишком много запросов. Повторите через минуту.'); }
            set_transient($bucket, $count + 1, MINUTE_IN_SECONDS);
            $data = wc_clean(wp_unslash($_POST));
            if (($data['operation'] ?? '') === 'select') { self::select($data); wp_send_json_success([]); }
            if (($data['operation'] ?? '') === 'packages') {
                $out = [];
                foreach (WC()->cart->get_shipping_packages() as $key => $package) {
                    $zone = WC_Shipping_Zones::get_zone_matching_package($package);
                    $enabled = array_filter($zone->get_shipping_methods(true), static fn($method) => $method->id === 'cdek_flex');
                    if (!$enabled) { continue; }
                    $out[] = ['key' => $key, 'hash' => CFW_Domain::fingerprint($package['destination']), 'selection' => WC()->session->get('cfw_selection_' . $key, [])];
                }
                wp_send_json_success($out);
            }
            wp_send_json_success(self::lookup(absint($data['package'] ?? 0), absint($data['city'] ?? 0)));
        } catch (Throwable $e) { wp_send_json_error(['message' => $e->getMessage()], 400); }
    }
    public static function render(): void {
        echo '<section class="cfw-checkout" aria-label="Доставка СДЭК"><h3>Доставка СДЭК</h3>';
        echo '<div class="cfw-pickers"></div>';
        echo '</section>';
    }
    public static function scripts(): void {
        if (!is_checkout() || is_order_received_page()) { return; }
        wp_enqueue_style('cfw-checkout', plugins_url('assets/checkout.css', CFW_FILE), [], CFW_VERSION);
        wp_enqueue_script('cfw-picker', plugins_url('assets/picker.js', CFW_FILE), [], CFW_VERSION, true);
        wp_localize_script('cfw-picker', 'CFW', ['ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('cfw_checkout'), 'mapKey' => CFW_Settings::config()['yandex_key'] ?? '']);
        if (!has_block('woocommerce/checkout')) { wp_enqueue_script('cfw-classic', plugins_url('assets/classic.js', CFW_FILE), ['jquery', 'cfw-picker'], CFW_VERSION, true); }
    }
}
