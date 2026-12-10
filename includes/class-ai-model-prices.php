<?php
if (!defined('ABSPATH')) { exit; }

/** Public Standard rates, refreshed independently of account/model availability. */
class AI_Model_Prices {
    const CRON = 'ai_refresh_model_price';
    const PREFIX = 'ai_openai_price_';


    public static function cache($id) {
        $cache = get_option(self::PREFIX . $id, array());
        return is_array($cache) ? $cache : array();
    }

    /** Only the reviewed Markdown schema is accepted; ambiguous tables fail closed. */
    public static function parse($document, $id, $type) {
        $invalid = new WP_Error('price_format', 'Не удалось однозначно прочитать базовые тарифы: формат страницы изменился или цены отсутствуют.');
        if (!is_string($document) || strlen($document) >= 524288 || !in_array($type, array('text', 'image'), true)) { return $invalid; }
        $document = str_replace("\r\n", "\n", $document);
        if (preg_match_all('/^Model ID: `([^`]+)`[ \t]*$/m', $document, $identities) !== 1 || $identities[1][0] !== $id) { return $invalid; }
        if (preg_match_all('/^## Pricing[ \t]*\n(.*?)(?=^##[ \t]|\z)/ms', $document, $pricing) !== 1) { return $invalid; }
        $input = self::metric($pricing[1][0], 'Text tokens', 'Input');
        $output = self::metric($pricing[1][0], $type === 'text' ? 'Text tokens' : 'Image tokens', 'Output');
        if ($input === null || $output === null) { return $invalid; }
        return array('input' => $input, 'output' => $output);
    }

    private static function metric($pricing, $section, $metric) {
        $pattern = '/^### ' . preg_quote($section, '/') . '[ \t]*\n(.*?)(?=^#{1,3}[ \t]|\z)/ms';
        if (preg_match_all($pattern, $pricing, $sections) !== 1) { return null; }
        $section = $sections[1][0];
        // A single table directly under the modality heading, with explicit USD / 1M.
        if (!preg_match('/\A\s*\| Metric \| Price \| Unit \|[ \t]*\n\|[ :|\-]+\|[ \t]*\n((?:\|[^\n]*\|[ \t]*(?:\n|\z))+)/', $section, $table)) { return null; }
        if (preg_match_all('/^\|[ \t]*Metric[ \t]*\|/m', $section) !== 1 || preg_match('/^####[ \t]/m', $section)) { return null; }
        $pattern = '/^\| ' . $metric . ' \| \$([0-9]+(?:\.[0-9]+)?) \| 1M tokens \|[ \t]*$/m';
        if (preg_match_all($pattern, $table[1], $values) !== 1 || preg_match_all('/^\| ' . $metric . ' \|/m', $table[1]) !== 1) { return null; }
        $value = (float) $values[1][0];
        return is_finite($value) && $value > 0 && $value <= 10000 ? $value : null;
    }

    public static function refresh($id) {
        $registry = AI_Model_Catalog::registry();
        if (!is_string($id) || !isset($registry[$id])) { return new WP_Error('price_model', 'Модель не входит в проверенный каталог.'); }
        $lock = self::PREFIX . 'lock_' . $id;
        if (get_transient($lock)) { return new WP_Error('price_busy', 'Цена этой модели уже обновляется.'); }
        set_transient($lock, 1, 45);
        try {
            $response = AI_HTTP_Client::get_model_document($id);
            if (is_wp_error($response)) {
                $result = new WP_Error('price_network', 'Не удалось загрузить тарифы OpenAI. Проверьте сеть и прокси.');
            } elseif (wp_remote_retrieve_response_code($response) !== 200) {
                $result = new WP_Error('price_http', 'Источник тарифов вернул HTTP ' . (int) wp_remote_retrieve_response_code($response) . '.');
            } else {
                $result = self::parse(wp_remote_retrieve_body($response), $id, $registry[$id]['type']);
            }
            self::save_result($id, $result);
            return is_wp_error($result) ? $result : true;
        } finally {
            delete_transient($lock);
        }
    }

    public static function save_result($id, $result) {
        $cache = self::cache($id);
        $cache['attempted'] = time();
        $cache['error'] = is_wp_error($result) ? $result->get_error_message() : null;
        if (!is_wp_error($result)) {
            $cache['input'] = $result['input'];
            $cache['output'] = $result['output'];
            $cache['checked'] = time();
        }
        update_option(self::PREFIX . $id, $cache, false);
    }

    public static function apply($model) {
        $cache = self::cache($model['id']);
        $live = isset($cache['input'], $cache['output'], $cache['checked']) &&
            is_numeric($cache['input']) && is_numeric($cache['output']) && $cache['input'] > 0 && $cache['output'] > 0;
        if ($live) {
            $model['input'] = (float) $cache['input'];
            $model['output'] = (float) $cache['output'];
        }
        $model['price_origin'] = $live ? 'live' : ($model['input'] !== null && $model['output'] !== null ? 'bundled' : null);
        $model['price_checked'] = $live ? wp_date('d.m.Y H:i', $cache['checked']) : AI_Model_Catalog::VERIFIED;
        $model['price_stale'] = $live ? time() - $cache['checked'] > 2 * DAY_IN_SECONDS : true;
        $model['price_error'] = isset($cache['error']) ? $cache['error'] : null;
        $model['price_attempted'] = isset($cache['attempted']) ? wp_date('d.m.Y H:i', $cache['attempted']) : null;
        return $model;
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
        } else {
            wp_send_json_success($data);
        }
    }
}
