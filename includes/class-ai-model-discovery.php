<?php
if (!defined('ABSPATH')) { exit; }

/** Learns compatible models from public documentation; never performs paid probes. */
class AI_Model_Discovery {
    const PREFIX = 'ai_openai_metadata_';

    public static function cache($id) {
        $value = get_option(self::PREFIX . $id, array());
        return is_array($value) ? $value : array();
    }

    public static function parse($document, $id, $previous = array()) {
        $error = new WP_Error('model_schema', 'Характеристики не подтверждены: формат документации изменился или отсутствуют сведения о совместимости.');
        if (!is_string($document) || strlen($document) >= 524288) { return $error; }
        $document = str_replace("\r\n", "\n", $document);
        if (preg_match_all('/^Model ID: `([^`]+)`[ \t]*$/m', $document, $identity) !== 1 || $identity[1][0] !== $id) { return $error; }
        if (preg_match_all('/^- Input modalities: ([^\n]+)$/m', $document, $inputs) !== 1 ||
            preg_match_all('/^- Output modalities: ([^\n]+)$/m', $document, $outputs) !== 1) { return $error; }
        $input = array_map('trim', explode(',', strtolower($inputs[1][0])));
        $output = array_map('trim', explode(',', strtolower($outputs[1][0])));
        $type = AI_Model_Catalog::candidate_type($id);
        if (!$type || !in_array('text', $input, true) || !in_array($type, $output, true)) { return $error; }
        if (preg_match_all('/^## Endpoints[ \t]*\n(.*?)(?=^##[ \t]|\z)/ms', $document, $sections) !== 1) { return $error; }
        $routes = array();
        preg_match_all('/^\|[^|]+\| `([^`]+)` \| (Supported|Not supported) \|[ \t]*$/m', $sections[1][0], $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            if (isset($routes[$row[1]])) { return $error; }
            $routes[$row[1]] = $row[2];
        }
        $route = $type === 'image' ? 'v1/images/generations' : 'v1/responses';
        // Existing chat-only models retain their reviewed adapter.
        if ($type === 'text' && isset($previous['endpoint']) && $previous['endpoint'] === 'chat') { $route = 'v1/chat/completions'; }
        if (!isset($routes[$route])) { return $error; }
        $supported = $routes[$route] === 'Supported';
        $generation = isset($previous['generation']) ? $previous['generation'] : 'current';
        if (preg_match('/^\*\*Latest\*\*/m', $document)) { $generation = 'current'; }
        if (preg_match('/^Status: Deprecated\b|^\*\*Deprecated\*\*/mi', $document)) { $generation = 'legacy'; }
        if (preg_match('/^Status: (?:Shut down|Retired)\b|^\*\*(?:Shut down|Retired)\*\*/mi', $document)) {
            $generation = 'retired';
            $supported = false;
        }
        $intro = preg_split('/^## /m', $document)[0];
        $rank = isset($previous['rank']) ? $previous['rank'] : null;
        // Documented positioning only; no inferred quality score from the model's price.
        if (preg_match('/state-of-the-art intelligence|most capable|detailed visual work/i', $intro)) { $rank = 100; }
        elseif (preg_match('/price-performance balance|go-to model|natural writing/i', $intro)) { $rank = 90; }
        elseif (preg_match('/fast image generation|fast iteration|high-quality everyday/i', $intro)) { $rank = 85; }
        elseif (preg_match('/cost efficiency|most efficient|cost-sensitive/i', $intro)) { $rank = 70; }
        $note = 'Совместимость подтверждена документацией OpenAI.';
        if (preg_match('/^> (?!For the complete)([^\n]+)$/m', $intro, $description)) {
            $note = substr(strip_tags($description[1]), 0, 400);
        }
        if (!$supported) { $note = $generation === 'retired' ? 'Модель снята с эксплуатации.' : 'Документация не подтверждает поддержку нужного API.'; }
        $config = array(
            'id' => $id, 'type' => $type, 'supported' => $supported,
            'input' => null, 'output' => null, 'rank' => $rank, 'generation' => $generation,
            'note' => $note, 'source' => 'https://developers.openai.com/api/docs/models/' . $id,
            'endpoint' => $type === 'image' ? 'images' : ($route === 'v1/responses' ? 'responses' : 'chat'),
            'sizes' => $type === 'image' ? array('auto', '1024x1024', '1536x1024', '1024x1536') : array(),
            'qualities' => $type === 'image' ? array('auto', 'low', 'medium', 'high') : array(),
            'max_output_tokens' => 4000, 'discovered' => true
        );
        // Keep only previously reviewed optional image features. New image models use the common GPT Image contract.
        foreach (array('sizes', 'qualities', 'input', 'output') as $field) {
            if (isset($previous[$field])) { $config[$field] = $previous[$field]; }
        }
        if (preg_match('/^- ([0-9][0-9,]*)(K)? max output tokens[ \t]*$/mi', $document, $limit)) {
            $config['max_output_tokens'] = max(1, min(16000, (int) str_replace(',', '', $limit[1]) * (!empty($limit[2]) ? 1000 : 1)));
        }
        return $config;
    }

    public static function refresh($id) {
        if (!is_string($id) || !in_array($id, AI_Model_Catalog::refresh_ids(), true)) {
            return new WP_Error('model_id', 'Модель отсутствует в текущем каталоге или списке OpenAI.');
        }
        $lock = self::PREFIX . 'lock_' . $id;
        if (get_transient($lock)) { return new WP_Error('model_busy', 'Модель уже проверяется.'); }
        set_transient($lock, 1, 45);
        try {
            $registry = AI_Model_Catalog::registry();
            $previous = isset($registry[$id]) ? $registry[$id] : array();
            $response = AI_HTTP_Client::get_model_document($id);
            $document = null;
            if (is_wp_error($response)) {
                $result = new WP_Error('model_network', 'Не удалось загрузить документацию OpenAI. Проверьте сеть и прокси.');
            } elseif (wp_remote_retrieve_response_code($response) !== 200) {
                $result = new WP_Error('model_http', 'Документация вернула HTTP ' . (int) wp_remote_retrieve_response_code($response) . '.');
            } else {
                $document = wp_remote_retrieve_body($response);
                $result = self::parse($document, $id, $previous);
            }
            $cache = self::cache($id);
            $cache['attempted'] = time();
            $cache['error'] = is_wp_error($result) ? $result->get_error_message() : null;
            if (!is_wp_error($result)) {
                $cache['model'] = $result;
                $cache['checked'] = time();
            }
            update_option(self::PREFIX . $id, $cache, false);
            $type = !is_wp_error($result) ? $result['type'] : AI_Model_Catalog::candidate_type($id);
            $prices = $document !== null ? AI_Model_Prices::parse($document, $id, $type) : $result;
            AI_Model_Prices::save_result($id, $prices);
            if (is_wp_error($result)) { return $result; }
            return is_wp_error($prices) ? $prices : true;
        } finally { delete_transient($lock); }
    }

    public static function ajax_refresh() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'Недостаточно прав.'), 403); return; }
        check_ajax_referer('ai_model_catalog', 'nonce');
        $id = isset($_POST['model']) && is_string($_POST['model']) ? wp_unslash($_POST['model']) : '';
        $result = self::refresh($id);
        $data = array('catalog' => AI_Model_Catalog::payload());
        if (is_wp_error($result)) {
            $data['message'] = $result->get_error_message();
            wp_send_json_error($data);
        } else { wp_send_json_success($data); }
    }
}
