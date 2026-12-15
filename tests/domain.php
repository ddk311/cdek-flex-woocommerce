<?php
/** Run: php tests/domain.php */
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/domain.php';
$count = 0;
function check($value, $message) { global $count; ++$count; if (!$value) { throw new RuntimeException($message); } }
function rejects(callable $fn, string $message) { try { $fn(); } catch (RuntimeException $e) { check(true, $message); return; } check(false, $message); }
check(CFW_Domain::price(300, ['fee' => 50, 'percent' => 10], 0, false) === 380.0, 'Markup');
check(CFW_Domain::price(300, ['fixed' => '0'], 0, false) === 0.0, 'Explicit zero');
check(CFW_Domain::price(300, ['fee' => -500], 0, false) === 0.0, 'No negative rate');
check(CFW_Domain::price(300, ['free_rule' => 'minimum', 'free_min' => 1000], 999, false) === 300.0, 'Minimum boundary');
check(CFW_Domain::price(300, ['free_rule' => 'minimum', 'free_min' => 1000], 1000, false) === 0.0, 'Minimum inclusive');
check(CFW_Domain::price(300, ['free_rule' => 'both', 'free_min' => 1000], 1000, false) === 300.0, 'Both needs coupon');
check(CFW_Domain::price(300, ['free_rule' => 'both', 'free_min' => 1000], 1000, true) === 0.0, 'Both conditions');
check(CFW_Domain::price(300, ['free_rule' => 'either', 'free_min' => 1000], 0, true) === 0.0, 'Either coupon');
check(CFW_Domain::price(300, ['free_rule' => 'minimum', 'free_min' => ''], 10000, false) === 300.0, 'Empty threshold');
foreach ([1 => false, 2 => true, 3 => false, 4 => true, 6 => true, 7 => true] as $mode => $point) { check(CFW_Domain::point_mode($mode) === $point, 'Delivery mode ' . $mode); }
$lines = CFW_Domain::money_lines(['name' => 'test'], 10000, 3);
check(array_sum(array_map(fn($line) => (int) round($line['payment']['value'] * 100) * $line['amount'], $lines)) === 10000, 'Exact cents');
check(array_sum(array_column($lines, 'amount')) === 3, 'Exact quantity');
check(CFW_Domain::fingerprint(['city' => ' Москва ', 'country' => 'RU']) === CFW_Domain::fingerprint(['country' => 'ru', 'city' => 'москва']), 'Normalized address');
check(CFW_Domain::fingerprint(['city' => 'Москва']) !== CFW_Domain::fingerprint(['city' => 'Тверь']), 'Address changed');
$row = ['weight' => 1500, 'length' => 10, 'width' => 5, 'height' => 2, 'quantity' => 3];
$boxes = CFW_Domain::packages([$row], []);
check(count($boxes) === 3 && array_sum(array_column($boxes, 'weight')) === 4500, 'Every unit packed');
rejects(fn() => CFW_Domain::packages([array_merge($row, ['weight' => 0])], []), 'Missing weight');
rejects(fn() => CFW_Domain::packages([array_merge($row, ['quantity' => 1.5])], []), 'Fractional quantity');
rejects(fn() => CFW_Domain::validate_packages([['number' => '1', 'weight' => 0]]), 'Invalid package');
rejects(fn() => CFW_Domain::validate_packages([$boxes[0], $boxes[0]]), 'Duplicate package');
echo "PASS: $count domain assertions\n";
