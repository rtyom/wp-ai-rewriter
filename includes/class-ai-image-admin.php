<?php

if (!class_exists('AI_Image_Admin')) :

class AI_Image_Admin {
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('add_meta_boxes', array($this, 'add_meta_box'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
    }
    
    public function add_admin_menu() {
        add_options_page(
            'AI Content Generator',
            'AI Content',
            'manage_options',
            'ai-content-settings',
            array($this, 'settings_page')
        );
        
        add_submenu_page(
            null,
            'AI Content Logs',
            'AI Logs',
            'manage_options',
            'ai-content-logs',
            array($this, 'logs_page')
        );
    }
    
    public function register_settings() {
        $current_quality = get_option('ai_image_quality', '');
        $quality_map = array(
            'standard' => 'medium',
            'hd' => 'high'
        );

        if (isset($quality_map[$current_quality])) {
            update_option('ai_image_quality', $quality_map[$current_quality]);
        } elseif (!in_array($current_quality, array('auto', 'low', 'medium', 'high', 'xhigh', 'max'), true)) {
            update_option('ai_image_quality', 'medium');
        }

        $current_size = get_option('ai_image_size', '');
        $size_map = array(
            '1792x1024' => '1536x1024',
            '1024x1792' => '1024x1536',
            '800x600' => '1024x1024',
            '512x512' => '1024x1024'
        );

        $allowed_sizes = array(
            'auto', '1024x1024', '1536x1024', '1024x1536',
            '2048x2048', '2048x1152', '3840x2160', '2160x3840'
        );

        if (isset($size_map[$current_size])) {
            update_option('ai_image_size', $size_map[$current_size]);
        } elseif (!in_array($current_size, $allowed_sizes, true)) {
            update_option('ai_image_size', '1536x1024');
        }

        if (!get_option('ai_image_format')) {
            update_option('ai_image_format', 'jpeg');
        }

        $compression = intval(get_option('ai_image_compression', 85));
        update_option('ai_image_compression', max(0, min(100, $compression)));
        register_setting('ai_content_settings', 'ai_image_api_key');
        register_setting('ai_content_settings', 'ai_proxy_settings', array(
            'sanitize_callback' => array('AI_HTTP_Client', 'sanitize_settings')
        ));
        register_setting('ai_content_settings', 'ai_image_model', array('sanitize_callback' => array('AI_Model_Catalog', 'sanitize_image')));
        register_setting('ai_content_settings', 'ai_rewrite_model', array('sanitize_callback' => array('AI_Model_Catalog', 'sanitize_text')));
        register_setting('ai_content_settings', 'ai_image_size');
        register_setting('ai_content_settings', 'ai_image_quality', array('sanitize_callback' => array('AI_Model_Catalog', 'sanitize_quality')));
        register_setting('ai_content_settings', 'ai_image_format');
        register_setting('ai_content_settings', 'ai_image_compression');
        register_setting('ai_content_settings', 'ai_rewrite_prompt');
        register_setting('ai_content_settings', 'ai_schedule_enabled');
        register_setting(
            'ai_content_settings',
            'ai_schedule_interval_hours',
            array('sanitize_callback' => array($this, 'sanitize_schedule_interval_hours'))
        );
        register_setting('ai_content_settings', 'ai_schedule_posts_count');
        register_setting('ai_content_settings', 'ai_schedule_post_status');
        register_setting('ai_content_settings', 'ai_schedule_target_status');
        register_setting('ai_content_settings', 'ai_schedule_action');
        register_setting('ai_content_settings', 'ai_schedule_days');
        register_setting('ai_content_settings', 'ai_date_behavior');
        register_setting('ai_content_settings', 'ai_date_range_days');

        if (
            isset($_POST['option_page']) &&
            'ai_content_settings' === wp_unslash($_POST['option_page'])
        ) {
            add_action('shutdown', array($this, 'reschedule_after_settings_save'));
        }
    }

    public function sanitize_schedule_interval_hours($hours) {
        return max(1, min(720, absint($hours)));
    }

    public function reschedule_after_settings_save() {
        AI_Post_Images_Loader::get_instance()->reschedule_event();
    }
    
    public function settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }
        
        $scheduler = new AI_Scheduler();
        $stats = $scheduler->get_scheduler_stats();
        ?>
        <div class="wrap">
            <h1>AI Content Generator Settings</h1>
            
