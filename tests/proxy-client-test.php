<?php
// Standalone contract tests: php -n tests/proxy-client-test.php (no real API calls).
define('ABSPATH', __DIR__ . '/');
define('WPINC', 'wp-includes');
if (extension_loaded('curl')) {
    fwrite(STDERR, "Run with php -n, without the cURL extension.\n");
    exit(1);
}
$settings = array();
$errors = array();
$direct_calls = 0;
$closed = 0;
$curl_failure = false;
$status = 200;
class WP_Error {
    public $code;
    public function __construct($code, $message) { $this->code = $code; }
}
function get_option($key, $default) { return $GLOBALS['settings'] ?: $default; }
function add_settings_error($key, $code, $message) { $GLOBALS['errors'][] = $code; }
function wp_remote_post($url, $args) { $GLOBALS['direct_calls']++; return 'direct'; }
function wp_remote_get($url, $args) { $GLOBALS['direct_calls']++; $GLOBALS['get_args'] = $args; return 'direct-get'; }
foreach (array('CURLOPT_POST', 'CURLOPT_POSTFIELDS', 'CURLOPT_HTTPHEADER', 'CURLOPT_RETURNTRANSFER',
    'CURLOPT_FOLLOWLOCATION', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT', 'CURLOPT_PROXY',
    'CURLOPT_PROXYPORT', 'CURLOPT_PROXYTYPE', 'CURLOPT_NOPROXY', 'CURLOPT_PROXYUSERNAME',
    'CURLOPT_PROXYPASSWORD', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'CURLOPT_CAINFO',
    'CURLOPT_HEADERFUNCTION', 'CURLOPT_PROXY_SSL_VERIFYPEER', 'CURLOPT_PROXY_SSL_VERIFYHOST',
    'CURLOPT_PROXY_CAINFO', 'CURLINFO_HTTP_CODE', 'CURLPROXY_HTTP', 'CURLPROXY_HTTPS',
    'CURLPROXY_SOCKS5_HOSTNAME', 'CURLOPT_HTTPGET') as $index => $name) { define($name, $index + 1); }
