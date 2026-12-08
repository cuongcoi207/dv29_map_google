<?php
/**
 * BDS Map – Tìm kiếm bất động sản bằng bản đồ (Google Maps JavaScript API + REST API)
 *
 * TÍNH NĂNG
 *   - Bản đồ Google, nền mặc định là VỆ TINH (có nút chuyển sang Bản đồ đường phố).
 *   - Xin quyền vị trí: đồng ý => zoom về vị trí người dùng và chỉ hiện dự án trong bán kính (mặc định 20 km).
 *   - Thẻ giá, gom cụm "N tin", danh sách bên trái đồng bộ với vùng nhìn của bản đồ.
 *   - Chỉ tài khoản đã đăng nhập mới xem được (page template + shortcode + REST API).
 *
 * CÀI ĐẶT
 *   1. Đặt cả thư mục  bds-map-google/  vào theme (bất kỳ chỗ nào trong wp-content cũng được –
 *      đường dẫn JS/CSS tự suy ra từ vị trí của file này). Thêm vào cuối functions.php:
 *          require_once get_theme_file_path( 'bds-map-google/bds-map.php' );
 *   2. Thêm vào wp-config.php (phía trên dòng "That's all, stop editing!"):
 *          define( 'BDS_MAP_GOOGLE_KEY', 'AIza...' );
 *          define( 'BDS_MAP_GOOGLE_MAP_ID', 'xxxxxxxxxxxxxxxx' ); // tuỳ chọn, mặc định DEMO_MAP_ID
 *          define( 'BDS_MAP_AUTO_LOCATE', false );   // tuỳ chọn: tắt tự động hỏi vị trí khi mở trang (chỉ hỏi khi bấm nút)
 *   3. Key phải được giới hạn theo HTTP referrer (https://tenmiencuaban.com/*) trong Google Cloud Console.
 *
 * Tương thích PHP 7.4+.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * 0. CẤU HÌNH – SỬA CHO KHỚP VỚI WEBSITE CỦA BẠN
 * ========================================================================= */
const BDS_MAP_POST_TYPE    = 'du_an';      // slug Custom Post Type (hoặc 'property')
const BDS_MAP_FIELD_PRICE   = 'price_net_duan';  // "Giá hiển thị" (Text) – giá công khai, cùng nguồn với card dự án
const BDS_MAP_FIELD_AREA    = 'dientich_duan';   // "Diện tích" (Number)
const BDS_MAP_FIELD_LATLNG  = 'maps_duan';       // "Vị trí" (Text) – link Google Maps
const BDS_MAP_FIELD_STATUS  = 'status_duan';     // "Tình trạng" (True/False): 1 = Đã bán
const BDS_MAP_FIELD_GALLERY = 'imgs_duan';       // "Ảnh dự án" (Gallery) – dùng khi bài chưa có ảnh đại diện
const BDS_MAP_FIELD_LAT     = '';                // để trống = không dùng field lat riêng
const BDS_MAP_FIELD_LNG     = '';                // để trống = không dùng field lng riêng

// LƯU Ý BẢO MẬT: API này công khai nên KHÔNG đưa vào các field nội bộ như
// giaql_duan (giá chuẩn), hoahong_duan, vitri_thue, price1_net_duan (giá/m² chỉ thành viên thấy).
const BDS_MAP_META_LAT     = '_bds_lat';   // meta đã chuẩn hoá (do code tự lưu)
const BDS_MAP_META_LNG     = '_bds_lng';
const BDS_MAP_SHORTCODE    = 'hien_thi_ban_do_bds';
const BDS_MAP_TEMPLATE     = 'template-ban-do-bds.php';
// JS/CSS/thư viện nằm CÙNG thư mục với file này. Nếu bạn gom chúng vào thư mục con (ví dụ 'asset'),
// điền tên thư mục con vào đây; để trống nếu để chung.
const BDS_MAP_ASSET_SUBDIR = '';
// Nơi lưu số lượt mở bản đồ theo ngày (hiện ở widget Bảng tin).
const BDS_MAP_LOADS_OPTION = 'bds_map_loads';

/* =========================================================================
 * 0b. QUYỀN XEM BẢN ĐỒ (mặc định: chỉ tài khoản đã đăng nhập)
 * ========================================================================= */

/**
 * Bản đồ yêu cầu đăng nhập. Muốn mở công khai, thêm vào wp-config.php:
 *     define( 'BDS_MAP_REQUIRE_LOGIN', false );
 * Muốn giới hạn theo vai trò (ví dụ chỉ nhân viên), dùng filter:
 *     add_filter( 'bds_map_user_can_view', function ( $allowed ) {
 *         return $allowed && current_user_can( 'edit_posts' );
 *     } );
 */