            <?php if (!get_option('ai_image_api_key')): ?>
                <div class="notice notice-warning">
                    <p><strong>Warning:</strong> API key is not configured. Please add your OpenAI API key below.</p>
                </div>
            <?php endif; ?>
            
            <form method="post" action="options.php">
                <?php settings_fields('ai_content_settings'); ?>
                
                <h2>API Settings</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row">OpenAI API Key</th>
                        <td>
                            <input type="password" name="ai_image_api_key" value="<?php echo esc_attr(get_option('ai_image_api_key')); ?>" class="regular-text" />
                            <p class="description">Get your API key from <a href="https://platform.openai.com/api-keys" target="_blank">platform.openai.com</a></p>
                        </td>
                    </tr>
                </table>
                
                <details class="ai-catalog">
                    <summary>Настройки прокси</summary>
                    <div class="ai-catalog-body">
                        <?php $this->proxy_settings_fields(); ?>
                    </div>
                </details>
                <?php AI_Model_Catalog::render_header(); ?>

                <h2>Image Generation</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row">Model</th>
                        <td>
                            <?php AI_Model_Catalog::render_picker('image'); ?>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Image Size</th>
                        <td>
                            <select name="ai_image_size">
                                <option value="auto" <?php selected(get_option('ai_image_size', '1536x1024'), 'auto'); ?>>Auto</option>
                                <option value="1024x1024" <?php selected(get_option('ai_image_size', '1536x1024'), '1024x1024'); ?>>1024x1024 — square</option>
                                <option value="1536x1024" <?php selected(get_option('ai_image_size', '1536x1024'), '1536x1024'); ?>>1536x1024 — landscape</option>
                                <option value="1024x1536" <?php selected(get_option('ai_image_size', '1536x1024'), '1024x1536'); ?>>1024x1536 — portrait</option>
                                <option value="2048x2048" <?php selected(get_option('ai_image_size', '1536x1024'), '2048x2048'); ?>>2048x2048 — 2K square</option>
                                <option value="2048x1152" <?php selected(get_option('ai_image_size', '1536x1024'), '2048x1152'); ?>>2048x1152 — 2K landscape</option>
                                <option value="3840x2160" <?php selected(get_option('ai_image_size', '1536x1024'), '3840x2160'); ?>>3840x2160 — 4K landscape</option>
                                <option value="2160x3840" <?php selected(get_option('ai_image_size', '1536x1024'), '2160x3840'); ?>>2160x3840 — 4K portrait</option>
                            </select>
                            <p class="description">
                                Для featured image рекомендуется <strong>1536x1024</strong>.
                                Большие 2K/4K изображения требуют больше времени и ресурсов.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Quality</th>
                        <td>
                            <select name="ai_image_quality">
                                <option value="auto" <?php selected(get_option('ai_image_quality', 'medium'), 'auto'); ?>>Auto</option>
                                <option value="low" <?php selected(get_option('ai_image_quality', 'medium'), 'low'); ?>>Low</option>
                                <option value="medium" <?php selected(get_option('ai_image_quality', 'medium'), 'medium'); ?>>Medium</option>
                                <option value="high" <?php selected(get_option('ai_image_quality', 'medium'), 'high'); ?>>High</option>
                                <option value="xhigh" <?php selected(get_option('ai_image_quality', 'medium'), 'xhigh'); ?>>Extra high (GPT Image 2.5/2.6)</option>
                                <option value="max" <?php selected(get_option('ai_image_quality', 'medium'), 'max'); ?>>Max (GPT Image 2.5/2.6)</option>
                            </select>
                            <p class="description">
                                Для обычных обложек статей рекомендуется <strong>Medium</strong>.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Output Format</th>
                        <td>
                            <select name="ai_image_format">
                                <option value="jpeg" <?php selected(get_option('ai_image_format', 'jpeg'), 'jpeg'); ?>>JPEG</option>
                                <option value="webp" <?php selected(get_option('ai_image_format', 'jpeg'), 'webp'); ?>>WebP</option>
                                <option value="png" <?php selected(get_option('ai_image_format', 'jpeg'), 'png'); ?>>PNG</option>
                            </select>
                            <p class="description">
                                JPEG быстрее и хорошо подходит для фотографических обложек.
                                WebP удобен для публикации в WordPress.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">Compression</th>
                        <td>
                            <input
                                type="number"
                                name="ai_image_compression"
                                value="<?php echo esc_attr(get_option('ai_image_compression', 85)); ?>"
                                min="0"
                                max="100"
                                step="1"
                                style="width: 80px;"
                            />
                            %
                            <p class="description">
                                Применяется к JPEG и WebP. Для PNG этот параметр не используется.
                                Рекомендуемое значение: 80–90.
                            </p>
                        </td>
                    </tr>
                </table>

