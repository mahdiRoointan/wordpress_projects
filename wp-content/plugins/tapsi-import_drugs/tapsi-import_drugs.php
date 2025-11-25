<?php
/*
 * Plugin Name: Tapsi Import diseases and drugs
 * Description: Import Tapsi products into CPT in background with pause/resume.
 * Version: 1.0.0
 * Author: Sobelz
 * Plugin URI: https://sobelz.com
 * License: GPLv2 or later
 */
if (!defined('ABSPATH')) {
    exit;
}

// CPT & Taxonomy

add_action('init', function () {
    if (!post_type_exists('diseases_drugs')) {
        register_post_type('diseases_drugs', [
            'label' => 'بیماری و داروها',
            'public' => false,
            'show_ui' => true,
            'has_archive' => false,
            'publicly_queryable' => false,
            'exclude_from_search' => true,
            'rewrite' => false,
            'supports' => ['title', 'editor', 'thumbnail'],
            'show_in_rest' => true,
        ]);
    }

    if (!taxonomy_exists('AllDiseases')) {
        register_taxonomy('AllDiseases', 'diseases_drugs', [
            'label' => 'بیماری ها',
            'hierarchical' => true,
            'show_admin_column' => true,
            'public' => false,
            'show_ui' => true,
            'has_archive' => false,
            'publicly_queryable' => false,
            'exclude_from_search' => true,
            'rewrite' => false,
            'show_in_rest' => true,
        ]);
    }
});

// Logging utilities

function tapsi_import_log_file_path() {
    $upload = wp_get_upload_dir();
    return trailingslashit($upload['basedir']) . 'tapsi_import_log.txt';
}

function tapsi_import_log_append($text) {
    $line = date('Y-m-d H:i:s') . ' - ' . $text . PHP_EOL;
    $file = tapsi_import_log_file_path();
    $dir = dirname($file);
    if (!file_exists($dir)) wp_mkdir_p($dir);
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);

    // keep tail in option for admin UI
    $size = @filesize($file) ?: 0;
    $tail = '';
    if ($size > 0) {
        $fp = @fopen($file, 'rb');
        if ($fp) {
            $seek = max(0, $size - 8192);
            fseek($fp, $seek);
            $tail = stream_get_contents($fp);
            fclose($fp);
        }
    }
    update_option('tapsi_import_log_tail', $tail);
}

function tapsi_import_log_read_tail() {
    return get_option('tapsi_import_log_tail', '') ?: (file_exists(tapsi_import_log_file_path()) ? @file_get_contents(tapsi_import_log_file_path()) : '');
}

// Diseases extraction (simplified)

function tapsi_import_extract_diseases_from_html_simple($html) {
    $out = [];
    if (empty($html)) return $out;

    // Try to find JSON blobs inside <script> tags and decode
    if (preg_match_all('#<script[^>]*>(.*?)</script>#is', $html, $scriptMatches) && !empty($scriptMatches[1])) {
        foreach ($scriptMatches[1] as $scriptContent) {
            // try to find any JSON object/array inside script content
            if (preg_match_all('/(\{(?:[^{}]|(?R))*\}|\[(?:[^\[\]]|(?R))*\])/s', $scriptContent, $jm)) {
                foreach ($jm[0] as $jsonCandidate) {
                    $decoded = json_decode($jsonCandidate, true);
                    if (!is_array($decoded)) continue;
                    // BFS search for items with name/title and optional carouselId
                    $queue = new SplQueue();
                    $queue->enqueue($decoded);
                    while (!$queue->isEmpty()) {
                        $cur = $queue->dequeue();
                        if (!is_array($cur)) continue;
                        if ((isset($cur['title']) || isset($cur['name'])) && (isset($cur['carouselId']) || isset($cur['id']))) {
                            $name = $cur['title'] ?? $cur['name'];
                            $carousel = $cur['carouselId'] ?? ($cur['id'] ?? null);
                            if ($name) $out[] = ['name' => trim($name), 'carousel' => is_numeric($carousel) ? intval($carousel) : null];
                        }
                        foreach ($cur as $v) if (is_array($v)) $queue->enqueue($v);
                    }
                    if (!empty($out)) {
                        tapsi_import_log_append("extract_diseases: json-heuristic found " . count($out));
                        return $out;
                    }
                }
            }
        }
    }

    // DOM simple fallback: find text nodes in p elements with small length
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query("//p");
    if ($nodes->length > 0) {
        $tmp = [];
        foreach ($nodes as $n) {
            $text = trim($n->textContent);
            if ($text === '' || mb_strlen($text) > 120) continue;
            $tmp[$text] = true;
        }
        if (!empty($tmp)) {
            foreach (array_keys($tmp) as $k) $out[] = ['name' => $k, 'carousel' => null];
            tapsi_import_log_append("extract_diseases: DOM-p heuristic found " . count($out));
            return $out;
        }
    }

    return $out;
}

