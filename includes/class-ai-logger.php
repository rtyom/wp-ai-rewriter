<?php

if (!class_exists('AI_Logger')) :

class AI_Logger {
    
    private static $instance = null;
    private $log_file;
    private $max_file_size = 5242880; // 5MB
    private $max_files = 5;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $upload_dir = wp_upload_dir();
        $log_dir = $upload_dir['basedir'] . '/ai-content-logs';
        
        if (!file_exists($log_dir)) {
            wp_mkdir_p($log_dir);
        }
        
        $this->log_file = $log_dir . '/ai-content-generator.log';
        $this->rotate_log_if_needed();
    }
    
    public function log($message, $type = 'INFO', $post_id = null) {
        $timestamp = current_time('mysql');
        $ip = $this->get_client_ip();
        $user_id = get_current_user_id();
        
        $log_entry = sprintf(
            "[%s] %s %s IP: %s User: %d",
            $timestamp,
            str_pad($type, 7),
            $message,
            $ip,
            $user_id
        );
        
        if ($post_id) {
            $log_entry .= " Post: {$post_id}";
        }
        
        $log_entry .= "\n";
        
        file_put_contents($this->log_file, $log_entry, FILE_APPEND | LOCK_EX);
        
        // Также пишем в системный лог для важных ошибок
        if ($type === 'ERROR') {
            error_log("AI Content Generator ERROR: " . $message);
        }
    }
    
    public function get_logs($lines = 100) {
        if (!file_exists($this->log_file)) {
            return array();
        }
        
        $content = file_get_contents($this->log_file);
        $log_entries = explode("\n", $content);
        $log_entries = array_filter($log_entries);
        
        return array_slice(array_reverse($log_entries), 0, $lines);
    }
    
    public function clear_logs() {
        if (file_exists($this->log_file)) {
            file_put_contents($this->log_file, '');
        }
    }
    
    public function get_log_file_size() {
        return file_exists($this->log_file) ? filesize($this->log_file) : 0;
    }
    
    private function rotate_log_if_needed() {
        if (!file_exists($this->log_file)) {
            return;
        }
        
        if (filesize($this->log_file) >= $this->max_file_size) {
            for ($i = $this->max_files - 1; $i >= 1; $i--) {
                $old_file = $this->log_file . '.' . $i;
                $new_file = $this->log_file . '.' . ($i + 1);
                
                if (file_exists($old_file)) {
                    if ($i == $this->max_files) {
                        unlink($old_file);
                    } else {
                        rename($old_file, $new_file);
                    }
                }
            }
            
            rename($this->log_file, $this->log_file . '.1');
        }
    }
    
    private function get_client_ip() {
        $ip_keys = array('HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'REMOTE_ADDR');
        
        foreach ($ip_keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ip = $_SERVER[$key];
                if (strpos($ip, ',') !== false) {
                    $ips = explode(',', $ip);
                    $ip = trim($ips[0]);
                }
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        
        return 'unknown';
    }
}

// Функции-помощники для удобного использования
function ai_log_info($message, $post_id = null) {
    AI_Logger::get_instance()->log($message, 'INFO', $post_id);
}

function ai_log_error($message, $post_id = null) {
    AI_Logger::get_instance()->log($message, 'ERROR', $post_id);
}

function ai_log_warning($message, $post_id = null) {
    AI_Logger::get_instance()->log($message, 'WARNING', $post_id);
}

function ai_log_debug($message, $post_id = null) {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        AI_Logger::get_instance()->log($message, 'DEBUG', $post_id);
    }
}

endif;