function bds_map_login_required() {
	return ! defined( 'BDS_MAP_REQUIRE_LOGIN' ) || (bool) BDS_MAP_REQUIRE_LOGIN;
}

function bds_map_user_can_view() {
	$allowed = bds_map_login_required() ? is_user_logged_in() : true;
	return (bool) apply_filters( 'bds_map_user_can_view', $allowed );
}

/** Khung "Vui lòng đăng nhập" thay cho bản đồ (dùng khi shortcode đặt ở trang bất kỳ). */
function bds_map_login_notice_html() {
	$back = is_singular() ? get_permalink() : home_url( '/' );
	if ( is_user_logged_in() ) {
		$msg  = 'Tài khoản của bạn không có quyền xem bản đồ này.';
		$link = '';
	} else {
		$msg  = 'Vui lòng đăng nhập để xem bản đồ bất động sản.';
		$link = sprintf( '<p><a class="button primary" href="%s">%s</a></p>', esc_url( wp_login_url( $back ) ), esc_html( 'Đăng nhập' ) );
	}
	return sprintf(
		'<div class="bdsg-login" style="max-width:480px;margin:48px auto;padding:24px;border:1px solid #e3e8eb;border-radius:10px;text-align:center"><p>%s</p>%s</div>',
		esc_html( $msg ),
		$link
	);
}

/** permission_callback của REST API: chặn người chưa đăng nhập, kể cả khi họ gọi thẳng vào địa chỉ API. */
function bds_map_rest_permission() {
	if ( bds_map_user_can_view() ) {
		return true;
	}
	return new WP_Error(
		'bds_map_login_required',
		'Bạn cần đăng nhập để xem dữ liệu bản đồ.',
		array( 'status' => is_user_logged_in() ? 403 : 401 )
	);
}

/* =========================================================================
 * 1. BÓC TÁCH TỌA ĐỘ & LƯU VÀO POST META
 * ========================================================================= */

/** Chuyển "21,0285" / "21.0285" / 21.0285 thành float, không hợp lệ thì trả null. */
function bds_map_to_float( $value ) {
	if ( is_string( $value ) ) {
		$value = str_replace( ',', '.', trim( $value ) );
	}
	return is_numeric( $value ) ? (float) $value : null;
}

function bds_map_valid_coords( $lat, $lng ) {
	return null !== $lat && null !== $lng
		&& $lat >= -90 && $lat <= 90
		&& $lng >= -180 && $lng <= 180
		&& ! ( 0.0 === (float) $lat && 0.0 === (float) $lng );
}

/**
 * Giải link rút gọn của Google Maps (maps.app.goo.gl, goo.gl/maps).
 * Chỉ đi theo redirect trong whitelist host để tránh SSRF.
 */
function bds_map_resolve_short_url( $url ) {
	$cache_key = 'bds_map_short_' . md5( $url );
	$cached    = get_transient( $cache_key );
	if ( is_string( $cached ) && '' !== $cached ) {
		return $cached;
	}
	$resolved = bds_map_resolve_short_url_uncached( $url );
	if ( '' !== $resolved ) {
		set_transient( $cache_key, $resolved, DAY_IN_SECONDS );
	}
	return $resolved;
}

function bds_map_resolve_short_url_uncached( $url ) {
	$short_hosts = array( 'maps.app.goo.gl', 'goo.gl', 'g.co' );

	for ( $i = 0; $i < 3; $i++ ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host ) {
			return '';
		}
		if ( ! in_array( strtolower( $host ), $short_hosts, true ) ) {
			return $url; // đã là link đầy đủ
		}
		$res = wp_safe_remote_get( esc_url_raw( $url ), array(
			'redirection' => 0,
			'timeout'     => 5,
			'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
			'headers'     => array( 'Accept-Language' => 'vi,en;q=0.8' ),
		) );
		if ( is_wp_error( $res ) ) {
			return '';
		}
		$loc = wp_remote_retrieve_header( $res, 'location' );
		if ( is_array( $loc ) ) {
			$loc = reset( $loc );
		}
		if ( empty( $loc ) ) {
			// Google đôi khi trả 200 kèm HTML thay vì 302: chỉ chấp nhận ghim địa điểm (!3d..!4d..) trong nội dung.
			$body = wp_remote_retrieve_body( $res );
			if ( $body && preg_match( '/!3d(-?\d{1,3}\.\d+)!4d(-?\d{1,3}\.\d+)/', $body, $bm ) ) {
				return '!3d' . $bm[1] . '!4d' . $bm[2];
			}
			return '';
		}
		$url = $loc;
	}
	return $url;
}

/**
 * Bóc lat/lng từ: link Google Maps (đầy đủ hoặc rút gọn), mã iframe embed,
 * chuỗi "21.0285,105.8542", hoặc mảng của ACF Google Map field.
 *
 * @return array{lat:float,lng:float}|null
 */
