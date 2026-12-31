<?php
// тут просто константы, которые должны быть в wp-config.php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

// Инициализация sodium
if (!extension_loaded('sodium')) {
	throw new Exception('sodium extension required');
}
sodium_crypto_box_seed_keypair(str_repeat("\x00", SODIUM_CRYPTO_BOX_SEEDBYTES));

// Тестовый ключ шифрования: 32 валидных байта в base64
define('FS_LMS_ENC_KEY', base64_encode(str_repeat("\x01", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
define('FS_LMS_HASH_SALT', 'test-hash-salt-for-unit-tests');
define('FS_LMS_OTP_BYPASS_CODE', 'TEST_BYPASS_000');

// WP constants
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
if (!defined('OBJECT'))  { define('OBJECT',  'OBJECT'); }
if (!defined('WP_DEBUG')) { define('WP_DEBUG', false); }
if (!defined('MINUTE_IN_SECONDS')) { define('MINUTE_IN_SECONDS', 60); }
if (!defined('HOUR_IN_SECONDS'))   { define('HOUR_IN_SECONDS', 3600); }
if (!defined('DAY_IN_SECONDS'))    { define('DAY_IN_SECONDS', 86400); }
if (!defined('WEEK_IN_SECONDS'))   { define('WEEK_IN_SECONDS', 604800); }
if (!defined('YEAR_IN_SECONDS'))   { define('YEAR_IN_SECONDS', 31536000); }

// WP class stubs
if (!class_exists('wpdb')) {
    class wpdb {
        public int $insert_id = 1;
        public string $last_error = '';
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $usermeta = 'wp_usermeta';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $options = 'wp_options';
        public function query(string $sql): bool|int { return 1; }
        public function prepare(string $sql, ...$args): string { return $sql; }
        public function insert(string $table, array $data, ?array $format = null): int|false { return 1; }
        public function update(string $table, array $data, array $where, $format = null, $where_format = null): int|false { return 1; }
        public function delete(string $table, array $where, $where_format = null): int|false { return 1; }
        public function get_var(string $query, int $x = 0, int $y = 0): mixed {
            if (str_contains($query, 'SELECT DATABASE()')) { return 'test'; }
            if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) { return '1'; }
            return null;
        }
        public function get_row(string $query, string $output = 'OBJECT', int $y = 0): mixed { return null; }
        public function get_results(string $query, string $output = 'OBJECT'): array { return []; }
        public function get_col(string $query, int $x = 0): array { return []; }
        public function esc_like(string $str): string { return $str; }
        public function get_charset_collate(): string { return ''; }
    }
}

if (!class_exists('WP_User')) {
    class WP_User {
        public int $ID = 0;
        public string $user_login = '';
        public string $user_email = '';
        public string $display_name = '';
        /** @var string[] */
        public array $roles = [];
    }
}

// WP function stubs
if (!function_exists('wp_basename')) {
    function wp_basename(string $path, string $suffix = ''): string { return basename($path, $suffix); }
}
if (!function_exists('get_current_user_id')) {
    // Управляется $GLOBALS['_fs_test_user_id'] (сбрасывается в fs_test_reset_ajax).
    function get_current_user_id(): int { return $GLOBALS['_fs_test_user_id'] ?? 0; }
}
if (!function_exists('is_user_logged_in')) {
    function is_user_logged_in(): bool { return $GLOBALS['_test_logged_in'] ?? true; }
}
if (!function_exists('wp_get_current_user')) {
    // Управляется $GLOBALS['_fs_test_user_roles'] (список слагов ролей текущего пользователя).
    function wp_get_current_user(): object {
        return (object) [ 'roles' => $GLOBALS['_fs_test_user_roles'] ?? [] ];
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $flags = 0, int $depth = 512): string|false {
        return json_encode($data, $flags, $depth);
    }
}
if (!function_exists('wp_raise_memory_limit')) {
    function wp_raise_memory_limit(string $context = 'admin'): string|false {
        return false;
    }
}
if (!function_exists('home_url')) {
    function home_url(string $path = '', string $scheme = 'http'): string {
        // Тесты подменяют адрес сайта, чтобы проверить http→https нормализацию.
        return ($GLOBALS['_fs_test_home_url'] ?? 'http://example.com') . $path;
    }
}
if (!function_exists('site_url')) {
    function site_url(string $path = '', ?string $scheme = null): string {
        return ($GLOBALS['_fs_test_site_url'] ?? 'http://example.com/') . ltrim($path, '/');
    }
}
if (!function_exists('set_url_scheme')) {
    // Упрощённая версия ядра: схему берём из home_url(), как это делает WordPress
    // для внутренних ссылок (тестам хватает http/https).
    function set_url_scheme(string $url, ?string $scheme = null): string {
        $scheme = $scheme ?? (str_starts_with(home_url(), 'https://') ? 'https' : 'http');
        return preg_replace('#^\w+://#', $scheme . '://', $url) ?? $url;
    }
}
if (!function_exists('wp_create_nonce')) {
    // Витрины кабинета собирают нонсы прямо в конфиге — тестам достаточно детерминированной заглушки.
    function wp_create_nonce(string $action = '-1'): string {
        return 'nonce_' . $action;
    }
}

if (!function_exists('admin_url')) {
    function admin_url(string $path = ''): string {
        return 'http://example.com/wp-admin/' . $path;
    }
}
if (!function_exists('set_transient')) {
    function set_transient(string $transient, mixed $value, int $expiration = 0): bool {
        $GLOBALS['_test_transients'][$transient] = $value;
        $GLOBALS['_test_transient_ttls'][$transient] = $expiration;
        return true;
    }
}
if (!function_exists('get_transient')) {
    function get_transient(string $transient): mixed {
        return $GLOBALS['_test_transients'][$transient] ?? false;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient(string $transient): bool {
        unset($GLOBALS['_test_transients'][$transient]);
        return true;
    }
}
if (!function_exists('wp_count_terms')) {
    function wp_count_terms(array $args = []): int {
        return $GLOBALS['_test_wp_count_terms'] ?? 0;
    }
}
// Термы таксономии {key}_task_number для EgeCompletenessChecker.
// Хранилище: $GLOBALS['_fs_test_terms'][taxonomy] = [ ['slug'=>.., 'name'=>..], ... ]
//            $GLOBALS['_fs_test_post_terms'][postId][taxonomy] = ['slug', ...]
if (!function_exists('get_terms')) {
    function get_terms(array $args = []): array {
        $taxonomy = is_array($args['taxonomy'] ?? null) ? ($args['taxonomy'][0] ?? '') : ($args['taxonomy'] ?? '');
        $rows     = $GLOBALS['_fs_test_terms'][$taxonomy] ?? [];
        return array_map(static function (array $r) {
            $o = new stdClass();
            $o->slug = (string) $r['slug'];
            $o->name = (string) ($r['name'] ?? $r['slug']);
            return $o;
        }, $rows);
    }
}
if (!function_exists('wp_get_post_terms')) {
    function wp_get_post_terms(int $postId, string $taxonomy = '', array $args = []): array {
        return $GLOBALS['_fs_test_post_terms'][$postId][$taxonomy] ?? [];
    }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text): string { return trim(strip_tags($text)); }
}
if (!function_exists('wp_trim_words')) {
    function wp_trim_words(string $text, int $num_words = 55, ?string $more = null): string {
        $words = preg_split('/\s+/u', trim(strip_tags($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= $num_words) { return implode(' ', $words); }
        return implode(' ', array_slice($words, 0, $num_words)) . ($more ?? '&hellip;');
    }
}
if (!function_exists('remove_meta_box')) {
    function remove_meta_box(string $id, string|array $screen, string $context): void {}
}
if (!function_exists('apply_filters')) {
    // Passthrough по умолчанию; тест может подменить результат конкретного хука
    // через $GLOBALS['_fs_test_filter_returns'][$hook] — нужно там, где код
    // спрашивает разрешение фильтром (напр. байпас гарда удаления термов).
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        return array_key_exists($hook, $GLOBALS['_fs_test_filter_returns'] ?? [])
            ? $GLOBALS['_fs_test_filter_returns'][$hook]
            : $value;
    }
}
if (!function_exists('do_action')) {
    // Колбэки не вызываются (как и в apply_filters выше), но факт вызова записывается —
    // тесты могут проверить, что сервис дёрнул generic-шов (например, fs_lms_video_registered).
    function do_action(string $hook, mixed ...$args): void {
        $GLOBALS['_fs_test_actions'][] = ['hook' => $hook, 'args' => $args];
    }
}
if (!function_exists('add_filter')) {
    // apply_filters() выше — заглушка-passthrough, зарегистрированные колбэки
    // никогда не вызываются, поэтому add_filter() здесь тоже no-op.
    function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool {
        return true;
    }
}
if (!function_exists('in_the_loop')) {
    function in_the_loop(): bool { return (bool) ($GLOBALS['_fs_test_in_loop'] ?? false); }
}
if (!function_exists('is_main_query')) {
    function is_main_query(): bool { return (bool) ($GLOBALS['_fs_test_main_query'] ?? false); }
}
if (!function_exists('is_page')) {
    function is_page(string|int|array $page = ''): bool {
        return in_array($GLOBALS['_fs_test_page_slug'] ?? null, (array) $page, true);
    }
}
if (!function_exists('add_action')) {
    // Как add_filter() выше — do_action() не хранит подписчиков, поэтому это тоже no-op;
    // достаточно, чтобы register()-методы контроллеров/подписчиков не падали в тестах.
    function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool {
        if (isset($GLOBALS['_fs_test_action_collector'])) {
            ($GLOBALS['_fs_test_action_collector'])($hook, $callback, $priority);
        }
        return true;
    }
}
if (!function_exists('wp_next_scheduled')) {
    // WP-cron: расписание запоминается в $GLOBALS['_fs_test_scheduled'][хук] — тест проверяет интервал.
    function wp_next_scheduled(string $hook): int|false {
        return $GLOBALS['_fs_test_scheduled'][$hook]['ts'] ?? false;
    }
}
if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = []): bool {
        $GLOBALS['_fs_test_scheduled'][$hook] = ['ts' => $timestamp, 'recurrence' => $recurrence];
        return true;
    }
}
if (!function_exists('has_filter')) {
    // add_filter() выше не запоминает регистрации — по умолчанию считаем «не подписан»
    // (модуль выключен/не настроен); тест может переопределить через $GLOBALS.
    function has_filter(string $hook, callable|bool $callback = false): int|bool {
        return $GLOBALS['_fs_test_has_filter'][$hook] ?? false;
    }
}
if (!function_exists('current_time')) {
    function current_time(string $type, bool $gmt = false): int|string {
        return match ($type) {
            'U', 'timestamp' => 1704110400,
            default => '2024-01-01 12:00:00',
        };
    }
}
if (!function_exists('get_option')) {
    function get_option(string $option, mixed $default = false): mixed {
        return $GLOBALS['_test_options'][$option] ?? $default;
    }
}
if (!function_exists('add_option')) {
    function add_option(string $option, mixed $value = '', string $deprecated = '', mixed $autoload = null): bool {
        if (array_key_exists($option, $GLOBALS['_test_options'] ?? [])) { return false; }
        $GLOBALS['_test_options'][$option] = $value;
        return true;
    }
}
if (!function_exists('clean_post_cache')) {
    function clean_post_cache(int $id): void {}
}
if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete(string|int $key, string $group = ''): bool { return true; }
}
if (!function_exists('wp_using_ext_object_cache')) {
    function wp_using_ext_object_cache(?bool $using = null): bool { return false; }
}
if (!function_exists('get_userdata')) {
    // Управляется $GLOBALS['_fs_test_userdata'][$userId] — объект с полями
    // WP_User (в т.ч. roles); без записи ведёт себя как «пользователя нет».
    function get_userdata(int $userId): WP_User|false {
        return $GLOBALS['_fs_test_userdata'][$userId] ?? false;
    }
}
if (!function_exists('clean_user_cache')) {
    function clean_user_cache(int|WP_User $user): void {}
}
if (!function_exists('get_user_meta')) {
    function get_user_meta(int $id, string $key, bool $single = false): mixed {
        $values = $GLOBALS['_test_user_meta'][$id] ?? [];
        return $single ? ($values[$key] ?? '') : (array_key_exists($key, $values) ? [$values[$key]] : []);
    }
}
if (!function_exists('update_user_meta')) {
    function update_user_meta(int $id, string $key, mixed $value): bool {
        if (($GLOBALS['_test_user_meta'][$id][$key] ?? null) === $value) { return false; }
        if (!empty($GLOBALS['_test_user_meta_fail'])) { return false; }
        $GLOBALS['_test_user_meta'][$id][$key] = $value;
        return true;
    }
}
if (!function_exists('user_can')) {
    function user_can(int $userId, string $cap): bool {
        return $GLOBALS['_test_user_can'][$userId][$cap] ?? false;
    }
}
if (!function_exists('wp_generate_password')) {
    function wp_generate_password(int $length = 12, bool $special_chars = true, bool $extra_special_chars = false): string {
        return substr(str_repeat('aB3$xY7!', 16), 0, max(1, $length));
    }
}

