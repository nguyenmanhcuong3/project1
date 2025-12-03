<?php
/**
 * Plugin Name: Woo VTPost Tracking
 * Description: Viettel Post (VTPost) integration for WooCommerce: automatic login -> owner connect, create shipment, track status, webhook, and customer-facing tracking.
 * Version: 1.1.0
 * Author: Miku
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 */

if (!defined('ABSPATH')) exit; // Exit if accessed directly

class Woo_VTPost_Tracking {
    private $last_url = '';
	/* ===== Options ===== */
	const OPT_GROUP         = 'woo_vtpost_tracking';
	const OPT_BASE_URL      = 'base_url';          // https://partner.viettelpost.vn
	const OPT_PARTNER_EMAIL = 'partner_email';     // login username (email or phone per your account)
	const OPT_PARTNER_PASS  = 'partner_password';  // login password
	const OPT_WEBHOOK_SECRET= 'webhook_secret';

	/* Transient keys (cache token) */
	const TRANSIENT_TOKEN   = 'woo_vtpost_token';
	const TRANSIENT_TOKEN_TTL = 60 * 60; // 60 minutes (adjust if VTPost token TTL differs)

	/* Order metas */
	const ORDER_META_TRACKING = '_vtpost_tracking_code';
	const ORDER_META_STATUS   = '_vtpost_tracking_status';
	const ORDER_META_HISTORY  = '_vtpost_tracking_history';

	/* API paths (can be filtered if VTPost changes) */
	const PATH_PRICE = '/v2/order/price';
	const PATH_LOGIN          = '/v2/user/Login';
	const PATH_OWNER_REGISTER = '/v2/user/ownerRegister'; // POST (requires token)
	const PATH_OWNER_CONNECT  = '/v2/user/ownerconnect';  // POST (requires token)
	const PATH_ORDER_CREATE   = '/v2/order/create';       // POST (requires token)
	const PATH_ORDER_GET      = '/v2/order/getOrder';     // GET  (requires token) ?ORDER_NUMBER=xxx
	// Optional printing link etc. can be added later

	public function __construct(){
		// Settings UI
		add_action('admin_init',  [$this, 'register_settings']);
		add_action('admin_menu',  [$this, 'add_settings_page']);

		// Order admin UI
		add_action('add_meta_boxes', [$this, 'add_order_metabox']);
        // Hiển thị ngay dưới phần Giao hàng
        add_action('woocommerce_admin_order_data_after_shipping_address', [$this, 'render_order_box_under_shipping']);

		// AJAX admin actions
		add_action('wp_ajax_vtpost_admin_login',        [$this, 'ajax_admin_login']);
		add_action('wp_ajax_vtpost_owner_connect',      [$this, 'ajax_owner_connect']);
		add_action('wp_ajax_vtpost_create_shipment',    [$this, 'ajax_create_shipment']);
		add_action('wp_ajax_vtpost_sync_status',        [$this, 'ajax_sync_status']);
		add_action('wp_ajax_vtpost_client_connect',      [$this, 'ajax_client_connect']);


		// Frontend
		add_action('woocommerce_order_details_after_order_table', [$this, 'show_tracking_on_order_page']);
		add_filter('woocommerce_email_order_meta_fields', [$this, 'add_tracking_to_emails'], 10, 3);
		add_shortcode('vtpost_tracking', [$this, 'shortcode_tracking']);
		
        add_action('woocommerce_after_account_orders', [$this, 'render_account_shipping_timeline']);
		// Webhook endpoint
		add_action('init', function(){
			if (isset($_GET['vtpost-webhook'])) { $this->handle_webhook(); exit; }
		});
	}

	/* ===== Settings ===== */
	public function register_settings(){
		register_setting(self::OPT_GROUP, self::OPT_GROUP);

		add_settings_section('vtpost_api', __('VTPost API', 'woo-vtpost'), function(){
			echo '<p>'.esc_html__('Điền URL cổng đối tác và thông tin đăng nhập tài khoản đối tác của bạn.', 'woo-vtpost').'</p>';
		}, self::OPT_GROUP);

		add_settings_field(self::OPT_BASE_URL, __('API Base URL', 'woo-vtpost'), function(){
			$value = esc_attr($this->get_option(self::OPT_BASE_URL, 'https://partner.viettelpost.vn'));
			echo '<input type="text" class="regular-text" name="'.self::OPT_GROUP.'['.self::OPT_BASE_URL.']" value="'.$value.'" placeholder="https://partner.viettelpost.vn" />';
		}, self::OPT_GROUP, 'vtpost_api');

		add_settings_field(self::OPT_PARTNER_EMAIL, __('USERNAME (Email/số ĐT)', 'woo-vtpost'), function(){
			$value = esc_attr($this->get_option(self::OPT_PARTNER_EMAIL));
			echo '<input type="text" class="regular-text" name="'.self::OPT_GROUP.'['.self::OPT_PARTNER_EMAIL.']" value="'.$value.'" />';
		}, self::OPT_GROUP, 'vtpost_api');

		add_settings_field(self::OPT_PARTNER_PASS, __('PASSWORD', 'woo-vtpost'), function(){
			$value = esc_attr($this->get_option(self::OPT_PARTNER_PASS));
			echo '<input type="password" class="regular-text" name="'.self::OPT_GROUP.'['.self::OPT_PARTNER_PASS.']" value="'.$value.'" autocomplete="new-password" />';
		}, self::OPT_GROUP, 'vtpost_api');

		add_settings_field(self::OPT_WEBHOOK_SECRET, __('Webhook Secret', 'woo-vtpost'), function(){
			$value = esc_attr($this->get_option(self::OPT_WEBHOOK_SECRET));
			echo '<input type="text" class="regular-text" name="'.self::OPT_GROUP.'['.self::OPT_WEBHOOK_SECRET.']" value="'.$value.'" placeholder="set-a-random-string" />';
		}, self::OPT_GROUP, 'vtpost_api');
	}

	public function add_settings_page(){
		add_submenu_page('woocommerce', 'VTPost Tracking', 'VTPost Tracking', 'manage_woocommerce', 'woo-vtpost-tracking', [$this, 'render_settings_page']);
	}

