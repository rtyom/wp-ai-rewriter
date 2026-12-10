<?php

if (!class_exists('AI_Content_Rewriter')) :

class AI_Content_Rewriter {
    
    private $api_key;
    private $api_url = 'https://api.openai.com/v1/chat/completions';
    
    public function __construct() {
        $this->api_key = get_option('ai_image_api_key');
        
        if (empty($this->api_key)) {
            return;
        }
        
        add_action('wp_ajax_rewrite_ai_content', array($this, 'ajax_rewrite_content'));
    }
    
    public function rewrite_post($post_id, $post) {
        // Берем промпт из настроек
        $user_prompt = get_option('ai_rewrite_prompt', 'Улучши этот текст, сделай его более интересным и SEO-оптимизированным:');
        
        // Формируем полный промпт с инструкциями по формату
        $full_prompt = $user_prompt . "\n\n" . $this->get_format_instructions();
        
        // Формируем контент для отправки: H1 + тело статьи
        $content_to_rewrite = "<h1>" . $post->post_title . "</h1>\n\n" . $post->post_content;
        
        // Добавляем маркеры входных данных
        $final_query = $full_prompt . "\n\n<входные_данные>\n" . $content_to_rewrite . "\n</входные_данные>";
        
        $rewritten_content = $this->call_chatgpt_api($final_query);
        
        if ($rewritten_content) {
            $parsed_content = $this->parse_rewritten_content($rewritten_content);
            
            if ($parsed_content) {
                return $this->update_post_with_parsed_content($post_id, $parsed_content);
            }
        }
        
        ai_log_error("Failed to rewrite content for post {$post_id}", $post_id);
        return false;
    }
    