// HTTP API stubs (Yandex SmartCaptcha validation). Per-test response via $GLOBALS['_test_http_response'].
if (!class_exists('WP_Error')) {
    class WP_Error {
        private string $code;
        private string $msg;
        /**
         * WP-сигнатура — (code, message). Исторические вызовы в тестах передают
         * ОДИН аргумент-сообщение, поэтому без второго считаем его сообщением.
         */
        public function __construct(string $code = '', string $message = '') {
            if ('' === $message) { $this->code = ''; $this->msg = '' !== $code ? $code : 'error'; }
            else                 { $this->code = $code; $this->msg = $message; }
        }
        public function get_error_message(): string { return $this->msg; }
        public function get_error_code(): string { return $this->code; }
    }
}
if (!function_exists('wp_remote_post')) {
    function wp_remote_post(string $url, array $args = array()): mixed {
        $GLOBALS['_test_http_last'] = array('url' => $url, 'args' => $args);
        return $GLOBALS['_test_http_response'] ?? array('response' => array('code' => 200), 'body' => '{"status":"ok"}');
    }
}
if (!function_exists('wp_remote_get')) {
    function wp_remote_get(string $url, array $args = array()): mixed {
        $GLOBALS['_test_http_last'] = array('url' => $url, 'args' => $args);
        return $GLOBALS['_test_http_response'] ?? array('response' => array('code' => 200), 'body' => '{"status":"ok"}');
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool { return $thing instanceof WP_Error; }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code(mixed $r): int {
        return is_array($r) ? (int) ($r['response']['code'] ?? 0) : 0;
    }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body(mixed $r): string {
        return is_array($r) ? (string) ($r['body'] ?? '') : '';
    }
}

// Программируемый дубль wpdb для интеграционных тестов репозиториев.
require_once __DIR__ . '/Support/FakeWpdb.php';
require_once __DIR__ . '/Support/GroupLessonFixtures.php';
require_once __DIR__ . '/Support/ProgramRowFixtures.php';
require_once __DIR__ . '/Support/ExamFixtures.php';

// Global wpdb instance used by TransactionRunner trait
$GLOBALS['wpdb'] = new wpdb();
$GLOBALS['_test_transients'] = [];
$GLOBALS['_test_wp_count_terms'] = 0;

// ---- Минимальное in-memory хранилище постов для unit-тестов банков контента ----
if (!class_exists('WP_Post')) {
    class WP_Post {
        public int $ID = 0;
        public string $post_type = '';
        public string $post_title = '';
        public string $post_status = 'publish';
        public string $post_password = '';
        public int $post_author = 0;
        public string $post_content = '';
        public string $post_name = '';
        public string $post_excerpt = '';
		public string $post_date = '';
		public string $post_date_gmt = '';
        public string $post_modified = '';
        public int $post_parent = 0;
        public int $menu_order = 0;
        public function __construct(array|object $data = []) {
            foreach ($data as $k => $v) {
                if (property_exists($this, $k)) { $this->$k = $v; }
            }
        }
    }
}

$GLOBALS['_fs_test_posts'] = [];   // id => WP_Post
$GLOBALS['_fs_test_meta']  = [];   // id => [key => value]

/** Сбрасывает хранилище постов между тестами. */
function fs_test_reset_posts(): void {
    $GLOBALS['_fs_test_posts'] = [];
    $GLOBALS['_fs_test_meta']  = [];
}

/** Создаёт пост в хранилище; meta — массив или null. */
function fs_test_seed_post(array $data, ?array $meta = null): WP_Post {
    static $auto = 1;
    if (empty($data['ID'])) { $data['ID'] = $auto++; }
    $post = new WP_Post($data);
    $GLOBALS['_fs_test_posts'][$post->ID] = $post;
    if (null !== $meta) { $GLOBALS['_fs_test_meta'][$post->ID] = $meta; }
    return $post;
}

if (!function_exists('get_post')) {
    function get_post($id = null) {
        return $GLOBALS['_fs_test_posts'][(int) $id] ?? null;
    }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta(int $id, string $key = '', bool $single = false): mixed {
        $meta = $GLOBALS['_fs_test_meta'][$id] ?? [];
        if ('' === $key) { return $meta; }
        return $meta[$key] ?? ($single ? '' : []);
    }
}
if (!function_exists('get_the_title')) {
    function get_the_title($id = 0): string {
        $p = get_post(is_object($id) ? $id->ID : (int) $id);
        return $p instanceof WP_Post ? $p->post_title : '';
    }
}
if (!function_exists('get_edit_post_link')) {
    function get_edit_post_link($id = 0, $context = 'display'): string {
        return 'post.php?post=' . (int) (is_object($id) ? $id->ID : $id) . '&action=edit';
    }
}
if (!function_exists('wp_is_post_revision')) {
    function wp_is_post_revision($post): bool { return false; }
}
if (!function_exists('wp_is_post_autosave')) {
    function wp_is_post_autosave($post): bool { return false; }
}
if (!function_exists('wp_editor')) {
    function wp_editor(string $content, string $editor_id, array $settings = []): void {
        echo '<textarea id="' . $editor_id . '">' . $content . '</textarea>';
    }
}
if (!function_exists('get_posts')) {
    function get_posts(array $args = []): array {
        $type       = $args['post_type'] ?? '';
        $statuses   = (array) ($args['post_status'] ?? ['publish']);
        $meta_query = $args['meta_query'] ?? [];
        // 'author' => 0 в WP означает «без фильтра» — так же трактуют его вызывающие
        // (WorkAuthoringService::getTaskCandidates передаёт 0 для scope != 'mine').
        $author     = (int) ($args['author'] ?? 0);
        $out        = [];
        foreach ($GLOBALS['_fs_test_posts'] as $post) {
            if ($type && $post->post_type !== $type) { continue; }
            if (!in_array('any', $statuses, true) && !in_array($post->post_status, $statuses, true)) { continue; }
            if ($author && (int) $post->post_author !== $author) { continue; }
            // Простое AND по равенству — покрывает bankNumberQuery()/bankSubjectQuery()
            // (LessonAuthoringService/WorkAuthoringService): пары ['key' => ..., 'value' => ...].
            $meta_ok = true;
            foreach ($meta_query as $clause) {
                if (!is_array($clause) || !isset($clause['key'])) { continue; }
                if (in_array($clause['compare'] ?? '', ['EXISTS', 'NOT EXISTS'], true)) {
                    $exists = array_key_exists($clause['key'], $GLOBALS['_fs_test_meta'][$post->ID] ?? []);
                    if ($exists !== ('EXISTS' === $clause['compare'])) { $meta_ok = false; break; }
                    continue;
                }
                $actual = $GLOBALS['_fs_test_meta'][$post->ID][$clause['key']] ?? null;
                if ((string) $actual !== (string) ($clause['value'] ?? '')) { $meta_ok = false; break; }
            }
            if (!$meta_ok) { continue; }
            $out[] = $post;
        }
        // Постраничная выдача (WorkAuthoringService: кандидаты по 50): как в ядре,
        // numberposts <= 0 — без лимита, offset — сколько записей пропустить.
        $offset = (int) ($args['offset'] ?? 0);
        $limit  = (int) ($args['numberposts'] ?? 0);
        if ($offset > 0 || $limit > 0) {
            $out = array_slice($out, $offset, $limit > 0 ? $limit : null);
        }
        // 'fields' => 'ids' — как в реальном WP, возвращаем массив ID вместо объектов
        // (нужно PostManager::getIds()/countByTerm()).
        if ('ids' === ($args['fields'] ?? '')) {
            return array_map(static fn (WP_Post $p): int => $p->ID, $out);
        }
        return $out;
    }
}
if (!function_exists('wp_update_post')) {
    function wp_update_post(array $arr, bool $wp_error = false): int|WP_Error {
        $id = (int) ($arr['ID'] ?? 0);
        if (!isset($GLOBALS['_fs_test_posts'][$id])) { return $wp_error ? new WP_Error('invalid_post', 'Invalid post ID.') : 0; }
        foreach ($arr as $k => $v) {
            if ('ID' !== $k && property_exists($GLOBALS['_fs_test_posts'][$id], $k)) {
                $GLOBALS['_fs_test_posts'][$id]->$k = $v;
            }
        }
        return $id;
    }
}
if (!function_exists('update_post_meta')) {
    function update_post_meta(int $id, string $key, mixed $value): bool {
        // Как в ядре: update_metadata() снимает слэши со значения.
        $GLOBALS['_fs_test_meta'][$id][$key] = wp_unslash($value);
        return true;
    }
}
if (!function_exists('update_metadata')) {
    function update_metadata(string $type, int $id, string $key, mixed $value, mixed $previous = ''): bool {
        if ('post' !== $type) return false;
        if (!empty($previous) && ( $GLOBALS['_fs_test_meta'][$id][$key] ?? null ) !== $previous) return false;
        return update_post_meta($id, $key, $value);
    }
}
if (!function_exists('wp_insert_post')) {
    function wp_insert_post(array $arr): int {
        static $auto = 9000;
        $id = (int) ($arr['ID'] ?? 0);
        if ($id <= 0) { $id = ++$auto; }
        $post = $GLOBALS['_fs_test_posts'][$id] ?? new WP_Post(['ID' => $id]);
        foreach ($arr as $k => $v) {
            if ('ID' !== $k && property_exists($post, $k)) { $post->$k = $v; }
        }
        $post->ID = $id;
        $GLOBALS['_fs_test_posts'][$id] = $post;
        return $id;
    }
}
if (!function_exists('wp_delete_post')) {
    function wp_delete_post(int $id, bool $force = false): WP_Post|false {
        $post = $GLOBALS['_fs_test_posts'][$id] ?? null;
        if (null === $post) { return false; }
        unset($GLOBALS['_fs_test_posts'][$id], $GLOBALS['_fs_test_meta'][$id]);
        return $post;
    }
}
if (!function_exists('update_postmeta_cache')) {
    // In-memory хранилище кэша не имеет — no-op (PostManager::primeMetaCache).
    function update_postmeta_cache(array $ids): bool { return true; }
}

// ---- Простые функции санитайзинга (для полей и Sanitizer-трейта) ----
/** Объекты терма: $GLOBALS['_fs_test_term_objects'][$term_id] = [post_id, ...]. */
if (!function_exists('get_objects_in_term')) {
    function get_objects_in_term(array $term_ids, array $taxonomies, array $args = []): array {
        $out = [];
        foreach ($term_ids as $id) { $out = array_merge($out, $GLOBALS['_fs_test_term_objects'][(int) $id] ?? []); }
        return $out;
    }
}
/** Термы: $GLOBALS['_fs_test_term_objs'][$term_id] = WP_Term. */
if (!function_exists('get_term')) {
    function get_term(int $term_id, string $taxonomy = ''): mixed {
        return $GLOBALS['_fs_test_term_objs'][$term_id] ?? null;
    }
}
if (!class_exists('WP_Term')) {
    class WP_Term {
        public int $term_id = 0;
        public string $name = '';
        public string $slug = '';
        public string $taxonomy = '';
        public function __construct(int $term_id = 0, string $name = '', string $taxonomy = '') {
            $this->term_id = $term_id;
            $this->name = $name;
            $this->taxonomy = $taxonomy;
        }
    }
}
/** Минимальный стаб под pre_get_posts-фильтры/сортировки (query_vars get/set). */
if (!class_exists('WP_Query')) {
    class WP_Query {
        /** @var array<string, mixed> */
        public array $query_vars = [];
        private bool $mainQuery = true;
        public function get(string $key): mixed { return $this->query_vars[$key] ?? ''; }
        public function set(string $key, mixed $value): void { $this->query_vars[$key] = $value; }
        public function is_main_query(): bool { return $this->mainQuery; }
        public function setMainQuery(bool $isMain): void { $this->mainQuery = $isMain; }
    }
}

/** wp_die() в тестах — исключение вместо остановки процесса. */
class FsTestWpDie extends \Exception {}
if (!function_exists('wp_die')) {
    function wp_die(mixed $message = '', mixed $title = '', mixed $args = []): never {
        throw new FsTestWpDie(is_scalar($message) ? (string) $message : 'wp_die');
    }
}
/** Термины задаются через $GLOBALS['_fs_test_terms'][$taxonomy][$name] = term_id. */
if (!function_exists('term_exists')) {
    function term_exists(int|string $term, string $taxonomy = '', ?int $parent = null): mixed {
        return $GLOBALS['_fs_test_terms'][$taxonomy][(string) $term] ?? 0;
    }
}
if (!function_exists('wp_slash')) {
    function wp_slash(mixed $value): mixed {
        if (is_array($value)) { return array_map('wp_slash', $value); }
        return is_string($value) ? addslashes($value) : $value;
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash(mixed $value): mixed {
        if (is_array($value)) { return array_map('wp_unslash', $value); }
        return is_string($value) ? stripslashes($value) : $value;
    }
}
if (!function_exists('wp_check_invalid_utf8')) {
    // Тестовый ввод всегда валидный UTF-8 — пропускаем как есть (реальная функция
    // WP чистит/обрезает невалидные байты, здесь это не нужно).
    function wp_check_invalid_utf8(mixed $string, bool $strip = false): string { return is_string($string) ? $string : ''; }
}
if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string { return trim(strip_tags($str)); }
}
if (!function_exists('wp_check_invalid_utf8')) {
    // Ядро при невалидном UTF-8 и без $strip отдаёт пустую строку — стаб повторяет это.
    function wp_check_invalid_utf8(string $string, bool $strip = false): string {
        if ('' === $string) { return ''; }
        if (false !== mb_check_encoding($string, 'UTF-8')) { return $string; }
        return $strip ? (string) mb_convert_encoding($string, 'UTF-8', 'UTF-8') : '';
    }
}
if (!function_exists('wpautop')) {
    // Достаточно для проверок «отрендерился ли текст шага»: разметку тесты не сверяют.
    function wpautop(string $text, bool $br = true): string {
        if ('' === trim($text)) { return ''; }
        return '<p>' . str_replace("\n\n", '</p><p>', trim($text)) . '</p>';
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags($str))); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key(string $key): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)); }
}
if (!function_exists('absint')) {
    function absint(mixed $n): int { return abs((int) $n); }
}
if (!function_exists('get_current_screen')) {
    // Экран админки: тесты подставляют объект в $GLOBALS['_fs_test_screen'].
    function get_current_screen(): ?object { return $GLOBALS['_fs_test_screen'] ?? null; }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw(string $url): string { return trim($url); }
}
if (!function_exists('wp_kses_allowed_html')) {
    // Достаточно набора тегов, которые встречаются в условиях заданий: список
    // нужен LegacyTaskRowDTO, чтобы отличить тег от голого `<` в формуле.
    function wp_kses_allowed_html(string $context = 'post'): array {
        return array_fill_keys(
            ['p', 'div', 'span', 'b', 'strong', 'i', 'em', 'u', 'br', 'img', 'a', 'ul', 'ol', 'li',
             'table', 'thead', 'tbody', 'tr', 'th', 'td', 'pre', 'code', 'sub', 'sup', 'h1', 'h2', 'h3', 'h4'],
            []
        );
    }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post(string $content): string { return $content; }
}
if (!function_exists('wpautop')) {
    function wpautop(string $text): string {
        $text = trim($text);
        if ('' === $text) { return ''; }
        $paragraphs = preg_split('/\n\s*\n/', $text);
        return implode("\n", array_map(
            static fn(string $p): string => '<p>' . trim(nl2br(trim($p))) . '</p>',
            array_filter(array_map('trim', $paragraphs), static fn(string $p): bool => '' !== $p)
        ));
    }
}
if (!function_exists('get_post_mime_type')) {
    function get_post_mime_type(int $postId): string|false {
        return $GLOBALS['_fs_test_post_mime_types'][$postId] ?? false;
    }
}
if (!function_exists('wp_logout_url')) {
    function wp_logout_url(string $redirect = ''): string {
        return 'http://example.test/wp-login.php?action=logout&redirect_to=' . rawurlencode($redirect);
    }
}
if (!function_exists('get_post_type')) {
    function get_post_type(int $postId): string|false {
        return $GLOBALS['_fs_test_post_types'][$postId] ?? false;
    }
}
if (!function_exists('wp_get_upload_dir')) {
    function wp_get_upload_dir(): array {
        return $GLOBALS['_fs_test_upload_dir'] ?? ['baseurl' => 'https://source.example/wp-content/uploads'];
    }
}
if (!function_exists('attachment_url_to_postid')) {
    function attachment_url_to_postid(string $url): int {
        return (int) ($GLOBALS['_fs_test_url_to_attachment'][$url] ?? 0);
    }
}
if (!function_exists('wp_get_original_image_path')) {
    function wp_get_original_image_path(int $postId): string|false {
        return $GLOBALS['_fs_test_original_image_paths'][$postId] ?? false;
    }
}
if (!function_exists('wp_get_original_image_url')) {
    function wp_get_original_image_url(int $postId): string|false {
        return $GLOBALS['_fs_test_original_image_urls'][$postId] ?? false;
    }
}
if (!function_exists('wp_getimagesize')) {
    function wp_getimagesize(string $path): array|false { return getimagesize($path); }
}
if (!function_exists('wp_get_attachment_metadata')) {
    function wp_get_attachment_metadata(int $postId): array|false {
        return $GLOBALS['_fs_test_attachment_meta'][$postId] ?? false;
    }
}
if (!function_exists('get_post_thumbnail_id')) {
    function get_post_thumbnail_id(int $postId = 0): int { return 0; }
}
if (!function_exists('delete_post_thumbnail')) {
    function delete_post_thumbnail(int $postId): bool { return true; }
}
if (!function_exists('set_post_thumbnail')) {
    function set_post_thumbnail(int $postId, int $thumbnailId): int|bool { return true; }
}
if (!function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules(bool $hard = true): void {}
}
if (!function_exists('wp_get_attachment_image_url')) {
    function wp_get_attachment_image_url(int $postId, string $size = 'thumbnail'): string|false {
        return $GLOBALS['_fs_test_attachment_size_urls'][$postId][$size] ?? false;
    }
}
if (!function_exists('user_can')) {
    function user_can(int $userId, string $cap): bool { return $GLOBALS['_fs_test_user_caps'][$userId][$cap] ?? false; }
}
if (!function_exists('sanitize_user')) {
    function sanitize_user(string $username, bool $strict = false): string {
        return preg_replace('/[^a-zA-Z0-9 _.\-@]/', '', $username);
    }
}
if (!function_exists('sanitize_email')) {
    function sanitize_email(string $email): string {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) ?: '';
    }
}
if (!function_exists('wp_defer_term_counting')) {
    function wp_defer_term_counting(bool $defer): bool { return $defer; }
}
if (!function_exists('wp_cache_flush')) {
    function wp_cache_flush(): bool { return true; }
}
if (!function_exists('taxonomy_exists')) {
    // Управляется $GLOBALS['_fs_test_taxonomies'] (список зарегистрированных слагов).
    function taxonomy_exists(string $taxonomy): bool {
        return in_array($taxonomy, $GLOBALS['_fs_test_taxonomies'] ?? [], true);
    }
}
if (!function_exists('sanitize_file_name')) {
    function sanitize_file_name(string $name): string {
        $name = preg_replace('#[^A-Za-z0-9._\-]#', '-', $name);
        return trim($name, '.-');
    }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title(string $title): string {
        $title = strtolower(trim($title));
        $title = preg_replace('/[^a-z0-9_\-]+/', '-', $title);
        return trim($title, '-');
    }
}

