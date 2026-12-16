<?php
// php -n tests/model-catalog-test.php -- isolated WP/API stubs, no paid requests.
define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
$options = array('ai_image_api_key' => 'test-key', 'ai_rewrite_model' => 'gpt-4o-mini', 'ai_image_model' => 'gpt-image-2');
$transients = $errors = $events = $actions = array();
class WP_Error {
    public $code;
    private $message;
    public function __construct($code, $message) { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k] = $v; }
function get_transient($k) { return isset($GLOBALS['transients'][$k]) ? $GLOBALS['transients'][$k] : false; }
function set_transient($k, $v, $ttl) { $GLOBALS['transients'][$k] = $v; }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); }
function wp_date($format, $time) { return gmdate($format, $time); }
function add_action($name, $fn) { $GLOBALS['actions'][$name] = $fn; }
function wp_next_scheduled($name, $args = array()) { return isset($GLOBALS['events'][$name . ($args ? json_encode($args) : '')]); }
function wp_schedule_event($time, $period, $name, $args = array()) { $GLOBALS['events'][$name . ($args ? json_encode($args) : '')] = array($time, $period); }
function wp_unschedule_hook($name) {
    $count = 0;
    foreach (array_keys($GLOBALS['events']) as $key) {
        if ($key === $name || strpos($key, $name . '[') === 0) { unset($GLOBALS['events'][$key]); $count++; }
    }
    $GLOBALS['cleared_hooks'][] = $name;
    return $count;
}
function add_settings_error($key, $code, $message) { $GLOBALS['errors'][] = $code; }
function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_header($r, $name) { return ''; }
function wp_json_encode($v) { return json_encode($v); }
function wp_unslash($v) { return stripslashes($v); }
function ai_log_info($m) {}
function ai_log_error($m) { $GLOBALS['last_error'] = $m; }
function current_user_can($permission) { return $GLOBALS['allowed']; }
function check_ajax_referer($action, $field) { $GLOBALS['nonce_checked'] = array($action, $field); }
function wp_send_json_error($data, $code = null) { $GLOBALS['ajax_error'] = array($data, $code); }
function wp_send_json_success($data) { $GLOBALS['ajax_success'] = $data; }
class AI_HTTP_Client {
    public static $response;
    public static $calls = array();
    public static function get($url, $args) { self::$calls[] = array($url, $args); return self::$response; }
    public static function post($url, $args) { self::$calls[] = array($url, $args); return self::$response; }
    public static function get_model_document($id) { self::$calls[] = array('document', $id); return self::$response; }
}
function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS: $message\n";
}
function response($data, $status = 200) { return array('response' => array('code' => $status), 'body' => json_encode($data)); }
require dirname(__DIR__) . '/includes/class-ai-model-catalog.php';
require dirname(__DIR__) . '/includes/class-ai-model-prices.php';
require dirname(__DIR__) . '/includes/class-ai-model-discovery.php';
require dirname(__DIR__) . '/includes/class-ai-content-rewriter.php';
require dirname(__DIR__) . '/includes/class-ai-image-generator.php';
$catalog = new AI_Model_Catalog();
check(AI_Model_Catalog::payload()['models'][0]['available'] === null, 'Availability is unknown before first refresh');
$events[AI_Model_Catalog::CRON] = array(time(), 'daily');
$events[AI_Model_Prices::CRON . '["gpt-6-luna"]'] = array(time(), 'daily');
$events['ai_scheduled_processing'] = array(time(), 'daily');
AI_Model_Catalog::disable_automatic_updates();
AI_Model_Catalog::disable_automatic_updates();
check(count($events) === 1 && isset($events['ai_scheduled_processing']) && count($cleared_hooks) === 2, 'Upgrade removes catalog/price cron once and preserves article schedule');
check(!isset($actions[AI_Model_Catalog::CRON]) && !isset($actions[AI_Model_Prices::CRON]), 'No catalog or price cron callbacks registered');
AI_HTTP_Client::$response = response(array('data' => array_map(static function ($id) { return array('id' => $id); },
    array('gpt-6-luna', 'gpt-6.2-astra', 'gpt-image-2.6-flare', 'gpt-image-2.6-sunburst', 'gpt-99', 'gpt-image-99', 'whisper-1'))));
