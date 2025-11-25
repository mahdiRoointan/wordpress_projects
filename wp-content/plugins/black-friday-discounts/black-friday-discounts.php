<?php
/**
 * Plugin Name: Black Friday Dynamic Discounts
 * Description: تخفیف مرحله‌ای بلک فرایدی با قابلیت داینامیک سازی از طریق پنل شخصی (حداقل 1 نوع تخفیف و حداکثر 10 نوع) اعداد وارد شده برحسب درصد بر روی محصولات اعمال میشوند.
 * Version: 1.0.0
 * Author: Sobelz
 * Plugin URI: https://sobelz.com
 * License: GPLv2 or later
 */


if (!defined('ABSPATH')) exit;

class BF_Dynamic_Discounts {
    // check discounts status - is activated or not
    const OPTION_KEY = 'bf_discounts_enabled';
    // discount types count
    const OPT_COUNT  = 'bf_discount_count';
    // all percentages
    const OPT_PERC   = 'bf_discount_percentages';

    private $default_percentages = [10,20,30];

    public function __construct() {
        // add discounts menu
        add_action('admin_menu', [$this,'admin_menu']);
        // when activation form submmited
        add_action('admin_post_bf_apply', [$this,'handle_apply']);
        // when deactivation form submmited
        add_action('admin_post_bf_deactivate', [$this,'handle_deactivate']);
        // when percentages activation form submmited
        add_action('admin_post_bf_save_settings', [$this,'handle_save_settings']);
        // when woocommerce want to calculate prices
        add_action('woocommerce_before_calculate_totals', [$this,'apply_discounts'],20);
        // showes discounts data in cart
        add_filter('woocommerce_cart_item_name', [$this,'display_discounted_rows'],10,3);
        // when plugin deactivate
        register_deactivation_hook(__FILE__, [$this,'on_deactivate']);
        // add js scripts
        add_action('wp_enqueue_scripts', [$this,'enqueue_scripts']);
    }

    // Admin 
    public function admin_menu() {
        add_menu_page('تخفیف بلک فرایدی',
        'تخفیف بلک فرایدی',
        'manage_woocommerce',
        'bf-discounts',
        [$this,'admin_page'],
        'dashicons-megaphone',
        56);
    }