                <h2>Content Rewriting</h2>
                <table class="form-table">
                    <tr><th scope="row">Model</th><td><?php AI_Model_Catalog::render_picker('text'); ?></td></tr>
                    <tr>
                        <th scope="row">Rewrite Prompt</th>
                        <td>
                            <textarea name="ai_rewrite_prompt" class="large-text" rows="4"><?php echo esc_textarea(get_option('ai_rewrite_prompt')); ?></textarea>
                            <p class="description">
                                Your prompt for ChatGPT. Format instructions will be added automatically.
                            </p>
                        </td>
                    </tr>
                </table>
                
                <h2>Scheduler Settings</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row">Enable Scheduler</th>
                        <td>
                            <input type="hidden" name="ai_schedule_enabled" value="0" />
                            <label>
                                <input type="checkbox" name="ai_schedule_enabled" value="1" <?php checked(get_option('ai_schedule_enabled'), 1); ?> />
                                Enable scheduled processing for posts
                            </label>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Run interval</th>
                        <td>
                            <input type="number" name="ai_schedule_interval_hours" value="<?php echo esc_attr(get_option('ai_schedule_interval_hours', 24)); ?>" min="1" max="720" step="1" /> hours
                            <p class="description">The next run starts after this number of hours from saving the settings.</p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Days of Week</th>
                        <td>
                            <?php
                            $days = array(
                                '1' => 'Monday',
                                '2' => 'Tuesday', 
                                '3' => 'Wednesday',
                                '4' => 'Thursday',
                                '5' => 'Friday',
                                '6' => 'Saturday',
                                '0' => 'Sunday'
                            );
                            $selected_days = (array) get_option('ai_schedule_days', array('1', '2', '3', '4', '5', '6', '0'));
                            foreach ($days as $day_num => $day_name): ?>
                                <label style="display: inline-block; width: 120px; margin-bottom: 5px;">
                                    <input type="checkbox" name="ai_schedule_days[]" value="<?php echo $day_num; ?>" 
                                        <?php checked(in_array($day_num, $selected_days)); ?> />
                                    <?php echo $day_name; ?>
                                </label>
                            <?php endforeach; ?>
                            <p class="description">Select days when scheduler should run</p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Posts per Batch</th>
                        <td>
                            <input type="number" name="ai_schedule_posts_count" value="<?php echo esc_attr(get_option('ai_schedule_posts_count', 5)); ?>" min="1" max="20" />
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Source Post Statuses</th>
                        <td>
                            <?php
                            $statuses = get_post_statuses();
                            $selected_statuses = (array) get_option('ai_schedule_post_status', array('draft', 'pending'));
                            foreach ($statuses as $status => $label): ?>
                                <label style="display: block; margin-bottom: 5px;">
                                    <input type="checkbox" name="ai_schedule_post_status[]" value="<?php echo $status; ?>" 
                                        <?php checked(in_array($status, $selected_statuses)); ?> />
                                    <?php echo $label; ?>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Target Post Status</th>
                        <td>
                            <select name="ai_schedule_target_status">
                                <?php foreach (get_post_statuses() as $status => $label): ?>
                                    <option value="<?php echo $status; ?>" 
                                        <?php selected(get_option('ai_schedule_target_status'), $status); ?>>
                                        <?php echo $label; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Post Date Behavior</th>
                        <td>
                            <select name="ai_date_behavior" id="ai_date_behavior">
                                <option value="keep_original" <?php selected(get_option('ai_date_behavior'), 'keep_original'); ?>>Keep original date</option>
                                <option value="current_time" <?php selected(get_option('ai_date_behavior'), 'current_time'); ?>>Set to processing time</option>
                                <option value="random_date" <?php selected(get_option('ai_date_behavior'), 'random_date'); ?>>Set random date</option>
                            </select>
                            <div id="date_range_container" style="margin-top: 5px; <?php echo (get_option('ai_date_behavior') !== 'random_date') ? 'display: none;' : ''; ?>">
                                <input type="number" name="ai_date_range_days" value="<?php echo esc_attr(get_option('ai_date_range_days', 30)); ?>" min="1" max="365" />
                                days ago (max range)
                            </div>
                            <p class="description">How to handle post dates after processing</p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">Action</th>
                        <td>
                            <select name="ai_schedule_action">
                                <option value="generate_image" <?php selected(get_option('ai_schedule_action'), 'generate_image'); ?>>Generate Images Only (1 API call)</option>
                                <option value="rewrite_content" <?php selected(get_option('ai_schedule_action'), 'rewrite_content'); ?>>Rewrite Content Only (1 API call)</option>
                                <option value="both" <?php selected(get_option('ai_schedule_action'), 'both'); ?>>Rewrite Content & Generate Images (2 API calls)</option>
                            </select>
                        </td>
                    </tr>
                </table>
                
