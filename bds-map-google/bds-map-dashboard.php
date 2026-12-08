<?php
/**
 * BDS Map – Widget "Thống kê Bản đồ BĐS" trên Bảng tin (Dashboard), bản Google Maps.
 *
 * Hiển thị:
 *   1. Lượt mở bản đồ (ƯỚC TÍNH): hôm nay, tháng này so với mức miễn phí, 7 ngày gần nhất.
 *      Mỗi lần một trang có bản đồ được mở ≈ 1 lượt tải bản đồ Google (đơn vị Google dùng để tính phí).
 *      Số liệu CHÍNH XÁC và hóa đơn: xem trong Google Cloud Console (có link ngay trong widget).
 *   2. Độ phủ tọa độ: bao nhiêu dự án đã có tọa độ trên bản đồ, bao nhiêu chưa.
 *   3. Tình trạng cấu hình: API key, Map ID.
 *
 * CÀI ĐẶT
 *   Chép file này vào CÙNG thư mục với bds-map.php, rồi thêm 1 dòng vào functions.php
 *   (nếu trước đó bạn đã có dòng nạp file bds-map-dashboard.php cũ thì SỬA dòng đó, đừng thêm dòng thứ hai):
 *       require_once get_theme_file_path( 'bds-map-google/bds-map-dashboard.php' );
 *
 * TUỲ CHỌN (wp-config.php)
 *       define( 'BDS_MAP_GOOGLE_FREE_LOADS', 10000 );   // mức lượt tải miễn phí/tháng dùng để vẽ thanh tiến độ
 *
 * Chỉ quản trị viên (manage_options) thấy widget. Tương thích PHP 7.4+.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BDS_MAP_DASH_LOCAL_CACHE = 'bds_map_dash_local_v2';

/* =========================================================================
 * 1. SỐ LIỆU
 * ========================================================================= */

/** Mức lượt tải miễn phí mỗi tháng. Google có thể đổi chính sách, nên cho phép chỉnh. */
function bds_map_dash_free_loads() {
	$n = defined( 'BDS_MAP_GOOGLE_FREE_LOADS' ) ? (int) BDS_MAP_GOOGLE_FREE_LOADS : 10000;
	return max( 1, (int) apply_filters( 'bds_map_dash_free_loads', $n ) );
}

/**
 * Lượt mở bản đồ theo ngày (do bds-map.php ghi nhận).
 *
 * @return array ['today'=>int, 'month'=>int, 'days'=>[ ['date'=>'Y-m-d','count'=>int], ... 7 ngày, mới nhất trước ]]
 */
function bds_map_dash_loads() {
	$option = defined( 'BDS_MAP_LOADS_OPTION' ) ? BDS_MAP_LOADS_OPTION : 'bds_map_loads';
	$stats  = get_option( $option, array() );
	if ( ! is_array( $stats ) ) {
		$stats = array();
	}

	$today = wp_date( 'Y-m-d' );
	$month = wp_date( 'Y-m' );
	$sum   = 0;
	foreach ( $stats as $day => $count ) {
		if ( 0 === strpos( (string) $day, $month ) ) {
			$sum += (int) $count;
		}
	}

	$days = array();
	for ( $i = 0; $i < 7; $i++ ) {
		$d      = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
		$days[] = array( 'date' => $d, 'count' => isset( $stats[ $d ] ) ? (int) $stats[ $d ] : 0 );
	}

	return array(
		'today' => isset( $stats[ $today ] ) ? (int) $stats[ $today ] : 0,
		'month' => $sum,
		'days'  => $days,
	);
}