function tapsi_import_fetch_diseases_from_site(&$out_debug = null) {
    $baseUrl = 'https://tapsi.doctor/app/diseases';
    tapsi_import_log_append("Fetching diseases page HTML from: {$baseUrl}");
    $resp = wp_remote_get($baseUrl, ['timeout' => 20, 'headers' => ['User-Agent' => 'Mozilla/5.0 (TapsiImport)']]);
    if (is_wp_error($resp)) {
        tapsi_import_log_append("wp_remote_get error: " . $resp->get_error_message());
    } else {
        $html = wp_remote_retrieve_body($resp);
        $out_debug = substr($html, 0, 4000);
        tapsi_import_log_append("wp_remote_get returned " . strlen($html) . " bytes");
        $found = tapsi_import_extract_diseases_from_html_simple($html);
        if (!empty($found)) return $found;
        tapsi_import_log_append("extract heuristics returned 0 items");
    }

    // hardcoded fallback (kept as before)
    $hardcoded = [
        ['name' => 'زگیل تناسلی (HPV)', 'carousel' => 60],
        ['name' => 'تغذیه و تناسب اندام', 'carousel' => 61],
        ['name' => 'دیابت (قند خون)', 'carousel' => 62],
        ['name' => 'آنفلوانزا و سرماخورگی', 'carousel' => 63],
        ['name' => 'مراقبت قبل حین و پس از بارداری', 'carousel' => 64],
        ['name' => 'ریزش مو', 'carousel' => 65],
        ['name' => 'اضطراب و افسردگی', 'carousel' => 66],
        ['name' => 'تغذیه و رشد کودک', 'carousel' => 67],
        ['name' => 'مشاوره جنسی', 'carousel' => 68],
        ['name' => 'هموروئید (بواسیر)', 'carousel' => 69],
        ['name' => 'سردرد و میگرن', 'carousel' => 70],
        ['name' => 'سنگ کلیه', 'carousel' => 71],
        ['name' => 'اختلالات گوارشی', 'carousel' => 72],
        ['name' => 'اختلالات تیروئیدی', 'carousel' => 73],
        ['name' => 'کبد چرب', 'carousel' => 74],
        ['name' => 'عفونت و درد دندان', 'carousel' => 75],
        ['name' => 'آلرژی و حساسیت', 'carousel' => 76],
        ['name' => 'عفونت مجاری ادراری', 'carousel' => 77],
        ['name' => 'درد استخوان و مفاصل', 'carousel' => 78],
        ['name' => 'کلسترول (چربی) بالای خون', 'carousel' => 79],
        ['name' => 'اگزما و درماتیت پوستی', 'carousel' => 80],
        ['name' => 'پسوریازیس و قارچ پوستی', 'carousel' => 81],
        ['name' => 'اختلالات خواب', 'carousel' => 82],
        ['name' => 'آکنه (جوش)', 'carousel' => 83],
        ['name' => 'جراحی زیبایی بینی', 'carousel' => 84],
        ['name' => 'عفونت چشم و گل مژه', 'carousel' => 85],
        ['name' => 'کیست تخمدان', 'carousel' => 86],
        ['name' => 'ترک اعتیاد', 'carousel' => 87],
        ['name' => 'آلزایمر و تقویت حافظه', 'carousel' => 88],
        ['name' => 'کیست مویی', 'carousel' => 89],
        ['name' => 'اختلال بیش فعالی (ADHD)', 'carousel' => 90],
        ['name' => 'دیسک گردن، کمر و آرتروز مفاصل', 'carousel' => 91],
        ['name' => 'اختلالات قاعدگی', 'carousel' => 92],
        ['name' => 'ناباروری', 'carousel' => 93],
        ['name' => 'اختلال بینایی', 'carousel' => 94],
        ['name' => 'سینوزیت', 'carousel' => 95],
        ['name' => 'آسم و بیماری های ریوی', 'carousel' => 96],
        ['name' => 'زردی نوزادان', 'carousel' => 97],
        ['name' => 'فشار خون بالا', 'carousel' => 98],
        ['name' => 'اختلالات قلب و عروق', 'carousel' => 99],
    ];
    tapsi_import_log_append("Falling back to hardcoded diseases (count: " . count($hardcoded) . ")");
    return $hardcoded;
}