// ────────────────────────────────────────────────────────────────
//  AJAX-callback harness — позволяет тестировать *Callbacks::ajax*().
//  Транспорт (BaseController ctor, authorize, success/error) застаблен;
//  wp_send_json_* бросает FsTestJsonResponse вместо exit, чтобы тест
//  перехватил ответ. Управление авторизацией — через глобалы ниже.
// ────────────────────────────────────────────────────────────────
if (!function_exists('__return_true'))  { function __return_true(): bool { return true; } }
if (!function_exists('__return_false')) { function __return_false(): bool { return false; } }
if (!function_exists('plugin_dir_path')) { function plugin_dir_path(string $f): string { return rtrim(dirname($f), '/\\') . '/'; } }
if (!function_exists('plugin_dir_url'))  { function plugin_dir_url(string $f): string { return 'http://example.test/'; } }
if (!function_exists('plugin_basename')) { function plugin_basename(string $f): string { return basename($f); } }

if (!function_exists('current_user_can')) {
    // Управляется $GLOBALS['_fs_test_can'] (по умолчанию — есть права); $GLOBALS['_fs_test_can_callback'] решает по конкретному праву.
    function current_user_can(string $cap): bool {
        if ( isset( $GLOBALS['_fs_test_can_callback'] ) ) { return (bool) ( $GLOBALS['_fs_test_can_callback'] )( $cap ); }
        return $GLOBALS['_fs_test_can'] ?? true;
    }
}
if (!function_exists('wp_verify_nonce')) {
    // Тем же флагом, что и check_ajax_referer: сохранение метабоксов ходит через wp_verify_nonce.
    function wp_verify_nonce($nonce, $action = -1) {
        return ($GLOBALS['_fs_test_nonce_ok'] ?? true) === false ? false : 1;
    }
}
if (!function_exists('check_ajax_referer')) {
    // Управляется $GLOBALS['_fs_test_nonce_ok']; при невалидном и $die — поведение WP (json error),
    // без $die — false, как в ядре.
    function check_ajax_referer($action, $query_arg = false, $die = true) {
        if (($GLOBALS['_fs_test_nonce_ok'] ?? true) === false) {
            if ($die) { wp_send_json_error('Неверный nonce'); }
            return false;
        }
        return 1;
    }
}
if (!function_exists('wp_doing_ajax')) {
    // Управляется $GLOBALS['_fs_test_doing_ajax'] (по умолчанию — AJAX-запрос).
    function wp_doing_ajax(): bool { return $GLOBALS['_fs_test_doing_ajax'] ?? true; }
}

