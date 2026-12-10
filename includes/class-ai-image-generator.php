<?php

if (!class_exists('AI_Image_Generator')) :

class AI_Image_Generator {

    private $api_key;
    private $api_url = 'https://api.openai.com/v1/images/generations';

    public function __construct() {
        $this->api_key = get_option('ai_image_api_key');

        if (empty($this->api_key)) {
            return;
        }

        add_action('wp_ajax_generate_ai_image', array($this, 'ajax_generate_image'));
    }

    public function generate_image_for_post($post_id, $post) {
        $excerpt = get_the_excerpt($post_id);

        if (empty(trim($excerpt))) {
            ai_log_error("Cannot generate image - excerpt is empty for post {$post_id}", $post_id);
            return false;
        }

        $prompt = $this->prepare_prompt($excerpt);
        $image_data = $this->call_api($prompt);

        if ($image_data && $this->save_image_as_featured($post_id, $image_data)) {
            update_post_meta($post_id, '_ai_image_generated', true);
            update_post_meta($post_id, '_ai_image_date', current_time('mysql'));
            ai_log_info("Image generated for post {$post_id} based on excerpt", $post_id);
            return true;
        }

        ai_log_error("Failed to generate image for post {$post_id}", $post_id);
        return false;
    }

    private function prepare_prompt($excerpt) {
        $excerpt = wp_trim_words(wp_strip_all_tags($excerpt), 40);

        return
            "Создай качественное привлекательное изображение для обложки статьи блога. " .
            "Изображение должно визуально отражать тему статьи, выглядеть профессионально " .
            "и подходить для публикации на новостном или информационном сайте. " .
            "Не добавляй текст, надписи, логотипы, водяные знаки и интерфейс сайта. " .
            "Тема статьи: " . $excerpt;
    }

    private function call_api($prompt) {
        $model = get_option('ai_image_model', 'gpt-image-2');
        $size = get_option('ai_image_size', '1536x1024');
        $quality = get_option('ai_image_quality', 'medium');
        $format = get_option('ai_image_format', 'jpeg');
        $compression = intval(get_option('ai_image_compression', 85));

        $config = AI_Model_Catalog::configuration($model, 'image');
        if (is_wp_error($config)) {
            ai_log_error($config->get_error_message());
            return false;
        }

        $allowed_sizes = $config['sizes'];

        if (!in_array($size, $allowed_sizes, true)) {
            ai_log_error('Выбранный размер не поддерживается моделью ' . $model . '. Проверьте настройки.');
            return false;
        }

        $allowed_quality = $config['qualities'];

        if (!in_array($quality, $allowed_quality, true)) {
            ai_log_error('Выбранное качество не поддерживается моделью ' . $model . '. Проверьте настройки.');
            return false;
        }

        $allowed_formats = array('png', 'jpeg', 'webp');

        if (!in_array($format, $allowed_formats, true)) {
            $format = 'jpeg';
        }

        $compression = max(0, min(100, $compression));

        $body = array(
            'model' => $model,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality,
            'n' => 1,
            'output_format' => $format
        );

        if ($format === 'jpeg' || $format === 'webp') {
            $body['output_compression'] = $compression;
        }

        $args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type' => 'application/json'
            ),
            'body' => wp_json_encode($body),
            'timeout' => 180
        );

        $response = AI_HTTP_Client::post($this->api_url, $args);

        if (is_wp_error($response)) {
            ai_log_error('Image Generator API Error: ' . $response->get_error_message());
            return false;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        $request_id = wp_remote_retrieve_header($response, 'x-request-id');

        if ($response_code < 200 || $response_code >= 300) {
            ai_log_error("Image Generator HTTP Error: {$response_code}");

            if (!empty($request_id)) {
                ai_log_error("OpenAI Request ID: {$request_id}");
            }

            ai_log_error("Error Body: " . $response_body);
            return false;
        }

        $data = json_decode($response_body, true);

        if (
            !is_array($data) ||
            !isset($data['data'][0]['b64_json']) ||
            empty($data['data'][0]['b64_json'])
        ) {
            ai_log_error('Image Generator API Response Error: ' . print_r($data, true));
            return false;
        }

        ai_log_info(
            "Image generated successfully. Model: {$model}, Size: {$size}, " .
            "Quality: {$quality}, Format: {$format}, Compression: {$compression}"
        );

        // GPT Image возвращает изображение как base64.
        return $data['data'][0]['b64_json'];
    }

    private function save_image_as_featured($post_id, $image_base64) {
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');

        $image_bytes = base64_decode($image_base64, true);

        if ($image_bytes === false || empty($image_bytes)) {
            ai_log_error('Image Save Error: invalid base64 image data', $post_id);
            return false;
        }

        $format = get_option('ai_image_format', 'jpeg');

        $extensions = array(
            'png' => 'png',
            'jpeg' => 'jpg',
            'webp' => 'webp'
        );

        $mime_types = array(
            'png' => 'image/png',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp'
        );

        if (!isset($extensions[$format])) {
            $format = 'jpeg';
        }

        $filename = sanitize_file_name(
            get_the_title($post_id) . '-' .
            wp_generate_password(6, false, false) . '.' .
            $extensions[$format]
        );

        $upload = wp_upload_bits($filename, null, $image_bytes);

        if (!empty($upload['error'])) {
            ai_log_error('Image Upload Error: ' . $upload['error'], $post_id);
            return false;
        }

        $filetype = wp_check_filetype($upload['file'], null);

        $mime_type = !empty($filetype['type'])
            ? $filetype['type']
            : $mime_types[$format];

        $attachment = array(
            'post_mime_type' => $mime_type,
            'post_title' => sanitize_text_field(get_the_title($post_id)),
            'post_content' => '',
            'post_status' => 'inherit'
        );

        $image_id = wp_insert_attachment(
            $attachment,
            $upload['file'],
            $post_id,
            true
        );

        if (is_wp_error($image_id)) {
            ai_log_error(
                'Image Attachment Error: ' . $image_id->get_error_message(),
                $post_id
            );

            if (file_exists($upload['file'])) {
                wp_delete_file($upload['file']);
            }

            return false;
        }

        $metadata = wp_generate_attachment_metadata($image_id, $upload['file']);

        if (!empty($metadata)) {
            wp_update_attachment_metadata($image_id, $metadata);
        }

        update_post_meta($image_id, '_ai_generated_image', true);

        if (set_post_thumbnail($post_id, $image_id)) {
            ai_log_info(
                "Featured image set for post {$post_id}. Attachment ID: {$image_id}",
                $post_id
            );
            return true;
        }

        ai_log_error(
            "Failed to set featured image for post {$post_id}. Attachment ID: {$image_id}",
            $post_id
        );

        return false;
    }

    public function ajax_generate_image() {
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

        $excerpt = get_the_excerpt($post_id);

        if (empty(trim($excerpt))) {
            wp_send_json_error('Excerpt is required for image generation');
        }

        $result = $this->generate_image_for_post($post_id, $post);

        if ($result) {
            wp_send_json_success('Image generated successfully');
        }

        wp_send_json_error('Image generation failed. Check AI logs.');
    }
}

endif;
