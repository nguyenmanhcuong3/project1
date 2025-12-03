<?php
/*
Plugin Name: AKPDT - Product Expiry to Out of Stock
Plugin URI: https://animekpdtshop.com
Description: Thêm ngày hết hạn cho sản phẩm. Khi quá ngày này, sản phẩm tự động chuyển sang trạng thái Hết hàng (out of stock).
Author: KPDT
Version: 1.0
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'AKPDT_EXPIRY_META_KEY', '_akpdt_expiry_date' );

/**
 * 1) Thêm field "Ngày hết hạn" vào trang sửa sản phẩm (tab General)
 */
add_action( 'woocommerce_product_options_general_product_data', 'akpdt_add_expiry_date_field' );
function akpdt_add_expiry_date_field() {
    echo '<div class="options_group">';

    woocommerce_wp_text_input( array(
        'id'          => AKPDT_EXPIRY_META_KEY,
        'label'       => __( 'Ngày hết hạn sản phẩm', 'akpdt-product-expiry' ),
        'type'        => 'date',
        'desc_tip'    => true,
        'description' => __( 'Khi quá ngày này, sản phẩm sẽ tự chuyển sang trạng thái Hết hàng.', 'akpdt-product-expiry' ),
    ) );

    echo '</div>';
}

/**
 * 2) Lưu ngày hết hạn & nếu đã quá hạn thì set luôn Hết hàng khi admin bấm Cập nhật sản phẩm
 */
add_action( 'woocommerce_admin_process_product_object', 'akpdt_save_expiry_date_field' );
function akpdt_save_expiry_date_field( $product ) {

    if ( isset( $_POST[ AKPDT_EXPIRY_META_KEY ] ) ) {
        $expiry_date = sanitize_text_field( $_POST[ AKPDT_EXPIRY_META_KEY ] );
        $product->update_meta_data( AKPDT_EXPIRY_META_KEY, $expiry_date );

        if ( ! empty( $expiry_date ) ) {
            $today = current_time( 'Y-m-d' );

            // Nếu ngày hết hạn <= hôm nay thì set luôn Hết hàng
            if ( $expiry_date <= $today && $product->get_stock_status() !== 'outofstock' ) {
                $product->set_stock_status( 'outofstock' );
            }
        }
    }
}

/**
 * 3) WP-Cron: mỗi giờ quét tất cả sản phẩm đã quá hạn để tự động chuyển sang Hết hàng
 */
register_activation_hook( __FILE__, 'akpdt_product_expiry_activate' );
function akpdt_product_expiry_activate() {
    if ( ! wp_next_scheduled( 'akpdt_check_product_expiry_event' ) ) {
        // chạy mỗi giờ, bạn muốn ít/ nhiều hơn thì đổi 'hourly' thành 'twicedaily' hoặc 'daily'
        wp_schedule_event( time(), 'hourly', 'akpdt_check_product_expiry_event' );
    }
}

register_deactivation_hook( __FILE__, 'akpdt_product_expiry_deactivate' );
function akpdt_product_expiry_deactivate() {
    $timestamp = wp_next_scheduled( 'akpdt_check_product_expiry_event' );
    if ( $timestamp ) {
        wp_unschedule_event( $timestamp, 'akpdt_check_product_expiry_event' );
    }
}

add_action( 'akpdt_check_product_expiry_event', 'akpdt_check_and_update_expired_products' );
function akpdt_check_and_update_expired_products() {
    $today = current_time( 'Y-m-d' );

    $args = array(
        'post_type'      => 'product',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => array(
            'relation' => 'AND',
            array(
                'key'     => AKPDT_EXPIRY_META_KEY,
                'value'   => $today,
                'compare' => '<=',
                'type'    => 'DATE',
            ),
            array(
                'key'     => '_stock_status',
                'value'   => 'outofstock',
                'compare' => '!=',
            ),
        ),
    );

    $query = new WP_Query( $args );

    if ( $query->have_posts() ) {
        foreach ( $query->posts as $product_id ) {
            $product = wc_get_product( $product_id );

            if ( $product && $product->get_stock_status() !== 'outofstock' ) {
                $product->set_stock_status( 'outofstock' );
                $product->save();
            }
        }
    }

    wp_reset_postdata();
}
/**
 * 4) Hiển thị thông báo hết hạn trên trang sản phẩm (front-end)
 */
