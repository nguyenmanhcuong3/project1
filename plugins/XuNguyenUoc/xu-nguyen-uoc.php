<?php
/*
Plugin Name: Xu Nguyện Ước
Plugin URI: https://animekpdtshop.com
Description: Hệ thống tích xu theo mốc tổng tiền + trang giao diện Xu Nguyện Ước kiểu milestone + sản phẩm đổi bằng xu.
Version: 2.1
Author: KPDT
*/

if ( ! defined( 'ABSPATH' ) ) exit;

/*----------------------------------------
  1) CẤU HÌNH MỐC TIỀN → XU
----------------------------------------*/
function akpdt_point_milestones() {
    return [
        500000      => 1,   // 500k  : 1 xu
        2000000     => 4,   // 2M    : 4 xu
        5000000     => 10,  // 5M    : 10 xu
        10000000    => 20,  // 10M   : 20 xu
        20000000    => 40,  // 20M   : 40 xu
        40000000    => 80,  // 40M   : 80 xu
    ];
}


/*----------------------------------------
  2) TỔNG TIỀN ĐÃ MUA (COMPLETED) – TỪ 16/11/2025
----------------------------------------*/
/*----------------------------------------
  2) TỔNG TIỀN ĐÃ MUA (COMPLETED) – THEO MÙA TỪ $start_date
----------------------------------------*/
function akpdt_get_user_total_spent( $user_id ) {
    if ( ! $user_id ) {
        $user_id = get_current_user_id();
    }
    if ( ! $user_id ) {
        return 0;
    }

    if ( ! function_exists( 'wc_get_orders' ) ) {
        return 0;
    }

    // >>> MỐC BẮT ĐẦU MÙA HIỆN TẠI – bạn chỉ cần sửa chỗ này
    $start_date = '2025-11-16 11:10:00';

    // Season key – mỗi lần bạn đổi start_date thì hash sẽ khác
    $season_key = 'v1_' . md5( $start_date );

    // Season key hiện đang lưu cho user
    $user_season = get_user_meta( $user_id, 'akpdt_season_key', true );

    // Nếu season khác => coi như sang mùa mới => reset toàn bộ data tích xu cho user này
    if ( $user_season !== $season_key ) {
        update_user_meta( $user_id, 'akpdt_season_key',   $season_key );
        update_user_meta( $user_id, 'akpdt_total_spent',   0 );
        update_user_meta( $user_id, 'akpdt_claimed_tiers', [] );
        update_user_meta( $user_id, 'akpdt_points',        0 );
        update_user_meta( $user_id, 'akpdt_points_used',   0 );
    }

    // Tính tổng tiền từ các đơn hoàn thành >= start_date
    $start_ts = strtotime( $start_date );

    $orders = wc_get_orders( [
        'customer_id' => $user_id,
        'status'      => 'completed',
        'limit'       => -1,
        'return'      => 'ids',
    ] );

    $total = 0;

    foreach ( $orders as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) continue;

        $completed_date = $order->get_date_completed();
        if ( $completed_date ) {
            $completed_datetime = $completed_date->date( 'Y-m-d H:i:s' );
            if ( $start_ts && strtotime( $completed_datetime ) >= $start_ts ) {
                $total += (float) $order->get_total();
            }
        }
    }

    return $total;
}

/*----------------------------------------
  3) CẬP NHẬT LẠI CHỈ TỔNG TIỀN – KHÔNG ĐỘNG VÀO XU
----------------------------------------*/
function akpdt_recalculate_user_totals( $user_id ) {
    if ( ! $user_id ) {
        return;
    }

    $total_spent = akpdt_get_user_total_spent( $user_id );
    update_user_meta( $user_id, 'akpdt_total_spent', $total_spent );
}

/*----------------------------------------
  4) HOOK KHI ĐƠN ĐỔI TRẠNG THÁI → CHỈ CẬP NHẬT TỔNG TIỀN
----------------------------------------*/
add_action( 'woocommerce_order_status_changed', function( $order_id ) {
    if ( ! function_exists( 'wc_get_order' ) ) return;

    $order = wc_get_order( $order_id );
    if ( ! $order ) return;

    $user_id = $order->get_user_id();
    if ( ! $user_id ) return;

    akpdt_recalculate_user_totals( $user_id );
} );