/** Độ phủ tọa độ (cache 10 phút). Cần bds-map.php đã được nạp. */
function bds_map_dash_local_stats() {
	if ( ! defined( 'BDS_MAP_POST_TYPE' ) || ! defined( 'BDS_MAP_META_LAT' ) ) {
		return null;
	}
	$cached = get_transient( BDS_MAP_DASH_LOCAL_CACHE );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$counts = wp_count_posts( BDS_MAP_POST_TYPE );
	$total  = ( $counts && isset( $counts->publish ) ) ? (int) $counts->publish : 0;

	$q = new WP_Query( array(
		'post_type'      => BDS_MAP_POST_TYPE,
		'post_status'    => 'publish',
		'posts_per_page' => 1,
		'fields'         => 'ids',
		'meta_query'     => array( array( 'key' => BDS_MAP_META_LAT, 'compare' => 'EXISTS' ) ),
	) );
	$with = (int) $q->found_posts;

	$out = array( 'total' => $total, 'with' => min( $with, $total ), 'missing' => max( 0, $total - $with ) );
	set_transient( BDS_MAP_DASH_LOCAL_CACHE, $out, 10 * MINUTE_IN_SECONDS );
	return $out;
}

/* =========================================================================
 * 2. HIỂN THỊ
 * ========================================================================= */

function bds_map_dash_pct( $used, $limit ) {
	return $limit > 0 ? max( 0, min( 100, round( $used / $limit * 100, 1 ) ) ) : 0;
}

function bds_map_dash_level( $pct ) {
	if ( $pct >= 90 ) {
		return 'bad';
	}
	return $pct >= 70 ? 'warn' : 'ok';
}

/** Thanh tiến độ: nhãn + "đã dùng / hạn mức (x%)". */
function bds_map_dash_bar( $label, $used, $limit ) {
	$pct = bds_map_dash_pct( $used, $limit );
	printf(
		'<div class="bdsm-row"><div class="bdsm-row__head"><span>%1$s</span><strong>%2$s / %3$s <em>(%4$s%%)</em></strong></div><div class="bdsm-bar bdsm-%5$s"><span style="width:%6$s%%"></span></div></div>',
		esc_html( $label ),
		esc_html( number_format_i18n( $used ) ),
		esc_html( number_format_i18n( $limit ) ),
		esc_html( number_format_i18n( $pct, 1 ) ),
		esc_attr( bds_map_dash_level( $pct ) ),
		esc_attr( max( $used > 0 ? 1 : 0, $pct ) ) // có dùng thì thanh luôn nhìn thấy được
	);
}

function bds_map_dash_fmt_day( $ymd ) {
	$dt = DateTime::createFromFormat( 'Y-m-d', $ymd, wp_timezone() );
	return $dt ? $dt->format( 'd/m' ) : $ymd;
}