check(AI_Model_Catalog::refresh() === true, 'Valid catalog refresh succeeds');
check($options['ai_rewrite_model'] === 'gpt-4o-mini' && $options['ai_image_model'] === 'gpt-image-2', 'Refresh never changes selected models');
$models = array_column(AI_Model_Catalog::payload()['models'], null, 'id');
check($models['gpt-6-luna']['available'] && $models['gpt-4o-mini']['available'] === false, 'Availability is matched by exact model ID');
check($models['gpt-99']['input'] === null && !$models['gpt-99']['supported'] && $models['gpt-image-99']['type'] === 'image', 'Unknown models have no guessed prices or capabilities');
check(!isset($models['whisper-1']), 'Unrelated audio model is excluded');
check(AI_Model_Catalog::sanitize_text('gpt-6-luna') === 'gpt-6-luna', 'Available text selection is accepted');
check(AI_Model_Catalog::sanitize_text('gpt-image-2.6-flare') === 'gpt-4o-mini', 'Wrong modality rejected');
check(AI_Model_Catalog::sanitize_text('gpt-99') === 'gpt-4o-mini', 'Unknown compatibility cannot be saved');
check(AI_Model_Catalog::sanitize_text(array('bad')) === 'gpt-4o-mini', 'Malformed setting rejected');
check(AI_Model_Catalog::sanitize_text('gpt-6.2-sol') === 'gpt-4o-mini', 'Unavailable model rejected');
check(AI_Model_Catalog::sanitize_text('gpt-4o-mini') === 'gpt-4o-mini', 'Existing unavailable selection is preserved');
$good_cache = AI_Model_Catalog::cache();
AI_HTTP_Client::$response = response(array('error' => 'secret-body'), 401);
check(is_wp_error(AI_Model_Catalog::refresh()), 'Authentication failure is reported');
check(AI_Model_Catalog::cache()['ids'] === $good_cache['ids'] && AI_Model_Catalog::cache()['updated'] === $good_cache['updated'], 'Failed refresh retains last successful list and date');
check(strpos(AI_Model_Catalog::cache()['error'], 'secret-body') === false, 'API error body is not exposed');
AI_HTTP_Client::$response = response(array('data' => array(array('id' => '<script>'))));
check(is_wp_error(AI_Model_Catalog::refresh()) && AI_Model_Catalog::cache()['ids'] === $good_cache['ids'], 'Malformed response does not replace cache');
AI_HTTP_Client::$response = response(array('unexpected' => array()));
check(is_wp_error(AI_Model_Catalog::refresh()), 'Missing data array rejected');
$options['ai_image_api_key'] = 'another-key';
check(AI_Model_Catalog::cache() === array() && AI_Model_Catalog::payload()['models'][0]['available'] === null, 'Cache cannot leak availability across API keys');
$options['ai_image_api_key'] = '';
check(is_wp_error(AI_Model_Catalog::refresh()), 'No key produces a useful error');
$options['ai_image_api_key'] = 'test-key';
$allowed = false;
$before = count(AI_HTTP_Client::$calls);
AI_Model_Catalog::ajax_refresh();
check($ajax_error[1] === 403 && count(AI_HTTP_Client::$calls) === $before, 'Non-admin cannot refresh');
$allowed = true;
AI_HTTP_Client::$response = response(array('data' => array()));
AI_Model_Catalog::ajax_refresh();
check($nonce_checked === array('ai_model_catalog', 'nonce') && isset($ajax_success), 'Admin refresh validates nonce and returns payload');
check(AI_Model_Catalog::cache()['ids'] === array(), 'Valid empty catalog marks all models unavailable');

// Request and response contracts for the selected models.
$options['ai_rewrite_model'] = 'gpt-6.2-astra';
$rewriter = new AI_Content_Rewriter();
$method = new ReflectionMethod($rewriter, 'call_chatgpt_api');
AI_HTTP_Client::$response = response(array('status' => 'completed', 'output' => array(
    array('type' => 'reasoning', 'summary' => array()),
    array('type' => 'web_search_call', 'status' => 'completed', 'action' => array('type' => 'search')),
    array('type' => 'message', 'content' => array(array('type' => 'output_text', 'text' => '<structure>ok</structure>'))))));