/*----------------------------------------
  5) HÀM TRẠNG THÁI XU (EARNED / USED / BALANCE)
----------------------------------------*/
/**
 * Tính trạng thái xu của user:
 * - earned: tổng xu kiếm được (từ các mốc đã claim)
 * - used  : tổng xu đã dùng để đổi quà
 * - balance: số xu hiện tại = earned - used
 *
 * Đồng thời đồng bộ:
 * - akpdt_points      = balance (để các chỗ cũ dùng)
 * - akpdt_points_used = used
 */
function akpdt_get_user_points_state( $user_id = 0 ) {
    if ( ! $user_id ) {
        $user_id = get_current_user_id();
    }
    if ( ! $user_id ) {
        return [
            'earned'  => 0,
            'used'    => 0,
            'balance' => 0,
        ];
    }

    $milestones = akpdt_point_milestones();
    ksort( $milestones );

    // Các mốc đã nhận xu
    $claimed = get_user_meta( $user_id, 'akpdt_claimed_tiers', true );
    if ( ! is_array( $claimed ) ) {
        $claimed = [];
    }
    $claimed = array_map( 'intval', $claimed );

    // Tổng xu kiếm được từ các mốc đã claim
    $earned = 0;
    foreach ( $claimed as $money ) {
        if ( isset( $milestones[ $money ] ) ) {
            $earned += (int) $milestones[ $money ];
        }
    }

    // Xu đã dùng để đổi quà
    $used = (int) get_user_meta( $user_id, 'akpdt_points_used', true );
    if ( $used < 0 ) {
        $used = 0;
    }

    // Nếu used > earned (do lỗi cũ) → reset used về 0 để an toàn
    if ( $used > $earned ) {
        $used = 0;
        update_user_meta( $user_id, 'akpdt_points_used', $used );
    }

    $balance = $earned - $used;
    if ( $balance < 0 ) {
        $balance = 0;
    }

    // Đồng bộ meta cũ
    update_user_meta( $user_id, 'akpdt_points',      $balance );
    update_user_meta( $user_id, 'akpdt_points_used', $used );

    return [
        'earned'  => $earned,
        'used'    => $used,
        'balance' => $balance,
    ];
}

/** Helper: số xu hiện tại (balance) */
function akpdt_get_user_points( $user_id = 0 ) {
    $state = akpdt_get_user_points_state( $user_id );
    return (int) $state['balance'];
}

/*----------------------------------------
  6) SYNC XU Ở MỌI REQUEST (CHO USER LOGIN)
----------------------------------------*/
add_action( 'init', function() {
    if ( is_user_logged_in() ) {
        // Tự động tính lại & sync akpdt_points / akpdt_points_used
        akpdt_get_user_points_state();
    }
} );

/*----------------------------------------
  7) AJAX: NHẬN XU CHO MỐC
----------------------------------------*/
add_action( 'wp_ajax_akpdt_claim_xu', 'akpdt_claim_xu_callback' );
function akpdt_claim_xu_callback() {
    if ( ! is_user_logged_in() ) {
        wp_send_json_error( [ 'message' => 'Bạn cần đăng nhập.' ] );
    }

    check_ajax_referer( 'akpdt_claim_xu', 'nonce' );

    $user_id = get_current_user_id();
    $money   = isset( $_POST['money'] ) ? (int) $_POST['money'] : 0;

    $milestones = akpdt_point_milestones();
    if ( ! isset( $milestones[ $money ] ) ) {
        wp_send_json_error( [ 'message' => 'Mốc không hợp lệ.' ] );
    }

    // Cập nhật lại tổng tiền đã mua để kiểm tra đạt mốc chưa
    akpdt_recalculate_user_totals( $user_id );
    $total_spent = (float) get_user_meta( $user_id, 'akpdt_total_spent', true );

    if ( $total_spent < $money ) {
        wp_send_json_error( [ 'message' => 'Bạn chưa đạt đủ mốc này.' ] );
    }

    // Lấy danh sách mốc đã nhận
    $claimed = get_user_meta( $user_id, 'akpdt_claimed_tiers', true );
    if ( ! is_array( $claimed ) ) {
        $claimed = [];
    }
    $claimed = array_map( 'intval', $claimed );

    if ( in_array( $money, $claimed, true ) ) {
        wp_send_json_error( [ 'message' => 'Mốc này đã được nhận xu rồi.' ] );
    }

    // Lưu thêm mốc mới
    $claimed[] = $money;
    update_user_meta( $user_id, 'akpdt_claimed_tiers', array_values( $claimed ) );

    // TÍNH LẠI trạng thái xu dựa trên toàn bộ mốc đã nhận + used
    $state = akpdt_get_user_points_state( $user_id );

    wp_send_json_success( [
        'total_points' => $state['balance'], // số xu hiện tại
        'claimed'      => $claimed,
    ] );
}

