<?php
ob_start();
require __DIR__ . '/model-catalog-test.php';
ob_end_clean();
function model_document($id, $type) {
    $fixture = file_get_contents(__DIR__ . '/fixtures/' . ($type === 'text' ? 'text' : 'image') . '-prices.md');
    $fixture = str_replace($type === 'text' ? 'gpt-6-luna' : 'gpt-image-2.6-sunburst', $id, $fixture);
    $fixture = str_replace('## Pricing', "> Our most capable model.\n**Latest**\n## Model details\n- Input modalities: text, image\n- Output modalities: " . $type . "\n- 8,000 max output tokens\n## Pricing", $fixture);
    return $fixture . "| Endpoint | Route | Support |\n| --- | --- | --- |\n| Responses | `v1/responses` | " . ($type === 'text' ? 'Supported' : 'Not supported') . " |\n| Image generation | `v1/images/generations` | " . ($type === 'image' ? 'Supported' : 'Not supported') . " |\n";
}
$text = model_document('gpt-7-sol', 'text');
$image = model_document('gpt-image-3', 'image');
$parsed = AI_Model_Discovery::parse($text, 'gpt-7-sol');
check(!is_wp_error($parsed) && $parsed['endpoint'] === 'responses' && $parsed['max_output_tokens'] === 8000, 'New text capability and output limit read from documentation');
check($parsed['rank'] === 100 && $parsed['generation'] === 'current', 'Documented quality positioning and latest badge used');
check(is_wp_error(AI_Model_Discovery::parse($text, 'gpt-8-sol')), 'Mismatched model document rejected');
check(is_wp_error(AI_Model_Discovery::parse(str_replace('Output modalities: text', 'Output modalities: audio', $text), 'gpt-7-sol')), 'Wrong output modality rejected');
check(is_wp_error(AI_Model_Discovery::parse(str_replace('Input modalities: text, image', 'Input modalities: image', $text), 'gpt-7-sol')), 'Model without text input rejected');
check(is_wp_error(AI_Model_Discovery::parse($text . '| Responses | `v1/responses` | Not supported |', 'gpt-7-sol')), 'Contradictory endpoint rows rejected');
$unsupported = AI_Model_Discovery::parse(str_replace('`v1/responses` | Supported', '`v1/responses` | Not supported', $text), 'gpt-7-sol');
check(!is_wp_error($unsupported) && !$unsupported['supported'], 'Explicit lack of endpoint support disables model');
$retired = AI_Model_Discovery::parse(str_replace('**Latest**', 'Status: Shut down', $text), 'gpt-7-sol');
check(!$retired['supported'] && $retired['generation'] === 'retired', 'Retired models cannot be selected');
$unknown_quality = AI_Model_Discovery::parse(str_replace('Our most capable model.', 'A new model.', $text), 'gpt-7-sol');
check($unknown_quality['rank'] === null, 'No invented quality rank when source gives no positioning');
check(is_wp_error(AI_Model_Discovery::refresh('gpt-7-sol')), 'Undiscovered IDs cannot fetch arbitrary documents');
$options['ai_image_api_key'] = 'test-key';
AI_HTTP_Client::$response = response(array('data' => array_map(static function ($id) { return array('id' => $id); },
    array('gpt-7-sol', 'gpt-image-3', 'gpt-7-sol-2027-01-01', 'gpt-realtime-5', 'gpt-6-luna'))));