function bds_map_parse_coordinates( $raw ) {
	// ACF Google Map field: array( 'address' =>, 'lat' =>, 'lng' => )
	if ( is_array( $raw ) ) {
		$lat = bds_map_to_float( isset( $raw['lat'] ) ? $raw['lat'] : null );
		$lng = bds_map_to_float( isset( $raw['lng'] ) ? $raw['lng'] : null );
		return bds_map_valid_coords( $lat, $lng ) ? array( 'lat' => $lat, 'lng' => $lng ) : null;
	}

	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return null;
	}

	// Nếu dán nguyên mã <iframe ... src="...">
	if ( preg_match( '/src\s*=\s*["\']([^"\']+)["\']/i', $raw, $m ) ) {
		$raw = $m[1];
	}
	$raw = rawurldecode( html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) );

	if ( preg_match( '#^https?://#i', $raw ) ) {
		$raw = bds_map_resolve_short_url( $raw );
		if ( '' === $raw ) {
			return null;
		}
		$raw = rawurldecode( $raw ); // URL sau redirect vẫn còn ký tự %2C, %C2%B0...
	}

	// [regex, đảo thứ tự (lng trước lat)?]
	$patterns = array(
		array( '/!3d(-?\d{1,3}\.\d+)!4d(-?\d{1,3}\.\d+)/', false ),                    // ghim chính xác của địa điểm
		array( '/@(-?\d{1,3}\.\d+),(-?\d{1,3}\.\d+)/', false ),                        // .../@21.02,105.85,17z
		array( '/[?&](?:q|query|ll|center|destination)=(-?\d{1,3}\.\d+),\s*\+?(-?\d{1,3}\.\d+)/i', false ), // ?q=lat,lng
		array( '/!2d(-?\d{1,3}\.\d+)!3d(-?\d{1,3}\.\d+)/', true ),                     // iframe embed: !2d{lng}!3d{lat}
		array( '/^\s*(-?\d{1,3}\.\d+)\s*[,;\s]\s*(-?\d{1,3}\.\d+)\s*$/', false ),      // "lat,lng" thuần
	);

	foreach ( $patterns as $p ) {
		if ( preg_match( $p[0], $raw, $m ) ) {
			$a = (float) $m[1];
			$b = (float) $m[2];
			$lat = $p[1] ? $b : $a;
			$lng = $p[1] ? $a : $b;
			if ( bds_map_valid_coords( $lat, $lng ) ) {
				return array( 'lat' => $lat, 'lng' => $lng );
			}
		}
	}
	return null;
}

/** Ưu tiên 2 field lat/lng riêng; nếu không có thì bóc từ field lat_lng. */
function bds_map_extract_post_coordinates( $post_id ) {
	if ( '' !== BDS_MAP_FIELD_LAT && '' !== BDS_MAP_FIELD_LNG ) {
		$lat = bds_map_to_float( get_post_meta( $post_id, BDS_MAP_FIELD_LAT, true ) );
		$lng = bds_map_to_float( get_post_meta( $post_id, BDS_MAP_FIELD_LNG, true ) );
		if ( bds_map_valid_coords( $lat, $lng ) ) {
			return array( 'lat' => $lat, 'lng' => $lng );
		}
	}
	return bds_map_parse_coordinates( get_post_meta( $post_id, BDS_MAP_FIELD_LATLNG, true ) );
}

/** Ghi (hoặc xoá) meta chuẩn hoá. Trả true nếu có tọa độ. */
function bds_map_update_coordinates( $post_id ) {
	$coords = bds_map_extract_post_coordinates( $post_id );
	if ( $coords ) {
		update_post_meta( $post_id, BDS_MAP_META_LAT, round( $coords['lat'], 7 ) );
		update_post_meta( $post_id, BDS_MAP_META_LNG, round( $coords['lng'], 7 ) );
		return true;
	}
	delete_post_meta( $post_id, BDS_MAP_META_LAT );
	delete_post_meta( $post_id, BDS_MAP_META_LNG );
	return false;
}

/** Xoá cache API (đổi "phiên bản" cache thay vì xoá từng transient). */
function bds_map_flush_cache() {
	update_option( 'bds_map_cache_ver', (string) microtime( true ), false );
}

/**
 * Hook lưu bài. Nonce của form sửa bài đã được WordPress core kiểm tra;
 * ở đây ta kiểm tra thêm: không phải autosave/revision, đúng post type, đúng quyền.
 */