    public function admin_page() {
        // check is active or not
        $enabled = get_option(self::OPTION_KEY,'no')==='yes';
        // get discount types count
        $count = (int) get_option(self::OPT_COUNT, 1);
        // validate min and max
        if ($count < 1) $count = 1;
        if ($count > 10) $count = 10;
        // set default value for percentages 
        $percentages = get_option(self::OPT_PERC, $this->default_percentages);
        //convert each array value to float for accepting float values
        $percentages = array_map('floatval', (array)$percentages);
        for ($i=0;$i<$count;$i++){
            if (!isset($percentages[$i])) $percentages[$i] = ($i+1)*10;
        }
        ?>
        <div class="wrap">
            <h1>تخفیف بلک فرایدی</h1>
            <p>با کلیک روی "اعمال تخفیفات"، کمپین فعال می‌شود و در سبد خرید کاربران تخفیف‌ها طبق الگوریتم اجرا می‌شود.</p>

            <!-- SETTINGS FORM (Option B location: under description, above apply buttons) -->
            <div class="bf-settings-card" style="margin:20px 0;padding:12px;border:1px solid #e1e1e1;background:#fff;">
                <h2 style="margin-top:0">تنظیمات انواع درصد تخفیف</h2>
                <form id="bf_settings_form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('bf_save_settings_nonce','bf_save_nonce'); ?>
                    <input type="hidden" name="action" value="bf_save_settings">
                    <table class="form-table">
                      <tr>
                        <th scope="row"><label for="bf_discount_count">تعداد انواع درصد تخفیف</label></th>
                        <td>
                          <input id="bf_discount_count" name="bf_discount_count" type="number"
                                 min="1" max="10" step="1" value="<?php echo esc_attr($count); ?>">
                          <!-- Quick-save button next to count input for better UX -->
                          <button id="bf_quick_save" type="button" class="button" style="margin-left:8px;">ذخیره</button>
                          <p class="description">حداقل 1، حداکثر 10 — پس از تغییر عدد، فیلدهای درصد ایجاد می‌شوند. اعشار پذیرفته می‌شود (مثلاً 12.5).</p>
                        </td>
                      </tr>
                    </table>

                    <div id="bf_percent_inputs_container">
                      <?php
                        for ($i = 0; $i < $count; $i++):
                          $val = isset($percentages[$i]) ? $percentages[$i] : (($i+1)*10);
                      ?>
                        <div class="bf-percent-row" style="margin-bottom:8px;display:flex;align-items:center;gap:8px;">
                          <label style="width:180px;">درصد تخفیف <?php echo $i+1; ?> :</label>
                          <input type="text" name="bf_discounts[]" class="bf-discount-input" value="<?php echo esc_attr($val); ?>" style="width:120px;padding:6px 8px;">
                          <span style="margin-left:6px;">%</span>
                        </div>
                      <?php endfor; ?>
                    </div>

                    <p class="submit">
                      <button type="submit" class="button button-primary">ذخیره تنظیمات درصدها</button>
                    </p>
                </form>
            </div>
            <!-- END SETTINGS FORM -->

            <?php if($enabled): ?>
                <p style="color:green"><strong>کمپین فعال است</strong></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-right:12px;">
                    <?php wp_nonce_field('bf_deactivate_nonce'); ?>
                    <input type="hidden" name="action" value="bf_deactivate">
                    <button class="button button-secondary" type="submit">غیرفعال‌سازی کمپین</button>
                </form>
            <?php else: ?>
                <p style="color:red"><strong>کمپین غیرفعال است</strong></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-right:12px;">
                    <?php wp_nonce_field('bf_apply_nonce'); ?>
                    <input type="hidden" name="action" value="bf_apply">
                    <button class="button button-primary" type="submit">اعمال تخفیفات</button>
                </form>
            <?php endif; ?>
        </div>

        <!-- Inline JS -->
        <script>
        (function(){
          document.addEventListener('DOMContentLoaded', function(){
            var container = document.getElementById('bf_percent_inputs_container');
            var countInput = document.getElementById('bf_discount_count');
            var quickSave = document.getElementById('bf_quick_save');
            var form = document.getElementById('bf_settings_form');

            function readExistingVals(){
              var nodes = container.querySelectorAll('input.bf-discount-input');
              var arr = [];
              nodes.forEach(function(n){ arr.push(n.value); });
              return arr;
            }

            function buildInputs(n, existingArr) {
              container.innerHTML = '';
              for (var i = 0; i < n; i++) {
                var row = document.createElement('div');
                row.className = 'bf-percent-row';
                row.style = 'margin-bottom:8px;display:flex;align-items:center;gap:8px;';
                var label = document.createElement('label');
                label.style = 'width:180px;';
                label.textContent = 'درصد تخفیف ' + (i+1) + ' :';
                var input = document.createElement('input');
                input.type = 'text';
                input.name = 'bf_discounts[]';
                input.className = 'bf-discount-input';
                input.style = 'width:120px;padding:6px 8px;';
                input.value = (existingArr && typeof existingArr[i] !== 'undefined') ? existingArr[i] : ((i+1)*10);
                var span = document.createElement('span');
                span.textContent = '%';
                span.style = 'margin-left:6px;';
                row.appendChild(label);
                row.appendChild(input);
                row.appendChild(span);
                container.appendChild(row);
              }
            }

            if (countInput) {
              countInput.addEventListener('change', function(){
                var v = parseInt(this.value, 10);
                if (isNaN(v)) v = 1;
                if (v < 1) v = 1;
                if (v > 10) v = 10;
                this.value = v;

                var existingVals = readExistingVals();
                buildInputs(v, existingVals);
              });
            }

            if (quickSave) {
              quickSave.addEventListener('click', function(){
                if (form) form.submit();
              });
            }
          });
        })();
        </script>
        <?php
    }