/** Ответ AJAX-хендлера, перехваченный вместо wp_send_json_*()+exit. */
class FsTestJsonResponse extends \Exception {
    public bool $success;
    public mixed $payload;
    public function __construct(bool $success, mixed $payload) {
        parent::__construct('fs-test-json');
        $this->success = $success;
        $this->payload = $payload;
    }
}
// Записываем ПЕРВЫЙ json-ответ в глобал и бросаем (как exit в проде). Если хендлер
// оборачивает success() в catch(\Throwable) и затем зовёт error(), первый (success)
// уже зафиксирован и не перезатирается — тест видит реальный ответ.
if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null, $status_code = null): void {
        if (!isset($GLOBALS['_fs_test_json'])) { $GLOBALS['_fs_test_json'] = new FsTestJsonResponse(true, $data); }
        throw $GLOBALS['_fs_test_json'];
    }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, $status_code = null): void {
        if (!isset($GLOBALS['_fs_test_json'])) { $GLOBALS['_fs_test_json'] = new FsTestJsonResponse(false, $data); }
        throw $GLOBALS['_fs_test_json'];
    }
}

/**
 * Вызывает AJAX-хендлер и возвращает ПЕРВЫЙ перехваченный JSON-ответ.
 * Бросает, если хендлер не вызвал success/error.
 */