/*======================================================================
  8) SẢN PHẨM CHỈ ĐỔI BẰNG XU – META _akpdt_point_price
======================================================================*/

/** 8.1 Field trong admin */
add_action( 'woocommerce_product_options_general_product_data', 'akpdt_add_point_price_field' );
function akpdt_add_point_price_field() {
    echo '<div class="options_group">';
    woocommerce_wp_text_input( [
        'id'                => '_akpdt_point_price',
        'label'             => 'Giá đổi bằng Xu (Xu Nguyện Ước)',
        'desc_tip'          => true,
        'description'       => 'Nếu > 0: sản phẩm này chỉ được đổi bằng xu, không bán bằng tiền mặt.',
        'type'              => 'number',
        'custom_attributes' => [
            'min'  => '0',
            'step' => '1',
        ],
    ] );
    echo '</div>';
}

/** 8.2 Lưu meta */
add_action( 'woocommerce_admin_process_product_object', 'akpdt_save_point_price_field' );
function akpdt_save_point_price_field( $product ) {
    if ( isset( $_POST['_akpdt_point_price'] ) ) {
        $value = (int) wc_clean( $_POST['_akpdt_point_price'] );
        if ( $value < 0 ) $value = 0;
        $product->update_meta_data( '_akpdt_point_price', $value );
    }
}

/** Helper: giá xu sản phẩm */
function akpdt_get_product_point_price( $product ) {
    if ( ! $product instanceof WC_Product ) {
        $product = wc_get_product( $product );
    }
    if ( ! $product ) return 0;

    $price = (int) $product->get_meta( '_akpdt_point_price', true );
    return max( 0, $price );
}

/** Helper: có phải sản phẩm đổi xu? */
function akpdt_is_point_only_product( $product ) {
    return akpdt_get_product_point_price( $product ) > 0;
}

/*----------------------------------------
  9) HIỂN THỊ GIÁ & BOX ĐỔI XU Ở TRANG SẢN PHẨM
----------------------------------------*/

/** 9.1 Giá hiển thị = X xu */
add_filter( 'woocommerce_get_price_html', 'akpdt_point_product_price_html', 10, 2 );
function akpdt_point_product_price_html( $price_html, $product ) {

    if ( ! akpdt_is_point_only_product( $product ) ) {
        return $price_html;
    }

    $point_price = akpdt_get_product_point_price( $product );
    if ( $point_price <= 0 ) {
        return $price_html;
    }

    return '<span class="price akpdt-point-price">'
           . esc_html( number_format_i18n( $point_price ) )
           . ' xu (chỉ đổi bằng Xu Nguyện Ước – không bán bằng tiền mặt)'
           . '</span>';
}

/** 9.2 Không cho mua bằng tiền */
add_filter( 'woocommerce_is_purchasable', 'akpdt_point_product_not_purchasable', 10, 2 );
function akpdt_point_product_not_purchasable( $is_purchasable, $product ) {
    if ( akpdt_is_point_only_product( $product ) ) {
        return false;
    }
    return $is_purchasable;
}

