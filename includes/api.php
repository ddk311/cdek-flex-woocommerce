<?php
defined('ABSPATH') || exit;
final class CFW_API {
    private array $config;
    public function __construct(?array $config = null) { $this->config = $config ?? CFW_Settings::config(); }
    public function identity(): string { return hash('sha256', ($this->config['sandbox'] ?? 'yes') . '|' . ($this->config['client_id'] ?? '')); }
    private function token_key(): string { return 'cfw_token_' . hash('sha256', $this->identity() . '|' . ($this->config['client_secret'] ?? '')); }
    public function authenticate(): void { $this->token(); }
    private function base(): string { return ($this->config['sandbox'] ?? 'yes') === 'yes' ? 'https://api.edu.cdek.ru/v2/' : 'https://api.cdek.ru/v2/'; }
    private function token(): string {
        $key = $this->token_key(); $cached = get_transient($key);
        if ($cached) { return (string) $cached; }
        if (empty($this->config['client_id']) || empty($this->config['client_secret'])) { throw new RuntimeException('Не заполнены ключи API СДЭК.'); }
        $response = wp_remote_post($this->base() . 'oauth/token', ['timeout' => 15, 'redirection' => 0, 'body' => [
            'grant_type' => 'client_credentials', 'client_id' => $this->config['client_id'], 'client_secret' => $this->config['client_secret'],
        ]]);
        if (is_wp_error($response)) { throw new RuntimeException('Нет связи с авторизацией СДЭК.'); }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || empty($data['access_token'])) { throw new RuntimeException('СДЭК отклонил авторизацию. Проверьте ключи и тестовый режим.'); }
        set_transient($key, $data['access_token'], max(1, (int) ($data['expires_in'] ?? 300) - 60));
        return $data['access_token'];
    }
    public function request(string $method, string $path, array $data = [], int $ttl = 0, bool $pdf = false, bool $allow_errors = false) {
        if (!preg_match('~^(calculator/(tariff|tarifflist)|location/cities|deliverypoints|orders(?:/[a-zA-Z0-9-]+)?|intakes(?:/[a-zA-Z0-9-]+)?|print/(?:orders|barcodes)(?:/[a-zA-Z0-9-]+(?:\.pdf)?)?)$~D', $path)) {
            throw new RuntimeException('Недопустимый путь API.');
        }
        $cache_key = 'cfw_api_' . hash('sha256', $this->identity() . $method . $path . wp_json_encode($data));
        if ($ttl && ($cached = get_transient($cache_key)) !== false) { return $cached; }
        $url = $this->base() . $path;
        if ($method === 'GET' && $data) { $url = add_query_arg($data, $url); }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $args = ['method' => $method, 'timeout' => 20, 'redirection' => 0, 'headers' => [
                'Authorization' => 'Bearer ' . $this->token(), 'Accept' => $pdf ? 'application/pdf' : 'application/json', 'Content-Type' => 'application/json',
            ]];
            if ($method !== 'GET' && $data) { $args['body'] = wp_json_encode($data); }
            $response = wp_remote_request($url, $args);
            if (is_wp_error($response)) { throw new RuntimeException('Нет ответа СДЭК. Для отправления сначала проверьте состояние, не создавайте повторно.'); }
            $status = wp_remote_retrieve_response_code($response);
            if ($status === 401 && $attempt === 0) { delete_transient($this->token_key()); continue; }
            if (($status < 200 || $status >= 300) && !($allow_errors && in_array($status, [400, 422], true))) { throw new RuntimeException('СДЭК: HTTP ' . $status . '. Проверьте настройки и состояние операции в личном кабинете.'); }
            $body = wp_remote_retrieve_body($response);
            if ($pdf) {
                if (!str_starts_with($body, '%PDF-')) { throw new RuntimeException('PDF ещё не готов. Повторите скачивание позже.'); }
                return $body;
            }
            $result = $body === '' ? [] : json_decode($body, true);
            if (!is_array($result)) { throw new RuntimeException('Некорректный ответ СДЭК.'); }
            $errors = $result['errors'] ?? [];
            foreach ($result['requests'] ?? [] as $request) { $errors = array_merge($errors, $request['errors'] ?? []); }
            if ($errors && !$allow_errors) {
                $codes = array_map(static fn($error) => sanitize_key($error['code'] ?? 'unknown'), $errors);
                throw new RuntimeException('СДЭК отклонил данные: ' . implode(', ', array_unique($codes)) . '.');
            }
            if ($ttl) { set_transient($cache_key, $result, $ttl); }
            return $result;
        }
        throw new RuntimeException('Не удалось авторизоваться в СДЭК.');
    }
    public function cities(string $country, string $city, string $postcode = ''): array {
        $query = ['country_codes' => $country, 'city' => $city, 'size' => 1000, 'page' => 0];
        if ($postcode !== '') { $query['postal_code'] = $postcode; }
        $rows = $this->request('GET', 'location/cities', $query, DAY_IN_SECONDS);
        return array_values(array_filter($rows, static fn($row) => ($row['country_code'] ?? '') === $country && mb_strtolower(trim($row['city'] ?? '')) === mb_strtolower(trim($city))));
    }
    public function points(int $city): array { return $this->request('GET', 'deliverypoints', ['city_code' => $city], HOUR_IN_SECONDS); }
}