// Duplicate detection (optimized)

function tapsi_import_find_duplicate(array $product): ?int {
    // check by known ids in meta
    $possible = [];
    foreach (['id', 'productId', 'recId'] as $k) {
        if (!empty($product[$k])) $possible[] = (string) $product[$k];
    }

    if (!empty($possible)) {
        foreach ($possible as $pid) {
            $q = new WP_Query([
                'post_type' => 'diseases_drugs',
                'posts_per_page' => 1,
                'fields' => 'ids',
                'meta_query' => [['key' => 'tapsi_product_id', 'value' => $pid, 'compare' => '=']],
            ]);
            if (!empty($q->posts)) return intval($q->posts[0]);
        }
    }

    // fallback: check by exact title using get_page_by_title (faster than WP_Query full text)
    $title = $product['productName'] ?? $product['name'] ?? null;
    if ($title) {
        $found = get_page_by_title(wp_strip_all_tags($title), OBJECT, 'diseases_drugs');
        if ($found && !empty($found->ID)) return intval($found->ID);
    }

    return null;
}

// Robust image sideload/attach

function tapsi_import_attach_image_to_post(int $post_id, string $image_url): bool {
    if (empty($image_url) || !filter_var($image_url, FILTER_VALIDATE_URL)) {
        tapsi_import_log_append("attach_image: invalid url for post {$post_id}");
        return false;
    }

    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';

    $tmp = null;
    try {
        $tmp = download_url($image_url);
        if (is_wp_error($tmp)) {
            tapsi_import_log_append("attach_image: download_url failed for {$image_url} - " . $tmp->get_error_message());
            return false;
        }

        // get filename from URL path
        $path_part = parse_url($image_url, PHP_URL_PATH);
        $filename = $path_part ? basename($path_part) : '';
        if (!$filename) {
            // fallback to content-disposition or a default
            $filename = 'image-' . time() . '.jpg';
        }

        $file = [
            'name' => sanitize_file_name($filename),
            'tmp_name' => $tmp
        ];

        // Allow WP to detect type; don't block by test_filetype
        $overrides = [
            'test_form' => false,
            'test_filetype' => false
        ];

        $results = wp_handle_sideload($file, $overrides);
        if (!empty($results['error'])) {
            tapsi_import_log_append("attach_image: wp_handle_sideload error for {$image_url} - " . $results['error']);
            @unlink($tmp);
            return false;
        }

        if (empty($results['file']) || !file_exists($results['file'])) {
            tapsi_import_log_append("attach_image: sideload result missing file for {$image_url}");
            @unlink($tmp);
            return false;
        }

        $attachment = [
            'post_mime_type' => $results['type'] ?? wp_check_filetype($results['file'])['type'] ?? 'image/jpeg',
            'post_title' => sanitize_file_name(pathinfo($results['file'], PATHINFO_BASENAME)),
            'post_content' => '',
            'post_status' => 'inherit'
        ];

        $attach_id = wp_insert_attachment($attachment, $results['file'], $post_id);
        if (is_wp_error($attach_id) || !$attach_id) {
            tapsi_import_log_append("attach_image: wp_insert_attachment failed for {$image_url}");
            // cleanup the sideloaded file if inserted incorrectly
            if (!empty($results['file']) && file_exists($results['file'])) @unlink($results['file']);
            return false;
        }

        $attach_data = wp_generate_attachment_metadata($attach_id, $results['file']);
        wp_update_attachment_metadata($attach_id, $attach_data);

        // set as post thumbnail
        set_post_thumbnail($post_id, $attach_id);

        tapsi_import_log_append("attach_image: success post={$post_id} attach_id={$attach_id}");
        return true;
    } catch (Throwable $e) {
        tapsi_import_log_append("attach_image exception for {$image_url}: " . $e->getMessage());
        if ($tmp && file_exists($tmp)) @unlink($tmp);
        return false;
    }
}