function bds_map_on_save_post( $post_id ) {
	if ( ! is_numeric( $post_id ) ) {
		return; // ACF có thể truyền 'options', 'user_1'...
	}
	$post_id = (int) $post_id;

	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}
	if ( BDS_MAP_POST_TYPE !== get_post_type( $post_id ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	bds_map_update_coordinates( $post_id );
	bds_map_flush_cache();
}
add_action( 'save_post_' . BDS_MAP_POST_TYPE, 'bds_map_on_save_post', 30 );
add_action( 'acf/save_post', 'bds_map_on_save_post', 30 ); // chạy sau khi ACF đã lưu field

function bds_map_flush_on_status_change( $post_id ) {
	if ( BDS_MAP_POST_TYPE === get_post_type( $post_id ) ) {
		bds_map_flush_cache();
	}
}
add_action( 'trashed_post', 'bds_map_flush_on_status_change' );
add_action( 'untrashed_post', 'bds_map_flush_on_status_change' );
add_action( 'before_delete_post', 'bds_map_flush_on_status_change' );

/* ---- Công cụ đồng bộ tọa độ cho các bài ĐÃ CÓ SẴN (có nonce + kiểm tra quyền) ---- */

add_action( 'admin_notices', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-' . BDS_MAP_POST_TYPE !== $screen->id || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_GET['bds_map_done'] ) ) {
		$links = '';
		if ( ! empty( $_GET['bds_map_fail_ids'] ) ) {
			$fail_ids = array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['bds_map_fail_ids'] ) ) ) ) );
			foreach ( $fail_ids as $fid ) {
				$edit = get_edit_post_link( $fid );
				if ( $edit ) {
					$links .= sprintf( ' <a href="%s">#%d</a>', esc_url( $edit ), (int) $fid );
				}
			}
			if ( $links ) {
				$links = ' Bài lỗi (tối đa 10):' . $links;
			}
		}
		printf(
			'<div class="notice notice-success is-dismissible"><p>%s%s</p></div>',
			esc_html(
				sprintf(
					'Đồng bộ tọa độ xong: %d bài có tọa độ, %d bài không bóc được tọa độ.',
					absint( $_GET['bds_map_done'] ),
					isset( $_GET['bds_map_fail'] ) ? absint( $_GET['bds_map_fail'] ) : 0
				)
			),
			$links // đã escape ở trên (esc_url, (int))
		);
	}

	$url = wp_nonce_url( admin_url( 'admin-post.php?action=bds_map_backfill' ), 'bds_map_backfill' );
	printf(
		'<div class="notice notice-info"><p><strong>Bản đồ BĐS:</strong> bóc tách tọa độ cho tất cả bài hiện có. <a class="button button-primary" href="%s">Đồng bộ tọa độ</a></p></div>',
		esc_url( $url )
	);
} );

add_action( 'admin_post_bds_map_backfill', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Bạn không có quyền thực hiện thao tác này.', 'default' ), 403 );
	}
	check_admin_referer( 'bds_map_backfill' ); // nonce, kiểm tra ở MỖI đợt

	// Chạy theo đợt (~12 giây/lần) rồi tự chuyển tiếp để không bị timeout.
	$state_key = 'bds_map_bf_' . get_current_user_id();
	$state     = isset( $_GET['cont'] ) ? get_transient( $state_key ) : false;
	if ( ! is_array( $state ) ) {
		$state = array( 'offset' => 0, 'ok' => 0, 'fail' => 0, 'skipped' => 0, 'fail_ids' => array() );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	$ids = get_posts( array(
		'post_type'      => BDS_MAP_POST_TYPE,
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'no_found_rows'  => true,
	) );
	$total   = count( $ids );
	$started = microtime( true );

	while ( $state['offset'] < $total && ( microtime( true ) - $started ) < 12 ) {
		$id = (int) $ids[ $state['offset'] ];
		$state['offset']++;

		// Bài đã có tọa độ thì bỏ qua => chạy lại nhiều lần vẫn nhanh.
		if ( '' !== (string) get_post_meta( $id, BDS_MAP_META_LAT, true ) ) {
			$state['skipped']++;
			continue;
		}
		if ( bds_map_update_coordinates( $id ) ) {
			$state['ok']++;
		} else {
			$state['fail']++;
			if ( count( $state['fail_ids'] ) < 10 ) {
				$state['fail_ids'][] = $id;
			}
		}
	}

	// Xong tất cả: dọn state và quay về danh sách kèm kết quả.
	if ( $state['offset'] >= $total ) {
		delete_transient( $state_key );
		bds_map_flush_cache();
		wp_safe_redirect( add_query_arg(
			array(
				'post_type'        => BDS_MAP_POST_TYPE,
				'bds_map_done'     => $state['ok'] + $state['skipped'],
				'bds_map_fail'     => $state['fail'],
				'bds_map_fail_ids' => implode( ',', array_map( 'absint', $state['fail_ids'] ) ),
			),
			admin_url( 'edit.php' )
		) );
		exit;
	}

	// Chưa xong: lưu tiến độ và tự gọi đợt kế tiếp.
	set_transient( $state_key, $state, HOUR_IN_SECONDS );
	$next = wp_nonce_url(
		add_query_arg( array( 'action' => 'bds_map_backfill', 'cont' => 1 ), admin_url( 'admin-post.php' ) ),
		'bds_map_backfill'
	);

	nocache_headers();
	header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
	printf(
		'<!doctype html><html><head><meta charset="%1$s"><meta http-equiv="refresh" content="1;url=%2$s"><title>%3$s</title></head><body style="font-family:system-ui,sans-serif;padding:40px;line-height:1.6"><h2>%3$s</h2><p>%4$s</p><p>%5$s <a href="%2$s">%6$s</a></p></body></html>',
		esc_attr( get_option( 'blog_charset' ) ),
		esc_url( $next ),
		esc_html( 'Đang đồng bộ tọa độ…' ),
		esc_html( sprintf(
			'Đã duyệt %d/%d bài. Có tọa độ: %d, lỗi: %d, bỏ qua (đã có sẵn): %d.',
			$state['offset'], $total, $state['ok'], $state['fail'], $state['skipped']
		) ),
		esc_html( 'Vui lòng không đóng trang này.' ),
		esc_html( 'Bấm vào đây nếu trang không tự chuyển.' )
	);
	exit;
} );

