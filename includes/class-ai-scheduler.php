<?php

if (!class_exists('AI_Scheduler')) :

class AI_Scheduler {

    private static $option_hooks_registered = false;
    
    public function __construct() {
        add_action('ai_scheduled_processing', array($this, 'process_scheduled_posts'));
        add_action('wp_ajax_run_ai_scheduler', array($this, 'ajax_run_scheduler'));

        if (!self::$option_hooks_registered) {
            add_action('updated_option', array($this, 'reschedule_on_option_update'), 10, 3);
            self::$option_hooks_registered = true;
        }

        if (get_option('ai_schedule_enabled') === '1') {
            $event = wp_get_scheduled_event('ai_scheduled_processing');
            if (!$event || $event->schedule !== 'ai_custom_interval' || $event->interval !== $this->get_schedule_interval_seconds()) {
                AI_Post_Images_Loader::get_instance()->reschedule_event();
            }
        }
    }

    private function get_schedule_interval_seconds() {
        return AI_Post_Images_Loader::get_instance()->get_schedule_interval_seconds();
    }

    /**
     * Keep the WP-Cron event aligned when scheduling settings are saved.
     */
    public function reschedule_on_option_update($option, $old_value, $value) {
        $schedule_options = array(
            'ai_schedule_enabled',
            'ai_schedule_interval_hours',
            'ai_schedule_days'
        );

        if (in_array($option, $schedule_options, true)) {
            AI_Post_Images_Loader::get_instance()->reschedule_event();
        }
    }
    
    public function process_scheduled_posts() {
        if (get_option('ai_schedule_enabled') !== '1') {
            return;
        }
        
        // Проверка дней недели
        $allowed_days = (array) get_option('ai_schedule_days', array('1', '2', '3', '4', '5', '6', '0'));
        $current_day = wp_date('w'); // 0 (вс) - 6 (сб)
        
        if (!in_array($current_day, $allowed_days)) {
            ai_log_info("Scheduler skipped: today (day {$current_day}) is not in scheduled days");
            return;
        }
        
        $this->process_batch();
    }
    
    public function process_batch() {
        $posts_count = intval(get_option('ai_schedule_posts_count', 5));
        $source_statuses = (array) get_option('ai_schedule_post_status', array('draft', 'pending'));
        $action = get_option('ai_schedule_action', 'generate_image');
        
        $args = array(
            'post_type'      => 'post',
            'post_status'    => $source_statuses,
            'posts_per_page' => $posts_count,
            'orderby'        => 'ID',
            'order'          => 'ASC'
        );
        
        $query = new WP_Query($args);
        $posts = $query->posts;
        
        if (empty($posts)) {
            ai_log_info("Scheduler: No posts found for processing");
            return array('processed' => 0, 'posts' => array());
        }
        
        ai_log_info("Starting batch processing for " . count($posts) . " posts. Action: {$action}");
        
        $rewriter = new AI_Content_Rewriter();
        $generator = new AI_Image_Generator();
        
        $processed_posts = array();
        $api_calls_count = 0;
        
        foreach ($posts as $post) {
            $post_id = $post->ID;
            $actions_done = array();
            
            // 1. Реврайт контента
            if ($action === 'rewrite_content' || $action === 'both') {
                $rewrite_result = $rewriter->rewrite_post($post_id, $post);
                if ($rewrite_result) {
                    $actions_done[] = 'rewritten';
                    $api_calls_count++;
                } else {
                    if (wp_trash_post($post_id)) {
                        ai_log_warning("Scheduler: post {$post_id} was moved to trash because content rewriting failed", $post_id);
                    } else {
                        ai_log_error("Scheduler: failed to move post {$post_id} to trash after content rewriting failed", $post_id);
                    }

                    // Do not generate an image or apply the target status after a failed rewrite.
                    continue;
                }
            }
            
            // Обновляем объект поста, так как реврайт мог изменить title/excerpt/content
            $post = get_post($post_id);
            
            // 2. Генерация изображения
            if ($action === 'generate_image' || $action === 'both') {
                $image_result = $generator->generate_image_for_post($post_id, $post);
                if ($image_result) {
                    $actions_done[] = 'image_generated';
                    $api_calls_count++;
                }
            }
            
            // 3. Изменение статуса и даты поста
            if (!empty($actions_done)) {
                $this->finalize_post_update($post_id);
                
                $processed_posts[] = array(
                    'id'     => $post_id,
                    'title'  => get_the_title($post_id),
                    'action' => implode(', ', $actions_done)
                );
            }
        }
        
        ai_log_info("Completed processing for " . count($processed_posts) . " posts. Total API calls: {$api_calls_count}");
        
        return array(
            'processed' => count($processed_posts),
            'posts'     => $processed_posts
        );
    }
    