check($method->invoke($rewriter, 'prompt') === '<structure>ok</structure>', 'Responses text extracted from message output');
$call = end(AI_HTTP_Client::$calls);
$body = json_decode($call[1]['body'], true);
check($call[0] === 'https://api.openai.com/v1/responses' && $body['model'] === 'gpt-6.2-astra' && $body['store'] === false && !isset($body['temperature']), 'Selected new model sent to Responses without unsupported temperature');
check($body['tool_choice'] === 'required' && count($body['tools']) === 1 && $body['tools'][0]['type'] === 'web_search'
    && $body['tools'][0]['external_web_access'] === true && $body['tools'][0]['search_context_size'] === 'high', 'Live search is mandatory without admin configuration');
$message = array('type' => 'message', 'content' => array(array('type' => 'output_text', 'text' => '<content>Без поиска</content>')));
foreach (array(array(), array('type' => 'web_search_call', 'status' => 'failed'),
    array('type' => 'web_search_call', 'status' => 'completed', 'action' => array('type' => 'open_page'))) as $invalid) {
    AI_HTTP_Client::$response = response(array('status' => 'completed', 'output' => array($invalid, $message)));
    check($method->invoke($rewriter, 'prompt') === false, 'No rewrite without successful search');
}
$citation = array('type' => 'url_citation', 'start_index' => 19, 'end_index' => 22, 'url' => 'https://example.org/a?x=1&y=2');
$message['content'][0]['text'] = '<content><p>Привет [1] и [2]</p></content>';
$message['content'][0]['annotations'] = array($citation, array_merge($citation, array('start_index' => 25, 'end_index' => 28, 'url' => 'https://example.kz/')));
AI_HTTP_Client::$response = response(array('status' => 'completed', 'output' => array(
    array('type' => 'web_search_call', 'status' => 'completed', 'action' => array('type' => 'search', 'sources' => array(array('url' => 'https://example.org/')))), $message)));
check(trim(preg_replace('/ +/', ' ', $method->invoke($rewriter, 'prompt'))) === '<content><p>Привет <a href="https://example.org/a?x=1&amp;y=2">example.org</a> и <a href="https://example.kz/">example.kz</a></p></content>', 'Multiple inline citations retain Cyrillic text and HTML');
$render = new ReflectionMethod($rewriter, 'render_citations');
$html = '<content><p>Привет <a href="https://example.org/a?x=1&amp;y=2">Источник</a></p></content>';
check($render->invoke($rewriter, $html, array($citation)) === $html, 'Existing HTML source link is not duplicated');
check($render->invoke($rewriter, $html, array(array_merge($citation, array('url' => 'javascript:alert(1)')))) === $html, 'Unsafe annotation URLs ignored');
AI_HTTP_Client::$response = response(array('status' => 'incomplete', 'output' => array()));
check($method->invoke($rewriter, 'prompt') === false, 'Incomplete response cannot update article');
$options['ai_rewrite_model'] = 'gpt-4o-mini';
AI_HTTP_Client::$response = response(array('choices' => array(array('message' => array('content' => 'legacy')))));
$before = count(AI_HTTP_Client::$calls);
check($method->invoke($rewriter, 'prompt') === false && count(AI_HTTP_Client::$calls) === $before, 'Chat-only route cannot silently bypass mandatory search');
$options['ai_image_model'] = 'gpt-image-2.6-flare';
$options['ai_image_quality'] = 'max';
$generator = new AI_Image_Generator();
$method = new ReflectionMethod($generator, 'call_api');
AI_HTTP_Client::$response = response(array('data' => array(array('b64_json' => 'aW1hZ2U='))));
check($method->invoke($generator, 'prompt') === 'aW1hZ2U=', 'New image model response parsed');
$call = end(AI_HTTP_Client::$calls);
$body = json_decode($call[1]['body'], true);
check($body['model'] === 'gpt-image-2.6-flare' && $body['quality'] === 'max', 'Selected image model and quality are not overwritten');
$options['ai_image_model'] = 'gpt-image-2';
$before = count(AI_HTTP_Client::$calls);
check($method->invoke($generator, 'prompt') === false && count(AI_HTTP_Client::$calls) === $before, 'Unsupported image quality fails before API charge');
check(AI_Model_Catalog::sanitize_quality('max') === 'medium', 'Settings reject unsupported quality');
$options['ai_image_model'] = 'gpt-image-2.6-sunburst';
check(AI_Model_Catalog::sanitize_quality('max') === 'max', 'Settings accept supported quality');
echo "All catalog tests passed.\n";
