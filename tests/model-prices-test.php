<?php
// No network: verifies price changes, parser guards, partial failures and scheduling.
ob_start();
require __DIR__ . '/model-catalog-test.php';
ob_end_clean();
$text = file_get_contents(__DIR__ . '/fixtures/text-prices.md');
$image = file_get_contents(__DIR__ . '/fixtures/image-prices.md');
check(AI_Model_Prices::parse($text, 'gpt-6-luna', 'text') === array('input' => 0.1, 'output' => 0.5), 'Text rates parsed from explicit USD / 1M rows');
check(AI_Model_Prices::parse($image, 'gpt-image-2.6-sunburst', 'image') === array('input' => 5.0, 'output' => 30.0), 'Image pricing uses text input and image output, not image input');
check(is_wp_error(AI_Model_Prices::parse($text, 'other-model', 'text')), 'Wrong model identity rejected');
foreach (array(
    str_replace('1M tokens', '1K tokens', $text),
    str_replace('$0.1', '€0.1', $text),
    str_replace('$0.5', '$0', $text),
    str_replace('$0.5', '$-5', $text),
    str_replace('$0.5', '$10001', $text),
    str_replace('| Output | $0.5 | 1M tokens |', '', $text),
    str_replace('| Output | $0.5 | 1M tokens |', "| Output | \$0.5 | 1M tokens |\n| Output | \$0.25 | 1M tokens |", $text),
    str_replace('### Text tokens', "### Text tokens\n#### Batch", $text),
    str_replace('### Text tokens', '### Batch text tokens', $text),
    str_replace('## Endpoints', "### Text tokens\n| Metric | Price | Unit |\n## Endpoints", $text),
    $text . "\n## Pricing\nAnother table",
    str_repeat('x', 524288), '<html>Access denied</html>', ''
) as $index => $invalid) {
    check(is_wp_error(AI_Model_Prices::parse($invalid, 'gpt-6-luna', 'text')), 'Ambiguous/missing/malformed price rejected: ' . $index);
}
check(AI_Model_Prices::parse(str_replace("\n", "\r\n", $text), 'gpt-6-luna', 'text')['input'] === 0.1, 'CRLF source accepted');
$options['ai_image_api_key'] = '';
$base = AI_Model_Catalog::registry()['gpt-6-luna'];
check(AI_Model_Prices::apply($base)['price_origin'] === 'bundled', 'Bundled rates clearly identified before first successful fetch');
check(count($events) === 1 && isset($events['ai_scheduled_processing']), 'Prices do not create background jobs');
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => str_replace(array('$0.1', '$0.5'), array('$0.2', '$0.8'), $text));
check(AI_Model_Prices::refresh('gpt-6-luna') === true, 'Price refresh works without API key');
$live = AI_Model_Prices::apply($base);
check($live['input'] === 0.2 && $live['output'] === 0.8 && $live['price_origin'] === 'live' && !$live['price_stale'], 'New prices immediately override bundled rates');
$payload = array_column(AI_Model_Catalog::payload()['models'], null, 'id');
check($payload['gpt-6-luna']['input'] === 0.2 && $payload['gpt-6-luna']['output'] === 0.8, 'Catalog calculations receive updated prices');
$previous = AI_Model_Prices::cache('gpt-6-luna');
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => 'changed format');
check(is_wp_error(AI_Model_Prices::refresh('gpt-6-luna')), 'Source format change reported');
$retained = AI_Model_Prices::apply($base);
check($retained['input'] === 0.2 && $retained['output'] === 0.8 && $retained['price_error'] && AI_Model_Prices::cache('gpt-6-luna')['checked'] === $previous['checked'], 'Failure retains previous rates and successful-check date');
AI_HTTP_Client::$response = array('response' => array('code' => 404), 'body' => 'private-network-error');
AI_Model_Prices::refresh('gpt-image-2');
$fallback = AI_Model_Prices::apply(AI_Model_Catalog::registry()['gpt-image-2']);
check($fallback['price_origin'] === 'bundled' && strpos($fallback['price_error'], '404') !== false && strpos($fallback['price_error'], 'private-network-error') === false, 'First-fetch HTTP failure preserves fallback and reports safe error');
AI_HTTP_Client::$response = new WP_Error('timeout', 'private proxy credentials');
AI_Model_Prices::refresh('gpt-6-luna');
check(strpos(AI_Model_Prices::cache('gpt-6-luna')['error'], 'private') === false, 'Network diagnostics do not leak credentials');
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => $image);
check(AI_Model_Prices::refresh('gpt-image-2.6-sunburst') === true && AI_Model_Prices::cache('gpt-6-luna')['input'] === 0.2, 'Independent model refresh preserves other caches on partial failure');
set_transient(AI_Model_Prices::PREFIX . 'lock_gpt-6-luna', 1, 45);
$before = count(AI_HTTP_Client::$calls);
check(is_wp_error(AI_Model_Prices::refresh('gpt-6-luna')) && count(AI_HTTP_Client::$calls) === $before, 'In-progress refresh is not duplicated');
delete_transient(AI_Model_Prices::PREFIX . 'lock_gpt-6-luna');
check(is_wp_error(AI_Model_Prices::refresh('../../secret')) && is_wp_error(AI_Model_Prices::refresh(array('bad'))) && count(AI_HTTP_Client::$calls) === $before, 'Only registry models may trigger a document request');
$allowed = false;
AI_Model_Prices::ajax_refresh();
check($ajax_error[1] === 403 && count(AI_HTTP_Client::$calls) === $before, 'Non-admin price refresh denied before network access');
$allowed = true;
$_POST['model'] = 'gpt-image-2.6-sunburst';
AI_Model_Prices::ajax_refresh();
check($nonce_checked === array('ai_model_catalog', 'nonce') && isset($ajax_success['catalog']), 'Manual price refresh checks nonce and returns updated catalog');
check($options['ai_rewrite_model'] === 'gpt-4o-mini' && $options['ai_image_model'] === 'gpt-image-2.6-sunburst', 'Price refresh never changes selected models');
echo "All price update tests passed.\n";

// Optional read-only smoke check of previously downloaded official Markdown pages.
if (!empty($argv[1])) {
    foreach (AI_Model_Catalog::registry() as $id => $model) {
        $document = file_get_contents(rtrim($argv[1], '/\\') . '/' . $id . '.md');
        $result = AI_Model_Prices::parse($document, $id, $model['type']);
        if (is_wp_error($result) && $model['generation'] === 'legacy') {
            echo 'LEGACY FALLBACK: ' . $id . " (prices absent or schema unsupported)\n";
        } else {
            check(!is_wp_error($result), 'Official document parsed: ' . $id);
        }
    }
}