/* =========================================================================
 * 2. REST API:  GET /wp-json/bds-map/v1/locations
 * ========================================================================= */

/** "4.2 tỷ", "850 triệu", "4200000000", "4.200.000.000" -> số VND (float). */
function bds_map_parse_price( $raw ) {
	if ( null === $raw || '' === $raw ) {
		return 0.0;
	}
	if ( is_numeric( $raw ) ) {
		return (float) $raw;
	}

	$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $raw ), 'UTF-8' ) : strtolower( trim( (string) $raw ) );
	if ( ! preg_match( '/\d[\d.,]*/', $s, $m ) ) {
		return 0.0;
	}
	$num  = rtrim( $m[0], '.,' );
	$unit = preg_replace( '/[\d.,\s]/u', '', $s );

	$mult = 1;
	if ( 0 === strpos( $unit, 'tỷ' ) || 0 === strpos( $unit, 'tỉ' ) || 0 === strpos( $unit, 'ty' ) ) {
		$mult = 1e9;
	} elseif ( 0 === strpos( $unit, 'triệu' ) || 0 === strpos( $unit, 'trieu' ) || 0 === strpos( $unit, 'tr' ) ) {
		$mult = 1e6;
	}

	if ( $mult > 1 ) {
		$val = (float) str_replace( ',', '.', $num );
	} elseif ( preg_match( '/^\d{1,3}([.,]\d{3})+$/', $num ) ) {
		$val = (float) str_replace( array( '.', ',' ), '', $num ); // 4.200.000.000
	} else {
		$val = (float) str_replace( ',', '.', $num );
	}
	return $val * $mult;
}

/** 4200000000 -> "4.2 Tỷ" ; 850000000 -> "850 Triệu". */
function bds_map_format_price( $value ) {
	$value = (float) $value;
	if ( $value <= 0 ) {
		return 'Liên hệ';
	}
	if ( $value >= 1e9 ) {
		return rtrim( rtrim( number_format( $value / 1e9, 2, '.', '' ), '0' ), '.' ) . ' Tỷ';
	}
	if ( $value >= 1e6 ) {
		return rtrim( rtrim( number_format( $value / 1e6, 1, '.', '' ), '0' ), '.' ) . ' Triệu';
	}
	return number_format( $value, 0, ',', '.' ) . ' đ';
}

/**
 * Nhãn giá cho marker. "price_net_duan" là Text nên có thể là "4.2 tỷ", "850 triệu",
 * "3 - 4 tỷ", "Thương lượng"... Chỉ rút gọn khi là 1 con số rõ ràng, còn lại hiển thị nguyên văn.
 */
function bds_map_price_label( $raw ) {
	$raw = trim( wp_strip_all_tags( (string) $raw ) );
	if ( '' === $raw ) {
		return 'Liên hệ';
	}
	$simple = is_numeric( $raw ) || (bool) preg_match( '/^\d[\d.,]*\s*(?:tỷ|tỉ|ty|triệu|trieu|tr)?$/iu', $raw );
	if ( $simple ) {
		$value = bds_map_parse_price( $raw );
		if ( $value >= 1e6 ) {
			return bds_map_format_price( $value );
		}
	}
	return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 24, 'UTF-8' ) : substr( $raw, 0, 24 );
}

