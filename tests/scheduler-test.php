<?php
// No WordPress installation, network requests or real posts are used.
$options = array();
$events = array();
$posts = array();
$rewrite_ok = true;
$image_ok = true;
$calls = 0;
$trash = 0;
$schedule_ok = true;
$reentry = null;
$wpdb = new class {
    public $options = 'wp_options';
    public $busy = false;
    public function prepare($sql, $name) { return $sql; }
    public function get_var($sql) {
        if (strpos($sql, 'RELEASE_LOCK') !== false) { $this->busy = false; return 1; }
        if ($this->busy) return 0;
        $this->busy = true;
        return 1;
    }
};
function wp_cache_delete($key, $group) {}
function wp_next_scheduled($hook, $args) { return in_array($args, $GLOBALS['events'], true); }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$id][$key]); }
class WP_Error {
    private $message;
    public function __construct($code, $message) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
function add_action(...$args) {}
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_option($key, $value, ...$args) {
    if (isset($GLOBALS['options'][$key])) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function update_option($key, $value, ...$args) { $GLOBALS['options'][$key] = $value; }
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function wp_generate_uuid4() { static $n = 0; return 'job-' . ++$n; }
function wp_schedule_single_event($time, $hook, $args, $error) {
    if (!$GLOBALS['schedule_ok']) return new WP_Error('fail', 'schedule failed');
    $GLOBALS['events'][] = $args;
    return true;
}
function get_posts($args) {
    return array_slice(array_keys(array_filter($GLOBALS['posts'], function ($p) use ($args) {
        return in_array($p->post_status, $args['post_status'], true)
            && (empty($args['meta_query']) || !isset($GLOBALS['meta'][$p->ID][$args['meta_query'][0]['key']]));
    })), 0, $args['numberposts']);
}
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_the_title($id) { return $GLOBALS['posts'][$id]->post_title; }
function wp_update_post($data) { $GLOBALS['posts'][$data['ID']]->post_status = $data['post_status']; }
function wp_trash_post($id) { $GLOBALS['trash']++; }
function ai_log_info(...$args) {}
function ai_log_warning(...$args) {}
function ai_log_error(...$args) {}
class AI_Content_Rewriter {
    public function rewrite_post($id, $post) {
        $GLOBALS['calls']++;
        if ($GLOBALS['reentry']) {
            $callback = $GLOBALS['reentry'];
            $GLOBALS['reentry'] = null;
            $callback();
        }
        return $GLOBALS['rewrite_ok'];
    }
}
class AI_Image_Generator {
    public function generate_image_for_post($id, $post) {
        $GLOBALS['calls']++;
        return $GLOBALS['image_ok'];
    }
}
require dirname(__DIR__) . '/includes/class-ai-scheduler.php';
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function reset_fixture() {
    $GLOBALS['options'] = array('ai_schedule_post_status' => array('pending'),
        'ai_schedule_posts_count' => 2, 'ai_schedule_action' => 'both');
    $GLOBALS['events'] = array();
    $GLOBALS['meta'] = array();
    $GLOBALS['posts'] = array();
    foreach (array(10, 20, 30) as $id) {
        $GLOBALS['posts'][$id] = (object) array('ID' => $id, 'post_type' => 'post',
            'post_status' => 'pending', 'post_title' => 'Post ' . $id);
    }
    $GLOBALS['calls'] = 0;
    $GLOBALS['rewrite_ok'] = $GLOBALS['image_ok'] = $GLOBALS['schedule_ok'] = true;
}
reset_fixture();
$scheduler = new AI_Scheduler();
$options['ai_schedule_post_status'] = array();
check(is_wp_error($scheduler->start_queue()) && !$events && !$calls, 'Empty statuses cannot start or spend API credits');
$options['ai_schedule_post_status'] = array('pending');
$job = $scheduler->start_queue();
check($job['ids'] === array(10, 20) && !$calls, 'Start returns a fixed queued batch without processing');
check($scheduler->start_queue()['id'] === $job['id'] && count($events) === 1, 'Double click reuses active job');
$reentry = function () use ($scheduler, $job) { $scheduler->process_queue_step($job['id'], 0); };
$scheduler->process_queue_step($job['id'], 0);
check($calls === 2 && $options['ai_scheduler_queue']['cursor'] === 1, 'Concurrent worker cannot process the same step twice');
$scheduler->process_queue_step($job['id'], 0);
check($calls === 2, 'Delayed duplicate event is ignored');
$scheduler->process_queue_step($job['id'], 1);
check($calls === 4 && !isset($options['ai_scheduler_queue']) && $options['ai_scheduler_last_job']['state'] === 'complete', 'Batch finishes and releases reservation');
check($posts[10]->post_status === 'publish' && $posts[20]->post_status === 'publish' && $posts[30]->post_status === 'pending', 'Only selected posts finalized');
reset_fixture();
$rewrite_ok = false;
$job = $scheduler->start_queue();
$scheduler->process_queue_step($job['id'], 0);
check($calls === 1 && !$trash && $posts[10]->post_status === 'pending', 'API rewrite failure keeps article and skips image');
check($options['ai_scheduler_last_job']['state'] === 'failed' && count($events) === 1, 'API failure stops batch without automatic retry');
reset_fixture();
$image_ok = false;
$job = $scheduler->start_queue();
$scheduler->process_queue_step($job['id'], 0);
check($posts[10]->post_status === 'pending' && $options['ai_scheduler_last_job']['state'] === 'failed', 'Image failure does not publish partially processed article');
reset_fixture();
$schedule_ok = false;
check(is_wp_error($scheduler->start_queue()) && !isset($options['ai_scheduler_queue']), 'Scheduling failure releases reservation');
reset_fixture();
$job = $scheduler->start_queue();
$posts[10]->post_status = 'trash';
$scheduler->process_queue_step($job['id'], 0);
check(!$calls && $posts[10]->post_status === 'trash', 'A post removed from source statuses is not processed');
reset_fixture();
$job = $scheduler->start_queue();
$options['ai_scheduler_queue']['updated'] -= 11;
$events = array();
$scheduler->start_queue();
check($events === array(array($job['id'], 0)) && !$calls, 'Lost dispatch restored without skipping unstarted post');
$options['ai_scheduler_queue']['state'] = 'running';
$options['ai_scheduler_queue']['updated'] -= 901;
$legacy_lock = 'ai_queue_step_' . $job['id'] . '_0';
$options[$legacy_lock] = time() - 901;
$wpdb->busy = true;
check($scheduler->start_queue()['cursor'] === 0 && !$meta, 'A slow live worker keeps ownership');
$wpdb->busy = false;
$resumed = $scheduler->start_queue();
check($resumed['cursor'] === 1 && !isset($options[$legacy_lock]) && isset($meta[10]), 'Abandoned legacy step is isolated and remaining batch resumes');
$scheduler->process_queue_step($job['id'], 0);
$scheduler->process_queue_step($job['id'], 1);
check($calls === 2 && $posts[10]->post_status === 'pending', 'Only the unstarted article is processed');
check($scheduler->start_queue()['ids'] === array(30), 'Automatic batches exclude interrupted articles');
$scheduler->process_queue_step($options['ai_scheduler_queue']['id'], 0);
check($scheduler->start_queue(true)['ids'] === array(10), 'Manual run can retry the interrupted article');
$scheduler->process_queue_step($options['ai_scheduler_queue']['id'], 0);
check(empty($meta[10]), 'Successful retry clears the interruption marker');
reset_fixture();
$options['ai_schedule_posts_count'] = 1;
$job = $scheduler->start_queue();
$options['ai_scheduler_queue']['state'] = 'running';
$options['ai_scheduler_queue']['updated'] -= 901;
$next = $scheduler->start_queue();
check($next['ids'] === array(20) && $options['ai_scheduler_last_job']['state'] === 'failed',
    'An interrupted single-post batch releases the scheduler for the next eligible article');
echo "All scheduler tests passed.\n";