	public function render_settings_page(){
  echo '<div class="wrap"><h1>VTPost Tracking</h1><form method="post" action="options.php">';
  settings_fields(self::OPT_GROUP);
  do_settings_sections(self::OPT_GROUP);
  submit_button();
  echo '</form>';

  // ===== Nút thao tác nhanh + khung hiện JSON =====
  echo '<hr/><h2>Thao tác nhanh</h2>';
  echo '<p>
          <button class="button" id="vtpost_do_login">Đăng nhập & lấy token</button>
          <button class="button" id="vtpost_owner_connect">Owner connect</button>
        </p>
        <pre id="vtpost_login_result" style="background:#111;color:#0f0;padding:8px;max-height:220px;overflow:auto"></pre>';
  echo '<p style="margin-top:8px">
        <strong>Kết nối máy khách (Owner)</strong><br>
        <input type="text" id="vtpost_owner_user" placeholder="Owner USERNAME" style="min-width:260px" />
        <input type="password" id="vtpost_owner_pass" placeholder="Owner PASSWORD" style="min-width:220px" />
        <button class="button" id="vtpost_client_connect">Kết nối máy khách</button>
      </p>';


  // ===== Script không phụ thuộc jQuery =====
  echo '<script>
document.addEventListener("DOMContentLoaded", function(){
  var btnLogin   = document.getElementById("vtpost_do_login");
  var btnConnect = document.getElementById("vtpost_owner_connect");
  var box        = document.getElementById("vtpost_login_result");

  function call(action, btn){
    if(!btn) return;
    btn.disabled = true;
    fetch(ajaxurl, {
      method: "POST",
      headers: {"Content-Type":"application/x-www-form-urlencoded"},
      body: "action="+encodeURIComponent(action)
    }).then(r=>r.json()).then(function(r){
      box.textContent = JSON.stringify(r, null, 2);
      btn.disabled = false;
    }).catch(function(e){
      box.textContent = "ERROR: " + e;
      btn.disabled = false;
    });
  }

  if(btnLogin)   btnLogin.addEventListener("click",   function(e){ e.preventDefault(); call("vtpost_admin_login", this); });
  if(btnConnect) btnConnect.addEventListener("click", function(e){ e.preventDefault(); call("vtpost_owner_connect", this); });
});
    var btnClient = document.getElementById("vtpost_client_connect");
  if(btnClient){
    btnClient.addEventListener("click", function(e){
      e.preventDefault();
      var box  = document.getElementById("vtpost_login_result");
      var user = document.getElementById("vtpost_owner_user").value || "";
      var pass = document.getElementById("vtpost_owner_pass").value || "";

      btnClient.disabled = true;
      fetch(ajaxurl, {
        method: "POST",
        headers: {"Content-Type":"application/x-www-form-urlencoded"},
        body: new URLSearchParams({
          action: "vtpost_client_connect",
          owner_user: user,
          owner_pass: pass
        }).toString()
      }).then(r=>r.json()).then(function(r){
        box.textContent = JSON.stringify(r, null, 2);
        btnClient.disabled = false;
      }).catch(function(e){
        box.textContent = "ERROR: " + e;
        btnClient.disabled = false;
      });
    });
  }

</script>';

  // Hướng dẫn
  echo '<hr/><h2>Hướng dẫn luồng chuẩn VTPost</h2><ol>
          <li>Login: <code>'.esc_html(self::PATH_LOGIN).'</code></li>
          <li>Owner register (nếu cần): <code>'.esc_html(self::PATH_OWNER_REGISTER).'</code></li>
          <li>Owner connect: <code>'.esc_html(self::PATH_OWNER_CONNECT).'</code></li>
          <li>Tạo vận đơn: <code>'.esc_html(self::PATH_ORDER_CREATE).'</code></li>
          <li>Tra cứu: <code>'.esc_html(self::PATH_ORDER_GET).'</code></li>
          <li>Webhook: <code>'.esc_html(home_url("/?vtpost-webhook=1")).'</code></li>
        </ol></div>';
}


	private function get_option($key, $default=''){
		$opts = get_option(self::OPT_GROUP, []);
		return isset($opts[$key]) ? $opts[$key] : $default;
	}

	/* ===== Admin metabox on order ===== */
	public function add_order_metabox(){
		add_meta_box('vtpost_tracking', 'VTPost Tracking', [$this, 'render_order_metabox'], 'shop_order', 'side', 'high');
	}