/** Ảnh đại diện; nếu chưa có thì lấy ảnh đầu tiên trong gallery "imgs_duan". */
function bds_map_get_thumbnail( $post_id ) {
	$url = get_the_post_thumbnail_url( $post_id, 'medium' );
	if ( $url ) {
		return $url;
	}
	$gallery = get_post_meta( $post_id, BDS_MAP_FIELD_GALLERY, true );
	if ( is_array( $gallery ) && ! empty( $gallery ) ) {
		$first = reset( $gallery );
		$first = is_array( $first ) && isset( $first['ID'] ) ? $first['ID'] : $first;
		if ( is_numeric( $first ) ) {
			$url = wp_get_attachment_image_url( (int) $first, 'medium' );
		}
	}
	return $url ? $url : '';
}

function bds_map_parse_area( $raw ) {
	if ( is_numeric( $raw ) ) {
		return (float) $raw;
	}
	if ( preg_match( '/\d+(?:[.,]\d+)?/', (string) $raw, $m ) ) {
		return (float) str_replace( ',', '.', $m[0] );
	}
	return 0.0;
}

function bds_map_format_area( $value ) {
	$value = (float) $value;
	if ( $value <= 0 ) {
		return '';
	}
	return rtrim( rtrim( number_format( $value, 1, ',', '.' ), '0' ), ',' ) . ' m²';
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'bds-map/v1', '/locations', array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => 'bds_map_rest_locations',
		// Mặc định yêu cầu đăng nhập (xem bds_map_user_can_view). Cookie + nonce X-WP-Nonce do JS gửi kèm.
		'permission_callback' => 'bds_map_rest_permission',
		'args'                => array(
			'limit' => array(
				'type'              => 'integer',
				'default'           => 500,
				'minimum'           => 1,
				'maximum'           => 1000,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		),
	) );
} );

function bds_map_rest_locations( WP_REST_Request $request ) {
	$limit = max( 1, min( 1000, (int) $request->get_param( 'limit' ) ) );
	$key   = 'bds_map_loc_' . md5( get_option( 'bds_map_cache_ver', '1' ) . '|' . $limit );
	$data  = get_transient( $key );

	if ( false === $data ) {
		$query = new WP_Query( array(
			'post_type'      => BDS_MAP_POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation' => 'AND',
				array( 'key' => BDS_MAP_META_LAT, 'compare' => 'EXISTS' ),
				array( 'key' => BDS_MAP_META_LNG, 'compare' => 'EXISTS' ),
			),
		) );

		$data = array();
		foreach ( $query->posts as $id ) {
			$lat = bds_map_to_float( get_post_meta( $id, BDS_MAP_META_LAT, true ) );
			$lng = bds_map_to_float( get_post_meta( $id, BDS_MAP_META_LNG, true ) );
			if ( ! bds_map_valid_coords( $lat, $lng ) ) {
				continue;
			}

			$price_raw   = get_post_meta( $id, BDS_MAP_FIELD_PRICE, true );
			$price_label = bds_map_price_label( $price_raw );
			$price       = bds_map_parse_price( $price_raw );
			$area        = bds_map_parse_area( get_post_meta( $id, BDS_MAP_FIELD_AREA, true ) );
			$thumb       = bds_map_get_thumbnail( $id );
			$sold        = (bool) get_post_meta( $id, BDS_MAP_FIELD_STATUS, true ); // 1 = Đã bán

			$data[] = array(
				'id'          => (int) $id,
				'title'       => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' ),
				'url'         => esc_url_raw( get_permalink( $id ) ),
				'thumbnail'   => $thumb ? esc_url_raw( $thumb ) : '',
				'price'       => $price,                          // số VND thô (0 nếu field là chữ)
				'price_label' => $price_label,                    // "4.2 Tỷ" hoặc nguyên văn nếu không rút gọn được
				'sold'        => $sold,                           // true = Đã bán
				'area'        => $area,                           // số m² thô
				'area_label'  => bds_map_format_area( $area ),    // "80 m²"
				'lat'         => $lat,
				'lng'         => $lng,
			);
		}
		set_transient( $key, $data, 6 * HOUR_IN_SECONDS );
	}

	$response = rest_ensure_response( $data );
	$response->header( 'Cache-Control', bds_map_login_required() ? 'private, max-age=300' : 'public, max-age=300' );
	return $response;
}

/* =========================================================================
 * 3. SHORTCODE [hien_thi_ban_do_bds] + NẠP GOOGLE MAPS
 * ========================================================================= */

/**
 * Khai báo trong wp-config.php (phía trên dòng "That's all, stop editing!"):
 *     define( 'BDS_MAP_GOOGLE_KEY', 'AIza...' );
 *     define( 'BDS_MAP_GOOGLE_MAP_ID', 'xxxxxxxxxxxxxxxx' ); // tuỳ chọn; mặc định DEMO_MAP_ID
 * Key phải được GIỚI HẠN theo HTTP referrer (https://tenmiencuaban.com/*) trong Google Cloud Console.
 */
function bds_map_google_key() {
	$key = defined( 'BDS_MAP_GOOGLE_KEY' ) ? (string) BDS_MAP_GOOGLE_KEY : '';
	return (string) apply_filters( 'bds_map_google_key', $key );
}