                <?php submit_button('Save Settings'); ?>
            </form>
            
            <div style="margin-top: 30px; padding: 20px; background: #f9f9f9; border-radius: 5px;">
                <h3>Scheduler Statistics</h3>
                
                <div style="padding: 15px; background: white; border-radius: 5px; border-left: 4px solid #0073aa; margin-bottom: 20px;">
                    <h4>Posts Processing</h4>
                    <p><strong>Total Posts:</strong> <?php echo $stats['total']; ?></p>
                    <p><strong>Processed:</strong> <?php echo $stats['processed']; ?></p>
                    <p><strong>Pending:</strong> <?php echo $stats['pending']; ?></p>
                </div>
                
                <h3>Quick Actions</h3>
                <div style="display: flex; gap: 10px; margin-bottom: 15px; flex-wrap: wrap;">
                    <button type="button" class="button button-primary" id="run-scheduler-now">
                        Run Scheduler Now
                    </button>
                </div>
                
                <div id="action-result" style="margin-top: 10px;"></div>
                <div id="processed-posts" style="margin-top: 15px;"></div>
                
                <div style="margin-top: 20px; padding-top: 20px; border-top: 1px solid #ddd;">
                    <a href="<?php echo admin_url('options-general.php?page=ai-content-logs'); ?>" class="button button-secondary">
                        View Logs
                    </a>
                </div>
            </div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            // Показ/скрытие диапазона дат
            $('#ai_date_behavior').change(function() {
                if ($(this).val() === 'random_date') {
                    $('#date_range_container').show();
                } else {
                    $('#date_range_container').hide();
                }
            });
            