    private function get_format_instructions() {
        return "
<инструкция_по_формату>
Ты должен вернуть ответ в строго структурированном формате, используя специальные теги. Не добавляй никакого вводного текста или markdown-разметки (вроде ```html).

Используй следующую структуру:

<structure>
    <title>Твой новый, кликабельный заголовок H1 (только текст)</title>
    <excerpt>Краткое описание статьи (2-3 предложения) для мета-тега description</excerpt>
    <content>
        Здесь основной текст статьи в формате HTML.
        - Используй теги <h2>, <h3>, <p>, <ul>, <ol>, <a>.
        - НЕ используй тег <h1> (он уже указан выше).
        - НЕ используй теги <html>, <head>, <body>.
        - Ссылки на законодательство РК (adilet.zan.kz и др.) должны быть кликабельными.
        - Без эмодзи.
    </content>
    <keywords>ключевое слово 1, ключевое слово 2, ключевое слово 3 (без слова 'Казахстан')</keywords>
</structure>
</инструкция_по_формату>";
    }
    
    private function parse_rewritten_content($content) {
        $result = array(
            'title' => '',
            'excerpt' => '',
            'tags' => array(),
            'content' => ''
        );
        
        // Извлекаем Title
        if (preg_match('/<title>(.*?)<\/title>/is', $content, $matches)) {
            $result['title'] = trim($matches[1]);
        }
        
        // Извлекаем Excerpt
        if (preg_match('/<excerpt>(.*?)<\/excerpt>/is', $content, $matches)) {
            $result['excerpt'] = trim($matches[1]);
        }
        
        // Извлекаем Content
        if (preg_match('/<content>(.*?)<\/content>/is', $content, $matches)) {
            $result['content'] = trim($matches[1]);
        }
        
        // Извлекаем Keywords
        if (preg_match('/<keywords>(.*?)<\/keywords>/is', $content, $matches)) {
            $keywords = trim($matches[1]);
            $keywords = rtrim($keywords, '.');
            $result['tags'] = array_map('trim', explode(',', $keywords));
        }
        
        if (empty($result['content'])) {
             ai_log_error("XML parsing failed. Raw response length: " . strlen($content));
             return false;
        }
        
        $result['content'] = preg_replace('/\n\s*\n\s*\n/', "\n\n", $result['content']);
        
        ai_log_info("Parsed content: title='{$result['title']}', content_length=" . strlen($result['content']));
        
        return $result;
    }
    
    private function update_post_with_parsed_content($post_id, $parsed_content) {
        $updated_post = array(
            'ID' => $post_id,
            'post_title' => wp_strip_all_tags($parsed_content['title']),
            'post_content' => wp_kses_post($parsed_content['content']),
            'post_excerpt' => wp_strip_all_tags($parsed_content['excerpt'])
        );
        
        $result = wp_update_post($updated_post, true);
        
        if (!is_wp_error($result)) {
            if (!empty($parsed_content['tags'])) {
                wp_set_post_tags($post_id, $parsed_content['tags'], false);
                ai_log_info("Tags added: " . implode(', ', $parsed_content['tags']), $post_id);
            }
            
            update_post_meta($post_id, '_ai_rewritten', true);
            update_post_meta($post_id, '_ai_rewrite_date', current_time('mysql'));
            
            ai_log_info("Content rewritten for post {$post_id}. Title: '{$parsed_content['title']}'", $post_id);
            return true;
        } else {
            ai_log_error("Failed to update post {$post_id}: " . $result->get_error_message(), $post_id);
            return false;
        }
    }
    
private function call_chatgpt_api($prompt) {
    $model = get_option('ai_rewrite_model', 'gpt-4o-mini');
    $config = AI_Model_Catalog::configuration($model, 'text');
    if (is_wp_error($config)) {
        ai_log_error($config->get_error_message());
        return false;
    }

    ai_log_info("Executing rewrite request using model: '{$model}'");

    $messages = array(
        array(
            'role' => 'system',
            'content' => 'Ты профессиональный копирайтер и SEO-специалист. Ты всегда возвращаешь ответ в строгом XML-формате, указанном в инструкции.'
        ),
        array(
            'role' => 'user',
            'content' => $prompt 
        )
    );
    
    // Формируем базовое тело запроса с max_completion_tokens
    $body = array(
        'model'                 => $model,
        'messages'              => $messages,
        'max_completion_tokens' => 3500,
    );

    $url = $this->api_url;
    if ($config['endpoint'] === 'responses') {
        $url = 'https://api.openai.com/v1/responses';
        $body = array('model' => $model, 'input' => $messages, 'max_output_tokens' => isset($config['max_output_tokens']) ? $config['max_output_tokens'] : 16000, 'store' => false);
    } else {
        $body['temperature'] = 0.7;
    }
    
    $args = array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $this->api_key,
            'Content-Type'  => 'application/json; charset=utf-8'
        ),
        'body'    => json_encode($body, JSON_UNESCAPED_UNICODE),
        'timeout' => 180
    );
    
    $response = AI_HTTP_Client::post($url, $args);
    
    if (is_wp_error($response)) {
        ai_log_error('Content Rewriter API Error: ' . $response->get_error_message());
        return false;
    }
    
    $response_code = wp_remote_retrieve_response_code($response);
    $response_body = wp_remote_retrieve_body($response);

    if ($response_code !== 200) {
        ai_log_error("Content Rewriter HTTP Error: {$response_code}");
        ai_log_error("Error Body: " . $response_body);
        return false;
    }
    
    $body_data = json_decode($response_body, true);

    if ($config['endpoint'] === 'responses') {
        // Never publish a partial response if the output/reasoning budget was exhausted.
        if (!isset($body_data['status']) || $body_data['status'] !== 'completed') {
            ai_log_error('Content Rewriter: ответ не завершён; статья не изменена.');
            return false;
        }
        $content = '';
        foreach (isset($body_data['output']) && is_array($body_data['output']) ? $body_data['output'] : array() as $item) {
            if (!isset($item['type']) || $item['type'] !== 'message') { continue; }
            foreach (isset($item['content']) && is_array($item['content']) ? $item['content'] : array() as $part) {
                if (isset($part['type'], $part['text']) && $part['type'] === 'output_text' && is_string($part['text'])) {
                    $content .= $part['text'];
                }
            }
        }
        return trim($content) !== '' ? trim($content) : false;
    }
    
    if (isset($body_data['choices'][0]['message']['content'])) {
        $content = trim($body_data['choices'][0]['message']['content']);
        ai_log_info("ChatGPT response received ({$model}), length: " . strlen($content));
        return $content;
    } else {
        ai_log_error('Content Rewriter API Response Error: ' . print_r($body_data, true));
        return false;
    }
}
    
    public function ajax_rewrite_content() {
        check_ajax_referer('ai_image_nonce', 'nonce');
        
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized');
        }
        
        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id) {
            wp_send_json_error('Invalid post ID');
        }
        
        $post = get_post($post_id);
        if (!$post) {
            wp_send_json_error('Post not found');
        }
        
        $result = $this->rewrite_post($post_id, $post);
        
        if ($result) {
            wp_send_json_success('Content rewritten successfully with structured data');
        } else {
            wp_send_json_error('Content rewriting failed. Check logs.');
        }
    }
}

endif;
