<?php
/**
 * Plugin Name: AI Post Images
 * Description: Генерация изображений и реврайт контента через ChatGPT API
 * Version: 5.9
 * Author: Your Name
 */

// Безопасность
if (!defined('ABSPATH')) {
    exit;
}

// Определяем константы
define('AI_POST_IMAGES_URL', plugin_dir_url(__FILE__));
define('AI_POST_IMAGES_PATH', plugin_dir_path(__FILE__));

// Класс-загрузчик для безопасной инициализации
class AI_Post_Images_Loader {
    
    private static $instance = null;
    private $components = array();
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Регистрируем активацию/деактивацию
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
        
        add_filter('cron_schedules', array($this, 'add_cron_schedule'));
        add_action('plugins_loaded', array($this, 'load_components'));
    }
    
    public function activate() {
        // Добавляем опции по умолчанию
        $default_options = array(
            'ai_image_api_key' => '',
            'ai_rewrite_model' => 'gpt-6-luna',
            'ai_image_model' => 'gpt-image-2.6-flare',
            'ai_image_size' => '1024x1024',
            'ai_image_quality' => 'medium',
            'ai_rewrite_prompt' => 'Улучши этот текст, сделай его более интересным и SEO-оптимизированным:',
            'ai_schedule_enabled' => '0',
            'ai_schedule_interval_hours' => '24',
            'ai_schedule_posts_count' => '5',
            'ai_schedule_post_status' => array('draft', 'pending'),
            'ai_schedule_target_status' => 'publish',
            'ai_schedule_action' => 'generate_image',
            'ai_schedule_days' => array('1', '2', '3', '4', '5', '6', '0'),
            'ai_date_behavior' => 'keep_original',
            'ai_date_range_days' => '30'
        );
        
        foreach ($default_options as $key =>$value) {
            if (get_option($key) === false) {
                add_option($key,$value);
            }
        }
        
        // Создаем директорию для логов
        $this->setup_logging();
        
        // Назначаем крон-задачи
        $this->reschedule_event();
    }
    
    public function deactivate() {
        // Очищаем крон-задачи
        wp_clear_scheduled_hook('ai_scheduled_processing');
        wp_clear_scheduled_hook('ai_refresh_model_catalog');
        wp_unschedule_hook('ai_refresh_model_price');
    }

    /**
     * Register the configurable recurrence used by the scheduler.
     */
    public function add_cron_schedule($schedules) {
        $schedules['ai_custom_interval'] = array(
            'interval' => $this->get_schedule_interval_seconds(),
            'display'  => 'AI Content Scheduler Interval'
        );

        return $schedules;
    }

    /**
     * Recreate the event so its next run is relative to the time of saving.
     */
    public function reschedule_event() {
        wp_clear_scheduled_hook('ai_scheduled_processing');

        if (get_option('ai_schedule_enabled') !== '1') {
            return;
        }

        wp_schedule_event(
            time() + $this->get_schedule_interval_seconds(),
            'ai_custom_interval',
            'ai_scheduled_processing'
        );
    }

    public function get_schedule_interval_seconds() {
        $hours = absint(get_option('ai_schedule_interval_hours', 24));
        $hours = max(1, min(720, $hours));

        return $hours * HOUR_IN_SECONDS;
    }
    
    private function setup_logging() {
        $upload_dir = wp_upload_dir();
        $log_dir =$upload_dir['basedir'] . '/ai-content-logs';
        
        if (!file_exists($log_dir)) {
            wp_mkdir_p($log_dir);
        }
        
        // Защищаем директорию
        $htaccess_file =$log_dir . '/.htaccess';
        if (!file_exists($htaccess_file)) {
            file_put_contents($htaccess_file, "Deny from all\n");
        }
        
        define('AI_LOG_PATH', $log_dir . '/ai-content-generator.log');
    }
    
    public function load_components() {
        // Проверяем зависимости
        if (!function_exists('wp_remote_post')) {
            add_action('admin_notices', array($this, 'show_missing_dependencies_notice'));
            return;
        }
        
        // Подключаем файлы
        $files = array(
            'includes/class-ai-http-client.php',
            'includes/class-ai-model-catalog.php',
            'includes/class-ai-model-prices.php',
            'includes/class-ai-model-discovery.php',
            'includes/class-ai-logger.php',
            'includes/class-ai-image-generator.php',
            'includes/class-ai-content-rewriter.php', 
            'includes/class-ai-scheduler.php',
            'includes/class-ai-image-admin.php'
        );
        
        foreach ($files as$file) {
            $file_path = AI_POST_IMAGES_PATH .$file;
            if (file_exists($file_path)) {
                require_once $file_path;
            } else {
                error_log("AI Post Images: Missing file - " . $file_path);
            }
        }
        
        // Инициализируем компоненты
        $this->components['logger'] = AI_Logger::get_instance();
        $this->components['catalog'] = new AI_Model_Catalog();
        $this->components['admin'] = new AI_Image_Admin();$this->components['generator'] = new AI_Image_Generator();
        $this->components['rewriter'] = new AI_Content_Rewriter();$this->components['scheduler'] = new AI_Scheduler();
    }
    
    public function show_missing_dependencies_notice() {
        ?>
        <div class="notice notice-error">
            <p>AI Post Images требует функции WordPress, которые недоступны. Плагин не может работать на этой конфигурации.</p>
        </div>
        <?php
    }
}

// Инициализируем плагин
AI_Post_Images_Loader::get_instance();