/** 9.3 Box + nút ĐỔI BẰNG XU trên trang sản phẩm */
add_action( 'woocommerce_single_product_summary', 'akpdt_point_product_notice', 25 );
function akpdt_point_product_notice() {

    global $product;

    if ( ! $product || ! akpdt_is_point_only_product( $product ) ) {
        return;
    }

    $point_price = akpdt_get_product_point_price( $product );
    $user_points = 0;
    $product_id  = $product->get_id();

    if ( is_user_logged_in() ) {
        $user_id = get_current_user_id();
        // Cập nhật tổng tiền & trạng thái xu trước khi hiển thị
        akpdt_recalculate_user_totals( $user_id );
        $user_points = akpdt_get_user_points( $user_id ); // vẫn giữ nếu sau này cần
    }

    echo '<div class="akpdt-point-product-box" style="margin-top:12px;padding:12px 14px;border-radius:10px;background:rgba(10,16,40,.9);color:#fff;font-size:13px;line-height:1.5;">';
    echo '<strong>Sản phẩm đổi bằng Xu Nguyện Ước</strong><br>';
    echo '• Giá đổi: <strong>' . esc_html( number_format_i18n( $point_price ) ) . ' xu</strong><br>';

    if ( is_user_logged_in() ) {
        $xu_page_url = 'https://animekpdtshop.com/xu-nguyen-uoc/';
        echo '• Ấn <a href="' . esc_url( $xu_page_url ) . '" style="color:#ffd86b;text-decoration:underline;">chuyển đến trang Xu Nguyện Ước</a> để xem số xu của bạn.<br>';
    } else {
        echo '• Vui lòng đăng nhập để xem số xu tích lũy của bạn.<br>';
    }

    echo '• Sản phẩm này <strong>không thể mua bằng tiền mặt</strong>.<br>';

    if ( is_user_logged_in() ) {
        if ( $user_points >= $point_price ) {
            echo '<button type="button"
                        class="button akpdt-redeem-btn"
                        data-product-id="' . esc_attr( $product_id ) . '"
                        style="margin-top:8px;background:#ffd86b;color:#151515;border:none;border-radius:999px;padding:6px 16px;cursor:pointer;">
                    Đổi ngay ' . esc_html( number_format_i18n( $point_price ) ) . ' xu
                  </button>';
        } else {
            $need = $point_price - $user_points;
            echo '<div style="margin-top:8px;color:#ffd6d6;">
                    Bạn còn thiếu khoảng <strong>' . esc_html( number_format_i18n( $need ) ) . ' xu</strong> để đổi sản phẩm này.
                  </div>';
        }
    } else {
        echo '<div style="margin-top:8px;">Hãy đăng nhập để có thể đổi quà bằng xu.</div>';
    }

    echo '</div>';
}


/*----------------------------------------
  10) AJAX: ĐỔI SẢN PHẨM BẰNG XU
----------------------------------------*/
add_action( 'wp_ajax_akpdt_redeem_product', 'akpdt_redeem_product_callback' );
function akpdt_redeem_product_callback() {

    if ( ! is_user_logged_in() ) {
        wp_send_json_error( [ 'message' => 'Bạn cần đăng nhập để đổi bằng xu.' ] );
    }

    $user_id    = get_current_user_id();
    $product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;

    if ( ! $product_id ) {
        wp_send_json_error( [ 'message' => 'Sản phẩm không hợp lệ.' ] );
    }

    $product = wc_get_product( $product_id );
    if ( ! $product ) {
        wp_send_json_error( [ 'message' => 'Không tìm thấy sản phẩm.' ] );
    }

    if ( ! akpdt_is_point_only_product( $product ) ) {
        wp_send_json_error( [ 'message' => 'Sản phẩm này không phải sản phẩm đổi bằng xu.' ] );
    }

    $point_price = akpdt_get_product_point_price( $product );
    if ( $point_price <= 0 ) {
        wp_send_json_error( [ 'message' => 'Giá xu của sản phẩm không hợp lệ.' ] );
    }

    // LẤY TRẠNG THÁI XU HIỆN TẠI
    $state   = akpdt_get_user_points_state( $user_id );
    $balance = (int) $state['balance'];
    $used    = (int) $state['used'];

    if ( $balance < $point_price ) {
        wp_send_json_error( [ 'message' => 'Bạn không đủ xu để đổi sản phẩm này.' ] );
    }

    // Cộng thêm xu đã dùng
    $used += $point_price;
    update_user_meta( $user_id, 'akpdt_points_used', $used );

    // Tính lại balance & đồng bộ meta
    $state      = akpdt_get_user_points_state( $user_id );
    $new_points = (int) $state['balance'];

    // Tạo đơn 0đ
    if ( ! function_exists( 'wc_create_order' ) ) {
        wp_send_json_error( [ 'message' => 'WooCommerce chưa sẵn sàng.' ] );
    }

    $order = wc_create_order( [
        'customer_id' => $user_id,
    ] );

    // Thêm sản phẩm
    $order->add_product( $product, 1 );

    // Thiết lập tiền tệ + tổng = 0đ
    $order->set_currency( get_woocommerce_currency() );
    $order->set_total( 0 );

    // Dùng update_status để Woo gửi email chuẩn
    $order->update_status(
        'processing',
        'Đổi quà bằng Xu Nguyện Ước'
    );

    wp_send_json_success( [
        'message'   => 'Đổi quà thành công! Đơn hàng của bạn đã được tạo.',
        'points'    => $new_points,              // số xu còn lại
        'order_id'  => $order->get_id(),
        'order_url' => $order->get_view_order_url(),
    ] );
}

