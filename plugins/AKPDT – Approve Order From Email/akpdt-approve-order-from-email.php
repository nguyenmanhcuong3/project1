<?php
/*
Plugin Name: AKPDT – Approve Order From Email
Plugin URI: https://animekpdtshop.com
Description: Thêm nút "Duyệt đơn – chuyển sang ĐÃ HOÀN THÀNH" vào email admin WooCommerce, bấm là duyệt luôn, không cần đăng nhập.
Version: 1.0
Author: KPDT
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * TẠO TOKEN BẢO MẬT CHO MỖI ĐƠN
 * - Lưu vào meta _akpdt_approve_token
 * - Chạy khi tạo đơn ở checkout hoặc tạo thủ công trong admin
 */
function akpdt_aofe_generate_token( $order_id ) {
    if ( ! $order_id ) return;

    // Nếu đã có token rồi thì thôi, tránh tạo lại
    if ( get_post_meta( $order_id, '_akpdt_approve_token', true ) ) {
        return;
    }

    $token = wp_generate_password( 20, false ); // 20 ký tự, không ký tự đặc biệt
    update_post_meta( $order_id, '_akpdt_approve_token', $token );
}
add_action( 'woocommerce_checkout_update_order_meta', 'akpdt_aofe_generate_token', 10, 1 );
add_action( 'woocommerce_new_order', 'akpdt_aofe_generate_token', 10, 1 ); // đơn tạo trong admin



/**
 * XỬ LÝ LINK DUYỆT ĐƠN TỪ EMAIL
 * - Không yêu cầu login
 * - Kiểm tra token, nếu đúng thì chuyển đơn sang completed
 */
function akpdt_aofe_handle_request() {
    if ( ! isset( $_GET['akpdt_mark_complete'] ) || ! isset( $_GET['key'] ) ) {
        return;
    }

    $order_id = absint( $_GET['akpdt_mark_complete'] );
    $token    = sanitize_text_field( wp_unslash( $_GET['key'] ) );

    if ( ! $order_id || empty( $token ) ) {
        return;
    }

    $saved_token = get_post_meta( $order_id, '_akpdt_approve_token', true );

    if ( ! $saved_token || ! hash_equals( $saved_token, $token ) ) {
        wp_die( '❌ Liên kết không hợp lệ hoặc đã được sử dụng.' );
    }

    $order = wc_get_order( $order_id );
    if ( ! $order ) {
        wp_die( 'Không tìm thấy đơn hàng.' );
    }

    // Nếu đã completed rồi thì báo lại, token cũng xóa luôn
    if ( $order->has_status( 'completed' ) ) {
        delete_post_meta( $order_id, '_akpdt_approve_token' );
        wp_die( 'Đơn hàng này đã ở trạng thái "ĐÃ HOÀN THÀNH".' );
    }

    // Cập nhật trạng thái
    $order->update_status( 'completed', 'Duyệt đơn bằng nút trong email (AKPDT).' );

    // Xóa token sau khi dùng (one-time link)
    delete_post_meta( $order_id, '_akpdt_approve_token' );

    // Giao diện báo thành công đơn giản
    ?>
    <!DOCTYPE html>
    <html lang="vi">
    <head>
        <meta charset="utf-8">
        <title>Đơn đã được duyệt</title>
    </head>
    <body style="font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; padding: 32px;">
        <h2>✔ Đơn hàng #<?php echo esc_html( $order_id ); ?> đã được chuyển sang trạng thái "ĐÃ HOÀN THÀNH".</h2>
        <p>Bạn có thể đóng tab này lại hoặc vào trang quản trị để xem chi tiết đơn hàng.</p>
    </body>
    </html>
    <?php
    exit;
}
add_action( 'init', 'akpdt_aofe_handle_request' );



/**
 * THÊM NÚT "DUYỆT ĐƠN" VÀO EMAIL GỬI ADMIN
 * - Chỉ thêm trong email HTML
 * - Customer email không thấy nút này
 */
function akpdt_aofe_add_button_to_email( $order, $sent_to_admin, $plain_text ) {

    // Chỉ email gửi cho admin + là dạng HTML
    if ( ! $sent_to_admin || $plain_text ) {
        return;
    }

    $order_id = $order->get_id();
    $token    = get_post_meta( $order_id, '_akpdt_approve_token', true );

    if ( ! $token ) {
        return;
    }

    $approve_url = add_query_arg(
        array(
            'akpdt_mark_complete' => $order_id,
            'key'                 => rawurlencode( $token ),
        ),
        home_url( '/' )
    );

    echo '<p style="margin-top:20px;margin-bottom:8px;">
            Bạn có thể duyệt nhanh đơn hàng này bằng nút bên dưới (không cần đăng nhập):
          </p>';

    echo '<p style="margin-top:8px;margin-bottom:24px;">
            <a href="' . esc_url( $approve_url ) . '" 
               style="
                    background:#22c55e;
                    color:#ffffff;
                    padding:12px 22px;
                    border-radius:999px;
                    text-decoration:none;
                    font-weight:600;
                    font-size:15px;
                    display:inline-block;
               ">
               ✔ DUYỆT ĐƠN – CHUYỂN SANG ĐÃ HOÀN THÀNH
            </a>
          </p>';
}
add_action( 'woocommerce_email_order_meta', 'akpdt_aofe_add_button_to_email', 20, 3 );