	public function render_order_metabox($post){
    $order   = wc_get_order($post->ID);
    $code    = get_post_meta($post->ID, self::ORDER_META_TRACKING, true);
    $status  = get_post_meta($post->ID, self::ORDER_META_STATUS, true);
    $history = get_post_meta($post->ID, self::ORDER_META_HISTORY, true);

    // Nếu meta lịch sử là JSON string cũ -> decode
    if (is_string($history) && $history !== '') {
        $tmp = json_decode($history, true);
        if (is_array($tmp)) $history = $tmp;
    }
    if (!is_array($history)) $history = [];

    // Nếu đã có mã VTPost nhưng history chưa có -> thêm 1 mốc "Tạo đơn hàng"
    if ($code && empty($history)) {
        $dt   = $order->get_date_created();
        $when = $dt ? $dt->date_i18n('Y-m-d H:i') : current_time('mysql');
        $history[] = [
            'time'  => $when,
            'title' => 'Tạo đơn hàng',
            'note'  => 'Đã tạo vận đơn VTPost.',
        ];
    }
    ?>
    <p>
        <label><strong><?php _e('Mã vận đơn VTPost:', 'woo-vtpost'); ?></strong></label>
        <input type="text" id="vtpost_tracking_code" class="widefat"
               value="<?php echo esc_attr($code); ?>" placeholder="EX: VT123456789"/>
    </p>
    <p>
        <button type="button" class="button" id="vtpost_save_code"><?php _e('Lưu mã', 'woo-vtpost'); ?></button>
        <button type="button" class="button" id="vtpost_create_shipment"><?php _e('Tạo vận đơn VTPost', 'woo-vtpost'); ?></button>
        <button type="button" class="button" id="vtpost_sync_status"><?php _e('Đồng bộ trạng thái', 'woo-vtpost'); ?></button>
    </p>

    <?php if ($status): ?>
        <p><strong><?php _e('Trạng thái gần nhất:', 'woo-vtpost'); ?></strong> <?php echo esc_html($status); ?></p>
    <?php endif; ?>

    <?php if (!empty($history)): ?>
        <div style="max-height:160px; overflow:auto; border:1px solid #eee; padding:6px; background:#fafafa">
            <?php
            foreach (array_reverse($history) as $row) {
                $time  = $row['time']  ?? '';
                $title = $row['title'] ?? ($row['status'] ?? ''); // hỗ trợ dữ liệu cũ
                $note  = $row['note']  ?? ($row['desc']   ?? ''); // hỗ trợ dữ liệu cũ
                echo '<div><code>'.esc_html($time).'</code> — <strong>'.esc_html($title).'</strong> '.esc_html($note).'</div>';
            }
            ?>
        </div>
    <?php endif; ?>

    <script>(function($){
      const orderId = <?php echo (int)$post->ID; ?>;
      function call(action, extra){
        extra = extra || {};
        extra.action   = action;
        extra.order_id = orderId;
        return $.ajax({
          url: ajaxurl,
          type: 'POST',
          data: extra,
          dataType: 'json'
        })
        .done(function(r){
          if (r && r.success){
            alert(r.data && r.data.msg ? r.data.msg : 'Done');
            if (r.data && r.data.code) $('#vtpost_tracking_code').val(r.data.code);
            location.reload();
          } else {
            alert('Error: ' + (r && r.data && r.data.msg ? r.data.msg : 'Unknown'));
          }
        })
        .fail(function(xhr){
          alert('AJAX ' + xhr.status + ':\n' + (xhr.responseText||'').slice(0,1200));
          console.error(xhr.responseText);
        });
      }
      $('#vtpost_save_code').on('click', function(){
        call('vtpost_sync_status', { code: $('#vtpost_tracking_code').val(), save_only: 1 });
      });
      $('#vtpost_create_shipment').on('click', function(){
        call('vtpost_create_shipment', {});
      });
      $('#vtpost_sync_status').on('click', function(){
        call('vtpost_sync_status', { code: $('#vtpost_tracking_code').val() });
      });
    })(jQuery);</script>
    <?php
}

	public function render_order_box_under_shipping($order){
    $order_id = $order->get_id();
    $code     = get_post_meta($order_id, self::ORDER_META_TRACKING, true);
    $status   = get_post_meta($order_id, self::ORDER_META_STATUS, true);
    $history  = get_post_meta($order_id, self::ORDER_META_HISTORY, true);
    if(!is_array($history)) $history = [];

    echo '<div class="vtpost-tracking-box" style="margin-top:10px;padding:10px;border:1px solid #ddd;background:#f9f9f9">';
    echo '<h4>VTPost Tracking</h4>';
    echo '<p><input type="text" id="vtpost_code_'.$order_id.'" value="'.esc_attr($code).'" placeholder="Mã vận đơn" style="width:100%"/></p>';
    echo '<p>';
    echo '<button type="button" class="button" id="vtpost_save_'.$order_id.'">Lưu mã</button> ';
    echo '<button type="button" class="button" id="vtpost_create_'.$order_id.'">Tạo vận đơn VTPost</button> ';
    echo '<button type="button" class="button" id="vtpost_sync_'.$order_id.'">Đồng bộ trạng thái</button>';
    echo '</p>';

    if($status) echo '<p><strong>Trạng thái:</strong> '.esc_html($status).'</p>';

    if($history){
        echo '<div style="max-height:120px;overflow:auto;border:1px solid #eee;padding:6px;background:#fff">';
        foreach(array_reverse($history) as $row){
            echo '<div><code>'.esc_html($row['time']).'</code> — <strong>'.esc_html($row['status']).'</strong> '.esc_html($row['desc']).'</div>';
        }
        echo '</div>';
    }

    ?>
    <script>
    (function(){
      const oid = <?php echo (int)$order_id; ?>;
      const codeEl = document.getElementById('vtpost_code_'+oid);
      function post(action, extra, cb){
        const params = new URLSearchParams(Object.assign({action:action, order_id:oid}, extra||{}));
        fetch(ajaxurl, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:params.toString()})
          .then(r=>r.json()).then(cb);
      }
      document.getElementById('vtpost_save_'+oid).addEventListener('click', function(){
        post('vtpost_sync_status',{code:codeEl.value,save_only:1},r=>alert(r.data?r.data.msg:'Saved'));
      });
      document.getElementById('vtpost_create_'+oid).addEventListener('click', function(){
        post('vtpost_create_shipment',{},r=>{
          if(r.success){ if(r.data && r.data.code){ codeEl.value=r.data.code; } alert(r.data.msg||'Created'); location.reload();}
          else alert(r.data?r.data.msg:'Error');
        });
      });
      document.getElementById('vtpost_sync_'+oid).addEventListener('click', function(){
        post('vtpost_sync_status',{code:codeEl.value},r=>{alert(r.data?r.data.msg:'Synced'); location.reload();});
      });
    })();
    </script>
    <?php
    echo '</div>';
}


	/* ===== AJAX: login & owner connect ===== */
	public function ajax_admin_login(){ if(!current_user_can('manage_woocommerce')) wp_send_json_error(['msg'=>'Permission denied']); $res=$this->login(true); is_wp_error($res)?wp_send_json_error(['msg'=>$res->get_error_message()]):wp_send_json_success(['msg'=>'Logged in','token'=>$res]); }
	public function ajax_owner_connect(){ if(!current_user_can('manage_woocommerce')) wp_send_json_error(['msg'=>'Permission denied']); $res=$this->owner_connect(); is_wp_error($res)?wp_send_json_error(['msg'=>$res->get_error_message(),'raw'=>$res->get_error_data()]):wp_send_json_success(['msg'=>'Owner connected','raw'=>$res]); }

	/* ===== AJAX: create & sync ===== */
	// Thử lần lượt nhiều biến thể (create|createOrder) × (Token|Bearer)