/*----------------------------------------
  11) JS CHO NÚT "ĐỔI NGAY" Ở TRANG SẢN PHẨM
----------------------------------------*/
add_action( 'wp_footer', 'akpdt_point_product_js' );
function akpdt_point_product_js() {
    if ( ! is_product() ) return;

    global $product;
    if ( ! $product || ! akpdt_is_point_only_product( $product ) ) return;

    $ajax_url = admin_url( 'admin-ajax.php' );
    ?>
    <script>
    (function(){
        const btn = document.querySelector('.akpdt-redeem-btn');
        if (!btn) return;

        btn.addEventListener('click', function(){
            if (btn.disabled) return;

            if (!confirm('Bạn chắc chắn muốn dùng xu để đổi sản phẩm này?')) {
                return;
            }

            const productId = btn.getAttribute('data-product-id');
            if (!productId) return;

            btn.disabled = true;
            const oldText = btn.textContent;
            btn.textContent = 'Đang xử lý...';

            const formData = new FormData();
            formData.append('action', 'akpdt_redeem_product');
            formData.append('product_id', productId);

            fetch('<?php echo esc_js( $ajax_url ); ?>', {
                method: 'POST',
                credentials: 'same-origin',
                body: formData
            })
            .then(r => r.json())
            .then(res => {
                if (!res || !res.success) {
                    alert(res && res.data && res.data.message ? res.data.message : 'Có lỗi xảy ra.');
                    btn.disabled = false;
                    btn.textContent = oldText;
                    return;
                }

                // Lấy số xu mới từ server
                if (res.data && typeof res.data.points !== 'undefined') {
                    const newPoints = parseInt(res.data.points, 10);
                    const span = document.querySelector('.akpdt-user-points');
                    if (span && !isNaN(newPoints)) {
                        try {
                            span.textContent = new Intl.NumberFormat('vi-VN').format(newPoints);
                        } catch(e) {
                            span.textContent = newPoints;
                        }
                    }
                }

                btn.disabled = true;
                btn.textContent = 'Đã đổi bằng xu';

                alert(res.data.message || 'Đổi quà thành công!');
                // KHÔNG reload nữa để số xu mới giữ nguyên trên trang
            })
            .catch(() => {
                alert('Không thể kết nối máy chủ.');
                btn.disabled = false;
                btn.textContent = oldText;
            });
        });
    })();
    </script>
    <?php
}