function bds_map_dash_render() {
	$loads = bds_map_dash_loads();
	$free  = bds_map_dash_free_loads();
	$max   = 1;
	foreach ( $loads['days'] as $row ) {
		$max = max( $max, $row['count'] );
	}
	$has_key    = defined( 'BDS_MAP_GOOGLE_KEY' ) && '' !== (string) BDS_MAP_GOOGLE_KEY;
	// Dùng đúng hàm của bds-map.php để bỏ qua giá trị mẫu như 'xxxxxxxxxxxxxxxx'.
	$has_mapid  = function_exists( 'bds_map_google_map_id' ) && 'DEMO_MAP_ID' !== bds_map_google_map_id();
	?>
	<style>
		.bdsm-dash h4 { margin: 18px 0 8px; font-size: 13px; }
		.bdsm-dash h4:first-child { margin-top: 0; }
		.bdsm-row { margin: 0 0 10px; }
		.bdsm-row__head { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; }
		.bdsm-row__head em { color: #646970; font-style: normal; font-weight: 400; }
		.bdsm-bar { height: 8px; margin-top: 4px; overflow: hidden; border-radius: 4px; background: #e6e9ec; }
		.bdsm-bar span { display: block; height: 100%; border-radius: 4px; }
		.bdsm-ok span { background: #1d8a5a; }
		.bdsm-warn span { background: #d98c00; }
		.bdsm-bad span { background: #c62828; }
		.bdsm-day { display: grid; grid-template-columns: 40px 1fr 44px; align-items: center; gap: 8px; margin: 3px 0; font-size: 12px; }
		.bdsm-day .bdsm-bar { margin: 0; }
		.bdsm-day .bdsm-bar span { background: #2271b1; }
		.bdsm-day b { text-align: right; font-weight: 600; }
		.bdsm-note { margin: 8px 0 0; color: #646970; font-size: 12px; line-height: 1.5; }
		.bdsm-pill { display: inline-block; margin: 0 6px 4px 0; padding: 1px 8px; border-radius: 999px; background: #eef0f2; font-size: 12px; }
		.bdsm-pill.ok { background: #e3f4ec; color: #1d6b49; }
		.bdsm-pill.bad { background: #fde8e8; color: #c62828; }
		.bdsm-foot { display: flex; justify-content: space-between; margin-top: 14px; color: #646970; font-size: 12px; }
	</style>
	<div class="bdsm-dash">

		<h4>Lượt mở bản đồ (ước tính)</h4>
		<?php
		bds_map_dash_bar( 'Tháng này (mức miễn phí tham khảo)', $loads['month'], $free );
		?>
		<div class="bdsm-row__head"><span>Hôm nay</span><strong><?php echo esc_html( number_format_i18n( $loads['today'] ) ); ?></strong></div>

		<h4>7 ngày gần nhất</h4>
		<?php foreach ( $loads['days'] as $row ) : ?>
			<div class="bdsm-day">
				<span><?php echo esc_html( bds_map_dash_fmt_day( $row['date'] ) ); ?></span>
				<div class="bdsm-bar"><span style="width:<?php echo esc_attr( max( $row['count'] > 0 ? 2 : 0, round( $row['count'] / $max * 100 ) ) ); ?>%"></span></div>
				<b><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?></b>
			</div>
		<?php endforeach; ?>
		<p class="bdsm-note">
			Đếm theo lượt mở trang có bản đồ trên website này. Số liệu chính xác, hạn mức và hóa đơn xem ở
			<a href="https://console.cloud.google.com/google/maps-apis/overview" target="_blank" rel="noopener noreferrer">Google Cloud Console → Google Maps Platform</a>
			(các mục Metrics, Quotas, Billing). Nên đặt cảnh báo ngân sách ở đó.
		</p>

		<?php $l = bds_map_dash_local_stats(); if ( $l ) : ?>
			<h4>Dự án trên bản đồ</h4>
			<?php bds_map_dash_bar( 'Đã có tọa độ', $l['with'], $l['total'] ); ?>
			<?php if ( $l['missing'] > 0 ) : ?>
				<p class="bdsm-note">
					<?php echo esc_html( number_format_i18n( $l['missing'] ) ); ?> dự án chưa có tọa độ.
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . BDS_MAP_POST_TYPE ) ); ?>">Đồng bộ tọa độ</a>
				</p>
			<?php endif; ?>
		<?php endif; ?>

		<h4>Cấu hình</h4>
		<span class="bdsm-pill <?php echo $has_key ? 'ok' : 'bad'; ?>"><?php echo esc_html( $has_key ? 'API key: đã khai báo' : 'API key: CHƯA khai báo' ); ?></span>
		<span class="bdsm-pill"><?php echo esc_html( $has_mapid ? 'Map ID riêng' : 'Map ID: DEMO_MAP_ID' ); ?></span>
		<span class="bdsm-pill"><?php echo esc_html( function_exists( 'bds_map_auto_locate' ) && ! bds_map_auto_locate() ? 'Tự hỏi vị trí: TẮT (chỉ khi bấm nút)' : 'Tự hỏi vị trí: bật' ); ?></span>

		<div class="bdsm-foot">
			<span><?php echo esc_html( 'Cập nhật ' . wp_date( 'H:i d/m' ) ); ?></span>
			<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bds_map_dash_refresh' ), 'bds_map_dash_refresh' ) ); ?>">Làm mới</a>
		</div>
	</div>
	<?php
}

/* =========================================================================
 * 3. ĐĂNG KÝ WIDGET + NÚT "LÀM MỚI"
 * ========================================================================= */

add_action( 'wp_dashboard_setup', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// Mặc định đặt ở cột thứ 3 của Bảng tin. Muốn đưa vào cột đầu:
	//   add_filter( 'bds_map_dashboard_context', function () { return 'normal'; } );
	$context = (string) apply_filters( 'bds_map_dashboard_context', 'column3' );
	if ( ! in_array( $context, array( 'normal', 'side', 'column3', 'column4' ), true ) ) {
		$context = 'normal';
	}
	add_meta_box( 'bds_map_stats', 'Thống kê Bản đồ BĐS', 'bds_map_dash_render', 'dashboard', $context, 'high' );
} );

add_action( 'admin_post_bds_map_dash_refresh', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html( 'Bạn không có quyền thực hiện thao tác này.' ), 403 );
	}
	check_admin_referer( 'bds_map_dash_refresh' ); // nonce
	delete_transient( BDS_MAP_DASH_LOCAL_CACHE );
	wp_safe_redirect( admin_url( 'index.php' ) );
	exit;
} );

/* =========================================================================
 * 4. CHẾ ĐỘ CHẨN ĐOÁN – mở  /wp-admin/index.php?bds_dash_debug=1  (chỉ quản trị viên thấy)
 *    Dùng khi widget không xuất hiện. Không in key hay giá trị bí mật nào.
 * ========================================================================= */
add_action( 'admin_notices', function () {
	global $pagenow, $wp_meta_boxes;

	if ( 'index.php' !== $pagenow || ! isset( $_GET['bds_dash_debug'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$found = 'KHÔNG CÓ – widget chưa được đăng ký (hoặc đăng ký xong thì bị xoá)';
	if ( ! empty( $wp_meta_boxes['dashboard'] ) && is_array( $wp_meta_boxes['dashboard'] ) ) {
		foreach ( $wp_meta_boxes['dashboard'] as $ctx => $priorities ) {
			foreach ( (array) $priorities as $prio => $boxes ) {
				if ( is_array( $boxes ) && array_key_exists( 'bds_map_stats', $boxes ) ) {
					$found = false === $boxes['bds_map_stats']
						? 'ĐÃ BỊ GỠ bởi code khác (remove_meta_box) ở cột "' . $ctx . '"'
						: 'CÓ – cột "' . $ctx . '", ưu tiên "' . $prio . '"';
				}
			}
		}
	}

	$hidden = get_user_meta( get_current_user_id(), 'metaboxhidden_dashboard', true );
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	$rows = array(
		'File bds-map-dashboard.php được nạp' => 'CÓ – ' . str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( __FILE__ ) ),
		'Quyền quản trị (manage_options)'     => 'CÓ',
		'Widget trong danh sách Bảng tin'     => $found,
		'Bị ẩn trong Tùy chọn màn hình'       => ( is_array( $hidden ) && in_array( 'bds_map_stats', $hidden, true ) ) ? 'CÓ – hãy tích lại ô của widget' : 'không',
		'Số cột đang chọn của Bảng tin'       => $screen ? (string) $screen->get_columns() : '?',
		'BDS_MAP_GOOGLE_KEY'                  => defined( 'BDS_MAP_GOOGLE_KEY' ) ? 'đã khai báo' : 'CHƯA khai báo',
		'BDS_MAP_GOOGLE_MAP_ID'               => defined( 'BDS_MAP_GOOGLE_MAP_ID' ) ? 'đã khai báo' : 'chưa (dùng DEMO_MAP_ID)',
		'BDS_MAP_AUTO_LOCATE'                 => function_exists( 'bds_map_auto_locate' ) ? ( bds_map_auto_locate() ? 'bật' : 'TẮT' ) : '?',
		'bds-map.php đã được nạp'             => defined( 'BDS_MAP_POST_TYPE' ) ? 'CÓ' : 'CHƯA (phần "Dự án trên bản đồ" sẽ không hiện)',
		'Phiên bản PHP'                       => PHP_VERSION,
	);

	echo '<div class="notice notice-info"><p><strong>BDS Map – chẩn đoán widget Bảng tin</strong></p><ul style="list-style:disc;margin-left:20px">';
	foreach ( $rows as $label => $value ) {
		printf( '<li>%s: <strong>%s</strong></li>', esc_html( $label ), esc_html( $value ) );
	}
	echo '</ul></div>';
} );