private function vtpost_try_create(array $payload, string $token, WC_Order $order) {
	$base = rtrim($this->get_option(self::OPT_BASE_URL, 'https://partner.viettelpost.vn'), '/');

	$variants = [
		// 1) /v2/order/create + Token
		[
			'url'     => $base . '/v2/order/create',
			'headers' => [
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'Token'        => $token,
			],
		],
		// 2) /v2/order/create + Authorization: Bearer
		[
			'url'     => $base . '/v2/order/create',
			'headers' => [
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			],
		],
		// 3) /v2/order/createOrder + Token
		[
			'url'     => $base . '/v2/order/createOrder',
			'headers' => [
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'Token'        => $token,
			],
		],
		// 4) /v2/order/createOrder + Authorization: Bearer
		[
			'url'     => $base . '/v2/order/createOrder',
			'headers' => [
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			],
		],
	];

	$last = null;

	foreach ($variants as $v) {
		$res = wp_remote_post($v['url'], [
			'headers' => $v['headers'],
			'body'    => wp_json_encode($payload),
			'timeout' => 20,
		]);
		$last = $res;

		if (!is_wp_error($res)) {
			$code = (int) wp_remote_retrieve_response_code($res);
			if (in_array($code, [200, 201], true)) {
				return $res; // thành công
			}
		}
	}

	return $last ?: new WP_Error('vtpost', 'Create order failed without response');
}


