<?php
defined('ABSPATH') || exit;
final class CFW_Settings extends WC_Integration {
    public function __construct() {
        $this->id = 'cdek_flex'; $this->method_title = 'CDEK Flex';
        $this->method_description = 'Прямое подключение к API СДЭК. Все функции доступны без подписки. Настройте методы в зонах доставки. Стоимость API — в рублях; валюта магазина должна быть RUB.';
        $this->form_fields = self::fields(); $this->init_settings();
        add_action('woocommerce_update_options_integration_' . $this->id, [$this, 'process_admin_options']);
    }
    public static function config(): array { return (array) get_option('woocommerce_cdek_flex_settings', []) + ['sandbox' => 'yes']; }
    public static function fields(): array {
        $fields = [];
        foreach ([
            'client_id' => ['Ключ API (Account)', 'text', ''], 'client_secret' => ['Секрет API (Secure password)', 'password', ''],
            'sandbox' => ['Тестовый API СДЭК', 'checkbox', 'yes'],
            'sender_name' => ['ФИО отправителя', 'text', ''], 'sender_company' => ['Компания отправителя', 'text', ''],
            'sender_phone' => ['Телефон отправителя', 'text', ''], 'sender_city' => ['Код города отправителя в СДЭК', 'number', ''],
            'sender_address' => ['Адрес отправителя (для забора от двери)', 'text', ''], 'sender_point' => ['Код ПВЗ отправки (для тарифов от склада)', 'text', ''],
            'weight' => ['Вес единицы по умолчанию, г', 'number', ''], 'length' => ['Длина единицы по умолчанию, см', 'number', ''],
            'width' => ['Ширина единицы по умолчанию, см', 'number', ''], 'height' => ['Высота единицы по умолчанию, см', 'number', ''],
            'auto_create' => ['Создавать отправления при переходе заказа в «Обработка»', 'checkbox', 'no'],
            'auto_sync' => ['Обновлять статусы каждый час', 'checkbox', 'yes'], 'auto_complete' => ['Завершать заказ после доставки всех отправлений', 'checkbox', 'no'],
            'notify' => ['Отправлять покупателю трек-номер отдельным примечанием к заказу', 'checkbox', 'no'],
            'middle_name' => ['Ключ метаполя отчества (необязательно)', 'text', ''],
            'yandex_key' => ['Ключ JavaScript API Яндекс Карт (необязательно)', 'text', ''],
        ] as $key => [$title, $type, $default]) { $fields[$key] = compact('title', 'type', 'default'); }
        $fields['client_secret']['description'] = 'Хранится в настройках WordPress. Не передаётся в браузер покупателя и журнал.';
        $fields['weight']['description'] = 'Без выдуманного веса: если поле и вес товара пусты, расчёт блокируется. По умолчанию каждая единица — отдельное место; упаковку можно исправить перед отправкой.';
        $fields['barcode_format'] = ['title' => 'Формат этикеток', 'type' => 'select', 'default' => 'A6', 'options' => ['A4' => 'A4', 'A5' => 'A5', 'A6' => 'A6']];
        return $fields;
    }
}
