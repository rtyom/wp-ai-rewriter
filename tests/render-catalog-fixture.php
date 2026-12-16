<?php
// CLI-only fixture for browser interaction tests; no WordPress server or API key needed.
if (PHP_SAPI !== 'cli') { exit; }
ob_start();
require __DIR__ . '/model-catalog-test.php';
ob_end_clean();
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return esc_attr($value); }
function selected($a, $b) { if ($a === $b) { echo ' selected'; } }
function disabled($a) { if ($a) { echo ' disabled'; } }
$options['ai_rewrite_model'] = 'gpt-4o-mini';
$options['ai_image_model'] = 'gpt-image-2';
$options[AI_Model_Catalog::CACHE] = array('key_hash' => hash('sha256', 'test-key'),
    'ids' => array_merge(array_keys(AI_Model_Catalog::registry()), array('gpt-99')), 'updated' => time());
?><!doctype html><html lang="ru"><meta charset="utf-8"><title>Catalog interaction fixture</title>
<style>body{font:15px Arial;margin:32px;color:#1d2327}td,th{padding:10px;text-align:left;border-bottom:1px solid #ddd}select,button,input{padding:6px;margin:4px}table{width:100%;border-collapse:collapse}.description{color:#50575e;line-height:1.6}.button-link{border:0;background:none;color:#2271b1;cursor:pointer}button:disabled{color:#777;cursor:default}</style>
<style>.screen-reader-text{position:absolute;clip-path:inset(50%)}<?php echo file_get_contents(dirname(__DIR__) . '/assets/model-catalog.css'); ?></style>
<form>
<?php AI_Model_Catalog::render_header(); ?>
<h2>Изображения</h2><?php AI_Model_Catalog::render_picker('image'); ?>
<label>Качество <select name="ai_image_quality"><option>medium</option><option>high</option><option>xhigh</option><option>max</option></select></label>
<h2>Текст</h2><?php AI_Model_Catalog::render_picker('text'); ?>
<button type="submit">Save Settings</button></form>
<script>var AIModelCatalog = <?php echo json_encode(array('url' => 'https://catalog.test/wp-admin/admin-ajax.php', 'nonce' => 'test-nonce', 'catalog' => AI_Model_Catalog::payload()), JSON_HEX_TAG | JSON_HEX_AMP); ?>;</script>
<script>
// Test-only transport: deterministic successful price change plus one partial failure.
window.fetch = async function (url, options) {
    const data = new URLSearchParams(options.body);
    if (data.get('action') === 'ai_refresh_model_details') {
        const model = AIModelCatalog.catalog.models.find(m => m.id === data.get('model'));
        const failed = model.id === 'gpt-image-2';
        model.price_attempted = '10.12.2026 15:00';
        if (failed) model.price_error = 'Источник тарифов вернул HTTP 404.';
        else {
            if (model.id === 'gpt-99') {
                model.supported = true; model.generation = 'current'; model.rank = 100;
                model.input = 0.02; model.output = 0.1;
                model.note = 'Тестовая новая модель: подтверждены Responses API и текстовый вывод.';
                model.metadata_checked = '10.12.2026 15:00';
            }
            model.price_origin = 'live'; model.price_checked = '10.12.2026 15:00';
            model.price_error = null; model.price_stale = false;
            if (model.id === 'gpt-6-luna') { model.input = 0.05; model.output = 0.25; }
        }
        return {json: async () => ({success: !failed, data: {catalog: AIModelCatalog.catalog}})};
    }
    return {json: async () => ({success: true, data: AIModelCatalog.catalog})};
};
</script>
<script><?php echo file_get_contents(dirname(__DIR__) . '/assets/model-catalog.js'); ?></script>
</html>