public function ajax_create_shipment(){
    try{
        if ( ! current_user_can('edit_shop_orders') ) {
            wp_send_json_error(['msg'=>'Permission denied']);
        }

        $order_id = (int)($_POST['order_id'] ?? 0);
        $order    = wc_get_order($order_id);
        if(!$order){
            wp_send_json_error(['msg'=>'Order not found']);
        }

        // Lấy token
        $token = $this->get_token();
        if(is_wp_error($token)){
            wp_send_json_error(['msg'=>$token->get_error_message()]);
        }

        // Gom tên SP + khối lượng (gram)
        $names = [];
        $wg    = 0;
        $unit  = get_option('woocommerce_weight_unit','kg');
        foreach($order->get_items() as $it){
            $names[] = $it->get_name();
            $p = $it->get_product();
            $w = $p ? (float)$p->get_weight() : 0.1;
            if ($w <= 0) $w = 0.1;
            $wg += ($unit==='g' ? $w : $w*1000) * (int)$it->get_quantity();
        }
        if (empty($names)) $names = ['Đơn hàng #'.$order->get_order_number()];
        $wg = max(100, (int)$wg);

        // COD nếu phương thức là COD
        $cod = ($order->get_payment_method()==='cod') ? (float)$order->get_total() : 0.0;

        /* ----------------- Người nhận: luôn có tên/phone/address ----------------- */
        // Tên: ưu tiên shipping -> billing -> company -> display_name -> fallback
        $to_first = $order->get_shipping_first_name();
        $to_last  = $order->get_shipping_last_name();
        if (!$to_first && !$to_last){
            $to_first = $order->get_billing_first_name();
            $to_last  = $order->get_billing_last_name();
        }
        $to_name = trim($to_first.' '.$to_last);

        if ($to_name === '') {
            $to_name = (string) $order->get_billing_company();
        }
        if ($to_name === '' && ($u = $order->get_user())){
            $to_name = $u->display_name ?: $u->user_login;
        }
        if ($to_name === '') {
            $to_name = 'Khách hàng';
        }

        // SĐT: shipping -> billing -> meta
        $to_phone = $order->get_shipping_phone()
                 ?: $order->get_billing_phone()
                 ?: (string) get_post_meta($order->get_id(), '_billing_phone', true);

        // Email (không bắt buộc nhưng nên có)
        $to_email = $order->get_billing_email() ?: '';

        // Địa chỉ: shipping -> billing
        $to_addr  = trim(
            ($order->get_shipping_address_1() ?: $order->get_billing_address_1()) . ' ' .
            ($order->get_shipping_address_2() ?: $order->get_billing_address_2()) . ' ' .
            ($order->get_shipping_city()     ?: $order->get_billing_city())
        );

        // Địa danh (nếu trước đó bạn đã lưu)
        $pid = (int) get_post_meta($order_id,'_vtpost_ship_province_id', true);
        $did = (int) get_post_meta($order_id,'_vtpost_ship_district_id', true);
        $wid = (int) get_post_meta($order_id,'_vtpost_ship_ward_id', true);

        $base = rtrim($this->get_option(self::OPT_BASE_URL,'https://partner.viettelpost.vn'), '/');

        /* --------- B1: /v2/order/price -> lấy SERVICE_CODE (ORDER_SERVICE) --------- */
        $service_code = '';
        $price_payload = [
            'PRODUCT_WEIGHT'   => $wg,
            'PRODUCT_PRICE'    => (float)$order->get_total(),
            'MONEY_COLLECTION' => $cod,
        ];
        if ($pid) $price_payload['RECEIVER_PROVINCE'] = $pid;
        if ($did) $price_payload['RECEIVER_DISTRICT'] = $did;
        if ($wid) $price_payload['RECEIVER_WARD']     = $wid;

        $price_res = wp_remote_post($base . self::PATH_PRICE, [
            'headers' => ['Accept'=>'application/json','Content-Type'=>'application/json','Token'=>$token],
            'body'    => wp_json_encode($price_payload),
            'timeout' => 20,
        ]);
        if (!is_wp_error($price_res)){
            $ph = (int) wp_remote_retrieve_response_code($price_res);
            $pb = wp_remote_retrieve_body($price_res);
            if (in_array($ph, [200,201], true)){
                $pj = json_decode($pb, true);
                if (!empty($pj['data'][0])) {
                    $service_code = $pj['data'][0]['SERVICE_CODE'] ?? ($pj['data'][0]['SERVICE_ID'] ?? '');
                } elseif (!empty($pj['data'])) {
                    $service_code = $pj['data']['SERVICE_CODE'] ?? ($pj['data']['SERVICE_ID'] ?? '');
                }
            } else {
                $order->add_order_note('VTPost price HTTP '.$ph.' raw: '.substr($pb,0,800));
            }
        }
        if (!$service_code) $service_code = 'VHT'; // bạn có thể đổi default theo tài khoản

        /* --------------------- B2: Payload tạo vận đơn --------------------- */
        $payload = [
            'ORDER_NUMBER'      => $order->get_order_number(),
            'ORDER_SERVICE'     => $service_code,

            'SENDER_FULLNAME'   => get_bloginfo('name'),
            'SENDER_ADDRESS'    => trim(get_option('woocommerce_store_address').' '.get_option('woocommerce_store_city')),
            'SENDER_PHONE'      => get_option('woocommerce_store_phone', $this->get_option(self::OPT_PARTNER_EMAIL)),

            // Người nhận (đã đảm bảo không rỗng)
            'RECEIVER_FULLNAME' => $to_name,
            'RECEIVER_PHONE'    => $to_phone,
            'RECEIVER_ADDRESS'  => $to_addr,
            'RECEIVER_EMAIL'    => $to_email, // thêm cho chắc

            'PRODUCT_NAME'      => implode(', ', $names),
            'PRODUCT_WEIGHT'    => $wg,
            'PRODUCT_PRICE'     => (float)$order->get_total(),
            'MONEY_COLLECTION'  => $cod,
            'ORDER_PAYMENT'     => 1,
            'PRODUCT_TYPE'      => 'HH',
            'ORDER_NOTE'        => 'Đơn #'.$order->get_order_number(),
        ];
        if ($pid) $payload['RECEIVER_PROVINCE'] = $pid;
        if ($did) $payload['RECEIVER_DISTRICT'] = $did;
        if ($wid) $payload['RECEIVER_WARD']     = $wid;

        /* ---- B3: Fallback endpoint – thử nhiều path thường gặp ---- */
        $paths = [
            self::PATH_ORDER_CREATE,   // /v2/order/create
            '/v2/order/insert',
            '/v2/order/createOrder',
        ];
        $attempts_log = [];
        $ok   = false;
        $code = '';
        $last_body = null;

        foreach ($paths as $p){
            $res = wp_remote_post($base.$p, [
                'headers' => ['Accept'=>'application/json','Content-Type'=>'application/json','Token'=>$token],
                'body'    => wp_json_encode($payload),
                'timeout' => 20,
            ]);

            if (is_wp_error($res)){
                $attempts_log[] = ['path'=>$p, 'error'=>$res->get_error_message()];
                continue;
            }

            $h = (int) wp_remote_retrieve_response_code($res);
            $b = wp_remote_retrieve_body($res);

            if (in_array($h, [200,201], true)){
                $j = json_decode($b, true);
                $code = $j['data']['ORDER_NUMBER']
                     ?? ($j['data']['TRACKING_CODE'] ?? ($j['ORDER_NUMBER'] ?? ''));
                if ($code){
                    $ok        = true;
                    $last_body = $j;
                    break;
                }
                $attempts_log[] = ['path'=>$p, 'code'=>$h, 'body'=>mb_substr($b,0,800)];
            } else {
                $attempts_log[] = ['path'=>$p, 'code'=>$h, 'body'=>mb_substr($b,0,800)];
            }
        }

        if (!$ok){
            $order->add_order_note('VTPost create failed. Tries: '.wp_json_encode($attempts_log, JSON_UNESCAPED_UNICODE));
            wp_send_json_error(['msg'=>'Tạo vận đơn thất bại (404/không tìm thấy endpoint?)','raw'=>$attempts_log]);
        }

        // Lưu mã vận đơn
        update_post_meta($order_id, self::ORDER_META_TRACKING, sanitize_text_field($code));
        $order->add_order_note('VTPost: tạo vận đơn thành công. Mã: '.$code);
        
        // Ghi trạng thái & 1 mốc "Đã tạo đơn" để timeline có dữ liệu ngay
update_post_meta($order_id, self::ORDER_META_STATUS, 'Tạo đơn hàng');

$history_now = get_post_meta($order_id, self::ORDER_META_HISTORY, true);
if (!is_array($history_now)) $history_now = [];

$when = date_i18n('Y-m-d H:i', current_time('timestamp'));
$history_now[] = [
    'time'  => $when,
    'title' => 'Tạo đơn hàng',
    'note'  => 'Đã tạo vận đơn VTPost.',
];
update_post_meta($order_id, self::ORDER_META_HISTORY, $history_now);


        
        wp_send_json_success(['msg'=>'Created shipment successfully', 'code'=>$code, 'raw'=>$last_body]);

    } catch (Throwable $e){
        error_log('VTPost create fatal: '.$e->getMessage().' @'.$e->getFile().':'.$e->getLine());
        wp_send_json_error(['msg'=>'Fatal: '.$e->getMessage()]);
    }
}





	public function ajax_sync_status(){
		if(!current_user_can('edit_shop_orders')) wp_send_json_error(['msg'=>'Permission denied']);
		$order_id = (int)($_POST['order_id'] ?? 0); $code = sanitize_text_field($_POST['code'] ?? ''); $save_only = !empty($_POST['save_only']);
		if(!$order_id) wp_send_json_error(['msg'=>'Order ID missing']);
		if($save_only){ update_post_meta($order_id, self::ORDER_META_TRACKING, $code); wp_send_json_success(['msg'=>'Saved']); }
		if(!$code) wp_send_json_error(['msg'=>'Tracking code empty']);
		$token = $this->get_token(); if(is_wp_error($token)) wp_send_json_error(['msg'=>$token->get_error_message()]);

		$resp = $this->api_request('GET', self::PATH_ORDER_GET.'?ORDER_NUMBER='.rawurlencode($code), null, $token);
		if(is_wp_error($resp)) wp_send_json_error(['msg'=>$resp->get_error_message()]);
		$data = json_decode(wp_remote_retrieve_body($resp), true);
		list($status, $history) = $this->normalize_tracking_response($data);
		// LƯU NGUYÊN VĂN - KHÔNG MAP
if ($status !== '') update_post_meta($order_id, self::ORDER_META_STATUS, $status);
if ($history)        update_post_meta($order_id, self::ORDER_META_HISTORY, $history);

wc_get_order($order_id)->add_order_note('VTPost status: '.$status);
wp_send_json_success(['msg'=>'Synced','status'=>$status,'raw'=>$data]);
	}

	/* ===== Customer display ===== */
	public function show_tracking_on_order_page($order){
		$code = get_post_meta($order->get_id(), self::ORDER_META_TRACKING, true); if(!$code) return;
		$status = get_post_meta($order->get_id(), self::ORDER_META_STATUS, true);
		echo '<section class="vtpost-tracking"><h2>VTPost</h2>';
		echo '<p>'.sprintf(__('Mã vận đơn: <strong>%s</strong>', 'woo-vtpost'), esc_html($code)).'</p>';
		if($status) echo '<p>'.sprintf(__('Trạng thái mới nhất: %s', 'woo-vtpost'), esc_html($status)).'</p>';
		echo '</section>';
	}
	public function add_tracking_to_emails($fields, $sent_to_admin, $order){
		$code = get_post_meta($order->get_id(), self::ORDER_META_TRACKING, true); if($code){ $fields['vtpost_tracking']=['label'=>__('VTPost Tracking','woo-vtpost'),'value'=>sprintf(__('Mã vận đơn: %s','woo-vtpost'),$code)]; }
		return $fields;
	}
	public function shortcode_tracking($atts){
		$atts = shortcode_atts(['placeholder'=>'Nhập mã VTPost (ORDER_NUMBER)'], $atts); ob_start(); ?>
		<form class="vtpost-tracking-form" method="post"><input type="text" name="vtpost_query" placeholder="<?php echo esc_attr($atts['placeholder']); ?>" required/><button type="submit"><?php _e('Theo dõi','woo-vtpost'); ?></button></form>
		<?php if(!empty($_POST['vtpost_query'])){ $q=sanitize_text_field($_POST['vtpost_query']); $token=$this->get_token(); if(!is_wp_error($token)){ $res=$this->api_request('GET', self::PATH_ORDER_GET.'?ORDER_NUMBER='.rawurlencode($q), null, $token); if(!is_wp_error($res)){ $data=json_decode(wp_remote_retrieve_body($res), true); list($status,$history)=$this->normalize_tracking_response($data); echo '<h3>'.esc_html($q).' — '.esc_html($status).'</h3>'; if($history){ echo '<ul class="vtpost-history">'; foreach($history as $row){ echo '<li><code>'.esc_html($row['time']).'</code> — <strong>'.esc_html($row['status']).'</strong> '.esc_html($row['desc']).'</li>'; } echo '</ul>'; } } else { echo '<p style="color:#c00">'.esc_html($res->get_error_message()).'</p>'; } } } return ob_get_clean(); }
	public function ajax_client_connect(){
    if(!current_user_can('manage_woocommerce')) wp_send_json_error(['msg'=>'Permission denied']);

    $owner_user = sanitize_text_field($_POST['owner_user'] ?? '');
    $owner_pass = sanitize_text_field($_POST['owner_pass'] ?? '');

    $resp = $this->owner_connect($owner_user, $owner_pass);
    if(is_wp_error($resp)) wp_send_json_error(['msg'=>$resp->get_error_message()]);
    wp_send_json_success($resp);
}

    public function render_account_shipping_timeline(){
    if ( ! is_user_logged_in() ) return;

    // Lấy toàn bộ đơn của user
    $orders = wc_get_orders([
        'customer_id' => get_current_user_id(),
        'limit'       => -1,
        'orderby'     => 'date',
        'order'       => 'DESC',
        'return'      => 'objects',
    ]);

    $boxes = [];
    foreach ($orders as $order) {
        $order_id = $order->get_id();

        $code    = get_post_meta($order_id, self::ORDER_META_TRACKING, true);
        $status  = get_post_meta($order_id, self::ORDER_META_STATUS,   true);
        $history = get_post_meta($order_id, self::ORDER_META_HISTORY,  true);

        // Nếu lịch sử đang lưu dạng JSON string -> decode
        if (is_string($history) && $history !== '') {
            $tmp = json_decode($history, true);
            if (is_array($tmp)) $history = $tmp;
        }
        if (!is_array($history)) $history = [];

        $is_placeholder = false;

        if (!$code) {
            // Chưa có mã: chỉ hiển thị khi đơn đã hoàn thành
            if (!$order->has_status('completed')) continue;

            $is_placeholder = true;

            $dt   = $order->get_date_completed() ?: $order->get_date_created();
            $when = $dt ? $dt->date_i18n('Y-m-d H:i') : current_time('mysql');

            // Placeholder giống app: một mốc “Đang sản xuất”
            $history = [[
                'time'  => $when,
                'title' => 'Đang sản xuất',
                'note'  => 'Đơn đã hoàn thành trên web, shop đang sản xuất/đóng gói.',
            ]];
        } else {
            // ĐÃ CÓ MÃ nhưng chưa có history -> bổ sung mốc “Tạo đơn hàng”
            if (empty($history)) {
                $dt   = $order->get_date_created();
                $when = $dt ? $dt->date_i18n('Y-m-d H:i') : current_time('mysql');

                $history[] = [
                    'time'  => $when,
                    'title' => 'Tạo đơn hàng',
                    'note'  => 'Đã tạo vận đơn VTPost.',
                ];
            }
        }

        // Tên sản phẩm
        $names = [];
        foreach ($order->get_items() as $it) $names[] = $it->get_name();
        $names_str = implode(', ', $names);

        // Tính nhãn pill (hiển thị ở đầu thẻ) — dùng nguyên văn VTPost
        if ($is_placeholder) {
            $pill = 'Sản phẩm đang trong quá trình sản xuất.';
        } else {
            if (!empty($history)) {
                $last  = end($history); // mốc mới nhất
                $pill  = $last['title'] ?? ($last['status'] ?? ($status ?: ''));
            } else {
                $pill  = $status ?: '';
            }
        }

        $boxes[] = [
            'order'          => $order,
            'code'           => $code,
            'pill'           => $pill,
            'history'        => $history,
            'names'          => $names_str,
            'is_placeholder' => $is_placeholder,
        ];
    }

    if (empty($boxes)) return; ?>

    <style>
      .vtf-grid{display:grid;grid-template-columns:1fr;gap:14px;margin-top:24px}
      .vtf-title{font-weight:700;font-size:18px;margin-bottom:6px}
      .vtf-card{border:1px solid #e5e7eb;border-radius:12px;background:#fff;overflow:hidden}
      .vtf-head{display:flex;justify-content:space-between;align-items:center;padding:12px 14px;cursor:pointer}
      .vtf-code{font-weight:700}
      .vtf-sub{color:#6b7280;font-size:13px;margin-top:2px}
      .vtf-pill{font-size:12px;background:#eef2ff;border:1px solid #dbeafe;border-radius:999px;padding:4px 10px;white-space:nowrap}
      .vtf-pill.gray{background:#f3f4f6;border-color:#e5e7eb;color:#374151}
      .vtf-body{display:none;padding:12px 14px;border-top:1px solid #f1f5f9;background:#fcfcfd}
      .vtf-open .vtf-body{display:block}
      .vtpa-line{list-style:none;margin:0;padding:0 0 0 14px;position:relative}
      .vtpa-line:before{content:"";position:absolute;left:6px;top:0;bottom:0;width:2px;background:#e5e7eb}
      .vtpa-line li{position:relative;margin:0 0 10px;padding-left:10px}
      .vtpa-line .dot{position:absolute;left:-1px;top:2px;width:10px;height:10px;border-radius:50%;background:#e11d48}
      .vtpa-line .time{display:block;color:#6b7280;font-family:monospace}
      .vtpa-line .txt{display:block;margin-top:2px}
    </style>

    <div class="vtf-grid">
      <div class="vtf-title">Quá trình vận chuyển</div>

      <?php foreach ($boxes as $b): ?>
        <div class="vtf-card">
          <div class="vtf-head" role="button">
            <div>
              <div class="vtf-code">
                Mã vận đơn: <?php echo $b['code'] ? esc_html($b['code']) : '<em>Chưa có</em>'; ?>
              </div>
              <div class="vtf-sub">
                Đơn #<?php echo esc_html($b['order']->get_order_number()); ?> — <?php echo esc_html($b['names']); ?>
              </div>
            </div>
            <div class="vtf-pill <?php echo $b['is_placeholder'] ? 'gray' : ''; ?>">
              <?php echo esc_html($b['pill'] ?: ''); ?>
            </div>
          </div>

          <div class="vtf-body">
            <?php if (!empty($b['history'])): ?>
              <ol class="vtpa-line">
                <?php foreach ($b['history'] as $row):
                  // In nguyên văn như app: title + note (fallback status/desc nếu dữ liệu cũ)
                  $title = $row['title'] ?? ($row['status'] ?? '');
                  $note  = $row['note']  ?? ($row['desc']   ?? '');
                ?>
                  <li>
                    <span class="dot"></span>
                    <span class="time"><?php echo esc_html($row['time'] ?? ''); ?></span>
                    <span class="txt">
                      <strong><?php echo esc_html($title); ?></strong>
                      <?php if ($note !== ''): ?> — <?php echo esc_html($note); ?><?php endif; ?>
                    </span>
                  </li>
                <?php endforeach; ?>
              </ol>
            <?php else: ?>
              <p><em>Chưa có lịch sử vận chuyển.</em></p>
            <?php endif; ?>

            <p style="margin-top:8px">
              <a href="<?php echo esc_url($b['order']->get_view_order_url()); ?>">
                Xem chi tiết đơn #<?php echo esc_html($b['order']->get_order_number()); ?>
              </a>
            </p>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <script>
      document.querySelectorAll('.vtf-card .vtf-head').forEach(function(h){
        h.addEventListener('click', function(){
          h.parentElement.classList.toggle('vtf-open');
        });
      });
    </script>
    <?php
}





	/* ===== Webhook ===== */
	private function handle_webhook(){
		$secret=$this->get_option(self::OPT_WEBHOOK_SECRET); $raw=file_get_contents('php://input'); $payload=json_decode($raw,true); $provided=isset($_GET['sig'])?sanitize_text_field($_GET['sig']):'';
		if($secret){ $calc=hash_hmac('sha256',$raw,$secret); if(!hash_equals($calc,$provided)){ http_response_code(401); echo 'invalid signature'; return; } }
		$code=$payload['ORDER_NUMBER']??$payload['tracking_code']??''; $status=$payload['status']??''; $history=$payload['history']??[]; if(!$code){ http_response_code(400); echo 'missing code'; return; }
		$orders=wc_get_orders(['limit'=>1,'meta_key'=>self::ORDER_META_TRACKING,'meta_value'=>$code]); if(empty($orders)){ http_response_code(404); echo 'order not found'; return; }
		$order=$orders[0]; if($status) update_post_meta($order->get_id(), self::ORDER_META_STATUS, sanitize_text_field($status)); if($history) update_post_meta($order->get_id(), self::ORDER_META_HISTORY, $history); $order->add_order_note('VTPost webhook: '.$status); echo 'ok';
	}

	/* ===== API helpers ===== */
	private function login($force=false){
		if(!$force){ $tok=get_transient(self::TRANSIENT_TOKEN); if($tok) return $tok; }
		$base = rtrim($this->get_option(self::OPT_BASE_URL,'https://partner.viettelpost.vn'),'/');
		$body = [ 'USERNAME'=>$this->get_option(self::OPT_PARTNER_EMAIL), 'PASSWORD'=>$this->get_option(self::OPT_PARTNER_PASS) ];
		if(empty($body['USERNAME']) || empty($body['PASSWORD'])) return new WP_Error('vtpost','Thiếu USERNAME/PASSWORD trong cài đặt VTPost');
		$res = wp_remote_post($base . self::PATH_LOGIN, [ 'headers'=>['Content-Type'=>'application/json','Accept'=>'application/json'], 'body'=>wp_json_encode($body), 'timeout'=>20 ]);
		if(is_wp_error($res)) return $res;$json = json_decode(wp_remote_retrieve_body($res), true);
      $token = $json['data']['token'] 
      ?? ($json['data'][0]['token'] ?? null) 
      ?? $json['token'] 
      ?? '';

		if(!$token) return new WP_Error('vtpost','Đăng nhập VTPost thất bại');
		set_transient(self::TRANSIENT_TOKEN, $token, self::TRANSIENT_TOKEN_TTL);
		return $token;
	}

	private function owner_connect($owner_user = null, $owner_pass = null){
    $token = $this->get_token();
    if(is_wp_error($token)) return $token;

    $base = rtrim($this->get_option(self::OPT_BASE_URL,'https://partner.viettelpost.vn'),'/');
    $url  = $base . self::PATH_OWNER_CONNECT;

    // VTPost cho phép 2 cách:
    // 1) Dùng Token header (máy khách đã được cấp quyền)
    // 2) Gửi USERNAME/PASSWORD (tài khoản chủ sở hữu API) để "kết nối máy khách"
    $args = [
        'headers'=>[
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
            'Token'        => $token, // đa số môi trường yêu cầu header 'Token'
        ],
        'timeout'=>20,
    ];
    if($owner_user && $owner_pass){
        $args['body'] = wp_json_encode([
            'USERNAME' => $owner_user,
            'PASSWORD' => $owner_pass,
        ]);
    }

    $res = wp_remote_post($url, $args);
    if(is_wp_error($res)) return $res;
    return json_decode(wp_remote_retrieve_body($res), true);
}


	private function get_token(){ $tok=get_transient(self::TRANSIENT_TOKEN); if($tok) return $tok; return $this->login(true); }

	private function api_request($method, $path, $body=null, $token=null){
    $base = rtrim($this->get_option(self::OPT_BASE_URL,'https://partner.viettelpost.vn'), '/');
    $url  = (strpos($path,'http') === 0) ? $path : $base . $path;
    $this->last_url = $url;

    $headers = [
        'Accept'       => 'application/json',
        'Content-Type' => 'application/json',
    ];
    if ($token) {
        // VTPost thường nhận header "Token"; gửi kèm Bearer cho chắc
        $headers['Token'] = $token;
        $headers['Authorization'] = 'Bearer '.$token;
    }

    $args = ['method'=>$method, 'timeout'=>20, 'headers'=>$headers];
    if ($body !== null) $args['body'] = wp_json_encode($body);

    return wp_remote_request($url, $args);
}




	private function normalize_tracking_response($raw){
    // VTPost thường bọc trong 'data'
    if (isset($raw['data'])) $raw = $raw['data'];

    $status_text = '';
    $history = [];

    // Lấy NHÃN trạng thái hiện tại theo đúng text VTPost
    // (Ưu tiên các trường tên dễ đọc, không dịch/mapping)
    if (isset($raw['STATUS_NAME'])) {
        $status_text = (string)$raw['STATUS_NAME'];
    } elseif (isset($raw['CURRENT_STATUS']['NAME'])) {
        $status_text = (string)$raw['CURRENT_STATUS']['NAME'];
    } elseif (isset($raw['STATUS'])) {
        // đôi khi STATUS có thể là string hoặc object
        $status_text = is_array($raw['STATUS'])
            ? ((string)($raw['STATUS']['NAME'] ?? ''))
            : (string)$raw['STATUS'];
    } elseif (isset($raw['status'])) {
        $status_text = (string)$raw['status'];
    }

    // Lịch sử (giữ nguyên văn)
    if (!empty($raw['HISTORY']) && is_array($raw['HISTORY'])) {
        foreach ($raw['HISTORY'] as $h) {
            $history[] = [
                'time'  => $h['TIME'] ?? $h['DATE'] ?? '',
                'title' => $h['STATUS_NAME'] ?? $h['STATUS'] ?? $h['CODE'] ?? '',
                'note'  => $h['NOTE'] ?? $h['DESCRIPTION'] ?? '',
            ];
        }
    } elseif (!empty($raw['history']) && is_array($raw['history'])) {
        foreach ($raw['history'] as $h) {
            $history[] = [
                'time'  => $h['time'] ?? $h['date'] ?? '',
                'title' => $h['title'] ?? $h['status'] ?? $h['code'] ?? '',
                'note'  => $h['note'] ?? $h['description'] ?? '',
            ];
        }
    }

    return [$status_text, $history];
}

}
// === Helper: Đổi mã trạng thái VTPost -> Nhãn tiếng Việt hiển thị
if ( ! function_exists('woo_vtpost_status_label') ) {
    function woo_vtpost_status_label($code) {
        // chuẩn hóa key
        $k = strtolower(trim((string)$code));

        // hỗ trợ cả code tiếng Anh, lẫn chữ Việt VTPost hay trả
        $map = [
            'created'            => 'Đã tạo đơn',
            'tạo đơn hàng'       => 'Đã tạo đơn',
            'đã tạo đơn'         => 'Đã tạo đơn',

            'pickup_success'     => 'Đã lấy hàng',
            'đã lấy hàng'        => 'Đã lấy hàng',
            'lấy hàng thành công'=> 'Đã lấy hàng',

            'in_transit'         => 'Đang vận chuyển',
            'đang vận chuyển'    => 'Đang vận chuyển',
            'đến kho'            => 'Đã về kho',
            'arrived_hub'        => 'Đã về kho',

            'out_for_delivery'   => 'Đang giao',
            'đang phát'          => 'Đang giao',

            'delivered'          => 'Giao thành công',
            'phát thành công'    => 'Giao thành công',
            'đã phát thành công' => 'Giao thành công',

            'returning'          => 'Đang hoàn',
            'returned'           => 'Đã hoàn hàng',

            'cancelled'          => 'Đã hủy',
            'hủy đơn'            => 'Đã hủy',
        ];

        return $map[$k] ?? ($code ?: 'Không rõ trạng thái');
    }
}


new Woo_VTPost_Tracking();