/**
 * Tự động hỏi vị trí khi mở trang? Mặc định: CÓ.
 * Tắt (chỉ hỏi khi người dùng bấm nút "Vị trí của tôi") bằng cách thêm vào wp-config.php:
 *     define( 'BDS_MAP_AUTO_LOCATE', false );
 */
function bds_map_auto_locate() {
	$on = ! defined( 'BDS_MAP_AUTO_LOCATE' ) || (bool) BDS_MAP_AUTO_LOCATE;
	return (bool) apply_filters( 'bds_map_auto_locate', $on );
}

function bds_map_google_map_id() {
	$id = defined( 'BDS_MAP_GOOGLE_MAP_ID' ) ? trim( (string) BDS_MAP_GOOGLE_MAP_ID ) : '';
	// Bỏ qua giá trị mẫu chưa thay (ví dụ 'xxxxxxxxxxxxxxxx') và dùng DEMO_MAP_ID để bản đồ vẫn chạy.
	if ( '' === $id || preg_match( '/^x+$/i', $id ) ) {
		$id = 'DEMO_MAP_ID';
	}
	return (string) apply_filters( 'bds_map_google_map_id', $id );
}

/** Đường dẫn tuyệt đối của 1 file asset (cùng thư mục với bds-map.php, hoặc thư mục con ASSET_SUBDIR). */
function bds_map_asset_path( $file ) {
	$sub = '' !== BDS_MAP_ASSET_SUBDIR ? trailingslashit( trim( BDS_MAP_ASSET_SUBDIR, '/\\' ) ) : '';
	return trailingslashit( wp_normalize_path( __DIR__ ) ) . $sub . $file;
}

/** URL của 1 file asset: suy ra từ vị trí thật của file này trong wp-content, nên không cần cấu hình đường dẫn. */
function bds_map_asset_url( $file ) {
	$sub  = '' !== BDS_MAP_ASSET_SUBDIR ? trailingslashit( trim( BDS_MAP_ASSET_SUBDIR, '/\\' ) ) : '';
	$dir  = wp_normalize_path( __DIR__ );
	$root = wp_normalize_path( WP_CONTENT_DIR );
	if ( 0 === strpos( $dir, $root ) ) {
		return content_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/' . $sub . $file );
	}
	return get_theme_file_uri( 'bds-map-google/' . $sub . $file ); // dự phòng khi nằm ngoài wp-content
}

function bds_map_register_assets() {
	$ver = function ( $file ) {
		$path = bds_map_asset_path( $file );
		return file_exists( $path ) ? (string) filemtime( $path ) : '1.0.0';
	};

	wp_register_style( 'bds-map', bds_map_asset_url( 'bds-map.css' ), array(), $ver( 'bds-map.css' ) );
	// Thư viện gom cụm @googlemaps/markerclusterer 2.6.2 (Apache-2.0), lưu cục bộ, không dùng CDN.
	wp_register_script( 'bds-markerclusterer', bds_map_asset_url( 'markerclusterer.min.js' ), array(), $ver( 'markerclusterer.min.js' ), false );
	wp_register_script( 'bds-map', bds_map_asset_url( 'bds-map.js' ), array( 'bds-markerclusterer' ), $ver( 'bds-map.js' ), false );

	wp_localize_script( 'bds-map', 'BDS_MAP', array(
		'endpoint' => esc_url_raw( rest_url( 'bds-map/v1/locations' ) ),
		// Chỉ gửi nonce cho người dùng đã đăng nhập (trang cache cho khách sẽ không bị nonce cũ).
		'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
		'apiKey'   => bds_map_google_key(),
		'mapId'    => bds_map_google_map_id(),
		// Chỉ quản trị viên mới thấy mã lỗi chi tiết của Google trên trang.
		'debug'    => current_user_can( 'manage_options' ),
		'autoLocate' => bds_map_auto_locate(),
	) );

	// Nạp sớm (trong <head>) nếu trang hiện tại dùng shortcode hoặc page template.
	$post = get_post();
	if ( is_singular() && $post && ( has_shortcode( $post->post_content, BDS_MAP_SHORTCODE ) || is_page_template( BDS_MAP_TEMPLATE ) ) ) {
		bds_map_enqueue_assets();
	}
}
add_action( 'wp_enqueue_scripts', 'bds_map_register_assets' );

function bds_map_enqueue_assets() {
	wp_enqueue_style( 'bds-map' );
	wp_enqueue_script( 'bds-map' );
}

// Báo cho WP Rocket / Autoptimize / Cloudflare Rocket Loader không trì hoãn hay gộp 2 file script này.
add_filter( 'script_loader_tag', function ( $tag, $handle ) {
	if ( in_array( $handle, array( 'bds-markerclusterer', 'bds-map' ), true ) ) {
		$tag = str_replace( '<script ', '<script data-cfasync="false" data-no-defer="1" data-no-minify="1" data-no-optimize="1" nowprocket ', $tag );
	}
	return $tag;
}, 10, 2 );