// Admin UI: Run page (kept mostly same, simplified JS)

add_action('admin_menu', function () {
    // remove default "Add New" submenu and add renamed one
    remove_submenu_page('edit.php?post_type=diseases_drugs', 'post-new.php?post_type=diseases_drugs');
    add_submenu_page('edit.php?post_type=diseases_drugs', 'اجرای عملیات', 'اجرای عملیات', 'manage_options', 'tapsi-import-run', 'tapsi_import_run_page_callback');
});

function tapsi_import_run_page_callback() {
    if (!current_user_can('manage_options')) wp_die('دسترسی مجاز نیست');
    $status = get_option('tapsi_import_status', []);
    ?>
    <div class="wrap">
        <h1>اجرای عملیات دریافت و ذخیره داروها</h1>
        <p>
            <button id="tapsi-import-start" class="button button-primary">شروع عملیات</button>
            <button id="tapsi-import-pause" class="button">توقف</button>
            <button id="tapsi-import-resume" class="button">ادامه</button>
            <button id="tapsi-import-clear" class="button button-secondary">پاک کردن وضعیت و لاگ</button>
        </p>

        <h2>وضعیت</h2>
        <div id="tapsi-import-status">
            <?php
            if (empty($status)) echo '<p>هیچ عملیاتی در حال اجرا نیست.</p>';
            else echo '<pre>' . esc_html(print_r($status, true)) . '</pre>';
            ?>
        </div>

        <h2>لاگ (آخرین ورودها)</h2>
        <textarea id="tapsi-import-log" style="width:100%;height:320px;" readonly><?php echo esc_textarea(tapsi_import_log_read_tail()); ?></textarea>
    </div>

    <script type="text/javascript">
    (function($){
        function doAction(mode) {
            $.post(ajaxurl, { action: 'tapsi_import_control', mode: mode, _ajax_nonce: '<?php echo wp_create_nonce('tapsi_import_control'); ?>' }, function(resp){
                if (resp.success) {
                    fetchStatusAndLog();
                    alert(resp.data);
                } else {
                    alert(resp.data || 'خطا');
                }
            });
        }
        function fetchStatusAndLog(){
            $.post(ajaxurl, { action: 'tapsi_import_fetch_status', _ajax_nonce: '<?php echo wp_create_nonce('tapsi_import_fetch'); ?>' }, function(resp){
                if (resp.success) {
                    $('#tapsi-import-status').html('<pre>' + resp.data.status_html + '</pre>');
                    $('#tapsi-import-log').val(resp.data.log);
                    var ta = $('#tapsi-import-log'); ta.scrollTop(ta[0].scrollHeight);
                }
            });
        }
        $('#tapsi-import-start').on('click', function(){ if(confirm('شروع شود؟')) doAction('start'); });
        $('#tapsi-import-pause').on('click', function(){ if(confirm('توقف شود؟')) doAction('pause'); });
        $('#tapsi-import-resume').on('click', function(){ doAction('resume'); });
        $('#tapsi-import-clear').on('click', function(){
            if (!confirm('پاک شود؟')) return;
            $.post(ajaxurl, { action: 'tapsi_import_clear_log', _ajax_nonce: '<?php echo wp_create_nonce('tapsi_import_clear'); ?>' }, function(resp){
                if (resp.success) { $('#tapsi-import-status').html('<p>هیچ عملیاتی در حال اجرا نیست.</p>'); $('#tapsi-import-log').val(''); alert('پاک شد'); }
            });
        });
        setInterval(fetchStatusAndLog, 3000);
    })(jQuery);
    </script>
    <?php
}

// AJAX: control / fetch / clear

