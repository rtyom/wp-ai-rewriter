<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Network proxy used only by this plugin's OpenAI requests. */
class AI_HTTP_Client {
    public static function defaults() {
        return array('enabled' => '0', 'type' => 'http', 'host' => '', 'port' => '', 'username' => '', 'password' => '');
    }

    public static function settings() {
        return array_merge(self::defaults(), (array) get_option('ai_proxy_settings', array()));
    }

    private static function valid($settings) {
        $host = $settings['host'];
        $valid_host = is_string($host) && (
            filter_var($host, FILTER_VALIDATE_IP) ||
            (preg_match('/^\[([^\[\]]+)\]$/D', $host, $matches) && filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) ||
            (strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $host))
        );
        return $valid_host && in_array($settings['type'], array('http', 'https', 'socks5'), true)
            && ctype_digit((string) $settings['port']) && (int) $settings['port'] >= 1 && (int) $settings['port'] <= 65535;
    }

    public static function sanitize_settings($input) {
        $previous = self::settings();
        $input = is_array($input) ? $input : array();
        $settings = self::defaults();
        foreach ($settings as $key => $default) {
            $settings[$key] = isset($input[$key]) && is_string($input[$key]) ? $input[$key] : $default;
        }
        $settings['enabled'] = $settings['enabled'] === '1' ? '1' : '0';
        $settings['host'] = trim($settings['host']);
        $settings['port'] = trim($settings['port']);
        // Never render the saved password in HTML. Empty input retains it.
        if ($settings['password'] === '') {
            $settings['password'] = $previous['password'];
        }
        if (!empty($input['clear_password'])) {
            $settings['password'] = '';
        }
        if (($settings['enabled'] === '1' || $settings['host'] !== '' || $settings['port'] !== '') && !self::valid($settings)) {
            add_settings_error('ai_proxy_settings', 'invalid_proxy', 'Прокси не сохранён: укажите HTTP, HTTPS или SOCKS5, имя хоста/IP без схемы и порт от 1 до 65535.');
            return $previous;
        }
        return $settings;
    }

    public static function post($url, $args) {
        return self::request($url, $args, 'POST');
    }

    public static function get($url, $args) {
        return self::request($url, $args, 'GET');
    }

    /** Public documentation: never attach the user's API key. */
    public static function get_model_document($id) {
        if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,100}$/D', $id)) {
            return new WP_Error('ai_document_id', 'Некорректный идентификатор модели.');
        }
        return self::request('https://developers.openai.com/api/docs/models/' . $id . '.md', array(
            'headers' => array('Accept' => 'text/markdown'), 'timeout' => 15,
            'limit_response_size' => 524288
        ), 'GET', true);
    }

    private static function request($url, $args, $method, $public_document = false) {
        $allowed = $method === 'GET'
            ? array('https://api.openai.com/v1/models')
            : array('https://api.openai.com/v1/chat/completions', 'https://api.openai.com/v1/responses', 'https://api.openai.com/v1/images/generations');
        $valid_document = $public_document && $method === 'GET' &&
            preg_match('~^https://developers\.openai\.com/api/docs/models/[a-z0-9][a-z0-9.-]{0,100}\.md$~D', $url);
        if (!$valid_document && !in_array($url, $allowed, true)) {
            return new WP_Error('ai_proxy_url', 'Недопустимый адрес API.');
        }
        $args['redirection'] = 0;
        $proxy = self::settings();
        if ($proxy['enabled'] !== '1') {
            return $method === 'GET' ? wp_remote_get($url, $args) : wp_remote_post($url, $args);
        }
        if (!self::valid($proxy)) {
            return new WP_Error('ai_proxy_config', 'Некорректные настройки прокси. Проверьте раздел API Settings.');
        }
        if (!function_exists('curl_init')) {
            return new WP_Error('ai_proxy_curl', 'Для работы через прокси требуется расширение PHP cURL.');
        }
        $types = array('http' => 'CURLPROXY_HTTP', 'https' => 'CURLPROXY_HTTPS', 'socks5' => 'CURLPROXY_SOCKS5_HOSTNAME');
        if (!defined($types[$proxy['type']])) {
            return new WP_Error('ai_proxy_type', 'Версия cURL на сервере не поддерживает выбранный тип прокси.');
        }
        // Restrict credentials to the intended API, with redirects disabled.
        $handle = curl_init($url);
        if ($handle === false) {
            return new WP_Error('ai_proxy_init', 'Не удалось создать соединение через прокси.');
        }
        $headers = array();
        foreach ($args['headers'] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $response_headers = array();
        $host = $proxy['host'];
        if (strpos($host, ':') !== false && substr($host, 0, 1) !== '[') {
            $host = '[' . $host . ']';
        }
        $options = array(
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => isset($args['timeout']) ? (int) $args['timeout'] : 60,
            CURLOPT_PROXY => $host,
            CURLOPT_PROXYPORT => (int) $proxy['port'],
            CURLOPT_PROXYTYPE => constant($types[$proxy['type']]),
            CURLOPT_NOPROXY => '',
            CURLOPT_PROXYUSERNAME => $proxy['username'],
            CURLOPT_PROXYPASSWORD => $proxy['password'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CAINFO => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
            CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$response_headers) {
                if (stripos($line, 'HTTP/') === 0) {
                    $response_headers = array();
                } elseif (strpos($line, ':') !== false) {
                    list($name, $value) = explode(':', $line, 2);
                    $response_headers[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            }
        );
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $args['body'];
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }
        if ($proxy['type'] === 'https') {
            $options[CURLOPT_PROXY_SSL_VERIFYPEER] = true;
            $options[CURLOPT_PROXY_SSL_VERIFYHOST] = 2;
            $options[CURLOPT_PROXY_CAINFO] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
        }
        try {
            if (!curl_setopt_array($handle, $options)) {
                return new WP_Error('ai_proxy_options', 'Не удалось настроить соединение через прокси.');
            }
            $body = curl_exec($handle);
            if ($body === false) {
                // Raw cURL errors can contain proxy credentials or addresses.
                return new WP_Error('ai_proxy_connection', 'Ошибка соединения через прокси (cURL ' . curl_errno($handle) . '). Проверьте настройки и доступность прокси.');
            }
            if ($public_document && strlen($body) >= 524288) {
                return new WP_Error('ai_document_size', 'Документ превышает допустимый размер.');
            }
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if ($status === 407) {
                return new WP_Error('ai_proxy_auth', 'Прокси отклонил авторизацию. Проверьте логин и пароль.');
            }
            return array(
                'headers' => $response_headers,
                'body' => $body,
                'response' => array('code' => $status, 'message' => ''),
                'cookies' => array(),
                'filename' => null
            );
        } finally {
            curl_close($handle);
        }
    }
}