function curl_init($url) { return new stdClass(); }
function curl_setopt_array($handle, $options) { $GLOBALS['curl_options'] = $options; return true; }
function curl_exec($handle) {
    $callback = $GLOBALS['curl_options'][CURLOPT_HEADERFUNCTION];
    foreach (array("HTTP/1.1 200 Connection established\r\n", "Proxy-Agent: test\r\n", "HTTP/2 200\r\n", "X-Request-ID: req-test\r\n") as $line) {
        $callback($handle, $line);
    }
    return $GLOBALS['curl_failure'] ? false : '{"ok":true}';
}
function curl_errno($handle) { return 7; }
function curl_getinfo($handle, $key) { return $GLOBALS['status']; }
function curl_close($handle) { $GLOBALS['closed']++; }
require dirname(__DIR__) . '/includes/class-ai-http-client.php';
function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS: $message\n";
}
$url = 'https://api.openai.com/v1/chat/completions';
$args = array('headers' => array('Authorization' => 'Bearer test'), 'body' => '{}', 'timeout' => 180);
check(AI_HTTP_Client::post($url, $args) === 'direct', 'Disabled proxy uses WordPress HTTP client');
$settings = array_merge(AI_HTTP_Client::defaults(), array('enabled' => '1', 'host' => 'proxy.example.com', 'port' => '8080', 'username' => 'user', 'password' => 'p&<>: word'));
$saved = $settings;
foreach (array('http' => CURLPROXY_HTTP, 'https' => CURLPROXY_HTTPS, 'socks5' => CURLPROXY_SOCKS5_HOSTNAME) as $type => $constant) {
    $settings['type'] = $type;
    $result = AI_HTTP_Client::post($url, $args);
    check($result['response']['code'] === 200 && $result['body'] === '{"ok":true}', "$type returns a WordPress-compatible response");
    check($curl_options[CURLOPT_PROXYTYPE] === $constant && $curl_options[CURLOPT_PROXYPORT] === 8080, "$type applies proxy routing");
    check($curl_options[CURLOPT_NOPROXY] === '' && $curl_options[CURLOPT_FOLLOWLOCATION] === false, "$type prevents bypass and redirects");
    check($curl_options[CURLOPT_PROXYPASSWORD] === 'p&<>: word' && $curl_options[CURLOPT_TIMEOUT] === 180, "$type preserves credentials and image timeout");
    check($result['headers'] === array('x-request-id' => 'req-test'), "$type discards CONNECT response headers");
}
$settings = $saved;
$input = $settings;
$input['password'] = '';
check(AI_HTTP_Client::sanitize_settings($input)['password'] === $saved['password'], 'Blank password retains saved secret');
$input['clear_password'] = '1';
check(AI_HTTP_Client::sanitize_settings($input)['password'] === '', 'Password can be explicitly cleared');
foreach (array('http://proxy.example.com', 'host/path', 'host:8080', '[[::1]]') as $host) {
    $input = $saved;
    $input['host'] = $host;
    check(AI_HTTP_Client::sanitize_settings($input) === $saved, "Invalid host rejected: $host");
}
foreach (array('0', '65536', '1.5', '-1') as $port) {
    $input = $saved;
    $input['port'] = $port;
    check(AI_HTTP_Client::sanitize_settings($input) === $saved, "Invalid port rejected: $port");
}
foreach (array('127.0.0.1', '::1', '[::1]') as $host) {
    $input = $saved;
    $input['host'] = $host;
    check(AI_HTTP_Client::sanitize_settings($input)['host'] === $host, "IP accepted: $host");
}
$curl_failure = true;
check(AI_HTTP_Client::post($url, $args)->code === 'ai_proxy_connection' && $direct_calls === 1, 'Connection failure does not fall back to direct access');
$curl_failure = false;
$status = 407;
check(AI_HTTP_Client::post($url, $args)->code === 'ai_proxy_auth', 'Proxy authentication failure is sanitized');
check($closed === 5, 'All cURL handles closed');
check(AI_HTTP_Client::post('https://example.com', $args)->code === 'ai_proxy_url', 'API credentials restricted to OpenAI endpoints');
$settings['port'] = '0';
check(AI_HTTP_Client::post($url, $args)->code === 'ai_proxy_config' && $direct_calls === 1, 'Invalid enabled proxy fails closed');
$settings = $saved;
$status = 200;
check(AI_HTTP_Client::get('https://api.openai.com/v1/models', array('headers' => $args['headers']))['response']['code'] === 200, 'Catalog uses configured proxy');
check($curl_options[CURLOPT_HTTPGET] === true && !isset($curl_options[CURLOPT_POSTFIELDS]), 'Catalog sends GET without a request body');
check(AI_HTTP_Client::post('https://api.openai.com/v1/responses', $args)['response']['code'] === 200, 'Responses endpoint uses configured proxy');
$settings['enabled'] = '0';
check(AI_HTTP_Client::get('https://api.openai.com/v1/models', array('headers' => $args['headers'])) === 'direct-get', 'Direct catalog uses WordPress GET');
check($get_args['redirection'] === 0, 'Direct requests cannot redirect API credentials');
check(AI_HTTP_Client::get('https://example.com', array())->code === 'ai_proxy_url', 'Direct GET is restricted to model endpoint');
check(AI_HTTP_Client::get_model_document('gpt-6-luna') === 'direct-get', 'Public price source works without an API key');
check($get_args['headers'] === array('Accept' => 'text/markdown') && $get_args['timeout'] === 15 && $get_args['limit_response_size'] === 524288, 'Public source has no authorization header and bounded request');
check(AI_HTTP_Client::get_model_document('../pricing')->code === 'ai_document_id', 'Document path traversal rejected');
check(AI_HTTP_Client::get_model_document(array('bad'))->code === 'ai_document_id', 'Non-string document ID rejected');
check(AI_HTTP_Client::get('https://developers.openai.com/api/docs/models/gpt-6-luna.md', $args)->code === 'ai_proxy_url', 'Authenticated API method cannot transmit credentials to docs');
$settings = $saved;
check(AI_HTTP_Client::get_model_document('gpt-6-luna')['response']['code'] === 200, 'Documentation uses configured proxy');
check($curl_options[CURLOPT_HTTPHEADER] === array('Accept: text/markdown') && $curl_options[CURLOPT_FOLLOWLOCATION] === false, 'Proxied documentation omits API credentials and disallows redirects');
echo "All proxy tests passed.\n";