/*----------------------------------------
  12) SHORTCODE: [akpdt_xu_nguyen_uoc] – TRANG OVERLAY
----------------------------------------*/
add_shortcode( 'akpdt_xu_nguyen_uoc', function() {

    if ( ! is_user_logged_in() ) {
        return '<p>Vui lòng <a href="'. esc_url( wc_get_page_permalink( 'myaccount' ) ) .'">đăng nhập</a> để xem Xu Nguyện Ước.</p>';
    }

    $user_id = get_current_user_id();

    // Cập nhật tổng tiền & trạng thái xu
    akpdt_recalculate_user_totals( $user_id );
    $state        = akpdt_get_user_points_state( $user_id );
    $total_points = (int) $state['balance'];

    $milestones = akpdt_point_milestones();
    ksort( $milestones );

    $total_spent   = (float) get_user_meta( $user_id, 'akpdt_total_spent', true );
    $claimed       = get_user_meta( $user_id, 'akpdt_claimed_tiers', true );
    if ( ! is_array( $claimed ) ) $claimed = [];
    $claimed = array_map( 'intval', $claimed );

    $money_keys = array_keys( $milestones );
    $max_money  = max( $money_keys );
    $progress_percent = $max_money > 0 ? min( 100, $total_spent / $max_money * 100 ) : 0;

    $ajax_url = admin_url( 'admin-ajax.php' );
    $nonce    = wp_create_nonce( 'akpdt_claim_xu' );
    $home_url = home_url( '/' );
    $page_id  = get_queried_object_id();

    ob_start();
    ?>
    <style>
    body.page-id-<?php echo esc_attr( $page_id ); ?>{
        overflow:hidden;
        background:#050716 !important;
    }
    .akpdt-xu-page{
        position:fixed;
        inset:0;
        z-index:2147483000;
        width:100vw;
        max-width:none !important;
        height:100vh;
        overflow-y:auto;
        margin:0;
        padding:0 0 80px;
        background:linear-gradient(180deg,#dbeeff 0,#050716 60%);
        font-family:inherit;
		/* Ẩn thanh cuộn nhưng vẫn cho phép scroll */
       -ms-overflow-style:none;   /* IE, Edge cũ */
       scrollbar-width:none;      /* Firefox */
    }
	.akpdt-xu-page::-webkit-scrollbar{
    width:0;
    height:0;
    display:none;              /* Chrome, Safari, Edge mới */
}
    .akpdt-xu-inner{
        max-width:none;
        width:100%;
        margin:0;
    }
    .akpdt-xu-video-wrap{
        position: relative;
        border-radius: 0;
        overflow: hidden;
        box-shadow: none;
        margin-bottom: 0;
    }
    .akpdt-xu-video{
        width: 100%;
        display:block;
    }
    .akpdt-xu-counter{
        position:absolute;
        left:16px;
        top:16px;
        padding:8px 14px;
        border-radius:16px;
        background:rgba(7,10,35,.80);
        color:#fff;
        font-size:13px;
        border:1px solid rgba(255,255,255,.30);
        backdrop-filter: blur(9px);
        display:flex;
        flex-direction:column;
        gap:4px;
        min-width:230px;
    }
    .akpdt-xu-counter-line{
        display:flex;
        align-items:center;
        gap:6px;
        white-space:nowrap;
    }
    .akpdt-xu-counter-label{
        opacity:.85;
    }
    .akpdt-xu-counter-value{
        font-weight:700;
        font-size:16px;
    }
    .akpdt-xu-money-value{
        font-weight:600;
        font-size:13px;
    }
    .akpdt-xu-counter-icon{
        width:18px;
        height:18px;
        display:inline-block;
        background:#fff;
        border-radius:50%;
        box-shadow:0 0 8px rgba(145,228,255,1);
    }
    .akpdt-xu-wrapper{
        margin-top:0;
        padding:20px 10px 26px;
        border-radius:0;
        background: radial-gradient(circle at top, #4f7dff 0, #151932 45%, #050716 100%);
        color:#fff;
        box-shadow:0 12px 30px rgba(0,0,0,.4);
    }
    .akpdt-xu-track{
        position:relative;
        display:flex;
        justify-content:space-between;
        gap:16px;
        margin-top:10px;
        padding-top:32px;
        --xu-progress: 0%;
    }
    .akpdt-xu-track::before{
        content:"";
        position:absolute;
        left:4%;
        right:4%;
        bottom:34px;
        height:3px;
        border-radius:999px;
        background:#ffffff;
        opacity:.4;
    }
    .akpdt-xu-track::after{
        content:"";
        position:absolute;
        left:4%;
        bottom:34px;
        height:3px;
        border-radius:999px;
        width: calc( (var(--xu-progress, 0%) / 100) * 92% );
        background: linear-gradient(90deg,#ff9adf,#ffe3ff);
        box-shadow:0 0 14px rgba(255,168,230,.9);
    }
    .akpdt-xu-node{
        position:relative;
        flex:1 1 0;
        text-align:center;
        z-index:1;
    }
    .akpdt-xu-node-circle{
        width:82px;
        height:82px;
        margin:0 auto 8px;
        border-radius:50%;
        padding:3px;
        background: radial-gradient(circle at 30% 0,#ffe6ff,#7bd1ff 60%,#14152c);
        box-shadow:0 0 16px rgba(120,215,255,.5);
        display:flex;
        align-items:center;
        justify-content:center;
        overflow:hidden;
        transition:transform .25s ease, box-shadow .25s ease;
    }
    .akpdt-xu-node-inner{
        width:100%;
        height:100%;
        border-radius:50%;
        display:flex;
        align-items:center;
        justify-content:center;
        font-size:22px;
        font-weight:700;
        background:rgba(10,16,40,.9);
    }
    .akpdt-xu-node-title{
        display:block;
        font-size:12px;
    }
    .akpdt-xu-node-reward{
        display:block;
        font-size:12px;
        opacity:.85;
    }
    .akpdt-xu-node-btn{
        display:inline-block;
        margin-top:6px;
        padding:3px 10px;
        border-radius:999px;
        font-size:11px;
        border:1px solid rgba(255,255,255,.35);
        background:rgba(8,16,40,.8);
    }
    .akpdt-xu-node-btn.is-locked{
        opacity:.6;
    }
    .akpdt-xu-node-btn.is-done{
        border-color:rgba(120,255,190,.9);
        background:rgba(20,70,50,.9);
    }
    .akpdt-xu-claim-btn{
        cursor:pointer;
        border-color:transparent;
        background:linear-gradient(90deg,#8be9ff,#ffd7ff);
        color:#14152c;
        box-shadow:0 0 12px rgba(139,233,255,1);
    }
    .akpdt-xu-node.is-unlocked .akpdt-xu-node-circle{
        box-shadow:0 0 22px rgba(139,233,255,1);
        transform:translateY(-4px);
    }
    .akpdt-xu-node.is-unlocked .akpdt-xu-node-circle::after{
        content:"";
        position:absolute;
        inset:-4px;
        border-radius:inherit;
        box-shadow:0 0 24px rgba(255,200,250,.9);
        opacity:.4;
    }
    .akpdt-xu-node.is-claimed .akpdt-xu-node-circle{
        box-shadow:0 0 26px rgba(255,230,150,1);
        background: radial-gradient(circle at 30% 0,#fff2c0,#ffd88b 60%,#3c2830);
    }
    .akpdt-xu-note{
        margin-top:14px;
        font-size:12px;
        opacity:.9;
    }
    .akpdt-xu-back-fixed{
        position:fixed;
        right:24px;
        bottom:24px;
        z-index:9999;
    }
    .akpdt-xu-back-btn{
        display:inline-block;
        padding:8px 18px;
        border-radius:999px;
        background:rgba(255,255,255,.94);
        color:#14152c;
        font-size:13px;
        font-weight:600;
        text-decoration:none;
        box-shadow:0 6px 18px rgba(0,0,0,.35);
    }
    .akpdt-xu-back-btn:hover{
        background:#ffffff;
    }
    @media (max-width:768px){
        .akpdt-xu-wrapper{
            padding:16px 10px 20px;
        }
        .akpdt-xu-track{
            flex-wrap:wrap;
            row-gap:20px;
        }
        .akpdt-xu-track::before,
        .akpdt-xu-track::after{
            display:none;
        }
        .akpdt-xu-back-fixed{
            right:14px;
            bottom:14px;
        }
    }
    </style>

    <div class="akpdt-xu-page">
      <div class="akpdt-xu-inner">

                <div class="akpdt-xu-video-wrap">
            <video class="akpdt-xu-video" autoplay muted loop playsinline>
                <source src="https://animekpdtshop.com/wp-content/uploads/2025/11/Tich-Luy-1.mp4" type="video/mp4">
            </video>

            <!-- BGM riêng cho trang Xu Nguyện Ước -->
            <audio id="akpdt-xu-bgm"
                   src="https://animekpdtshop.com/wp-content/uploads/2025/11/Tich-Luy.mp3"
                   preload="auto"
                   loop></audio>


            <div class="akpdt-xu-counter">
                <div class="akpdt-xu-counter-line">
                    <span class="akpdt-xu-counter-label">Số xu tích lũy:</span>
                    <span class="akpdt-xu-counter-value"><?php echo esc_html( $total_points ); ?></span>
                    <span class="akpdt-xu-counter-icon"></span>
                </div>
                <div class="akpdt-xu-counter-line">
                    <span class="akpdt-xu-counter-label">Số tiền mua tích lũy:</span>
                    <span class="akpdt-xu-money-value"><?php echo wc_price( $total_spent ); ?></span>
                </div>
            </div>
        </div>

        <div class="akpdt-xu-wrapper">
            <div class="akpdt-xu-track" style="--xu-progress: <?php echo esc_attr( $progress_percent ); ?>%;">
                <?php
                $index = 0;
                foreach ( $milestones as $money => $points ) :
                    $index++;
                    $unlocked   = $total_spent >= $money;
                    $is_claimed = in_array( (int) $money, $claimed, true );
                ?>
                    <div class="akpdt-xu-node
                        <?php echo $unlocked ? ' is-unlocked' : ''; ?>
                        <?php echo $is_claimed ? ' is-claimed'  : ''; ?>"
                         data-money="<?php echo esc_attr( $money ); ?>"
                         data-points="<?php echo esc_attr( $points ); ?>"
                         data-index="<?php echo esc_attr( $index ); ?>">

                        <div class="akpdt-xu-node-circle">
                            <div class="akpdt-xu-node-inner">
                                <?php echo esc_html( $index ); ?>
                            </div>
                        </div>

                        <div class="akpdt-xu-node-info">
                            <span class="akpdt-xu-node-title">
                                Tích Lũy <?php echo wc_price( $money ); ?>
                            </span>
                            <span class="akpdt-xu-node-reward">
                                +<?php echo esc_html( $points ); ?> xu
                            </span>

                            <?php if ( $is_claimed ) : ?>
                                <span class="akpdt-xu-node-btn is-done">Đã nhận</span>
                            <?php elseif ( $unlocked ) : ?>
                                <button type="button"
                                        class="akpdt-xu-node-btn akpdt-xu-claim-btn">
                                    Nhận xu
                                </button>
                            <?php else : ?>
                                <span class="akpdt-xu-node-btn is-locked">Chưa đạt</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="akpdt-xu-note">
                Xu Nguyện Ước được tính dựa trên tổng giá trị các đơn hàng
                <strong>ĐÃ HOÀN THÀNH</strong>. Khi tổng chi tiêu vượt mốc mới,
                nút tương ứng sẽ sáng lên để bạn có thể ấn "Nhận xu". Mỗi mốc chỉ nhận xu một lần.
            </p>
        </div>

      </div>

      <div class="akpdt-xu-back-fixed">
        <a class="akpdt-xu-back-btn" href="<?php echo esc_url( $home_url ); ?>">← Trở về Trang chủ</a>
      </div>
    </div>

    <script>
    (function(){
        const ajaxUrl = "<?php echo esc_js( $ajax_url ); ?>";
        const nonce   = "<?php echo esc_js( $nonce ); ?>";

        const wrapper = document.querySelector('.akpdt-xu-wrapper');
        if (!wrapper) return;

        wrapper.addEventListener('click', function(e){
            const btn = e.target.closest('.akpdt-xu-claim-btn');
            if (!btn) return;

            const node  = btn.closest('.akpdt-xu-node');
            const money = node.getAttribute('data-money');

            btn.disabled = true;
            btn.textContent = 'Đang xử lý...';

            const formData = new FormData();
            formData.append('action', 'akpdt_claim_xu');
            formData.append('nonce',  nonce);
            formData.append('money',  money);

            fetch(ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: formData
            })
            .then(res => res.json())
            .then(res => {
                if (!res || !res.success) {
                    alert(res && res.data && res.data.message ? res.data.message : 'Có lỗi xảy ra.');
                    btn.disabled = false;
                    btn.textContent = 'Nhận xu';
                    return;
                }

                const totalPoints = res.data.total_points;
                const counter = document.querySelector('.akpdt-xu-counter-value');
                if (counter && typeof totalPoints !== 'undefined') {
                    counter.textContent = totalPoints;
                }

                node.classList.add('is-claimed');
                btn.remove();
                const spanDone = document.createElement('span');
                spanDone.className = 'akpdt-xu-node-btn is-done';
                spanDone.textContent = 'Đã nhận';
                node.querySelector('.akpdt-xu-node-info').appendChild(spanDone);
            })
            .catch(() => {
                alert('Không thể kết nối máy chủ.');
                btn.disabled = false;
                btn.textContent = 'Nhận xu';
            });
        });
    })();
    </script>
        <script>
    (function(){
        const bgm = document.getElementById('akpdt-xu-bgm');
        if (!bgm) return;

        // 1) TẮT TOÀN BỘ AUDIO KHÁC (KHÔNG ĐỤNG TỚI VIDEO NỀN)
        document.querySelectorAll('audio').forEach(function(el){
            if (el !== bgm) {
                try {
                    el.pause();
                    el.currentTime = 0;
                } catch(e){}
            }
        });

        // 2) HÀM BẬT BGM
        function startBgm(){
            if (!bgm) return;
            bgm.volume = 0.7; // chỉnh âm lượng nếu muốn
            bgm.play().catch(function(){
                // nếu trình duyệt chặn autoplay thì sẽ bật khi user tương tác
            });
        }

        // Thử autoplay luôn
        startBgm();

        // Nếu bị chặn, lần tương tác đầu tiên sẽ bật nhạc
        ['click','keydown','touchstart'].forEach(function(evt){
            window.addEventListener(evt, function once(){
                startBgm();
                window.removeEventListener(evt, once);
            }, { once: true });
        });

        // 3) Khi bấm "Trở về Trang chủ" thì tắt BGM
        const backBtn = document.querySelector('.akpdt-xu-back-btn');
        if (backBtn) {
            backBtn.addEventListener('click', function(){
                try {
                    bgm.pause();
                    bgm.currentTime = 0;
                } catch(e){}
            });
        }

        // 4) Khi rời trang
        window.addEventListener('pagehide', function(){
            try {
                bgm.pause();
                bgm.currentTime = 0;
            } catch(e){}
        });
    })();
    </script>

    <?php
    return ob_get_clean();
} );
