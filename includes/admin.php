<?php
defined('ABSPATH') || exit;
final class CFW_Admin {
    public static function boot(): void {
        add_action('add_meta_boxes', static function () {
            $screens = ['shop_order'];
            if (function_exists('wc_get_page_screen_id')) { $screens[] = wc_get_page_screen_id('shop-order'); }
            foreach ($screens as $screen) { add_meta_box('cfw-shipments', 'CDEK Flex — отправления', [self::class, 'box'], $screen, 'normal', 'default'); }
        });
        add_action('wp_ajax_cfw_admin', [self::class, 'ajax']);
        add_action('admin_post_cfw_download', [self::class, 'download']);
        add_action('admin_enqueue_scripts', static function () {
            $screen = get_current_screen();
            if (!$screen || !in_array($screen->id, ['shop_order', 'woocommerce_page_wc-orders'], true)) { return; }
            wp_enqueue_script('cfw-admin', plugins_url('assets/admin.js', CFW_FILE), ['jquery'], CFW_VERSION, true);
            wp_localize_script('cfw-admin', 'CFWAdmin', ['ajax' => admin_url('admin-ajax.php'), 'download' => admin_url('admin-post.php'), 'nonce' => wp_create_nonce('cfw_admin')]);
        });
        add_filter('plugin_action_links_' . plugin_basename(CFW_FILE), static function ($links) {
            array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=integration&section=cdek_flex')) . '">Настройки</a>'); return $links;
        });
        add_action('admin_notices', static function () {
            if (!current_user_can('manage_woocommerce')) { return; }
            if (get_woocommerce_currency() !== 'RUB') { echo '<div class="notice notice-warning"><p>CDEK Flex: расчёт доступен для RUB. Конвертация валют не настроена.</p></div>'; }
        });
    }
    public static function box($object): void {
        $order = $object instanceof WC_Order ? $object : wc_get_order($object->ID);
        if (!$order || !current_user_can('edit_shop_order', $order->get_id())) { return; }
        echo '<div id="cfw-admin" data-order="' . esc_attr($order->get_id()) . '"><p>Сначала проверьте проект отправления. Запрос создания выполняется один раз; при таймауте используйте проверку состояния.</p>';
        foreach ($order->get_items('shipping') as $item) {
            if ($item->get_method_id() !== 'cdek_flex') { continue; }
            $state = (array) $item->get_meta('_cfw_state');
            echo '<fieldset class="cfw-shipment" data-item="' . esc_attr($item->get_id()) . '" style="border:1px solid #ccd0d4;padding:16px;margin:12px 0"><legend>' . esc_html($item->get_name()) . '</legend>';
            echo '<p>Тариф: ' . esc_html($item->get_meta('_cfw_tariff')) . ' · ПВЗ: ' . esc_html($item->get_meta('_cfw_point')) . ' · Состояние: ' . esc_html($state['status'] ?? 'Черновик') . ' · Трек: ' . esc_html($state['tracking'] ?? '—') . '</p>';
            foreach (['preview' => 'Проверить проект', 'create' => 'Создать отправление', 'refresh' => 'Проверить состояние', 'cancel' => 'Отменить отправление', 'invoice' => 'Сформировать накладную', 'download_invoice' => 'Скачать накладную', 'barcode' => 'Сформировать этикетки', 'download_barcode' => 'Скачать этикетки'] as $action => $label) {
                echo '<button type="button" class="button cfw-action" data-action="' . esc_attr($action) . '" style="margin:3px">' . esc_html($label) . '</button>';
            }
            $packing = $item->get_meta('_cfw_packing') ?: [];
            echo '<details><summary>Упаковка: объединить товары в несколько мест</summary><p>JSON-массив: number, weight (г), length/width/height (см), units — номера единиц товаров с нуля в проекте отправления. Пустой массив возвращает упаковку по умолчанию.</p><textarea class="cfw-packing" rows="6" style="width:100%" aria-label="Упаковка JSON">' . esc_textarea(wp_json_encode($packing, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</textarea><button type="button" class="button cfw-action" data-action="packing">Сохранить упаковку</button></details>';
            echo '<details><summary>Вызвать курьера</summary><p>Дата и время по местному времени склада.</p><input class="cfw-date" type="date" aria-label="Дата забора"> <input class="cfw-from" type="time" value="10:00" aria-label="Начало ожидания"> <input class="cfw-to" type="time" value="18:00" aria-label="Конец ожидания">';
            foreach (['intake' => 'Вызвать', 'intake_refresh' => 'Состояние заявки', 'intake_cancel' => 'Отменить вызов'] as $action => $label) { echo ' <button type="button" class="button cfw-action" data-action="' . esc_attr($action) . '">' . esc_html($label) . '</button>'; }
            echo '</details><pre class="cfw-result" role="status" style="white-space:pre-wrap;max-height:420px;overflow:auto"></pre></fieldset>';
        }
        echo '<details class="cfw-prepare"><summary>Подготовить существующий / ручной заказ к отправке</summary><p>Выберите существующую строку доставки. Она станет CDEK Flex; сумма и налоги сохранятся. Все физические товары заказа попадут в это отправление. Для заказов с несколькими доставками используйте оформление корзины.</p><select class="cfw-line" aria-label="Строка доставки">';
        foreach ($order->get_items('shipping') as $item) { if ($item->get_method_id() !== 'cdek_flex') { echo '<option value="' . esc_attr($item->get_id()) . '">' . esc_html($item->get_name()) . '</option>'; } }
        echo '</select><p><label>ID метода в зоне <input class="cfw-instance" type="number" min="1"></label> <label>Код города получателя <input class="cfw-city" type="number" min="1"></label> <label>Код тарифа <input class="cfw-tariff" type="number" min="1"></label> <label>Код ПВЗ получателя <input class="cfw-point" type="text"></label></p><button class="button cfw-prepare-button" type="button">Подготовить отправление</button><pre class="cfw-result" role="status" style="white-space:pre-wrap"></pre></details></div>';
    }
    private static function authorize(): array {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { wp_die('Требуется POST.', '', ['response' => 405]); }
        check_admin_referer('cfw_admin', 'nonce');
        $data = wc_clean(wp_unslash($_POST)); $id = absint($data['order'] ?? 0);
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $id)) { wp_die('Недостаточно прав.', '', ['response' => 403]); }
        return $data;
    }
    public static function ajax(): void {
        $data = self::authorize();
        try {
            if (($data['operation'] ?? '') === 'prepare') { self::prepare($data); wp_send_json_success('Подготовлено. Обновите страницу заказа.'); }
            $result = CFW_Orders::operate(absint($data['order']), absint($data['item'] ?? 0), sanitize_key($data['operation'] ?? ''), $data);
            wp_send_json_success($result);
        } catch (Throwable $e) { wp_send_json_error(['message' => $e->getMessage()], 400); }
    }
    public static function download(): void {
        $data = self::authorize();
        try {
            if (!in_array($data['operation'] ?? '', ['download_invoice', 'download_barcode'], true)) { throw new RuntimeException('Неизвестный документ.'); }
            $pdf = CFW_Orders::operate(absint($data['order']), absint($data['item']), $data['operation']);
            nocache_headers(); header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: attachment; filename="cdek-' . absint($data['order']) . '-' . absint($data['item']) . '.pdf"');
            echo $pdf; exit;
        } catch (Throwable $e) { wp_die(esc_html($e->getMessage())); }
    }
    private static function prepare(array $data): void {
        $order = wc_get_order(absint($data['order'])); $item = $order ? $order->get_item(absint($data['item'] ?? 0)) : false;
        if (!$item || !($item instanceof WC_Order_Item_Shipping)) { throw new RuntimeException('Сохраните строку доставки в заказе.'); }
        foreach ($order->get_items('shipping') as $other) { if ($other->get_method_id() === 'cdek_flex') { throw new RuntimeException('Заказ уже содержит отправление CDEK Flex.'); } }
        $instance = absint($data['instance'] ?? 0); $zone = WC_Shipping_Zones::get_zone_by('instance_id', $instance);
        $methods = $zone ? $zone->get_shipping_methods() : [];
        if (!isset($methods[$instance]) || $methods[$instance]->id !== 'cdek_flex') { throw new RuntimeException('Не найден метод CDEK Flex в зоне доставки.'); }
        $method = new CFW_Shipping($instance); $config = $method->warehouse(); $contents = [];
        foreach ($order->get_items('line_item') as $id => $line) { $product = $line->get_product(); if ($product && $product->needs_shipping()) { $contents[$id] = ['data' => $product, 'quantity' => $line->get_quantity(), 'line_total' => $line->get_total(), 'line_tax' => $line->get_total_tax()]; } }
        $rows = CFW_Shipping::rows($contents); $boxes = CFW_Domain::packages($rows, $config); $api = new CFW_API();
        $city = absint($data['city'] ?? 0); $tariff = absint($data['tariff'] ?? 0);
        $cities = $api->cities($order->get_shipping_country(), $order->get_shipping_city(), $order->get_shipping_postcode());
        if (!in_array($city, array_map('intval', array_column($cities, 'code')), true)) { throw new RuntimeException('Код города не соответствует адресу заказа.'); }
        $result = $api->request('POST', 'calculator/tarifflist', ['type' => 1, 'currency' => 1, 'from_location' => ['code' => (int) ($config['sender_city'] ?? 0)], 'to_location' => ['code' => $city], 'packages' => array_map(static function ($box) { unset($box['_row'], $box['_unit'], $box['number']); return $box; }, $boxes)]);
        $rates = array_column($result['tariff_codes'] ?? [], null, 'tariff_code'); $rate = $rates[$tariff] ?? null;
        if (!$rate) { throw new RuntimeException('Тариф недоступен для этого заказа.'); }
        $mode = (int) $rate['delivery_mode']; $point = sanitize_text_field($data['point'] ?? '');
        if (CFW_Domain::point_mode($mode)) { $points = array_column($api->points($city), null, 'code'); CFW_Checkout::check_point($points[$point] ?? [], $city, $mode, $boxes, $order->get_payment_method() === 'cod'); }
        $meta = ['_cfw_tariff' => $tariff, '_cfw_mode' => $mode, '_cfw_city' => $city, '_cfw_point' => $point, '_cfw_rows' => $rows, '_cfw_packages' => $boxes,
            '_cfw_api_price' => $rate['delivery_sum'], '_cfw_origin' => array_intersect_key($config, array_flip(['sender_city', 'sender_point', 'sender_address'])),
            '_cfw_services' => [], '_cfw_address_hash' => CFW_Domain::fingerprint(['country' => $order->get_shipping_country(), 'state' => $order->get_shipping_state(), 'city' => $order->get_shipping_city(), 'postcode' => $order->get_shipping_postcode()])];
        $item->set_method_id('cdek_flex'); $item->set_instance_id($instance); $item->set_method_title('СДЭК: ' . $rate['tariff_name']);
        foreach ($meta as $key => $value) { $item->update_meta_data($key, $value); }
        $item->save(); $order->add_order_note('CDEK Flex: строка доставки подготовлена вручную; стоимость для покупателя сохранена.');
    }
}