/**
 * Ghi nhận 1 lượt mở bản đồ cho ngày hôm nay (ước tính số lượt tải bản đồ Google bị tính phí).
 * Chỉ giữ 62 ngày gần nhất. Lưu không autoload nên không làm chậm mọi trang.
 */
function bds_map_count_load() {
	$stats = get_option( BDS_MAP_LOADS_OPTION, array() );
	if ( ! is_array( $stats ) ) {
		$stats = array();
	}
	$day           = wp_date( 'Y-m-d' );
	$stats[ $day ] = isset( $stats[ $day ] ) ? (int) $stats[ $day ] + 1 : 1;
	krsort( $stats );
	update_option( BDS_MAP_LOADS_OPTION, array_slice( $stats, 0, 62, true ), false );
}

/**
 * [hien_thi_ban_do_bds fullscreen="yes" radius="20" list="yes" height="80vh" limit="500"]
 *   radius : bán kính (km) quanh vị trí người dùng khi họ cho phép truy cập vị trí
 *   list   : yes/no – hiện danh sách dự án bên trái
 *   base   : satellite (mặc định, ảnh vệ tinh kèm nhãn) | street – nền khi mở trang
 */
function bds_map_shortcode( $atts ) {
	// Chưa đăng nhập: không in bản đồ, không nạp JS/CSS, chỉ hiện lời nhắc đăng nhập.
	if ( ! bds_map_user_can_view() ) {
		return bds_map_login_notice_html();
	}

	static $instance = 0;
	$instance++;

	if ( '' === bds_map_google_key() ) {
		return current_user_can( 'manage_options' )
			? '<p style="padding:14px 16px;background:#fff3cd;border:1px solid #e6c85c;border-radius:6px">'
				. esc_html( 'Bản đồ BĐS: chưa cấu hình Google Maps API key. Thêm define( \'BDS_MAP_GOOGLE_KEY\', \'...\' ); vào wp-config.php.' )
				. '</p>'
			: '';
	}

	$atts = shortcode_atts( array(
		'height'     => '80vh',
		'fullscreen' => 'no',
		'center'     => '16.047,108.206', // chỉ dùng trước khi tải xong dữ liệu
		'zoom'       => 6,
		'limit'      => 500,
		'radius'     => 20,
		'list'       => 'yes',
		'base'       => 'satellite', // satellite | street
	), $atts, BDS_MAP_SHORTCODE );

	// Sanitize từng thuộc tính.
	$height = preg_match( '/^\d+(\.\d+)?(px|vh|rem|em|%)$/', trim( $atts['height'] ) ) ? trim( $atts['height'] ) : '80vh';
	$full   = in_array( strtolower( $atts['fullscreen'] ), array( 'yes', 'true', '1' ), true );
	$list   = in_array( strtolower( $atts['list'] ), array( 'no', 'false', '0' ), true ) ? '0' : '1';
	$zoom   = max( 1, min( 19, absint( $atts['zoom'] ) ) );
	$limit  = max( 1, min( 1000, absint( $atts['limit'] ) ) );
	$radius = max( 1, min( 200, absint( $atts['radius'] ) ) );
	$base   = 'street' === strtolower( $atts['base'] ) ? 'street' : 'satellite';

	$center = array_map( 'bds_map_to_float', explode( ',', (string) $atts['center'] ) );
	if ( count( $center ) !== 2 || ! bds_map_valid_coords( $center[0], $center[1] ) ) {
		$center = array( 16.047, 108.206 );
	}

	bds_map_enqueue_assets(); // dự phòng khi shortcode nằm trong widget / builder
	bds_map_count_load();

	return sprintf(
		'<div class="bdsg-wrap%1$s"><div id="bdsg-%2$d" class="bdsg" style="height:%3$s" data-center="%4$s" data-zoom="%5$d" data-limit="%6$d" data-fullscreen="%7$s" data-radius="%8$d" data-list="%9$s" data-base="%12$s"><div class="bdsg__status">%10$s</div></div><noscript>%11$s</noscript></div>',
		$full ? ' bdsg-wrap--full' : '',
		$instance,
		esc_attr( $height ),
		esc_attr( $center[0] . ',' . $center[1] ),
		$zoom,
		$limit,
		$full ? '1' : '0',
		$radius,
		$list,
		esc_html( 'Đang tải bản đồ…' ),
		esc_html( 'Vui lòng bật JavaScript để xem bản đồ.' ),
		esc_attr( $base )
	);
}
add_shortcode( BDS_MAP_SHORTCODE, 'bds_map_shortcode' );
