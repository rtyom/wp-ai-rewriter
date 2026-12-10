<?php
if (!defined('ABSPATH')) { exit; }

/** Live availability and prices, backed by a reviewed compatibility registry. */
class AI_Model_Catalog {
    const VERIFIED = '2026-12-10';
    const CACHE = 'ai_openai_model_catalog';
    const CRON = 'ai_refresh_model_catalog';

    public function __construct() {
        add_action('admin_init', array(__CLASS__, 'disable_automatic_updates'));
        add_action('wp_ajax_ai_refresh_model_catalog', array(__CLASS__, 'ajax_refresh'));
        add_action('wp_ajax_ai_refresh_model_details', array('AI_Model_Discovery', 'ajax_refresh'));
    }

    public static function disable_automatic_updates() {
        if (!get_option('ai_catalog_manual_updates', false)) {
            $models = wp_unschedule_hook(self::CRON);
            $prices = wp_unschedule_hook(AI_Model_Prices::CRON);
            if ($models !== false && $prices !== false && !is_wp_error($models) && !is_wp_error($prices)) {
                update_option('ai_catalog_manual_updates', 1, false);
            }
        }
    }

    public static function candidate_type($id) {
        if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,100}$/D', $id)) { return null; }
        if (strpos($id, 'gpt-image-') === 0) { return 'image'; }
        return preg_match('/^(gpt-|chat-|o[0-9])/', $id) && !preg_match('/audio|realtime|transcrib|tts|codex|search|computer|embedding|moderation|live|oss/', $id) ? 'text' : null;
    }

    public static function refresh_ids() {
        $cache = self::cache();
        $ids = array_keys(self::registry());
        foreach (isset($cache['ids']) ? $cache['ids'] : array() as $id) {
            // Aliases represent current models; dated snapshots are not automatically expanded.
            if (self::candidate_type($id) && !preg_match('/-20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $id)) { $ids[] = $id; }
        }
        return array_values(array_unique($ids));
    }

    public static function registry() {
        // Standard processing, USD / 1M tokens; no Batch/Flex/cache discounts.
        // Rank is an editorial recommendation, not a measured benchmark score.
        $rows = array(
            'gpt-6.2-astra' => array('text', 8, 40, 100, 'current', 'Максимальные возможности; сложный рерайт'),
            'gpt-6.2-sol' => array('text', 2, 10, 90, 'current', 'Баланс качества и стоимости'),
            'gpt-6.1-terra' => array('text', 1, 5, 80, 'current', 'Естественный текст и быстрая обработка'),
            'gpt-6-luna' => array('text', 0.1, 0.5, 70, 'current', 'Экономичная массовая обработка'),
            'gpt-4o-mini' => array('text', 0.15, 0.6, 30, 'legacy', 'Устаревшая модель; сохранена для совместимости'),
            'gpt-image-2.6-sunburst' => array('image', 5, 30, 100, 'current', 'Рекомендация для детальных композиций'),
            'gpt-image-2.6-flare' => array('image', 5, 30, 90, 'current', 'Быстрая генерация и итерации'),
            'gpt-image-2.5-sunburst' => array('image', 5, 30, 80, 'previous', 'Предыдущее поколение, детальные композиции'),
            'gpt-image-2.5-flare' => array('image', 5, 30, 70, 'previous', 'Предыдущее поколение, повседневные обложки'),
            'gpt-image-2' => array('image', 5, 30, 40, 'legacy', 'Устаревшая модель; сохранена для совместимости')
        );
        $result = array();
        foreach ($rows as $id => $r) {
            $result[$id] = array(
                'id' => $id, 'type' => $r[0], 'input' => $r[1], 'output' => $r[2],
                'rank' => $r[3], 'generation' => $r[4], 'note' => $r[5], 'supported' => true,
                'source' => 'https://developers.openai.com/api/docs/models/' . $id,
                'endpoint' => $id === 'gpt-4o-mini' ? 'chat' : ($r[0] === 'text' ? 'responses' : 'images'),
                'sizes' => $r[0] === 'image' ? array('auto', '1024x1024', '1536x1024', '1024x1536', '2048x2048', '2048x1152', '3840x2160', '2160x3840') : array(),
                'qualities' => $r[0] === 'image' ? array('auto', 'low', 'medium', 'high') : array()
            );
            if ($r[0] === 'image' && $id !== 'gpt-image-2') {
                $result[$id]['qualities'] = array('auto', 'low', 'medium', 'high', 'xhigh', 'max');
            }
        }
        $cache = self::cache();
        $ids = array_merge(array_keys($result), isset($cache['ids']) ? $cache['ids'] : array(),
            array(get_option('ai_rewrite_model', ''), get_option('ai_image_model', '')));
        foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
            if (!self::candidate_type($id)) { continue; }
            $metadata = AI_Model_Discovery::cache($id);
            if (isset($metadata['model']) && is_array($metadata['model'])) {
                $result[$id] = $metadata['model'];
            }
        }
        return $result;
    }

    private static function key_hash() {
        return hash('sha256', trim((string) get_option('ai_image_api_key', '')));
    }

    public static function cache() {
        $cache = get_option(self::CACHE, array());
        return is_array($cache) && isset($cache['key_hash']) && hash_equals(self::key_hash(), $cache['key_hash']) ? $cache : array();
    }

    public static function refresh() {
        $key = trim((string) get_option('ai_image_api_key', ''));
        if ($key === '') { return new WP_Error('missing_key', 'Сначала сохраните API-ключ в настройках.'); }
        $lock = 'ai_model_refresh_' . substr(self::key_hash(), 0, 16);
        if (get_transient($lock)) { return new WP_Error('busy', 'Обновление уже выполняется. Повторите через минуту.'); }
        set_transient($lock, 1, 60);
        try {
            $response = AI_HTTP_Client::get('https://api.openai.com/v1/models', array(
                'headers' => array('Authorization' => 'Bearer ' . $key), 'timeout' => 30
            ));
            $error = null;
            if (is_wp_error($response)) {
                $error = 'Не удалось соединиться с OpenAI. Проверьте сеть и прокси.';
            } elseif (wp_remote_retrieve_response_code($response) !== 200) {
                $error = 'OpenAI вернул HTTP ' . (int) wp_remote_retrieve_response_code($response) . '. Проверьте API-ключ, права и лимиты.';
            } else {
                $data = json_decode(wp_remote_retrieve_body($response), true);
                if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
                    $error = 'OpenAI вернул некорректный список моделей.';
                }
            }
            $cache = self::cache();
            if ($error === null) {
                $ids = array();
                foreach ($data['data'] as $model) {
                    if (!is_array($model) || !isset($model['id']) || !is_string($model['id']) || !preg_match('/^[a-zA-Z0-9._:\/-]{1,200}$/D', $model['id'])) {
                        $error = 'OpenAI вернул некорректную запись модели.';
                        break;
                    }
                    $ids[] = $model['id'];
                }
                if ($error === null) {
                    $cache = array('key_hash' => self::key_hash(), 'ids' => array_values(array_unique($ids)), 'updated' => time());
                }
            }
            $cache['key_hash'] = self::key_hash();
            $cache['attempted'] = time();
            $cache['error'] = $error;
            update_option(self::CACHE, $cache, false);
            return $error === null ? true : new WP_Error('refresh_failed', $error);
        } finally {
            delete_transient($lock);
        }
    }

    public static function payload() {
        $cache = self::cache();
        $models = self::registry();
        foreach ($models as $id => $model) {
            $models[$id] = AI_Model_Prices::apply($model);
        }
        foreach (isset($cache['ids']) ? $cache['ids'] : array() as $id) {
            if (isset($models[$id])) { continue; }
            $type = self::candidate_type($id);
            if (!$type) { continue; }
            $models[$id] = array('id' => $id, 'type' => $type, 'input' => null, 'output' => null,
                'rank' => null, 'generation' => 'unknown', 'supported' => false,
                'note' => preg_match('/-20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $id) ? 'Фиксированная версия. Для обновления выберите основное имя модели.' : 'Обнаружена в API. Характеристики проверяются общей кнопкой обновления.', 'source' => null);
        }
        foreach (array('text' => 'ai_rewrite_model', 'image' => 'ai_image_model') as $type => $option) {
            $saved = get_option($option, $type === 'text' ? 'gpt-4o-mini' : 'gpt-image-2');
            if (is_string($saved) && !isset($models[$saved])) {
                $models[$saved] = array('id' => $saved, 'type' => $type, 'input' => null, 'output' => null,
                    'rank' => null, 'generation' => 'unknown', 'supported' => false,
                    'note' => 'Сохранённая модель не входит в проверенный справочник.', 'source' => null);
            }
        }
        foreach ($models as $id => &$model) {
            $model['available'] = isset($cache['ids']) ? in_array($id, $cache['ids'], true) : null;
            $metadata = AI_Model_Discovery::cache($id);
            $model['metadata_checked'] = isset($metadata['checked']) ? wp_date('d.m.Y H:i', $metadata['checked']) : null;
            $model['metadata_error'] = isset($metadata['error']) ? $metadata['error'] : null;
        }
        unset($model);
        return array('models' => array_values($models), 'verified' => self::VERIFIED, 'refresh_ids' => self::refresh_ids(),
            'updated' => isset($cache['updated']) ? wp_date('d.m.Y H:i', $cache['updated']) : null,
            'stale' => isset($cache['updated']) && time() - $cache['updated'] > DAY_IN_SECONDS,
            'error' => isset($cache['error']) ? $cache['error'] : null);
    }

    public static function ajax_refresh() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'Недостаточно прав.'), 403); return; }
        check_ajax_referer('ai_model_catalog', 'nonce');
        $result = self::refresh();
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message(), 'catalog' => self::payload()));
        } else {
            wp_send_json_success(self::payload());
        }
    }

    public static function sanitize_text($value) { return self::sanitize($value, 'text', 'ai_rewrite_model', 'gpt-4o-mini'); }
    public static function sanitize_image($value) { return self::sanitize($value, 'image', 'ai_image_model', 'gpt-image-2'); }

    public static function sanitize_quality($value) {
        $config = self::configuration(get_option('ai_image_model', 'gpt-image-2'), 'image');
        if (is_wp_error($config) || !is_string($value) || !in_array($value, $config['qualities'], true)) {
            add_settings_error('ai_image_quality', 'invalid_quality', 'Качество не поддерживается выбранной моделью. Установлено Medium.');
            return 'medium';
        }
        return $value;
    }

    private static function sanitize($value, $type, $option, $default) {
        $old = get_option($option, $default);
        if ($value === $old) { return $old; } // Never silently switch an existing installation.
        $registry = self::registry();
        $cache = self::cache();
        if (!is_string($value) || !isset($registry[$value]) || !$registry[$value]['supported'] || $registry[$value]['type'] !== $type ||
            (isset($cache['ids']) && !in_array($value, $cache['ids'], true))) {
            add_settings_error($option, 'invalid_model', 'Модель не сохранена: выберите совместимую модель, доступную вашему ключу.');
            return $old;
        }
        return $value;
    }

    public static function configuration($id, $type) {
        $registry = self::registry();
        if (!is_string($id) || !isset($registry[$id]) || !$registry[$id]['supported'] || $registry[$id]['type'] !== $type) {
            return new WP_Error('unsupported_model', 'Выбранная модель не поддерживается. Проверьте каталог в настройках AI Content.');
        }
        return $registry[$id];
    }

    public static function render_header() {
        ?>
        <h2>Каталог моделей OpenAI</h2>
        <p><button type="button" class="button" id="ai-refresh-models">Обновить модели и цены</button>
        <span id="ai-catalog-status" role="status" aria-live="polite"></span></p>
        <p id="ai-price-status" role="status" aria-live="polite"></p>
        <p class="description">Модели, характеристики и цены обновляются только общей кнопкой, без cron. Список доступности проверяется
        сохранённым API-ключом. Документация и базовые цены Standard в USD за 1 млн токенов загружаются без API-ключа,
        через тот же прокси. Дата проверки и ошибки показаны у каждой модели. При ошибке сохраняются прежние данные.
        Первоначальный справочник проверен <?php echo esc_html(self::VERIFIED); ?>.
        Новые основные версии моделей становятся доступными после подтверждения нужного API и модальности в документации.
        Обновление плагина требуется только при изменении протокола API или формата документации.
        <a href="https://developers.openai.com/api/docs/pricing" target="_blank" rel="noopener noreferrer">Тарифы OpenAI</a>.
        Наличие модели в списке API не гарантирует доступ к генерации: могут потребоваться дополнительные права.</p>
        <?php
    }

    public static function render_picker($type) {
        $option = $type === 'text' ? 'ai_rewrite_model' : 'ai_image_model';
        $current = get_option($option, $type === 'text' ? 'gpt-4o-mini' : 'gpt-image-2');
        ?>
        <div class="ai-model-picker" data-type="<?php echo esc_attr($type); ?>">
            <label for="<?php echo esc_attr($option); ?>"><strong><?php echo $type === 'text' ? 'Модель для текста' : 'Модель для изображений'; ?></strong></label>
            <select id="<?php echo esc_attr($option); ?>" name="<?php echo esc_attr($option); ?>">
                <?php foreach (self::payload()['models'] as $model): if ($model['type'] !== $type) { continue; } ?>
                <option value="<?php echo esc_attr($model['id']); ?>" <?php selected($current, $model['id']); ?>
                    <?php disabled($current !== $model['id'] && (!$model['supported'] || $model['available'] === false)); ?>><?php echo esc_html($model['id']); ?></option>
                <?php endforeach; ?>
            </select>
            <div class="ai-catalog-controls" hidden>
                <p><button type="button" class="button" data-pick="cheap"><?php echo $type === 'text' ? 'Выбрать самую дешёвую' : 'Выбрать по минимальному тарифу'; ?></button>
                <button type="button" class="button" data-pick="quality">Выбрать по качеству</button>
                <label>Показать <select data-filter><option value="current">Актуальные</option><option value="all">Все, включая предыдущие и неизвестные</option></select></label>
                <label>Порядок <select data-sort><option value="quality">По качеству</option><option value="cheap">По стоимости</option><option value="name">По названию</option></select></label></p>
                <?php if ($type === 'text'): ?>
                <p>Пример расчёта на одну статью:
                <label>вход <input type="number" data-input-tokens value="2000" min="1" max="1000000" step="1" style="width:100px"></label>
                <label>выход <input type="number" data-output-tokens value="1000" min="1" max="128000" step="1" style="width:100px"></label> токенов.</p>
                <p class="description">Оценка без кэша, налогов и дополнительных reasoning-токенов. Реальный расход может отличаться.</p>
                <?php else: ?>
                <p class="description">Сравнение по тарифу выходных токенов. При одинаковом тарифе цена картинки может отличаться:
                она зависит от модели, размера, качества и числа токенов. Равный тариф не означает равную стоимость картинки.
                <a href="https://developers.openai.com/api/docs/guides/image-generation#calculating-costs" target="_blank" rel="noopener noreferrer">Калькулятор OpenAI</a>.</p>
                <?php endif; ?>
                <p class="ai-pick-status" role="status" aria-live="polite"></p>
                <div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>Модель</th><th>Вход (текст), $/1M</th><th><?php echo $type === 'text' ? 'Выход (текст), $/1M' : 'Выход (изображение), $/1M'; ?></th><th><?php echo $type === 'text' ? 'Пример, $/статья' : 'Рекомендация'; ?></th><th>Доступность</th></tr></thead><tbody></tbody></table></div>
            </div>
            <p class="description">Рекомендация по качеству основана на позиционировании OpenAI, а не на тесте ваших статей.
            Быстрый выбор учитывает фильтр и модели, найденные для вашего ключа. Изменения применяются кнопкой «Save Settings».</p>
        </div>
        <?php
    }
}
