<?php

if (!class_exists('AI_Scheduler')) :

class AI_Scheduler {

    private static $option_hooks_registered = false;
    const STALE_SECONDS = 900;
    const INTERRUPTED_META = '_ai_scheduler_interrupted';
    
    public function __construct() {
        add_action('ai_scheduled_processing', array($this, 'process_scheduled_posts'));
        add_action('wp_ajax_run_ai_scheduler', array($this, 'ajax_run_scheduler'));
        add_action('wp_ajax_ai_scheduler_status', array($this, 'ajax_scheduler_status'));
        add_action('ai_process_queue_step', array($this, 'process_queue_step'), 10, 2);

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
        
        $result = $this->start_queue();
        if (is_wp_error($result)) {
            ai_log_error('Scheduler: ' . $result->get_error_message());
        }
    }
    
    public function process_batch($post_ids = null) {
        $posts_count = intval(get_option('ai_schedule_posts_count', 5));
        $source_statuses = (array) get_option('ai_schedule_post_status', array('draft', 'pending'));
        $source_statuses = array_values(array_intersect($source_statuses, array('draft', 'pending', 'private', 'publish')));
        if (!$source_statuses) {
            return array('processed' => 0, 'posts' => array());
        }
        $action = get_option('ai_schedule_action', 'generate_image');
        
        $args = array(
            'post_type'      => 'post',
            'post_status'    => $source_statuses,
            'posts_per_page' => $posts_count,
            'orderby'        => 'ID',
            'order'          => 'ASC'
        );
        
        // A queued job has a fixed selection; never select the first posts again.
        if ($post_ids === null) {
            $query = new WP_Query($args);
            $posts = $query->posts;
        } else {
            $posts = array_filter(array_map('get_post', $post_ids), function ($post) use ($source_statuses) {
                return $post && $post->post_type === 'post' && in_array($post->post_status, $source_statuses, true);
            });
        }
        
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
                    ai_log_error("Scheduler: rewrite failed; post {$post_id} retained without changing its status", $post_id);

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
                } else {
                    ai_log_error("Scheduler: image failed; post {$post_id} was not finalized", $post_id);
                    continue;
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
        $this->check_ajax_access();
        $result = $this->start_queue(true);
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        }
        spawn_cron();
        wp_send_json_success($result);
    }

    private function check_ajax_access() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Недостаточно прав.', 403);
        }
        if (!check_ajax_referer('ai_image_nonce', 'nonce', false)) {
            wp_send_json_error('Сессия страницы устарела. Обновите страницу.', 403);
        }
    }

    public function ajax_scheduler_status() {
        $this->check_ajax_access();
        $job = $this->active_queue();
        if (!$job) {
            $job = get_option('ai_scheduler_last_job', null);
        }
        if ($job && in_array($job['state'], array('queued', 'running'), true)) {
            // Explicit dispatch also works when automatic WP-Cron is disabled.
            spawn_cron();
        }
        wp_send_json_success($job);
    }

    public function start_queue($manual = false) {
        $active = $this->active_queue();
        if ($active) {
            return $active;
        }
        $statuses = array_values(array_intersect((array) get_option('ai_schedule_post_status', array('draft', 'pending')), array('draft', 'pending', 'private', 'publish')));
        if (!$statuses) {
            return new WP_Error('ai_empty_status', 'Выберите исходный статус статей (например, Pending Review) и сохраните настройки.');
        }
        $args = array('post_type' => 'post', 'post_status' => $statuses,
            'numberposts' => max(1, min(100, intval(get_option('ai_schedule_posts_count', 5)))),
            'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids');
        if (!$manual) {
            $args['meta_query'] = array(array('key' => self::INTERRUPTED_META, 'compare' => 'NOT EXISTS'));
        }
        $ids = get_posts($args);
        if (!$ids) {
            return new WP_Error('ai_empty_queue', 'Нет статей с выбранными исходными статусами.');
        }
        $job = array('id' => wp_generate_uuid4(), 'state' => 'queued', 'ids' => $ids,
            'cursor' => 0, 'total' => count($ids), 'processed' => 0, 'posts' => array(),
            'updated' => time(), 'message' => 'Задача поставлена в очередь.');
        // add_option is an atomic reservation shared by manual runs and WP-Cron.
        if (!add_option('ai_scheduler_queue', $job, '', false)) {
            return get_option('ai_scheduler_queue') ?: new WP_Error('ai_queue_storage', 'Не удалось сохранить фоновую задачу.');
        }
        $scheduled = wp_schedule_single_event(time(), 'ai_process_queue_step', array($job['id'], 0), true);
        if (is_wp_error($scheduled) || !$scheduled) {
            delete_option('ai_scheduler_queue');
            return new WP_Error('ai_schedule_failed', 'Не удалось создать фоновую задачу WP-Cron.');
        }
        ai_log_info('Scheduler queue created: ' . $job['id'] . ', posts: ' . implode(',', $ids));
        return $job;
    }

    private function finish_queue($job, $state, $message) {
        if (!empty($job['interrupted'])) {
            $message .= ' Пропущены после обрыва: ' . implode(', ', $job['interrupted']) . '. Повтор доступен при ручном запуске.';
            if ($state === 'complete') {
                $state = 'failed';
            }
        }
        $job['state'] = $state;
        $job['message'] = $message;
        $job['updated'] = time();
        update_option('ai_scheduler_last_job', $job, false);
        delete_option('ai_scheduler_queue');
        ai_log_info('Scheduler queue ' . $state . ': ' . $message);
    }

    // MySQL releases the named lock when the worker connection closes, even on SIGKILL.
    private function acquire_lock($id) {
        global $wpdb;
        $name = 'ai_queue_' . md5($wpdb->options . ':' . $id);
        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) === 1 ? $name : false;
    }

    private function release_lock($name) {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    private function active_queue() {
        $job = get_option('ai_scheduler_queue');
        if (!$job || !$this->needs_recovery($job)) {
            return $job;
        }
        $lock = $this->acquire_lock($job['id']);
        if (!$lock) {
            return $job;
        }
        try {
            $id = $job['id'];
            wp_cache_delete('ai_scheduler_queue', 'options');
            $job = get_option('ai_scheduler_queue');
            if (!$job || $job['id'] !== $id || !$this->needs_recovery($job)) {
                return $job;
            }
            $legacy_lock = 'ai_queue_step_' . $id . '_' . $job['cursor'];
            if ($job['state'] === 'running' || get_option($legacy_lock)) {
                $post_id = $job['ids'][$job['cursor']];
                update_post_meta($post_id, self::INTERRUPTED_META, $id);
                $job['interrupted'][] = $post_id;
                ai_log_warning('Обработка прервана. Статья ' . $post_id . ' пропущена до ручного запуска.', $post_id);
                delete_option($legacy_lock);
                $job['cursor']++;
                if ($job['cursor'] >= $job['total']) {
                    $this->finish_queue($job, 'failed', 'Обработка прервана.');
                    return false;
                }
            }
            $job['state'] = 'queued';
            $job['updated'] = time();
            $job['message'] = 'Очередь восстановлена.';
            update_option('ai_scheduler_queue', $job, false);
            $args = array($id, $job['cursor']);
            if (!wp_next_scheduled('ai_process_queue_step', $args)) {
                $scheduled = wp_schedule_single_event(time() + 5, 'ai_process_queue_step', $args, true);
                if (is_wp_error($scheduled) || !$scheduled) {
                    $this->finish_queue($job, 'failed', 'Не удалось восстановить событие WP-Cron.');
                    return false;
                }
            }
            return $job;
        } finally {
            $this->release_lock($lock);
        }
    }

    private function needs_recovery($job) {
        $age = time() - $job['updated'];
        if ($age >= self::STALE_SECONDS) {
            return true;
        }
        return $age >= 10 && $job['state'] === 'queued'
            && !get_option('ai_queue_step_' . $job['id'] . '_' . $job['cursor'])
            && !wp_next_scheduled('ai_process_queue_step', array($job['id'], $job['cursor']));
    }

    public function process_queue_step($id, $cursor) {
        $lock = $this->acquire_lock($id);
        if (!$lock) {
            return;
        }
        wp_cache_delete('ai_scheduler_queue', 'options');
        $job = get_option('ai_scheduler_queue');
        if (!$job || $job['id'] !== $id || $job['cursor'] !== (int) $cursor || $job['state'] !== 'queued'
            || get_option('ai_queue_step_' . $id . '_' . $cursor)) {
            $this->release_lock($lock);
            return;
        }
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }
        try {
            $job['state'] = 'running';
            $job['updated'] = time();
            $job['message'] = 'Обрабатывается статья ' . ($cursor + 1) . ' из ' . $job['total'];
            update_option('ai_scheduler_queue', $job, false);
            $result = $this->process_batch(array($job['ids'][$cursor]));
            if (!$result['processed']) {
                $this->finish_queue($job, 'failed', 'Ошибка обработки статьи ' . $job['ids'][$cursor] . '. Статус статьи сохранён. Подробности в журнале.');
            } else {
                delete_post_meta($job['ids'][$cursor], self::INTERRUPTED_META);
                $job['processed'] += $result['processed'];
                $job['posts'] = array_merge($job['posts'], $result['posts']);
                $job['cursor']++;
                $job['updated'] = time();
                if ($job['cursor'] >= $job['total']) {
                    $this->finish_queue($job, 'complete', 'Обработано статей: ' . $job['processed']);
                } else {
                    $job['state'] = 'queued';
                    update_option('ai_scheduler_queue', $job, false);
                    $scheduled = wp_schedule_single_event(time(), 'ai_process_queue_step', array($id, $job['cursor']), true);
                    if (is_wp_error($scheduled) || !$scheduled) {
                        $this->finish_queue($job, 'failed', 'Не удалось запланировать следующую статью.');
                    }
                }
            }
        } catch (Throwable $e) {
            ai_log_error('Scheduler worker failed: ' . $e->getMessage());
            $this->finish_queue($job, 'failed', 'Серверная ошибка. Подробности в журнале.');
        } finally {
            $this->release_lock($lock);
        }
    }
}

endif;