AI_Model_Catalog::refresh();
check(in_array('gpt-7-sol', AI_Model_Catalog::refresh_ids(), true) && in_array('gpt-image-3', AI_Model_Catalog::refresh_ids(), true), 'Combined update includes newly discovered text/image IDs');
check(!in_array('gpt-7-sol-2027-01-01', AI_Model_Catalog::refresh_ids(), true) && !in_array('gpt-realtime-5', AI_Model_Catalog::refresh_ids(), true), 'Snapshots and unrelated modalities do not expand update workload');
$saved_models = array($options['ai_rewrite_model'], $options['ai_image_model']);
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => $text);
$before = count(AI_HTTP_Client::$calls);
check(AI_Model_Discovery::refresh('gpt-7-sol') === true && count(AI_HTTP_Client::$calls) === $before + 1, 'One document request updates both metadata and prices');
$payload = array_column(AI_Model_Catalog::payload()['models'], null, 'id');
check($payload['gpt-7-sol']['supported'] && $payload['gpt-7-sol']['available'] && $payload['gpt-7-sol']['price_origin'] === 'live', 'New model becomes selectable with live prices');
check(AI_Model_Catalog::sanitize_text('gpt-7-sol') === 'gpt-7-sol', 'New text choice passes server-side validation');
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => $image);
check(AI_Model_Discovery::refresh('gpt-image-3') === true && AI_Model_Catalog::sanitize_image('gpt-image-3') === 'gpt-image-3', 'New image choice passes server-side validation');
$config = AI_Model_Catalog::configuration('gpt-image-3', 'image');
check($config['qualities'] === array('auto', 'low', 'medium', 'high') && !in_array('3840x2160', $config['sizes'], true), 'New image model uses common API settings without invented advanced features');
check($saved_models === array($options['ai_rewrite_model'], $options['ai_image_model']), 'Updating catalog never changes chosen models');
$old = AI_Model_Discovery::cache('gpt-7-sol');
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => 'changed document');
check(is_wp_error(AI_Model_Discovery::refresh('gpt-7-sol')), 'Changed documentation format reported');
check(AI_Model_Discovery::cache('gpt-7-sol')['model'] === $old['model'] && AI_Model_Discovery::cache('gpt-7-sol')['checked'] === $old['checked'], 'Last successful capabilities and timestamp survive failure');
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => str_replace('**Latest**', 'Status: Shut down', $text));
AI_Model_Discovery::refresh('gpt-7-sol');
check(is_wp_error(AI_Model_Catalog::configuration('gpt-7-sol', 'text')) && AI_Model_Catalog::sanitize_text('gpt-7-sol') === $saved_models[0], 'Retirement disables request adapter and new selections');
// Re-enable a documented model and verify that the generator actually sends the discovered ID.
AI_HTTP_Client::$response = array('response' => array('code' => 200), 'body' => $text);
AI_Model_Discovery::refresh('gpt-7-sol');
$options['ai_rewrite_model'] = 'gpt-7-sol';
$rewriter = new AI_Content_Rewriter();
$method = new ReflectionMethod($rewriter, 'call_chatgpt_api');
AI_HTTP_Client::$response = response(array('status' => 'completed', 'output' => array(
    array('type' => 'web_search_call', 'status' => 'completed', 'action' => array('type' => 'search')),
    array('type' => 'message', 'content' => array(array('type' => 'output_text', 'text' => 'new text'))))));
check($method->invoke($rewriter, 'prompt') === 'new text', 'Discovered text model runs through Responses adapter');
$call = end(AI_HTTP_Client::$calls);
$body = json_decode($call[1]['body'], true);
check($body['model'] === 'gpt-7-sol' && $body['max_output_tokens'] === 8000, 'Request respects discovered model ID and output limit');
$options['ai_image_model'] = 'gpt-image-3';
$options['ai_image_quality'] = 'medium';
$generator = new AI_Image_Generator();
$method = new ReflectionMethod($generator, 'call_api');
AI_HTTP_Client::$response = response(array('data' => array(array('b64_json' => 'aW1hZ2U='))));
check($method->invoke($generator, 'prompt') === 'aW1hZ2U=', 'Discovered image model runs through Images adapter');
$call = end(AI_HTTP_Client::$calls);
check(json_decode($call[1]['body'], true)['model'] === 'gpt-image-3', 'Image model ID is not overwritten');
$options['ai_image_size'] = '3840x2160';
$before = count(AI_HTTP_Client::$calls);
check($method->invoke($generator, 'prompt') === false && count(AI_HTTP_Client::$calls) === $before, 'Unsupported size fails before a paid request');
$allowed = false;
AI_Model_Discovery::ajax_refresh();
check($ajax_error[1] === 403 && count(AI_HTTP_Client::$calls) === $before, 'Non-admin metadata update denied');
$allowed = true;
$_POST['model'] = '../../secret';
AI_Model_Discovery::ajax_refresh();
check($nonce_checked === array('ai_model_catalog', 'nonce') && count(AI_HTTP_Client::$calls) === $before, 'Combined detail endpoint validates nonce and permitted IDs');
echo "All model discovery tests passed.\n";
if (!empty($argv[1])) {
    foreach (glob(rtrim($argv[1], '/\\') . '/*.md') as $path) {
        $id = basename($path, '.md');
        if (!AI_Model_Catalog::candidate_type($id)) { continue; }
        $result = AI_Model_Discovery::parse(file_get_contents($path), $id);
        check(!is_wp_error($result), 'Official capabilities parsed: ' . $id);
    }
}
