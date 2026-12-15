<?php
add_filter('pre_wp_mail', '__return_true');
/** Run only on an EMPTY disposable WordPress site: wp eval-file tests/integration.php */
if (!defined('WP_ENVIRONMENT_TYPE') || WP_ENVIRONMENT_TYPE !== 'local' || !str_contains(ABSPATH, 'cdek-flex-work/test-site')) { throw new RuntimeException('Disposable test site required.'); }
$GLOBALS['cfw_test_count'] = 0; $writes = 0; $auths = 0; $timeout = false; $unauthorized = false; $reject = false; $created = [];
function verify($condition, $message) { ++$GLOBALS['cfw_test_count']; if (!$condition) throw new RuntimeException('FAIL: ' . $message); }
function fails(callable $fn, $message) { try { $fn(); } catch (Throwable $e) { verify(true, $message); return; } verify(false, $message); }
function response($data, $code = 200) { return ['response' => ['code' => $code, 'message' => 'fixture'], 'body' => is_string($data) ? $data : wp_json_encode($data), 'headers' => [], 'cookies' => []]; }
add_filter('pre_http_request', function ($pre, $args, $url) use (&$writes, &$auths, &$timeout, &$unauthorized, &$created, &$reject) {
    if (!str_starts_with($url, 'https://api.edu.cdek.ru/v2/')) return new WP_Error('blocked', 'External traffic disabled in tests.');
    $path = parse_url($url, PHP_URL_PATH); parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
    if (str_ends_with($path, '/oauth/token')) { ++$auths; return response(['access_token' => 'fixture-token', 'expires_in' => 3600]); }
    if ($unauthorized) { $unauthorized = false; return response([], 401); }
    if (str_ends_with($path, '/location/cities')) return response([['code' => 44, 'city' => 'Москва', 'country_code' => 'RU', 'region' => 'Москва']]);
    if (str_ends_with($path, '/deliverypoints')) return response([['code' => 'MSK1', 'type' => 'PVZ', 'is_handout' => true, 'have_cashless' => true, 'weight_max' => 30, 'location' => ['city_code' => 44, 'address' => 'Тестовый адрес']]]);
    if (str_ends_with($path, '/calculator/tarifflist')) return response(['tariff_codes' => [
        ['tariff_code' => 136, 'tariff_name' => 'Посылка склад-склад', 'delivery_mode' => 4, 'delivery_sum' => 300, 'period_min' => 1, 'period_max' => 2],
        ['tariff_code' => 137, 'tariff_name' => 'Посылка склад-дверь', 'delivery_mode' => 3, 'delivery_sum' => 400, 'period_min' => 1, 'period_max' => 3],
    ]]);
    if (str_ends_with($path, '/calculator/tariff')) return response(['total_sum' => 350]);
    if (str_ends_with($path, '/orders') && $args['method'] === 'POST' && !str_contains($path, '/print/')) {
        ++$writes; if ($reject) { return response(['errors' => [['code' => 'fixture_validation']]], 400); } $data = json_decode($args['body'], true); $id = sprintf('00000000-0000-4000-8000-%012d', $writes);
        $created[$id] = ['uuid' => $id, 'number' => $data['number'], 'cdek_number' => (string) (1000 + $writes), 'statuses' => [['code' => 'CREATED', 'date_time' => '2026-12-15T10:00:00+0300']]];
        if ($timeout) return new WP_Error('timeout', 'fixture timeout');
        return response(['entity' => ['uuid' => $id], 'requests' => [['state' => 'ACCEPTED']]], 202);
    }
    if (str_contains($path, '/print/')) {
        if (str_ends_with($path, '.pdf')) return response('%PDF-1.4 fixture');
        return response(['entity' => ['uuid' => '11111111-1111-4111-8111-111111111111']], 202);
    }
    if ($args['method'] === 'DELETE') return response(['requests' => [['state' => 'ACCEPTED']]], 202);
    if (str_contains($path, '/orders/') || str_ends_with($path, '/orders')) {
        $id = basename($path); $entity = $created[$id] ?? null;
        foreach ($created as $entry) { if (($query['im_number'] ?? '') === $entry['number']) $entity = $entry; }
        return response(['entity' => $entity ?: []]);
    }
    return new WP_Error('unhandled', 'Unhandled fixture');
}, 10, 3);
wp_set_current_user(1);
update_option('woocommerce_currency', 'RUB'); update_option('woocommerce_weight_unit', 'kg'); update_option('woocommerce_dimension_unit', 'cm'); update_option('woocommerce_calc_taxes', 'no');
update_option('woocommerce_cdek_flex_settings', ['sandbox' => 'yes', 'client_id' => 'fixture-account', 'client_secret' => 'fixture-secret', 'sender_name' => 'Тестовый отправитель', 'sender_phone' => '+70000000000', 'sender_city' => '44', 'sender_point' => 'MSK1', 'sender_address' => 'Тестовая улица', 'auto_create' => 'no', 'auto_sync' => 'no']);
foreach (WC_Shipping_Zones::get_zones() as $old_zone) { (new WC_Shipping_Zone($old_zone['id']))->delete(); }
$zone = new WC_Shipping_Zone(); $zone->set_zone_name('Fixture'); $zone->set_zone_order(0); $zone->add_location('RU', 'country'); $zone->save();
$instance = $zone->add_shipping_method('cdek_flex');
update_option('woocommerce_cdek_flex_' . $instance . '_settings', ['title' => 'СДЭК', 'show' => 'all', 'delivery' => 'all']);
if (!WC()->session) WC()->initialize_session();
if (!WC()->cart) WC()->initialize_cart();
WC()->customer->set_shipping_state(''); WC()->customer->set_shipping_country('RU'); WC()->customer->set_shipping_city('Москва'); WC()->customer->set_shipping_postcode('101000'); WC()->customer->set_shipping_address_1('Тестовая 1'); WC()->customer->set_calculated_shipping(true); WC()->customer->save();
$product = new WC_Product_Simple(); $product->set_name('Тестовая цепь'); $product->set_regular_price('33.33'); $product->set_weight('1.5'); $product->set_length('10'); $product->set_width('5'); $product->set_height('2'); $product->set_status('publish'); $product->save();
WC()->cart->empty_cart(); WC()->cart->add_to_cart($product->get_id(), 3); WC()->cart->calculate_totals();
$packages = WC()->shipping()->get_packages();
verify(count($packages) === 1, 'One shipping package');
$rates = array_values($packages[0]['rates']);
verify(count($rates) === 2, 'Rates registered through actual WooCommerce');
$rate = $rates[0]; verify((float) $rate->get_cost() === 300.0, 'API rate cost');
verify((int) $rate->get_meta_data()['_cfw_packages'][0]['weight'] === 1500, 'kg converted to grams');
WC()->session->set('chosen_shipping_methods', [$rate->get_id()]);
fails(fn() => CFW_Checkout::validate(), 'PVZ required');
$lookup = CFW_Checkout::lookup(0);
CFW_Checkout::select(['package' => 0, 'city' => 44, 'point' => 'MSK1', 'hash' => $lookup['hash']]);
CFW_Checkout::validate(true); verify(true, 'Valid point accepted');
fails(fn() => CFW_Checkout::select(['package' => 0, 'city' => 44, 'point' => 'FORGED', 'hash' => $lookup['hash']]), 'Forged PVZ rejected');
fails(fn() => CFW_Checkout::select(['package' => 0, 'city' => 44, 'point' => 'MSK1', 'hash' => 'old']), 'Stale address rejected');
function make_order($product, $packages, $rate) {
    $order = wc_create_order(); $order->add_product($product, 3); $order->set_payment_method('cod');
    $address = ['country' => 'RU', 'city' => 'Москва', 'postcode' => '101000', 'address_1' => 'Тестовая 1', 'first_name' => 'Тест', 'last_name' => 'Тестов', 'phone' => '+70000000000'];
    $order->set_address($address, 'shipping'); $order->set_address($address, 'billing');
    WC()->checkout()->create_order_shipping_lines($order, [$rate->get_id()], $packages);
    $order->calculate_totals(); $order->save(); return $order;
}
$order = make_order($product, $packages, $rate); $item = array_values($order->get_items('shipping'))[0];
verify($item->get_meta('_cfw_point') === 'MSK1', 'PVZ stored on shipping item');
$payload = CFW_Orders::payload($order, $item);
verify(count($payload['packages']) === 3, 'Multi-place order');
verify(is_int($payload['packages'][0]['weight']) && is_int($payload['packages'][0]['items'][0]['weight']), 'Stored metadata converted back to API integers');
$order->set_status('processing'); $order->save();
verify($order->is_paid() && !$order->get_date_paid(), 'WooCommerce processing COD is not received payment');
verify(CFW_Orders::payload($order, $item)['packages'][0]['items'][0]['payment']['value'] > 0, 'COD retained for processing order');
verify(abs(array_sum(array_map(fn($box) => $box['items'][0]['payment']['value'], $payload['packages'])) - 99.99) < .001, 'COD items sum exact');
verify($payload['delivery_recipient_cost']['value'] === 300.0, 'COD shipping amount');
CFW_Orders::operate($order->get_id(), $item->get_id(), 'create');
verify($writes === 1, 'One submission');
fails(fn() => CFW_Orders::operate($order->get_id(), $item->get_id(), 'create'), 'Duplicate create rejected'); verify($writes === 1, 'Duplicate has no HTTP write');
CFW_Orders::operate($order->get_id(), $item->get_id(), 'refresh');
$fresh = wc_get_order($order->get_id())->get_item($item->get_id()); verify($fresh->get_meta('_cfw_state')['tracking'] === '1001', 'Status and tracking stored');
CFW_Orders::operate($order->get_id(), $item->get_id(), 'invoice');
verify(str_starts_with(CFW_Orders::operate($order->get_id(), $item->get_id(), 'download_invoice'), '%PDF-'), 'PDF endpoint');
CFW_Orders::operate($order->get_id(), $item->get_id(), 'cancel');
verify(wc_get_order($order->get_id())->get_item($item->get_id())->get_meta('_cfw_state')['status'] === 'CANCEL_REQUESTED', 'Cancel awaits confirmation');
$second = make_order($product, $packages, $rate); $item2 = array_values($second->get_items('shipping'))[0]; $timeout = true;
fails(fn() => CFW_Orders::operate($second->get_id(), $item2->get_id(), 'create'), 'Timeout reported');
verify($writes === 2, 'Timed out write was sent once');
fails(fn() => CFW_Orders::operate($second->get_id(), $item2->get_id(), 'create'), 'Timeout retry blocked'); verify($writes === 2, 'No duplicate after timeout');
$timeout = false; CFW_Orders::operate($second->get_id(), $item2->get_id(), 'refresh');
verify(wc_get_order($second->get_id())->get_item($item2->get_id())->get_meta('_cfw_state')['tracking'] === '1002', 'Reconciled by shop number');
$before_auths = $auths; $unauthorized = true; (new CFW_API())->request('GET', 'orders', ['im_number' => $payload['number']]);
verify($auths === $before_auths + 1, '401 refreshes token once');
fails(fn() => (new CFW_API())->request('GET', 'https://attacker.invalid/'), 'API path whitelist');
$third = make_order($product, $packages, $rate); $item3 = array_values($third->get_items('shipping'))[0];
CFW_Orders::operate($third->get_id(), $item3->get_id(), 'packing', ['packing' => wp_json_encode([['number' => '1', 'weight' => 4600, 'length' => 30, 'width' => 20, 'height' => 10, 'units' => [0,1,2]]])]);
$preview = CFW_Orders::operate($third->get_id(), $item3->get_id(), 'preview');
verify(count($preview['packages']) === 1 && count($preview['packages'][0]['items']) === 3, 'Combined packing preserves all units');
$reject = true; fails(fn() => CFW_Orders::operate($third->get_id(), $item3->get_id(), 'create'), 'Explicit API rejection reported');
verify(wc_get_order($third->get_id())->get_item($item3->get_id())->get_meta('_cfw_state')['status'] === 'REJECTED', 'Definite rejection persisted');
$reject = false; CFW_Orders::operate($third->get_id(), $item3->get_id(), 'create');
verify(wc_get_order($third->get_id())->get_item($item3->get_id())->get_meta('_cfw_state')['attempt'] === 2, 'Retry allowed only after definite rejection');
$rotated = CFW_Settings::config(); $rotated['client_secret'] = 'rotated-fixture'; update_option('woocommerce_cdek_flex_settings', $rotated);
CFW_Orders::operate($second->get_id(), $item2->get_id(), 'refresh'); verify(true, 'Secret rotation preserves shipment identity');
add_option('cfw_lock_' . $third->get_id(), (string) microtime(true), '', false);
$before_writes = $writes;
fails(fn() => CFW_Orders::operate($third->get_id(), $item3->get_id(), 'create'), 'Concurrent action rejected by mutex');
verify($before_writes === $writes, 'Mutex prevents network mutation'); delete_option('cfw_lock_' . $third->get_id());
$tracking_state = wc_get_order($order->get_id())->get_item($item->get_id())->get_meta('_cfw_state');
$created[$tracking_state['uuid']]['statuses'] = [['code' => 'DELIVERED', 'date_time' => '2026-12-15T12:00:00+0300'], ['code' => 'CREATED', 'date_time' => '2026-12-15T10:00:00+0300']];
update_option('woocommerce_cdek_flex_settings', array_merge(CFW_Settings::config(), ['auto_complete' => 'yes']));
CFW_Orders::operate($order->get_id(), $item->get_id(), 'refresh');
verify(wc_get_order($order->get_id())->get_status() === 'completed', 'Delivered shipment completes order only when explicitly enabled');
update_option('woocommerce_cdek_flex_settings', array_merge(CFW_Settings::config(), ['client_id' => 'other-account']));
fails(fn() => CFW_Orders::operate($second->get_id(), $item2->get_id(), 'refresh'), 'Environment/account mismatch blocked');
echo "PASS: " . $GLOBALS["cfw_test_count"] . " WordPress/WooCommerce integration assertions\n";