            var schedulerButton = $('#run-scheduler-now');
            var schedulerTimer;
            var schedulerNonce = '<?php echo wp_create_nonce('ai_image_nonce'); ?>';
            function schedulerMessage(message, error) {
                $('#action-result').empty().append(
                    $('<div>').addClass('notice ' + (error ? 'notice-error' : 'notice-info'))
                        .append($('<p>').text(message))
                );
            }
            function showSchedulerJob(job) {
                if (!job) {
                    schedulerButton.text('Run Scheduler Now').prop('disabled', false);
                    return;
                }
                var active = job.state === 'queued' || job.state === 'running';
                schedulerButton.text(active ? 'Processing...' : 'Run Scheduler Now').prop('disabled', active);
                schedulerMessage(job.message + ' (' + job.processed + '/' + job.total + ')', job.state === 'failed');
                var list = $('<ul>');
                (job.posts || []).forEach(function(post) {
                    list.append($('<li>').append($('<a>').attr({
                        href: '<?php echo esc_url(admin_url('post.php')); ?>?post=' + Number(post.id) + '&action=edit',
                        target: '_blank', rel: 'noopener'
                    }).text(post.title)).append(document.createTextNode(' (' + post.action + ')')));
                });
                $('#processed-posts').empty().append(list);
                if (active) schedulerTimer = setTimeout(pollScheduler, 4000);
            }
            function schedulerRequest(action) {
                return $.ajax({url: ajaxurl, method: 'POST', dataType: 'json', timeout: 20000,
                    data: {action: action, nonce: schedulerNonce}});
            }
            function schedulerFailure(xhr) {
                var message = xhr.responseJSON && xhr.responseJSON.data;
                schedulerMessage(typeof message === 'string' ? message :
                    'Не удалось получить ответ сервера (HTTP ' + xhr.status + '). Задача могла продолжить работу; проверяем её состояние без повторного запуска.', true);
                if (xhr.status === 401 || xhr.status === 403) {
                    schedulerButton.text('Обновите страницу').prop('disabled', true);
                } else {
                    schedulerButton.text('Проверяем состояние...').prop('disabled', true);
                    schedulerTimer = setTimeout(pollScheduler, 5000);
                }
            }
            function pollScheduler() {
                clearTimeout(schedulerTimer);
                schedulerRequest('ai_scheduler_status').done(function(response) {
                    if (response.success) showSchedulerJob(response.data);
                    else schedulerMessage(response.data, true);
                }).fail(schedulerFailure);
            }
            schedulerButton.click(function() {
                clearTimeout(schedulerTimer);
                schedulerButton.text('Запуск...').prop('disabled', true);
                schedulerRequest('run_ai_scheduler').done(function(response) {
                    if (response.success) showSchedulerJob(response.data);
                    else {
                        schedulerMessage(response.data, true);
                        schedulerButton.text('Run Scheduler Now').prop('disabled', false);
                    }
                }).fail(schedulerFailure);
            });
            pollScheduler();
        });
        </script>
        
        <style>
        #date_range_container input {
            width: 80px;
            display: inline-block;
        }
        </style>
        <?php
    }
    
    private function proxy_settings_fields() {
        $proxy = AI_HTTP_Client::settings();
        ?>
        <p>Применяется к рерайту и генерации изображений, вручную и по расписанию. Требуется PHP cURL.</p>
        <table class="form-table">
            <tr>
                <th scope="row">Использовать прокси</th>
                <td>
                    <input type="hidden" name="ai_proxy_settings[enabled]" value="0" />
                    <label><input type="checkbox" name="ai_proxy_settings[enabled]" value="1" <?php checked($proxy['enabled'], '1'); ?> /> Включить</label>
                    <p class="description">Если прокси недоступен, запрос завершится ошибкой. Прямое соединение автоматически не используется.</p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="ai-proxy-type">Тип прокси</label></th>
                <td><select id="ai-proxy-type" name="ai_proxy_settings[type]">
                    <?php foreach (array('http' => 'HTTP', 'https' => 'HTTPS', 'socks5' => 'SOCKS5 (DNS через прокси)') as $type => $label): ?>
                        <option value="<?php echo esc_attr($type); ?>" <?php selected($proxy['type'], $type); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai-proxy-host">Адрес</label></th>
                <td><input id="ai-proxy-host" type="text" name="ai_proxy_settings[host]" value="<?php echo esc_attr($proxy['host']); ?>" class="regular-text" placeholder="proxy.example.com" />
                    <p class="description">Имя хоста или IP без http://, порта и пути.</p></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai-proxy-port">Порт</label></th>
                <td><input id="ai-proxy-port" type="number" name="ai_proxy_settings[port]" value="<?php echo esc_attr($proxy['port']); ?>" min="1" max="65535" step="1" /></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai-proxy-user">Логин</label></th>
                <td><input id="ai-proxy-user" type="text" name="ai_proxy_settings[username]" value="<?php echo esc_attr($proxy['username']); ?>" class="regular-text" autocomplete="off" />
                    <p class="description">Оставьте пустым, если авторизация не нужна.</p></td>
            </tr>
            <tr>
                <th scope="row"><label for="ai-proxy-password">Пароль</label></th>
                <td><input id="ai-proxy-password" type="password" name="ai_proxy_settings[password]" value="" class="regular-text" autocomplete="new-password" />
                    <p class="description"><?php echo $proxy['password'] !== '' ? 'Пароль сохранён. Пустое поле оставляет его без изменений.' : 'Пароль не задан.'; ?></p>
                    <label><input type="checkbox" name="ai_proxy_settings[clear_password]" value="1" /> Удалить сохранённый пароль</label>
                </td>
            </tr>
        </table>
        <?php
    }

    public function logs_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }
        
        $logger = AI_Logger::get_instance();
        $logs = $logger->get_logs(200);
        $file_size = $logger->get_log_file_size();
        
        if (isset($_POST['clear_logs']) && check_admin_referer('ai_clear_logs')) {
            $logger->clear_logs();
            echo '<div class="notice notice-success"><p>Logs cleared successfully</p></div>';
            $logs = array();
        }
        
        if (isset($_POST['download_logs']) && check_admin_referer('ai_download_logs')) {
            $this->download_logs();
        }
        ?>
        <div class="wrap">
            <h1>AI Content Generator Logs</h1>
            
            <div style="margin: 20px 0;">
                <p><strong>Log file size:</strong> <?php echo size_format($file_size, 2); ?></p>
                
                <form method="post" style="display: inline-block; margin-right: 10px;">
                    <?php wp_nonce_field('ai_clear_logs'); ?>
                    <button type="submit" name="clear_logs" class="button button-secondary" 
                            onclick="return confirm('Are you sure you want to clear all logs?')">
                        Clear Logs
                    </button>
                </form>
                
                <form method="post" style="display: inline-block;">
                    <?php wp_nonce_field('ai_download_logs'); ?>
                    <button type="submit" name="download_logs" class="button button-secondary">
                        Download Logs
                    </button>
                </form>
                
                <a href="<?php echo admin_url('options-general.php?page=ai-content-settings'); ?>" 
                   class="button button-primary" style="margin-left: 10px;">
                    Back to Settings
                </a>
            </div>
            
            <div style="background: #f6f7f7; border: 1px solid #ccd0d4; padding: 20px; max-height: 600px; overflow-y: auto;">
                <?php if (empty($logs)): ?>
                    <p>No logs found.</p>
                <?php else: ?>
                    <pre style="font-family: 'Courier New', monospace; font-size: 12px; line-height: 1.4;"><?php
                    foreach ($logs as $log) {
                        echo htmlspecialchars($log) . "\n";
                    }
                    ?></pre>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
    
    private function download_logs() {
        $logger = AI_Logger::get_instance();
        $logs = $logger->get_logs(1000);
        
        header('Content-Type: text/plain');
        header('Content-Disposition: attachment; filename="ai-content-logs-' . date('Y-m-d') . '.txt"');
        
        foreach ($logs as $log) {
            echo $log . "\n";
        }
        exit;
    }
    
    public function add_meta_box() {
        add_meta_box(
            'ai_content_generator',
            'AI Content Generator',
            array($this, 'meta_box_content'),
            array('post', 'page'),
            'side',
            'default'
        );
    }
    
    public function meta_box_content($post) {
        if (empty(get_option('ai_image_api_key'))) {
            echo '<p>Please configure API key in settings.</p>';
            return;
        }
        
        wp_nonce_field('ai_image_nonce', 'ai_image_nonce');
        ?>
        <div style="display: flex; flex-direction: column; gap: 5px;">
            <button type="button" class="button" onclick="handleAIAction('generate_ai_image')">
                Generate Featured Image
            </button>
            <button type="button" class="button" onclick="handleAIAction('rewrite_ai_content')">
                Rewrite Content & Create Excerpt
            </button>
            
            <p style="font-size: 12px; color: #666; margin: 5px 0 0 0;">
                Post type: <?php echo $post->post_type; ?><br>
                <?php if ($post->post_type === 'post'): ?>
                    <em>Available for batch processing in scheduler</em>
                <?php else: ?>
                    <em>Manual processing only</em>
                <?php endif; ?>
            </p>
            
            <div id="ai-result" style="margin-top: 10px;"></div>
        </div>
        
        <script>
        function handleAIAction(action) {
            var button = event.target;
            var originalText = button.textContent;
            button.textContent = 'Processing...';
            button.disabled = true;
            
            jQuery.post(ajaxurl, {
                action: action,
                post_id: <?php echo $post->ID; ?>,
                nonce: '<?php echo wp_create_nonce('ai_image_nonce'); ?>'
            }, function(response) {
                if (response.success) {
                    jQuery('#ai-result').html('<div class="notice notice-success"><p>' + response.data + '</p></div>');
                    setTimeout(function() { location.reload(); }, 1000);
                } else {
                    jQuery('#ai-result').html('<div class="notice notice-error"><p>Error: ' + response.data + '</p></div>');
                }
                button.textContent = originalText;
                button.disabled = false;
            });
        }
        </script>
        <?php
    }
    
    public function enqueue_admin_scripts($hook) {
        if ($hook === 'settings_page_ai-content-settings') {
            wp_enqueue_style('ai-model-catalog', AI_POST_IMAGES_URL . 'assets/model-catalog.css', array(), '5.9');
            wp_enqueue_script('ai-model-catalog', AI_POST_IMAGES_URL . 'assets/model-catalog.js', array(), '5.9', true);
            wp_localize_script('ai-model-catalog', 'AIModelCatalog', array(
                'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ai_model_catalog'),
                'catalog' => AI_Model_Catalog::payload()
            ));
        }
        if ('settings_page_ai-content-settings' === $hook || 'post.php' === $hook || 'post-new.php' === $hook) {
            wp_enqueue_script('jquery');
        }
    }
}

endif;