    /**
     * Финальное обновление статуса и даты после генерации/реврайта
     */
    private function finalize_post_update($post_id) {
        $target_status = get_option('ai_schedule_target_status', 'publish');
        
        $update_data = array(
            'ID'          => $post_id,
            'post_status' => $target_status,
        );
        
        // Вычисляем и применяем дату
        $new_date = $this->calculate_post_date();
        if ($new_date !== false) {
            $update_data['post_date']     = $new_date;
            $update_data['post_date_gmt'] = get_gmt_from_date($new_date);
            $update_data['edit_date']     = true; // Принудительно отключает сброс даты в текущее время WordPress
        }
        
        wp_update_post($update_data);
        ai_log_info("Post {$post_id} finalized: status set to '{$target_status}', date set to '" . ($new_date ? $new_date : 'kept original') . "'", $post_id);
    }
    
    /**
     * Расчет случайной даты в заданном диапазоне
     */
    private function calculate_post_date() {
        $behavior = get_option('ai_date_behavior', 'keep_original');
        
        if ($behavior === 'current_time') {
            return current_time('mysql');
        }
        
        if ($behavior === 'random_date') {
            $days_range = intval(get_option('ai_date_range_days', 30));
            if ($days_range < 1) {
                $days_range = 30;
            }
            
            // Случайный сдвиг назад в секундах
            $max_seconds_ago = $days_range * DAY_IN_SECONDS;
            $random_offset = mt_rand(0, $max_seconds_ago);
            
            $random_timestamp = current_time('timestamp') - $random_offset;
            return date('Y-m-d H:i:s', $random_timestamp);
        }
        
        return false;
    }
    
    public function get_scheduler_stats() {
        $source_statuses = (array) get_option('ai_schedule_post_status', array('draft', 'pending'));
        
        $total_posts = wp_count_posts('post');
        $pending_count = 0;
        
        foreach ($source_statuses as $status) {
            if (isset($total_posts->$status)) {
                $pending_count += $total_posts->$status;
            }
        }
        
        // Считаем обработанные по мета-полям
        $args = array(
            'post_type'      => 'post',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'meta_query'     => array(
                'relation' => 'OR',
                array(
                    'key'     => '_ai_rewritten',
                    'compare' => 'EXISTS'
                ),
                array(
                    'key'     => '_ai_image_generated',
                    'compare' => 'EXISTS'
                )
            )
        );
        
        $query = new WP_Query($args);
        $processed_count = $query->found_posts;
        
        return array(
            'total'     => $pending_count + $processed_count,
            'processed' => $processed_count,
            'pending'   => $pending_count
        );
    }
    
    public function ajax_run_scheduler() {
        check_ajax_referer('ai_image_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        $result = $this->process_batch();
        
        if ($result) {
            wp_send_json_success(array(
                'message' => "Successfully processed {$result['processed']} posts",
                'posts'   => $result['posts']
            ));
        } else {
            wp_send_json_error('Failed to run scheduler or no posts to process');
        }
    }
}

endif;