add_action('wp_ajax_tapsi_import_control', function () {
    if (!current_user_can('manage_options')) wp_send_json_error('دسترسی مجاز نیست');
    if (!check_ajax_referer('tapsi_import_control', '_ajax_nonce', false)) wp_send_json_error('توکن نامعتبر');

    $mode = $_POST['mode'] ?? '';
    if ($mode === 'start') {
        update_option('tapsi_import_log_tail', '');
        @unlink(tapsi_import_log_file_path());
        $debug_html = null;
        $diseases_or_error = tapsi_import_fetch_diseases_from_site($debug_html);
        if (is_wp_error($diseases_or_error)) {
            tapsi_import_log_append("خطا: " . $diseases_or_error->get_error_message());
            wp_send_json_error('خطا در دریافت لیست بیماری ها. لاگ را چک کنید.');
        }
        $diseases = [];
        foreach ($diseases_or_error as $it) {
            if (is_array($it) && !empty($it['name'])) {
                $diseases[] = ['name' => $it['name'], 'carousel' => $it['carousel'] ?? null];
            }
        }
        if (empty($diseases)) {
            tapsi_import_log_append("هیچ بیماری ای آماده ذخیره نبود.");
            wp_send_json_error('هیچ بیماری ای برای واردسازی پیدا نشد. لاگ را چک کنید.');
        }
        update_option('tapsi_import_diseases', $diseases);
        $status = [
            'disease_index' => 0,
            'page' => 1,
            'carouselId' => 60,
            'product_index' => 0,
            'paused' => false,
            'running' => true,
            'started_at' => current_time('mysql'),
        ];
        update_option('tapsi_import_status', $status);
        tapsi_import_log_append("شروع عملیات ایمپورت. تعداد بیماری ها: " . count($diseases));
        if (!wp_next_scheduled('tapsi_import_cron_runner')) {
            wp_schedule_event(time(), 'every10seconds', 'tapsi_import_cron_runner');
        }
        wp_send_json_success('عملیات شروع شد. وضعیت را در همین صفحه می‌بینی.');
    } elseif ($mode === 'pause') {
        $status = get_option('tapsi_import_status', []);
        if (empty($status)) wp_send_json_error('هیچ عملیاتی در حال اجرا نیست.');
        $status['paused'] = true;
        $status['running'] = false;
        $status['paused_at'] = current_time('mysql');
        update_option('tapsi_import_status', $status);
        tapsi_import_log_append("عملیات متوقف شد (pause).");
        wp_send_json_success('عملیات متوقف شد.');
    } elseif ($mode === 'resume') {
        $status = get_option('tapsi_import_status', []);
        if (empty($status)) wp_send_json_error('هیچ عملیاتی برای ادامه وجود ندارد.');
        $status['paused'] = false;
        $status['running'] = true;
        $status['resumed_at'] = current_time('mysql');
        update_option('tapsi_import_status', $status);
        tapsi_import_log_append("ادامه عملیات (resume) از نقطه ذخیره شده.");
        if (!wp_next_scheduled('tapsi_import_cron_runner')) {
            wp_schedule_event(time(), 'every10seconds', 'tapsi_import_cron_runner');
        }
        wp_send_json_success('ادامه عملیات فعال شد.');
    } else {
        wp_send_json_error('حالت نامعتبر');
    }
});

add_action('wp_ajax_tapsi_import_fetch_status', function () {
    if (!current_user_can('manage_options')) wp_send_json_error('دسترسی مجاز نیست');
    if (!check_ajax_referer('tapsi_import_fetch', '_ajax_nonce', false)) wp_send_json_error('توکن نامعتبر');
    $status = get_option('tapsi_import_status', []);
    $log = tapsi_import_log_read_tail();
    ob_start();
    if (empty($status)) echo 'هیچ عملیات فعالی وجود ندارد.';
    else {
        echo 'در حال اجرا: ' . (!empty($status['running']) ? 'بله' : 'خیر') . "\n";
        echo 'توقف: ' . (!empty($status['paused']) ? 'بله' : 'خیر') . "\n";
        echo 'شناسه بیماری در حال اجرا : ' . intval($status['disease_index']) . "\n";
        echo 'صفحه: ' . intval($status['page']) . "\n";
        echo 'شناسه دارو: ' . intval($status['product_index']) . "\n";
        if (!empty($status['started_at'])) echo 'شروع شده در : ' . esc_html($status['started_at']) . "\n";
        if (!empty($status['paused_at'])) echo 'توقف در: ' . esc_html($status['paused_at']) . "\n";
    }
    $status_html = ob_get_clean();
    wp_send_json_success(['status_html' => $status_html, 'log' => $log]);
});

add_action('wp_ajax_tapsi_import_clear_log', function () {
    if (!current_user_can('manage_options')) wp_send_json_error('دسترسی مجاز نیست');
    if (!check_ajax_referer('tapsi_import_clear', '_ajax_nonce', false)) wp_send_json_error('توکن نامعتبر');
    update_option('tapsi_import_log_tail', '');
    update_option('tapsi_import_status', []);
    @unlink(tapsi_import_log_file_path());
    wp_send_json_success('پاک شد');
});