function fs_test_capture_json(callable $fn): FsTestJsonResponse {
    $GLOBALS['_fs_test_json'] = null;
    try {
        $fn();
    } catch (FsTestJsonResponse $r) {
        // ответ зафиксирован в глобале
    }
    if (!isset($GLOBALS['_fs_test_json'])) {
        throw new \RuntimeException('AJAX-хендлер не вызвал wp_send_json_success/error');
    }
    return $GLOBALS['_fs_test_json'];
}

// i18n / escaping — заглушки (возвращают вход без изменений).
if (!function_exists('__'))           { function __($text, $domain = null) { return $text; } }
if (!function_exists('_e'))           { function _e($text, $domain = null): void { echo $text; } }
if (!function_exists('settings_errors')) { function settings_errors(): void {} }
if (!function_exists('esc_html'))     { function esc_html($text) { return $text; } }
if (!function_exists('esc_html_e'))   { function esc_html_e($text, $domain = null): void { echo $text; } }
if (!function_exists('esc_attr_e'))   { function esc_attr_e($text, $domain = null): void { echo $text; } }
if (!function_exists('mysql2date'))   { function mysql2date($format, $date) { return gmdate($format, (int) strtotime($date)); } }
if (!function_exists('esc_attr'))     { function esc_attr($text) { return $text; } }
if (!function_exists('esc_textarea')) { function esc_textarea($text) { return $text; } }
if (!function_exists('esc_html__'))   { function esc_html__($text, $domain = null) { return $text; } }
if (!function_exists('esc_attr__'))   { function esc_attr__($text, $domain = null) { return $text; } }
if (!function_exists('selected')) {
    function selected($a, $b = true, bool $echo = true): string {
        $result = ((string) $a === (string) $b) ? ' selected="selected"' : '';
        if ($echo) { echo $result; }
        return $result;
    }
}
if (!function_exists('checked')) {
    function checked($a, $b = true, bool $echo = true): string {
        $result = ((string) $a === (string) $b) ? ' checked="checked"' : '';
        if ($echo) { echo $result; }
        return $result;
    }
}
if (!function_exists('disabled')) {
    function disabled($a, $b = true, bool $echo = true): string {
        $result = ((string) $a === (string) $b) ? ' disabled="disabled"' : '';
        if ($echo) { echo $result; }
        return $result;
    }
}
if (!function_exists('wp_nonce_field')) {
    function wp_nonce_field($action = -1, string $name = '_wpnonce', bool $referer = true, bool $echo = true): string {
        $field = '<input type="hidden" name="' . $name . '" value="test-nonce" />';
        if ($echo) { echo $field; }
        return $field;
    }
}

