<?php
defined('ABSPATH') || exit;
final class CFW_Orders {
    public static function boot(): void {
        add_action('init', static function () { if (!wp_next_scheduled('cfw_sync')) { wp_schedule_event(time() + 300, 'hourly', 'cfw_sync'); } });
        add_action('cfw_sync', [self::class, 'sync']);
        add_action('cfw_sync_batch', [self::class, 'sync']);
        add_action('cfw_sync_one', static function ($order_id, $item_id) {
            if ((CFW_Settings::config()['auto_sync'] ?? 'yes') !== 'yes') { return; }
            try { self::operate((int) $order_id, (int) $item_id, 'refresh'); }
            catch (Throwable $e) { wc_get_logger()->warning('Status sync failed for order ' . (int) $order_id . ': ' . $e->getMessage(), ['source' => 'cdek-flex']); }
        }, 10, 2);
        add_action('woocommerce_order_status_processing', static function ($id) {
            if ((CFW_Settings::config()['auto_create'] ?? 'no') !== 'yes') { return; }
            $order = wc_get_order($id);
            foreach ($order->get_items('shipping') as $item) {
                if ($item->get_method_id() !== 'cdek_flex') { continue; }
                try { self::operate($id, $item->get_id(), 'create'); } catch (Throwable $e) { $order->add_order_note('CDEK Flex: ' . $e->getMessage()); }
            }
        });
        add_action('woocommerce_order_details_after_order_table', [self::class, 'tracking']);
        add_action('woocommerce_email_after_order_table', [self::class, 'tracking'], 10, 4);
    }
    public static function tracking($order, $admin = false, $plain = false, $email = null): void {
        foreach ($order->get_items('shipping') as $item) {
            $state = (array) $item->get_meta('_cfw_state');
            if (empty($state['tracking'])) { continue; }
            $text = 'СДЭК: ' . $state['tracking'] . ' · ' . ($state['status'] ?? '');
            if ($plain) { echo esc_html($text) . "\n"; }
            else { echo '<p>' . esc_html($text) . ' — <a href="' . esc_url('https://www.cdek.ru/ru/tracking/?order_id=' . rawurlencode($state['tracking'])) . '">Отследить отправление</a></p>'; }
        }
    }
    public static function payload($order, $item): array {
        if ($order->get_currency() !== 'RUB') { throw new RuntimeException('Для этого подключения требуется валюта RUB.'); }
        $config = CFW_Settings::config(); $origin = (array) $item->get_meta('_cfw_origin');
        $rows = (array) $item->get_meta('_cfw_rows'); $boxes = (array) $item->get_meta('_cfw_packages');
        if (!$rows || !$boxes) { throw new RuntimeException('Состав отправления отсутствует. Добавьте доставку CDEK Flex и пересчитайте заказ.'); }
        // Reconcile product quantities/prices with current order; never submit a stale checkout snapshot.
        $current = [];
        foreach ($order->get_items('line_item') as $line) {
            $id = $line->get_variation_id() ?: $line->get_product_id();
            if (isset($current[$id])) { throw new RuntimeException('Повторяющиеся строки одного товара требуют ручного распределения отправлений.'); }
            $current[$id] = $line;
        }
        $allocated = [];
        foreach ($order->get_items('shipping') as $shipping) {
            if ($shipping->get_method_id() !== 'cdek_flex') { continue; }
            foreach ((array) $shipping->get_meta('_cfw_rows') as $row) { $allocated[$row['product_id']] = ($allocated[$row['product_id']] ?? 0) + $row['quantity']; }
        }
        foreach ($rows as $row) {
            $line = $current[$row['product_id']] ?? null;
            if (!$line || $allocated[$row['product_id']] > $line->get_quantity()) { throw new RuntimeException('Состав заказа изменён. Пересоберите отправление.'); }
            $expected = ((float) $line->get_total() + (float) $line->get_total_tax()) / $line->get_quantity() * $row['quantity'];
            if (abs($expected - $row['total']) > 0.005) { throw new RuntimeException('Цена заказа изменилась после расчёта доставки. Пересоберите отправление.'); }
        }
        $cod = $order->get_payment_method() === 'cod' && !$order->get_date_paid();
        if ($order->has_status(['cancelled', 'refunded', 'failed'])) { throw new RuntimeException('Нельзя отправить отменённый, возвращённый или неуспешный заказ.'); }
        if (!$cod && !$order->is_paid()) { throw new RuntimeException('Заказ не оплачен. Автоматическая отправка доступна после оплаты или с наложенным платежом.'); }
        if ($cod && ($order->get_fees() || $order->get_refunds())) { throw new RuntimeException('Заказ со сборами/возвратами требует отдельного расчёта наложенного платежа.'); }
        $mode = (int) $item->get_meta('_cfw_mode'); $city = (int) $item->get_meta('_cfw_city');
        if (!$city || !$item->get_meta('_cfw_tariff')) { throw new RuntimeException('Не указан город или тариф СДЭК.'); }
        $address = ['country' => $order->get_shipping_country(), 'state' => $order->get_shipping_state(), 'city' => $order->get_shipping_city(), 'postcode' => $order->get_shipping_postcode()];
        if ($item->get_meta('_cfw_address_hash') !== CFW_Domain::fingerprint($address)) { throw new RuntimeException('Адрес заказа изменён. Пересчитайте доставку перед отправкой.'); }
        $phone = $order->get_shipping_phone() ?: $order->get_billing_phone();
        $name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
        if (!empty($config['middle_name'])) { $name .= ' ' . $order->get_meta($config['middle_name']); }
        if (!$phone || !$name || empty($config['sender_name']) || empty($config['sender_phone'])) { throw new RuntimeException('Заполните ФИО и телефоны получателя и отправителя.'); }
        $result = ['type' => 1, 'number' => 'CF-' . substr(hash('sha256', home_url()), 0, 8) . '-' . $order->get_id() . '-' . $item->get_id(),
            'tariff_code' => (int) $item->get_meta('_cfw_tariff'), 'items_cost_currency' => 'RUB', 'recipient_currency' => 'RUB',
            'sender' => ['name' => $config['sender_name'], 'company' => $config['sender_company'] ?? '', 'phones' => [['number' => $config['sender_phone']]]],
            'recipient' => ['name' => trim($name), 'phones' => [['number' => $phone]]],
            'delivery_recipient_cost' => ['value' => $cod ? round((float) $item->get_total() + (float) $item->get_total_tax(), 2) : 0],
            'services' => (array) $item->get_meta('_cfw_services'), 'packages' => [],
        ];
        if (CFW_Domain::sender_point_mode($mode)) { $result['shipment_point'] = $origin['sender_point'] ?? ''; if (!$result['shipment_point']) { throw new RuntimeException('Не задан ПВЗ отправки.'); } }
        else { $result['from_location'] = ['code' => (int) ($origin['sender_city'] ?? 0), 'address' => $origin['sender_address'] ?? '']; if (!$result['from_location']['code'] || !$result['from_location']['address']) { throw new RuntimeException('Не задан адрес отправителя.'); } }
        if (CFW_Domain::point_mode($mode)) {
            $point = $item->get_meta('_cfw_point');
            $points = array_column((new CFW_API())->points($city), null, 'code');
            // Validate final packing after any operator override below.
            $result['delivery_point'] = $point;
        } else {
            $result['to_location'] = ['code' => $city, 'address' => trim($order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2())];
            if (!$result['to_location']['address']) { throw new RuntimeException('Для курьера нужен адрес получателя.'); }
        }
        foreach ($boxes as $box) {
            foreach (['weight', 'length', 'width', 'height'] as $field) { $box[$field] = (int) $box[$field]; }
            $row = $rows[$box['_row']] ?? null;
            if (!$row) { throw new RuntimeException('Нарушена связь упаковки и товаров.'); }
            $cents = (int) round($row['total'] * 100); $quantity = (int) $row['quantity'];
            $unit_cents = intdiv($cents, $quantity) + ($box['_unit'] < $cents % $quantity ? 1 : 0);
            $box['items'] = [['name' => mb_substr($row['name'], 0, 255), 'ware_key' => mb_substr($row['sku'], 0, 255), 'cost' => $unit_cents / 100, 'weight' => $box['weight'], 'amount' => 1, 'payment' => ['value' => $cod ? $unit_cents / 100 : 0]]];
            unset($box['_row'], $box['_unit']); $result['packages'][] = $box;
        }
        $override = $item->get_meta('_cfw_packing');
        if (is_array($override) && $override) {
            $all = array_merge(...array_column($result['packages'], 'items')); $used = []; $packed = [];
            foreach (CFW_Domain::validate_packages($override) as $box) {
                $items = [];
                foreach ($box['units'] ?? [] as $unit) {
                    if (!is_int($unit) || !isset($all[$unit]) || isset($used[$unit])) { throw new RuntimeException('Каждая единица товара должна попасть ровно в одно место.'); }
                    $used[$unit] = true; $items[] = $all[$unit];
                }
                if (!$items) { throw new RuntimeException('Пустое грузовое место.'); }
                if ($box['weight'] < array_sum(array_column($items, 'weight'))) { throw new RuntimeException('Вес упаковки меньше веса вложенных товаров.'); }
                unset($box['units']); $box['items'] = $items; $packed[] = $box;
            }
            if (count($used) !== count($all)) { throw new RuntimeException('Не все товары распределены по местам.'); }
            $result['packages'] = $packed;
        }
        if (CFW_Domain::point_mode($mode)) { CFW_Checkout::check_point($points[$point] ?? [], $city, $mode, $result['packages'], $cod); }
        return apply_filters('cfw_order_payload', $result, $order, $item);
    }
    private static function save($item, array $state): void { $item->update_meta_data('_cfw_state', $state); $item->save(); }
    public static function operate(int $order_id, int $item_id, string $action, array $data = []) {
        $lock = 'cfw_lock_' . $order_id; $value = (string) microtime(true);
        if (!add_option($lock, $value, '', false)) {
            // Atomic expiry of abandoned mutex. Submission intent is persisted independently and never retried automatically.
            $old = get_option($lock);
            if ((float) $old < microtime(true) - 180) {
                global $wpdb;
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock, $old));
                wp_cache_delete($lock, 'options');
            }
            throw new RuntimeException('Операция уже выполняется. Повторите проверку позже.');
        }
        try {
            $order = wc_get_order($order_id); $item = $order ? $order->get_item($item_id) : false;
            if (!$item || !($item instanceof WC_Order_Item_Shipping) || $item->get_method_id() !== 'cdek_flex') { throw new RuntimeException('Отправление не найдено.'); }
            $state = (array) $item->get_meta('_cfw_state'); $api = new CFW_API();
            if (($state['status'] ?? '') !== 'REJECTED' && !empty($state['identity']) && $state['identity'] !== $api->identity()) { throw new RuntimeException('Изменены ключи или среда API. Верните подключение, в котором создано отправление.'); }
            if ($action === 'packing') {
                if (!empty($state['intent']) && ($state['status'] ?? '') !== 'REJECTED') { throw new RuntimeException('Упаковка уже отправленного заказа не изменяется локально.'); }
                $packing = json_decode($data['packing'] ?? '', true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($packing)) { throw new RuntimeException('Ожидается JSON-массив упаковок.'); }
                if ($packing) { CFW_Domain::validate_packages($packing); }
                $item->update_meta_data('_cfw_packing', $packing); $item->save();
                return 'Упаковка сохранена. Проверьте проект отправления перед созданием.';
            }
            if ($action === 'preview') { return self::payload($order, $item); }
            if ($action === 'create') {
                if (!empty($state['intent']) && ($state['status'] ?? '') !== 'REJECTED') { throw new RuntimeException('Запрос уже отправлялся. Нажмите «Проверить состояние»; повторное создание заблокировано.'); }
                $payload = self::payload($order, $item); $api->authenticate();
                $attempt = (int) ($state['attempt'] ?? 0) + 1;
                $history = $state['history'] ?? [];
                if ($state) { $previous = $state; unset($previous['history']); $history[] = $previous; }
                $payload['number'] .= '-' . $attempt;
                $state = ['attempt' => $attempt, 'history' => $history, 'intent' => true, 'identity' => $api->identity(), 'number' => $payload['number'], 'status' => 'SUBMISSION_PENDING', 'created' => time()];
                self::save($item, $state); // Durable write BEFORE the network request.
                $order->update_meta_data('_cfw_has_shipments', 'yes'); $order->save();
                $response = $api->request('POST', 'orders', $payload, 0, false, true);
                if (self::rejected($response)) {
                    $state['status'] = 'REJECTED'; $state['uuid'] = $response['entity']['uuid'] ?? '';
                    self::save($item, $state); throw new RuntimeException('СДЭК отклонил создание. Исправьте данные; повторное создание теперь разрешено.');
                }
                $state['uuid'] = self::uuid($response['entity']['uuid'] ?? ''); $state['status'] = 'ACCEPTED';
                self::save($item, $state); $order->add_order_note('CDEK Flex: запрос создания отправления принят. Ожидается подтверждение СДЭК.');
                return 'Запрос принят. Нажмите «Проверить состояние» через несколько секунд.';
            }
            if ($action === 'refresh') {
                if (empty($state['number'])) { throw new RuntimeException('Сначала создайте отправление.'); }
                $response = !empty($state['uuid']) ? $api->request('GET', 'orders/' . self::uuid($state['uuid']), [], 0, false, true) : $api->request('GET', 'orders', ['im_number' => $state['number']], 0, false, true);
                if (self::rejected($response) && !empty($response['entity']['uuid']) && ($response['entity']['uuid'] === ($state['uuid'] ?? '') || ($response['entity']['number'] ?? '') === $state['number'])) {
                    $state['status'] = 'REJECTED'; self::save($item, $state); return 'СДЭК отклонил создание. Исправьте данные и создайте отправление повторно.';
                }
                $entity = $response['entity'] ?? [];
                if (empty($entity['uuid'])) { throw new RuntimeException('Отправление пока не найдено. Повторите проверку позже или сверьте личный кабинет СДЭК.'); }
                if (($entity['number'] ?? '') !== $state['number']) { throw new RuntimeException('Номер отправления не совпадает. Требуется проверка в СДЭК.'); }
                $state['uuid'] = self::uuid($entity['uuid']);
                $state['tracking'] = (string) ($entity['cdek_number'] ?? '');
                $statuses = $entity['statuses'] ?? [];
                usort($statuses, static fn($a, $b) => strcmp($b['date_time'] ?? '', $a['date_time'] ?? ''));
                $state['status'] = $statuses[0]['code'] ?? 'ACCEPTED'; $state['updated'] = time();
                self::save($item, $state);
                if (!empty($state['tracking']) && empty($state['notified']) && (CFW_Settings::config()['notify'] ?? 'no') === 'yes') {
                    $order->add_order_note('Ваш заказ отправлен СДЭК. Трек-номер: ' . $state['tracking'], true);
                    $state['notified'] = true; self::save($item, $state);
                }
                if ((CFW_Settings::config()['auto_complete'] ?? 'no') === 'yes' && $order->has_status('processing')) {
                    $all = true;
                    foreach ($order->get_items('shipping') as $other) {
                        $s = (array) $other->get_meta('_cfw_state');
                        if ($other->get_method_id() !== 'cdek_flex' || ($s['status'] ?? '') !== 'DELIVERED') { $all = false; }
                    }
                    if ($all) { $order->update_status('completed', 'Все отправления СДЭК доставлены.'); }
                }
                return 'Статус: ' . $state['status'] . ($state['tracking'] ? '. Трек: ' . $state['tracking'] : '');
            }
            $uuid = self::uuid($state['uuid'] ?? '');
            if ($action === 'cancel') {
                $api->request('DELETE', 'orders/' . $uuid); $state['status'] = 'CANCEL_REQUESTED'; self::save($item, $state);
                return 'Запрос отмены принят. Проверьте состояние; подтверждение приходит асинхронно.';
            }
            if (in_array($action, ['invoice', 'barcode', 'download_invoice', 'download_barcode'], true)) {
                $kind = str_contains($action, 'barcode') ? 'barcodes' : 'orders'; $key = 'print_' . $kind;
                if (str_starts_with($action, 'download_')) {
                    return $api->request('GET', 'print/' . $kind . '/' . self::uuid($state[$key] ?? '') . '.pdf', [], 0, true);
                }
                if (!empty($state[$key])) { return 'Документ уже запрошен. Используйте кнопку скачивания.'; }
                $payload = ['orders' => [['order_uuid' => $uuid]], 'copy_count' => 1];
                if ($kind === 'barcodes') { $payload['format'] = CFW_Settings::config()['barcode_format'] ?? 'A6'; }
                $response = $api->request('POST', 'print/' . $kind, $payload);
                $state[$key] = self::uuid($response['entity']['uuid'] ?? ''); self::save($item, $state);
                return 'Документ формируется. Скачайте его через несколько секунд.';
            }
            if ($action === 'intake') {
                if (!empty($state['intake_intent'])) { throw new RuntimeException('Вызов курьера уже отправлялся. Проверьте заявку; не создавайте дубль.'); }
                $date = $data['date'] ?? ''; $from = $data['from'] ?? ''; $to = $data['to'] ?? '';
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < wp_date('Y-m-d') || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $from) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $to) || $from >= $to) { throw new RuntimeException('Проверьте дату и интервал ожидания курьера.'); }
                $state['intake_intent'] = true; self::save($item, $state);
                $response = $api->request('POST', 'intakes', ['order_uuid' => $uuid, 'intake_date' => $date, 'intake_time_from' => $from, 'intake_time_to' => $to]);
                $state['intake_uuid'] = self::uuid($response['entity']['uuid'] ?? ''); self::save($item, $state);
                return 'Заявка на курьера принята для обработки.';
            }
            if (in_array($action, ['intake_refresh', 'intake_cancel'], true)) {
                $response = $api->request($action === 'intake_cancel' ? 'DELETE' : 'GET', 'intakes/' . self::uuid($state['intake_uuid'] ?? ''));
                return $action === 'intake_cancel' ? 'Запрос отмены курьера принят.' : ['statuses' => $response['entity']['statuses'] ?? [], 'requests' => array_column($response['requests'] ?? [], 'state')];
            }
            throw new RuntimeException('Неизвестная операция.');
        } finally { delete_option($lock); }
    }
    public static function rejected(array $response): bool {
        if (!empty($response['errors']) && empty($response['entity']['uuid'])) { return true; }
        foreach ($response['requests'] ?? [] as $request) {
            if (($request['type'] ?? '') === 'CREATE' && ($request['state'] ?? '') === 'INVALID') { return true; }
        }
        return false;
    }
    public static function uuid(string $value): string {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $value)) { throw new RuntimeException('UUID отсутствует или некорректен. Сначала проверьте состояние отправления.'); }
        return $value;
    }
    public static function sync(int $page = 1): void {
        if ((CFW_Settings::config()['auto_sync'] ?? 'yes') !== 'yes') { return; }
        $page = max(1, $page);
        $orders = wc_get_orders(['limit' => 100, 'page' => $page, 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => '_cfw_has_shipments', 'meta_value' => 'yes']);
        foreach ($orders->orders as $order) {
            foreach ($order->get_items('shipping') as $item) {
                if ($item->get_method_id() !== 'cdek_flex') { continue; }
                $state = (array) $item->get_meta('_cfw_state');
                if (empty($state['intent']) || in_array($state['status'] ?? '', ['DELIVERED', 'REMOVED', 'INVALID', 'REJECTED'], true)) { continue; }
                if (function_exists('as_enqueue_async_action')) {
                    as_enqueue_async_action('cfw_sync_one', [$order->get_id(), $item->get_id()], 'cdek-flex', true);
                } elseif (!wp_next_scheduled('cfw_sync_one', [$order->get_id(), $item->get_id()])) {
                    wp_schedule_single_event(time() + 10, 'cfw_sync_one', [$order->get_id(), $item->get_id()]);
                }
            }
        }
        if ($page < $orders->max_num_pages && !wp_next_scheduled('cfw_sync_batch', [$page + 1])) { wp_schedule_single_event(time() + 10, 'cfw_sync_batch', [$page + 1]); }
    }
}