    public function handle_apply() {
        check_admin_referer('bf_apply_nonce');
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 'Error', array('response' => 403));
        update_option(self::OPTION_KEY,'yes');
        wp_safe_redirect(admin_url('admin.php?page=bf-discounts'));
        exit;
    }

    public function handle_deactivate() {
        check_admin_referer('bf_deactivate_nonce');
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 'Error', array('response' => 403));
        update_option(self::OPTION_KEY,'no');
        wp_safe_redirect(admin_url('admin.php?page=bf-discounts'));
        exit;
    }

    public function on_deactivate() {
        update_option(self::OPTION_KEY,'no');
    }

    public function handle_save_settings() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 'Error', array('response' => 403));
        if (!isset($_POST['bf_save_nonce']) || !wp_verify_nonce($_POST['bf_save_nonce'],'bf_save_settings_nonce')) {
            wp_die('Nonce verification failed', 'Error', array('response' => 403));
        }

        $map = array('۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٫'=>'.','،'=>',');
        $normalize = function($s) use($map){
            $s = trim($s);
            $s = strtr($s, $map);
            $s = str_replace(',', '.', $s);
            return $s;
        };

        $count = isset($_POST['bf_discount_count']) ? intval($_POST['bf_discount_count']) : 1;
        if ($count < 1) $count = 1;
        if ($count > 10) $count = 10;

        $incoming = isset($_POST['bf_discounts']) && is_array($_POST['bf_discounts']) ? $_POST['bf_discounts'] : array();
        $existing = get_option(self::OPT_PERC, $this->default_percentages);

        $final = array();
        for ($i=0;$i<$count;$i++){
            if (isset($incoming[$i]) && $incoming[$i] !== '') {
                $str = $normalize($incoming[$i]);
                $num = floatval($str);
                if ($num < 0) $num = 0;
                if ($num > 100) $num = 100;
                $final[$i] = $num;
            } elseif (isset($existing[$i])) {
                $final[$i] = floatval($existing[$i]);
            } else {
                $final[$i] = ($i+1)*10;
            }
        }

        if (count($final) < 1) {
            for ($i = count($final); $i < 1; $i++) $final[] = ($i+1)*10;
            $count = max($count, 1);
        }

        update_option(self::OPT_COUNT, $count);
        update_option(self::OPT_PERC, $final);

        $referer = wp_get_referer();
        if (!$referer) $referer = admin_url('admin.php?page=bf-discounts');
        wp_safe_redirect($referer);
        exit;
    }

    /* ---------------- Frontend Scripts ---------------- */
    public function enqueue_scripts() {
        if(function_exists('is_cart') && is_cart()){
            wp_enqueue_script(
                'wc-cart',
                WC()->plugin_url() . '/assets/js/frontend/cart.min.js',
                array('jquery'),
                isset(WC()->version) ? WC()->version : false,
                true
            );
        }
    }

    /* ---------------- Core Algorithm ---------------- */
    public function apply_discounts($cart) {
        if(is_admin() && !defined('DOING_AJAX')) return;
        if(did_action('woocommerce_before_calculate_totals')>1) return;

        $enabled = get_option(self::OPTION_KEY,'no')==='yes';
        if(!$enabled){
            $this->restore_prices($cart);
            return;
        }

        try{
            $this->process_cart($cart);
        }catch(Exception $e){
            if(function_exists('error_log')) error_log('BF Discounts Error: '.$e->getMessage());
        }
    }

    private function restore_prices($cart){
        foreach($cart->get_cart() as $key=>$item){
            if(isset($item['bf_orig_price'])){
                $item['data']->set_price($item['bf_orig_price']);
                $cart->cart_contents[$key]['data']=$item['data'];
            }
            if(isset($cart->cart_contents[$key]['bf_discounted_units'])){
                unset($cart->cart_contents[$key]['bf_discounted_units']);
            }
        }
    }

    private function process_cart($cart){
        $units=[];
        foreach($cart->get_cart() as $key=>$item){
            $qty=intval($item['quantity']);
            if($qty<=0) continue;

            $price=floatval($item['data']->get_price());
            if(!isset($item['bf_orig_price'])) $cart->cart_contents[$key]['bf_orig_price']=$price;

            for($i=0;$i<$qty;$i++){
                $units[]=['cart_key'=>$key,'price'=>$price,'product_id'=>$item['product_id']];
            }
        }

        if(empty($units)) {
            foreach($cart->get_cart() as $key=>$item){
                if(isset($cart->cart_contents[$key]['bf_discounted_units'])){
                    unset($cart->cart_contents[$key]['bf_discounted_units']);
                }
            }
            return;
        }

        $percents = get_option(self::OPT_PERC, $this->default_percentages);
        $percents = array_map('floatval', (array)$percents);
        if (empty($percents)) $percents = $this->default_percentages;

        // sort descending (highest -> lowest)
        rsort($percents, SORT_NUMERIC);

        // decimals array (parallel to percents) for calculations
        $decimals = array_map(function($p){ return floatval($p) / 100.0; }, $percents);
        $numPercents = count($decimals);

        $unit_discounts=[];
        foreach($cart->get_cart() as $key=>$item) $unit_discounts[$key]=[];

        $remaining = $units;
        $assign_seq = 0;

        while(count($remaining) > 0){
            $remainingCount = count($remaining);

            $groupSize = $numPercents;
            if ($groupSize > $remainingCount) $groupSize = $remainingCount;

            $startIndex = ($groupSize < $numPercents) ? ($numPercents - $groupSize) : 0;

            // sort remaining by price ascending (cheapest first)
            usort($remaining, function($a,$b){ return $a['price'] <=> $b['price']; });

            $assign = [];
            for($i=0;$i<$groupSize;$i++){
                $percent_decimal = $decimals[$startIndex + $i];
                $percent_value = round($percent_decimal * 100, 6);

                if ($i == $groupSize - 1){
                    $sel = array_pop($remaining);
                } else {
                    $sel = array_shift($remaining);
                }

                $assign[] = ['unit' => $sel, 'discount_decimal' => $percent_decimal, 'discount_percent' => $percent_value];
            }

            foreach($assign as $a){
                $ck = $a['unit']['cart_key'];
                $base = $a['unit']['price'];
                $d_decimal = $a['discount_decimal'];
                $percent_for_display = $a['discount_percent'];

                $new = round($base * (1 - $d_decimal), 0);
                if ($new < 0) $new = 0;

                $unit_discounts[$ck][] = [
                    'price'   => $new,
                    'percent' => $percent_for_display,
                    'seq'     => $assign_seq
                ];

                $assign_seq++;
            }
        }

        // set final prices per cart item (average of unit prices)
        foreach($cart->get_cart() as $key=>$item){
            if(!isset($unit_discounts[$key]) || count($unit_discounts[$key])===0){
                if(isset($cart->cart_contents[$key]['bf_discounted_units'])){
                    unset($cart->cart_contents[$key]['bf_discounted_units']);
                }
                continue;
            }

            $units_for_item = $unit_discounts[$key];
            usort($units_for_item, function($a, $b){ return $a['seq'] <=> $b['seq']; });

            $ui_units = array_map(function($u){
                return [
                    'price'   => $u['price'],
                    'percent' => $u['percent']
                ];
            }, $units_for_item);

            $cart->cart_contents[$key]['bf_discounted_units'] = $ui_units;

            $total_price = array_sum(array_column($units_for_item,'price'));
            $count_units = count($units_for_item);
            if($count_units > 0){
                $avg_price = $total_price / $count_units;
                $item['data']->set_price($avg_price);
                $cart->cart_contents[$key]['data'] = $item['data'];
            }
        }
    }

    // show in cart
    public function display_discounted_rows($name,$item,$key){
        if(!isset($item['bf_discounted_units'])) return $name;

        $html='<div>'.$name.'</div>';
        $orig_price = isset($item['bf_orig_price']) ? $item['bf_orig_price'] : '';
        if ($orig_price !== '') {
            $html.='<div style="text-decoration:line-through;color:#888;">'.wc_price($orig_price).'</div>';
        }

        $count=1;
        foreach($item['bf_discounted_units'] as $unit){
            $ord=$this->ordinal($count);
            $pct = (float)$unit['percent'];
            $pct_str = (floor($pct) == $pct) ? number_format($pct,0) : rtrim(rtrim(number_format($pct,2,'.',''),'0'),'.');
            $html.='<div style="margin-left:10px;">'.$pct_str.'% تخفیف برای خرید '.$ord.' | قیمت جدید: '.wc_price($unit['price']).'</div>';
            $count++;
        }

        return $html;
    }

    private function ordinal($number){
        $map=[1=>'اول',2=>'دوم',3=>'سوم',4=>'چهارم',5=>'پنجم',6=>'ششم',7=>'هفتم',8=>'هشتم',9=>'نهم',10=>'دهم'];
        return isset($map[$number])?$map[$number]:$number.'ام';
    }
}

new BF_Dynamic_Discounts();