add_action( 'woocommerce_single_product_summary', 'akpdt_show_expiry_notice_frontend', 25 );
function akpdt_show_expiry_notice_frontend() {
    if ( ! is_product() ) {
        return;
    }

    global $product;
    if ( ! $product ) {
        return;
    }

    $expiry_date = $product->get_meta( AKPDT_EXPIRY_META_KEY );

    // Không có ngày hết hạn thì thôi
    if ( empty( $expiry_date ) ) {
        return;
    }

    $today        = current_time( 'Y-m-d' );
    $display_date = date_i18n( 'd/m/Y', strtotime( $expiry_date ) );

    echo '<p class="akpdt-expiry-notice" style="margin-top:10px;font-size:14px;">';

    if ( $expiry_date > $today ) {
        // Chưa tới hạn
        echo '🕒 <strong>Dự kiến hết hàng sau ngày ' . esc_html( $display_date ) . '.</strong>';
    } else {
        // Đã quá hạn
        echo '⚠️ <strong>Sản phẩm đã được đánh dấu hết hàng (hạn đến ' . esc_html( $display_date ) . ').</strong>';
    }

    echo '</p>';
}
/**
 * 5) ADMIN BULK EDIT: Cho phép đặt / xoá ngày hết hạn cho nhiều sản phẩm
 *    (màn hình Chỉnh sửa hàng loạt như screenshot của bạn).
 */

/* 5.1 Hiển thị field trong khu vực Chỉnh sửa hàng loạt */
add_action( 'woocommerce_product_bulk_edit_start', 'akpdt_bulk_edit_field' );
function akpdt_bulk_edit_field() {
    ?>
    <div class="inline-edit-group akpdt-bulk-expiry">
        <label class="alignleft">
            <span class="title"><?php esc_html_e( 'Ngày hết hạn sản phẩm', 'akpdt-product-expiry' ); ?></span>
            <span class="input-text-wrap">
                <input type="date"
                       name="akpdt_bulk_expiry_date"
                       class="text akpdt-bulk-expiry-date"
                       value="" />
            </span>
        </label>

        <label class="alignleft">
            <span class="title"><?php esc_html_e( 'Tùy chọn', 'akpdt-product-expiry' ); ?></span>
            <span class="input-text-wrap">
                <select name="akpdt_bulk_expiry_action">
                    <option value="no_change"><?php esc_html_e( 'Không thay đổi', 'akpdt-product-expiry' ); ?></option>
                    <option value="set"><?php esc_html_e( 'Đặt lại ngày', 'akpdt-product-expiry' ); ?></option>
                    <option value="clear"><?php esc_html_e( 'Xoá ngày hết hạn', 'akpdt-product-expiry' ); ?></option>
                </select>
            </span>
        </label>
        <br class="clear" />
    </div>
    <?php
}

/* 5.2 Lưu dữ liệu khi bấm Cập nhật trong Chỉnh sửa hàng loạt */
add_action( 'woocommerce_product_bulk_edit_save', 'akpdt_bulk_edit_save_expiry', 10, 1 );
function akpdt_bulk_edit_save_expiry( $product ) {

    $action = isset( $_REQUEST['akpdt_bulk_expiry_action'] )
        ? sanitize_text_field( wp_unslash( $_REQUEST['akpdt_bulk_expiry_action'] ) )
        : 'no_change';

    if ( 'no_change' === $action ) {
        return;
    }

    if ( 'clear' === $action ) {
        $product->delete_meta_data( AKPDT_EXPIRY_META_KEY );
        $product->save();
        return;
    }

    if ( 'set' === $action && ! empty( $_REQUEST['akpdt_bulk_expiry_date'] ) ) {
        $date = sanitize_text_field( wp_unslash( $_REQUEST['akpdt_bulk_expiry_date'] ) );
        $product->update_meta_data( AKPDT_EXPIRY_META_KEY, $date );
        $product->save();
    }
}