// Cron schedule + runner

add_filter('cron_schedules', function ($schedules) {
    $schedules['every10seconds'] = ['interval' => 10, 'display' => 'هر ۱۰ ثانیه'];
    return $schedules;
});

add_action('tapsi_import_cron_runner', 'tapsi_import_run_async');

function tapsi_import_run_async() {
    $status = get_option('tapsi_import_status', []);
    $diseases = get_option('tapsi_import_diseases', []);
    if (empty($status) || empty($diseases)) return;
    if (!empty($status['paused'])) return;

    $max_products_per_run = 20;
    $processed = 0;

    $disease_index = max(0, intval($status['disease_index']));
    $page = max(1, intval($status['page']));
    $product_index = max(0, intval($status['product_index']));
    $total_diseases = count($diseases);

    // normalize name helper
    $normalize_name = function ($name) {
        $name = trim($name);
        $name = str_replace(["\xc2\xa0", "\u{00A0}", '–', '—'], [' ', ' ', '-', '-'], $name);
        $name = preg_replace('/\s+/u', ' ', $name);
        $name = preg_replace('/[\(\)]/u', '', $name);
        return $name;
    };

    for ($di = $disease_index; $di < $total_diseases; $di++) {
        $d_item = $diseases[$di];
        $diseaseName = $normalize_name($d_item['name'] ?? 'disease_' . $di);
        $carouselId = $d_item['carousel'] ?? (60 + $di);
        $status['carouselId'] = $carouselId;
        $status['disease_index'] = $di;
        update_option('tapsi_import_status', $status);

        // Ensure taxonomy exists
        $term = term_exists($diseaseName, 'AllDiseases');
        if ($term === 0 || $term === null) {
            $created = wp_insert_term($diseaseName, 'AllDiseases', ['slug' => sanitize_title($diseaseName)]);
            $term_id = (!is_wp_error($created) && !empty($created['term_id'])) ? intval($created['term_id']) : 0;
        } else {
            $term_id = is_array($term) ? intval($term['term_id'] ?? $term['term_taxonomy_id'] ?? 0) : intval($term);
        }

        $hasMore = true;
        $current_page = ($di === $disease_index) ? $page : 1;

        while ($hasMore) {
            $status = get_option('tapsi_import_status', []);
            if (!empty($status['paused'])) {
                $status['running'] = false;
                update_option('tapsi_import_status', $status);
                tapsi_import_log_append("Runner paused during disease_index={$di} page={$current_page}");
                return;
            }

            $apiUrl = "https://api.tapsidoctor.app/Promotion/GetProductCarousel?carouselId={$carouselId}&pageNumber={$current_page}";
            $resp = wp_remote_get($apiUrl, ['timeout' => 20, 'headers' => ['User-Agent' => 'Mozilla/5.0 (TapsiImport)']]);

            if (is_wp_error($resp)) {
                tapsi_import_log_append("GET carousel api error for carouselId={$carouselId} page={$current_page}: " . $resp->get_error_message());
                $hasMore = false;
                break;
            }

            $body = wp_remote_retrieve_body($resp);
            $data = json_decode($body, true);

            $results = [];
            if (!empty($data['queryResult']) && is_array($data['queryResult'])) $results = $data['queryResult'];
            elseif (!empty($data['items']) && is_array($data['items'])) $results = $data['items'];
            elseif (is_array($data) && isset($data[0]) && is_array($data[0])) $results = $data;

            if (empty($results)) {
                $hasMore = false;
                break;
            }

            foreach ($results as $pindex => $product) {
                if ($di === $disease_index && $current_page == $page && $pindex < $product_index) continue;

                // duplicate check
                $existing = tapsi_import_find_duplicate($product);
                if ($existing) {
                    tapsi_import_log_append("Skipping duplicate product for disease={$diseaseName} title=" . substr($product['productName'] ?? $product['name'] ?? 'NoName', 0, 80) . " existing_post_id={$existing}");
                    // update meta_data if changed
                    update_post_meta($existing, 'meta_data', $product);
                    continue;
                }

                $post_title = $product['productName'] ?? ($product['name'] ?? 'No Name');
                $post_content = $product['shortDescription'] ?? ($product['description'] ?? '');

                $post_id = wp_insert_post([
                    'post_type' => 'diseases_drugs',
                    'post_title' => wp_strip_all_tags($post_title),
                    'post_content' => wp_slash($post_content),
                    'post_status' => 'publish',
                ]);

                if (!is_wp_error($post_id) && $post_id) {
                    if ($term_id) wp_set_object_terms($post_id, $term_id, 'AllDiseases', true);
                    else wp_set_object_terms($post_id, $diseaseName, 'AllDiseases', true);

                    $prodId = $product['id'] ?? $product['productId'] ?? $product['recId'] ?? null;
                    if ($prodId) update_post_meta($post_id, 'tapsi_product_id', (string)$prodId);

                    update_post_meta($post_id, 'meta_data', $product);

                    // attach image (best-effort)
                    $image_url = $product['imageLink'] ?? $product['image'] ?? $product['productImage'] ?? $product['thumbnail'] ?? null;
                    if ($image_url) tapsi_import_attach_image_to_post($post_id, $image_url);

                    tapsi_import_log_append("Inserted post_id={$post_id} productName={$post_title} disease={$diseaseName}");
                } else {
                    tapsi_import_log_append("Failed to insert post for product: " . substr($post_title, 0, 120));
                }

                $processed++;
                $status['disease_index'] = $di;
                $status['page'] = $current_page;
                $status['product_index'] = $pindex + 1;
                update_option('tapsi_import_status', $status);

                if ($processed >= $max_products_per_run) return;
            }

            $current_page++;
            if ($current_page > 200) {
                tapsi_import_log_append('Too many pages, breaking');
                $hasMore = false;
                break;
            }
        }

        // reset product index for next disease
        $status['product_index'] = 0;
        update_option('tapsi_import_status', $status);
    }

    tapsi_import_log_append("Import finished. total_diseases={$total_diseases}");
    $status = get_option('tapsi_import_status', []);
    $status['running'] = false;
    $status['paused'] = false;
    update_option('tapsi_import_status', $status);
    wp_clear_scheduled_hook('tapsi_import_cron_runner');
}