/** Управляется $GLOBALS['_fs_test_users_by'][$field][$value] (WP_User); нет записи — false. */
function get_user_by( string $field, mixed $value ): WP_User|false {
    return $GLOBALS['_fs_test_users_by'][$field][(string) $value] ?? false;
}

/** Возвращает пустую строку — миниатюры не нужны в unit-тестах. */
function get_the_post_thumbnail_url( int $post_id, string $size = 'post-thumbnail' ): string {
    return '';
}

if (!function_exists('wp_parse_url')) {
    function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
}
if (!function_exists('wp_date')) {
    function wp_date(string $format, ?int $timestamp = null): string { return gmdate($format, $timestamp ?? time()); }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(): string {
        return sprintf('%08x-%04x-4%03x-%04x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0x8000, 0xbfff), random_int(0, 0xffffffffffff));
    }
}
if (!function_exists('wp_timezone')) {
    // Таймзона сайта; управляется $GLOBALS['_fs_test_timezone'] (по умолчанию UTC).
    function wp_timezone(): DateTimeZone { return new DateTimeZone($GLOBALS['_fs_test_timezone'] ?? 'UTC'); }
}
if (!function_exists('get_gmt_from_date')) {
    function get_gmt_from_date(string $date, string $format = 'Y-m-d H:i:s'): string {
        return (new DateTimeImmutable($date, wp_timezone()))->setTimezone(new DateTimeZone('UTC'))->format($format);
    }
}
if (!function_exists('get_date_from_gmt')) {
    function get_date_from_gmt(string $date, string $format = 'Y-m-d H:i:s'): string {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->setTimezone(wp_timezone())->format($format);
    }
}

if (!function_exists('update_option')) {
    function update_option(string $option, mixed $value, mixed $autoload = null): bool {
		if (!empty($GLOBALS['_test_fail_update_option'])) { return false; }
		if (($GLOBALS['_test_fail_option_name'] ?? null) === $option) { return false; }
        $GLOBALS['_test_options'][$option] = $value;
        return true;
    }
}
if (!function_exists('delete_option')) {
    function delete_option(string $option): bool {
        unset($GLOBALS['_test_options'][$option]);
        return true;
    }
}

// ---- REST-стабы (модульные REST-контроллеры: AdSync, VideoLibrary) ----
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request {
        private array $headers = [];
        private array $params  = [];
        private string $body   = '';
        public function set_header(string $key, string $value): void { $this->headers[strtolower($key)] = $value; }
        public function get_header(string $key): ?string { return $this->headers[strtolower($key)] ?? null; }
        public function set_body(string $body): void { $this->body = $body; }
        public function get_body(): string { return $this->body; }
        public function set_param(string $key, mixed $value): void { $this->params[$key] = $value; }
        public function get_param(string $key): mixed { return $this->params[$key] ?? ($this->get_json_params()[$key] ?? null); }
        public function get_json_params(): mixed { return '' !== $this->body ? json_decode($this->body, true) : $this->params; }
    }
}
if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response {
        public function __construct(private mixed $data = null, private int $status = 200) {}
        public function get_data(): mixed { return $this->data; }
        public function get_status(): int { return $this->status; }
    }
}
if (!function_exists('esc_url')) {
    function esc_url(string $url): string { return $url; }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg(array $args, string $url): string {
        $sep = str_contains($url, '?') ? '&' : '?';
        return $url . $sep . http_build_query($args);
    }
}
if (!function_exists('get_permalink')) {
    function get_permalink(int|object $post = 0): string|false {
        $id = is_object($post) ? $post->ID : $post;
        return get_post($id) instanceof WP_Post ? "http://example.com/?p={$id}" : false;
    }
}
if (!function_exists('wp_get_attachment_url')) {
    // Управляется $GLOBALS['_fs_test_attachment_urls'][id] (нет записи — false, как в WP).
    function wp_get_attachment_url(int $id): string|false { return $GLOBALS['_fs_test_attachment_urls'][$id] ?? false; }
}
if (!function_exists('get_attached_file')) {
    function get_attached_file(int $id): string|false { return $GLOBALS['_fs_test_attached_files'][$id] ?? false; }
}
if (!function_exists('size_format')) {
    function size_format(int|float $bytes, int $decimals = 0): string|false { return $bytes . ' B'; }
}

/** Сбрасывает флаги авторизации харнесса к «всё разрешено» (вызывать в setUp). */
function fs_test_reset_ajax(): void {
    $GLOBALS['_fs_test_can']      = true;
    $GLOBALS['_fs_test_nonce_ok'] = true;
    unset($GLOBALS['_fs_test_user_id']);
    $_POST = [];
    $_GET  = [];
}

// Query variables for public template preparation (same storage as WP_Query).
if (!function_exists('get_query_var')) {
    function get_query_var(string $key, mixed $default = ''): mixed {
        return $GLOBALS['_fs_test_query_vars'][$key] ?? $default;
    }
}
if (!function_exists('set_query_var')) {
    function set_query_var(string $key, mixed $value): void {
        $GLOBALS['_fs_test_query_vars'][$key] = $value;
    }
}

if ( ! function_exists( 'wp_delete_file' ) ) {
    function wp_delete_file( string $file ): bool {
        return is_file( $file ) && unlink( $file );
    }
}

if ( ! function_exists( 'number_format_i18n' ) ) {
    function number_format_i18n( float $number, int $decimals = 0 ): string { return number_format( $number, $decimals ); }
}