// Activation / Deactivation

register_activation_hook(__FILE__, function () {
    if (!wp_next_scheduled('tapsi_import_cron_runner')) {
        wp_schedule_event(time(), 'every10seconds', 'tapsi_import_cron_runner');
    }
    update_option('tapsi_import_log_tail', '');
    update_option('tapsi_import_status', []);
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('tapsi_import_cron_runner');
});


// Shortcode: [show_drugs id="117699"]

function tapsi_show_drugs_shortcode($atts) {
    $atts = shortcode_atts([
        'id' => '',
    ], $atts, 'show_drugs');

    if (empty($atts['id'])) {
        return '<p>هیچ دارویی مشخص نشده است.</p>';
    }

	// make array with int values 
    $ids = array_map('intval', explode(',', $atts['id']));
	// remove empty items
    $ids = array_filter($ids);

    $out = '<div class="tapsi-drugs-list">';

    foreach ($ids as $pid) {
        // read meta_data
        $meta = get_post_meta($pid, 'meta_data', true);
        if (!is_array($meta)) continue;

        // get IRC
        $irc = $meta['irc'] ?? null;
        if (!$irc) continue;

        // Base Link (Tapsi.doctor)
        $link = "https://tapsi.doctor/app/product/supplement/" . $irc;

        // Drug title
        $title = get_the_title($pid);

        // drug img
        $thumb = '';
        $thumb_url = get_the_post_thumbnail_url($pid, 'medium');
        if ($thumb_url) {
            $thumb = '<img src="' . esc_url($thumb_url) . '" alt="' . esc_attr($title) . '" style="max-width:140px; border-radius:8px;">';
        }

        // خروجی هر آیتم
        $out .= '
        ' . $thumb . '
        <div class="tapsi-drug-item" style="margin-bottom:20px;">
            <a href="' . esc_url($link) . '" target="_blank" style="font-size:18px; font-weight:bold; display:block; margin-bottom:6px;">
                ' . esc_html($title) . '
            </a>
        </div>';
    }

    $out .= '</div>';
    return $out;
}
add_shortcode('show_drugs', 'tapsi_show_drugs_shortcode');