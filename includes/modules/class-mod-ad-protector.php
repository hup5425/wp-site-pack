<?php
/**
 * 모듈: 애드 프로텍터. (가장 복잡 — 통계 브릿지 사용)
 *  - 두 단계(0.5.8 · 사장님 결정 2026-12-04):
 *      숨김 — N회 클릭되면 그 브라우저에서 광고를 hide_hours 동안 숨긴다(차단 기록에 안 남김).
 *      차단 — 숨긴 뒤 window_min 안에 같은 IP 에서 또 클릭이 오면 unblock_days 동안 IP 차단(기록).
 *    예전(0.5.7 까지)은 «N회까지 허용, 넘으면 차단» 이라 1 로 두면 두 번째 클릭까지 이뤄졌다.
 *  - 허용/차단 IP·차단 국가. 차단 시 광고 숨김/모달. CloudFlare 연동(옵션).
 *  - IP 해시·국가는 통계(class-geo)에서 읽어 재사용, 없으면 자체 폴백.
 *  - 차단 기록은 전용 테이블 {prefix}wsp_ad_blocks (설정 옵션과 따로라 저장 충돌 없음).
 *
 * 🔴 페이지 캐시(Breeze)+CDN 전제 — HTML 에는 방문자마다 달라지는 값을 넣지 않는다.
 *    HTML(캐시됨)   : ajax 주소 · 액션 이름 같은 **모든 방문자에게 같은 설정**만.
 *    admin-ajax(캐시 안 됨): 차단 여부 · 안내 문구 · nonce 를 그때그때 판단해 돌려준다.
 *    예전에는 차단 여부와 nonce 를 HTML 에 박아서, 한 사람이 차단되면 그 HTML 이 25분간
 *    남들에게도 나가 안내창이 뜨고(①), 캐시된 낡은 nonce 로 보낸 클릭 집계는 조용히 버려졌다(②).
 *
 * @package wp-site-pack
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WSP_Mod_Ad_Protector extends WSP_Module {

	/** 차단 기록 표 버전 — 2: 지역·통신사·눌린 글·유입·기기·차단 방식 칸(0.5.5). */
	const DB_VER = 3;

	public function id()   { return 'ad_protector'; }
	public function name() { return '애드 프로텍터'; }
	public function desc() { return '광고를 반복 클릭하는 IP를 감지·차단해 무효 클릭을 줄입니다.'; }
	public function icon() { return 'dashicons-shield'; }

	public function default_settings() {
		return array(
			'max_clicks'   => 1,   // 이만큼 클릭되면 숨긴다.
			'hide_hours'   => 24,  // 숨기는 시간(브라우저 기준이라 길어도 남이 피해 보지 않는다).
			'window_min'   => 30,  // 숨긴 뒤 이 시간 안에 같은 IP 에서 또 오면 차단(IP 는 여러 사람이 돌려 써서 짧게 둔다).
			'unblock_days' => 30,
			'no_blog_ads'  => 0,   // 네이버 블로그에서 온 방문자에게 광고를 부르지 않는다(게재 제한 중인 계정의 사이트에서 켠다 · 2026-12-08).
			'use_cf'       => 0,
			'cf_token'     => '',
			'cf_zone'      => '',
			'proxy_cdn'    => 0,
			'allow_ips'    => array(),
			'block_ips'    => array(),
			'block_countries' => array(),
			// 차단 때 안내창 — 기본은 끔(사장님 결정 2026-12-04). 일부러 누르는 사람에게 «걸렸다» 고 알려 주면
			// 브라우저를 바꿔 다시 온다. 끄면 광고만 조용히 빠진다.
			'show_modal'   => 0,
			'modal_text'   => '비정상적인 광고 클릭이 감지되어 이 페이지의 광고 표시가 제한되었습니다.',
		);
	}

	protected function table() {
		global $wpdb;
		return $wpdb->prefix . 'wsp_ad_blocks';
	}

	/** 광고 클릭 재기 표(0.5.18) — 뜬 뒤 몇 ms 만에 눌렸나 · 누르고 몇 ms 만에 돌아왔나. IP·주소는 두지 않는다. */
	protected function clicks_table() {
		global $wpdb;
		return $wpdb->prefix . 'wsp_ad_clicks';
	}

	public function on_activate() {
		global $wpdb;
		$table   = $this->table();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			ip_hash CHAR(32) NOT NULL,
			ip VARCHAR(64) NOT NULL DEFAULT '',
			country CHAR(2) NOT NULL DEFAULT '',
			clicks INT UNSIGNED NOT NULL DEFAULT 0,
			blocked_at DATETIME NOT NULL,
			expires_at DATETIME NULL,
			region VARCHAR(60) NOT NULL DEFAULT '',
			city VARCHAR(60) NOT NULL DEFAULT '',
			isp VARCHAR(120) NOT NULL DEFAULT '',
			net VARCHAR(30) NOT NULL DEFAULT '',
			page VARCHAR(255) NOT NULL DEFAULT '',
			src VARCHAR(120) NOT NULL DEFAULT '',
			ua VARCHAR(80) NOT NULL DEFAULT '',
			how VARCHAR(10) NOT NULL DEFAULT '',
			PRIMARY KEY (id),
			KEY ip_hash (ip_hash)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		// kind: c 센 클릭 · r 이미 차단된 방문자 · d 3초 안 연타 · a 허용 IP
		// page_ms: 페이지를 연 때부터 클릭까지 · shown_ms: 눌린 광고 칸이 그려진 때부터 클릭까지 · back_ms: 누르고 돌아오기까지(NULL = 안 돌아옴)
		$ct = $this->clicks_table();
		dbDelta( "CREATE TABLE {$ct} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			clicked_at DATETIME NOT NULL,
			slot VARCHAR(60) NOT NULL DEFAULT '',
			kind CHAR(1) NOT NULL DEFAULT 'c',
			page_ms INT UNSIGNED NULL,
			shown_ms INT UNSIGNED NULL,
			back_ms INT UNSIGNED NULL,
			cid CHAR(16) NOT NULL DEFAULT '',
			PRIMARY KEY (id),
			KEY clicked_at (clicked_at),
			KEY cid (cid)
		) {$charset};" );
		update_option( 'wsp_adp_db', self::DB_VER );
	}

	/** 표 모양이 바뀐 버전으로 올라왔으면 칸을 더한다(모듈을 껐다 켜지 않아도). */
	protected function maybe_upgrade_table() {
		if ( (int) get_option( 'wsp_adp_db', 0 ) !== self::DB_VER ) {
			$this->on_activate();
		}
	}

	public function register() {
		$this->maybe_upgrade_table();
		// 프런트: 광고 클릭 감지 스크립트(방문자와 무관한 설정만 실어 보낸다).
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		// 머리 맨 앞: 이 브라우저가 차단돼 있으면 광고 요청 자체를 멈춘다(애드센스 로더보다 먼저 나가야 한다).
		add_action( 'wp_head', array( $this, 'head_guard' ), 0 );
		// AJAX: 지금 이 방문자가 차단 대상인지(캐시를 타지 않는 자리).
		add_action( 'wp_ajax_wsp_ad_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_nopriv_wsp_ad_status', array( $this, 'ajax_status' ) );
		// AJAX: 클릭 카운트.
		add_action( 'wp_ajax_wsp_ad_click', array( $this, 'ajax_click' ) );
		add_action( 'wp_ajax_nopriv_wsp_ad_click', array( $this, 'ajax_click' ) );
		// AJAX: 광고를 누른 방문자가 돌아왔다(재기만 — 세거나 막지 않는다).
		add_action( 'wp_ajax_wsp_ad_back', array( $this, 'ajax_back' ) );
		add_action( 'wp_ajax_nopriv_wsp_ad_back', array( $this, 'ajax_back' ) );
		// 만료 차단 자동 해제(가벼운 게이트).
		add_action( 'wp_loaded', array( $this, 'maybe_purge_expired' ) );
	}

	/**
	 * 프런트 자원 등록.
	 *
	 * 🔴 여기서 내보내는 값은 **누가 보든 똑같아야 한다**(이 HTML 이 캐시되어 25분간 모두에게 나간다).
	 *    그래서 차단 여부·안내 문구·nonce 는 넣지 않는다 — 페이지가 뜬 뒤 JS 가 admin-ajax 로 물어본다.
	 *    "로그인 편집자면 스크립트를 아예 빼는" 분기도 없앴다. 그것도 사람마다 HTML 이 달라지는 자리라,
	 *    편집자가 연 페이지가 캐시되면 남들에게도 감지가 빠진 HTML 이 나간다. 제외 판단 역시 admin-ajax 가 한다.
	 */
	public function assets() {
		if ( is_admin() ) {
			return;
		}
		WSP_Assets::front_style( 'ad-protector' );
		WSP_Assets::front_script( 'ad-protector', array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'status' => 'wsp_ad_status',
			'click'  => 'wsp_ad_click',
			'back'   => 'wsp_ad_back',
		), 'WSP_ADP' );
	}

	/**
	 * 차단된 브라우저에서는 광고를 아예 부르지 않는다.
	 *
	 * 누구에게나 똑같은 글자라 캐시돼도 된다 — 판단은 방문자 브라우저의 localStorage 가 한다
	 * (`wsp_adp_b` = 차단 만료 시각. ad-protector.js 가 적는다).
	 * `adsbygoogle.pauseAdRequests = 1` 은 애드센스가 정식으로 주는 «광고 요청 멈춤» 스위치다.
	 * 예전에는 광고가 뜬 뒤 CSS 로 숨겨서, 차단된 사람에게도 노출이 잡히고 잠깐 보였다.
	 */
	public function head_guard() {
		if ( is_admin() ) {
			return;
		}
		echo "<script>try{var wspB=+localStorage.getItem('wsp_adp_b');if(wspB&&wspB>Date.now()){(window.adsbygoogle=window.adsbygoogle||[]).pauseAdRequests=1;document.documentElement.className+=' wsp-adp-blocked';}}catch(e){}</script>\n";
		// 네이버 블로그에서 온 방문자 — 그 탭에서 보는 동안은 광고를 부르지 않는다(다음 쪽으로 넘어가도 · sessionStorage).
		// 페이지 캐시가 있어도 되게 브라우저에서 가른다. 숨김·차단(wsp_adp_b)과는 따로 센다.
		$s = $this->settings();
		if ( ! empty( $s['no_blog_ads'] ) ) {
			echo "<script>try{var wspH=(document.referrer.match(/^https?:\\/\\/([^\\/:]+)/)||[])[1]||'';if(/(^|\\.)blog\\.naver\\.com$/.test(wspH)||sessionStorage.getItem('wsp_adp_nb')){sessionStorage.setItem('wsp_adp_nb','1');(window.adsbygoogle=window.adsbygoogle||[]).pauseAdRequests=1;document.documentElement.className+=' wsp-adp-nb';}}catch(e){}</script>\n";
		}
	}

	/** 지금 차단되면 며칠 뒤 풀리는지(초). 0 일(영구)이면 10년. */
	protected function block_ttl() {
		$s    = $this->settings();
		$days = (int) $s['unblock_days'];
		return ( $days > 0 ? $days : 3650 ) * DAY_IN_SECONDS;
	}

	/** N회 클릭된 브라우저에서 광고를 숨기는 시간(초). */
	protected function hide_ttl() {
		$s = $this->settings();
		return max( 1, (int) $s['hide_hours'] ) * HOUR_IN_SECONDS;
	}

	/** «차단 기록 전체 삭제» 를 한 횟수 — 브라우저에 적어 둔 차단도 같이 풀리게 하는 표시. */
	protected function epoch() {
		return (int) get_option( 'wsp_adp_epoch', 0 );
	}

	/**
	 * 하루치 숫자를 하나 올린다 — 감지가 실제로 되는지 밖에서(서버 관리 도구 «광고 감시») 볼 수 있게.
	 *
	 *  clicks  : 감지한 광고 클릭(차단 전 방문자)
	 *  hides   : 광고를 숨긴 횟수(N회에 닿음 — 차단이 아니다)
 *  blocks  : 새로 차단한 횟수(숨긴 뒤 같은 IP 에서 또 클릭)
	 *  refused : 이미 차단된 방문자가 또 누른 횟수(광고가 숨기 전 그 페이지에서)
	 *  over    : (0.5.7 까지) 브라우저 집계로 걸린 차단 — 이제 쓰지 않는다
	 *
	 * 60일치만 둔다. 자동 로드하지 않는다(클릭이 있을 때만 읽고 쓴다).
	 * 애드센스가 보고한 클릭 수와 clicks 를 견주면 감지율이 나온다.
	 */
	protected function bump( $what ) {
		$log = get_option( 'wsp_adp_daily', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$day = current_time( 'Y-m-d' );
		if ( ! isset( $log[ $day ] ) ) {
			$log[ $day ] = array();
			if ( count( $log ) > 60 ) {
				ksort( $log );
				$log = array_slice( $log, -60, null, true );
			}
		}
		$log[ $day ][ $what ] = ( isset( $log[ $day ][ $what ] ) ? (int) $log[ $day ][ $what ] : 0 ) + 1;
		update_option( 'wsp_adp_daily', $log, false );
	}

	/** 로그인한 편집자(관리자·에디터 등)는 추적/차단에서 제외 — 본인이 차단되는 사고 방지. */
	protected function is_exempt_user() {
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/** 이 방문자의 IP. 전달 헤더는 '프록시/CDN 뒤에 있음' 을 켠 경우에만 읽는다. */
	protected function client_ip() {
		$s = $this->settings();
		return WSP_Stats_Bridge::client_ip( ! empty( $s['proxy_cdn'] ) );
	}

	/**
	 * 지금 이 방문자의 상태를 알려 준다(캐시 안 되는 자리).
	 *
	 * admin-ajax.php 는 워드프레스가 맨 앞에서 nocache_headers() 를 부르고 POST 로만 보내므로
	 * Breeze 페이지 캐시도 CDN 도 저장하지 않는다 → 사람마다 다른 이 답은 여기서만 만든다.
	 *
	 *  state: off(추적 제외) · watch(감시만) · blocked(차단)
	 *  nonce: 방금 만든 것이라 캐시 때문에 낡을 일이 없다. 클릭 보고에 그대로 쓴다.
	 */
	public function ajax_status() {
		nocache_headers();
		if ( $this->is_exempt_user() ) {
			wp_send_json_success( array( 'state' => 'off' ) );
		}
		$s  = $this->settings();
		$ip = $this->client_ip();
		$blocked = ( '' !== $ip && $this->is_blocked( $ip ) );
		$allowed = ( '' !== $ip && in_array( $ip, (array) $s['allow_ips'], true ) );
		wp_send_json_success( array(
			// allow = 허용 IP(브라우저에 남은 차단 표시도 지운다).
			'state' => $blocked ? 'blocked' : ( $allowed ? 'allow' : 'watch' ),
			'text'  => $blocked ? $s['modal_text'] : '',
			// 안내창을 띄울지(끄면 광고만 조용히 숨긴다).
			'modal' => empty( $s['show_modal'] ) ? 0 : 1,
			// 브라우저 쪽에서만 차단된 경우(IP 가 바뀐 같은 사람)에 띄울 문구.
			'btext' => $s['modal_text'],
			// 서버가 차단 중이라고 답하는 동안은 하루씩 이어 붙인다(풀리면 하루 안에 따라 풀린다).
			'ttl'   => DAY_IN_SECONDS,
			'max'   => max( 1, (int) $s['max_clicks'] ),
			// 숨기는 시간(초) — 브라우저가 스스로 세어 max 에 닿으면 이만큼 숨긴다.
			'hide'  => $this->hide_ttl(),
			'epoch' => $this->epoch(),
			// 비로그인 방문자에게 워드프레스 nonce 는 뜻이 약하지만, 남의 사이트에서 쏘는
			// 요청을 걸러 주기는 한다. 캐시된 HTML 이 아니라 이 답으로 주므로 늘 유효하다.
			'nonce' => wp_create_nonce( 'wsp_ad' ),
		) );
	}

	/**
	 * 이 IP가 차단 대상인지(수동 차단 IP / 차단 국가 / 시간창 초과 기록).
	 *
	 * @param string $ip
	 * @return bool
	 */
	public function is_blocked( $ip ) {
		if ( '' === $ip ) {
			return false;
		}
		$s = $this->settings();

		// 허용 IP 는 항상 통과.
		if ( in_array( $ip, (array) $s['allow_ips'], true ) ) {
			return false;
		}
		// 수동 차단 IP.
		if ( in_array( $ip, (array) $s['block_ips'], true ) ) {
			return true;
		}
		// 차단 국가.
		if ( ! empty( $s['block_countries'] ) ) {
			$country = WSP_Stats_Bridge::country_code( $ip );
			if ( $country && in_array( $country, (array) $s['block_countries'], true ) ) {
				return true;
			}
		}
		// 자동 차단 기록(미만료).
		global $wpdb;
		$hash  = WSP_Stats_Bridge::ip_hash( $ip );
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE ip_hash = %s AND ( expires_at IS NULL OR expires_at > %s ) LIMIT 1",
			$hash, current_time( 'mysql' )
		) );
		return (bool) $row;
	}

	/** 광고 클릭 AJAX — 세고, max 에 닿으면 «숨김», 숨긴 뒤 또 오면 «차단». */
	public function ajax_click() {
		nocache_headers();
		$s = $this->settings();
		// nonce 는 상태 응답에서 갓 받은 것이라 정상이면 반드시 맞는다.
		// 틀리면(페이지를 12시간 넘게 열어 둔 경우 등) 조용히 버리지 말고 다시 받아 오라고 알린다.
		if ( ! check_ajax_referer( 'wsp_ad', 'nonce', false ) ) {
			wp_send_json_error( array( 'renew' => 1 ) );
		}
		// 로그인 편집자는 집계·차단하지 않음.
		if ( $this->is_exempt_user() ) {
			wp_send_json_success( array( 'blocked' => 0 ) );
		}
		$ip = $this->client_ip();
		if ( '' === $ip ) {
			wp_send_json_success( array( 'blocked' => 0 ) );
		}
		if ( in_array( $ip, (array) $s['allow_ips'], true ) ) {
			$this->log_click( 'a' );
			wp_send_json_success( array( 'blocked' => 0 ) );
		}
		if ( $this->is_blocked( $ip ) ) {
			$this->log_click( 'r' );
			$this->bump( 'refused' );
			wp_send_json_success( array( 'blocked' => 1, 'text' => $s['modal_text'], 'ttl' => DAY_IN_SECONDS ) );
		}
		$hash   = WSP_Stats_Bridge::ip_hash( $ip );
		$key    = 'wsp_adc_' . $hash;
		$window = max( 1, (int) $s['window_min'] ) * MINUTE_IN_SECONDS;
		$max    = max( 1, (int) $s['max_clicks'] );
		$now    = time();
		// 기록 = array( n: 횟수, t: 마지막 클릭 시각 ). 0.5.7 까지는 횟수(숫자)만 두었다.
		$rec   = get_transient( $key );
		$count = is_array( $rec ) ? (int) ( $rec['n'] ?? 0 ) : (int) $rec;
		$last  = is_array( $rec ) ? (int) ( $rec['t'] ?? 0 ) : 0;

		// 연타는 봐준다 — 앞 클릭 뒤 3초 안에 온 것은 같은 클릭으로 본다(세지도 차단하지도 않는다).
		if ( $last && $now - $last <= 3 ) {
			$this->log_click( 'd' );
			wp_send_json_success( array( 'blocked' => 0, 'hide' => $count >= $max ? 1 : 0, 'ttl' => $this->hide_ttl() ) );
		}

		$this->log_click( 'c' );
		$this->bump( 'clicks' );
		$count++;
		set_transient( $key, array( 'n' => $count, 't' => $now ), $window );

		// 숨긴 뒤(이미 max 에 닿았는데) 같은 IP 에서 또 왔다 — 브라우저를 바꾸거나 기록을 지우고 다시 누른 것 → 차단.
		if ( $count > $max ) {
			$this->bump( 'blocks' );
			$this->block_ip( $ip, $hash, $count, 'ip' );
			wp_send_json_success( array( 'blocked' => 1, 'text' => $s['modal_text'], 'ttl' => $this->block_ttl() ) );
		}
		// max 에 닿았다 — 광고를 숨기라고 알린다(차단 기록은 남기지 않는다).
		if ( $count === $max ) {
			$this->bump( 'hides' );
			wp_send_json_success( array( 'blocked' => 0, 'hide' => 1, 'ttl' => $this->hide_ttl() ) );
		}
		wp_send_json_success( array( 'blocked' => 0 ) );
	}

	/** 클릭 보고에 붙어 온 재기 값을 한 줄 남긴다(동작에는 영향 없음 · 실패해도 조용히). */
	protected function log_click( $kind ) {
		global $wpdb;
		$ms   = function ( $k ) {
			$v = isset( $_POST[ $k ] ) ? trim( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security
			return ( '' === $v || ! is_numeric( $v ) ) ? null : min( 86400000, max( 0, (int) $v ) );
		};
		$slot = isset( $_POST['slot'] ) ? sanitize_text_field( wp_unslash( $_POST['slot'] ) ) : ''; // phpcs:ignore WordPress.Security
		$cid  = isset( $_POST['cid'] ) ? preg_replace( '/[^0-9a-f]/', '', strtolower( (string) wp_unslash( $_POST['cid'] ) ) ) : ''; // phpcs:ignore WordPress.Security
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $this->clicks_table(), array(
			'clicked_at' => current_time( 'mysql' ),
			'slot'     => mb_substr( $slot, 0, 60 ),
			'kind'     => $kind,
			'page_ms'  => $ms( 'pms' ),
			'shown_ms' => $ms( 'sms' ),
			'cid'      => substr( $cid, 0, 16 ),
		) );
	}

	/** 광고를 누른 방문자가 돌아왔다 — 그 클릭 줄에 걸린 시간을 적는다(한 번만 · 1시간 안의 줄만). */
	public function ajax_back() {
		nocache_headers();
		if ( ! check_ajax_referer( 'wsp_ad', 'nonce', false ) || $this->is_exempt_user() ) {
			wp_send_json_success();
		}
		$cid = isset( $_POST['cid'] ) ? preg_replace( '/[^0-9a-f]/', '', strtolower( (string) wp_unslash( $_POST['cid'] ) ) ) : ''; // phpcs:ignore WordPress.Security
		$ms  = isset( $_POST['ms'] ) ? (int) $_POST['ms'] : -1; // phpcs:ignore WordPress.Security
		if ( 16 !== strlen( $cid ) || $ms < 0 || $ms > 30 * MINUTE_IN_SECONDS * 1000 ) {
			wp_send_json_success();
		}
		global $wpdb;
		$t = $this->clicks_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET back_ms = %d WHERE cid = %s AND back_ms IS NULL AND clicked_at >= %s",
			$ms, $cid, gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - HOUR_IN_SECONDS )
		) );
		wp_send_json_success();
	}

	protected function block_ip( $ip, $hash, $clicks, $how = 'ip' ) {
		global $wpdb;
		$s       = $this->settings();
		$country = WSP_Stats_Bridge::country_code( $ip );
		$expires = $s['unblock_days'] > 0
			? gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) + (int) $s['unblock_days'] * DAY_IN_SECONDS )
			: null;
		$info = $this->ip_info( array( $ip ) );
		$info = isset( $info[ $ip ] ) ? $info[ $ip ] : array();
		// 눌린 글 = 이 보고를 보낸 페이지(브라우저가 붙이는 Referer). 유입 = 그 방문이 처음 들어온 곳(JS 가 보낸다).
		$page = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$ref  = isset( $_POST['ref'] ) ? esc_url_raw( wp_unslash( $_POST['ref'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $this->table(), array(
			'ip_hash'    => $hash,
			'ip'         => $ip,
			'country'    => $country ? $country : ( isset( $info['cc'] ) ? $info['cc'] : '' ),
			'clicks'     => (int) $clicks,
			'blocked_at' => current_time( 'mysql' ),
			'expires_at' => $expires,
			'region'     => isset( $info['region'] ) ? $info['region'] : '',
			'city'       => isset( $info['city'] ) ? $info['city'] : '',
			'isp'        => isset( $info['isp'] ) ? $info['isp'] : '',
			'net'        => isset( $info['net'] ) ? $info['net'] : '',
			'page'       => mb_substr( (string) wp_parse_url( $page, PHP_URL_PATH ) . ( wp_parse_url( $page, PHP_URL_QUERY ) ? '?' . wp_parse_url( $page, PHP_URL_QUERY ) : '' ), 0, 255 ),
			'src'        => mb_substr( self::source_label( $ref ), 0, 120 ),
			'ua'         => mb_substr( self::ua_label( $ua ), 0, 80 ),
			'how'        => 'browser' === $how ? 'browser' : 'ip',
		) );

		// CloudFlare 연동(옵션): 엣지에서 IP 차단.
		if ( ! empty( $s['use_cf'] ) && $s['cf_token'] && $s['cf_zone'] ) {
			$this->cf_block( $ip, $s['cf_token'], $s['cf_zone'] );
		}
	}

	/**
	 * IP 의 지역·통신사·회선 종류. ip-api.com 묶음 조회(한 번에 100개까지 · 무료는 http 뿐 · 분당 15번).
	 * 방문자통계 플러그인이 국가 판별에 쓰는 곳과 같다. 실패하면 빈 배열 — 차단은 그대로 된다.
	 *
	 * @param string[] $ips
	 * @return array ip => array( region, city, isp, net, cc )
	 */
	protected function ip_info( $ips ) {
		$ips = array_values( array_unique( array_filter( array_map( 'strval', (array) $ips ) ) ) );
		if ( ! $ips ) {
			return array();
		}
		$body = array();
		foreach ( array_slice( $ips, 0, 100 ) as $ip ) {
			$body[] = array( 'query' => $ip, 'fields' => 'status,countryCode,regionName,city,isp,org,mobile,proxy,hosting,query' );
		}
		$res = wp_remote_post( 'http://ip-api.com/batch', array(
			'timeout' => 4,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array();
		}
		$rows = json_decode( wp_remote_retrieve_body( $res ), true );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( ! is_array( $r ) || empty( $r['query'] ) || 'success' !== ( $r['status'] ?? '' ) ) {
				continue;
			}
			$net = array();
			if ( ! empty( $r['mobile'] ) )  { $net[] = '모바일'; }
			if ( ! empty( $r['proxy'] ) )   { $net[] = 'VPN·프록시'; }
			if ( ! empty( $r['hosting'] ) ) { $net[] = '서버 회선'; }
			$isp = (string) ( $r['isp'] ?? '' );
			if ( '' === $isp ) { $isp = (string) ( $r['org'] ?? '' ); }
			$out[ $r['query'] ] = array(
				'region' => mb_substr( self::region_ko( sanitize_text_field( (string) ( $r['regionName'] ?? '' ) ) ), 0, 60 ),
				'city'   => mb_substr( sanitize_text_field( (string) ( $r['city'] ?? '' ) ), 0, 60 ),
				'isp'    => mb_substr( sanitize_text_field( $isp ), 0, 120 ),
				'net'    => $net ? implode( ',', $net ) : '일반',
				'cc'     => strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $r['countryCode'] ?? '' ) ), 0, 2 ) ),
			);
		}
		return $out;
	}

	/** ip-api 는 한국어 이름을 주지 않는다 — 우리나라 시·도만 한글로 바꾼다(시·군·구는 로마자 그대로). */
	public static function region_ko( $name ) {
		$map = array(
			'Seoul' => '서울', 'Busan' => '부산', 'Daegu' => '대구', 'Incheon' => '인천', 'Gwangju' => '광주', 'Daejeon' => '대전',
			'Ulsan' => '울산', 'Sejong' => '세종', 'Sejong-si' => '세종', 'Gyeonggi-do' => '경기', 'Gangwon-do' => '강원', 'Gangwon' => '강원',
			'North Chungcheong' => '충북', 'South Chungcheong' => '충남', 'North Jeolla' => '전북', 'Jeonbuk' => '전북', 'South Jeolla' => '전남',
			'North Gyeongsang' => '경북', 'South Gyeongsang' => '경남', 'Jeju-do' => '제주', 'Jeju' => '제주',
			'Chungcheongbuk-do' => '충북', 'Chungcheongnam-do' => '충남', 'Jeollabuk-do' => '전북', 'Jeollanam-do' => '전남',
			'Gyeongsangbuk-do' => '경북', 'Gyeongsangnam-do' => '경남',
		);
		return isset( $map[ $name ] ) ? $map[ $name ] : $name;
	}

	/** 유입 주소 → 사람이 읽는 이름(네이버 블로그는 블로그 아이디까지). */
	public static function source_label( $ref ) {
		$ref = trim( (string) $ref );
		if ( '' === $ref ) {
			return '직접·알 수 없음';
		}
		$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $ref, PHP_URL_PATH );
		$qs   = (string) wp_parse_url( $ref, PHP_URL_QUERY );
		if ( '' === $host ) {
			return '직접·알 수 없음';
		}
		if ( preg_match( '/(^|\.)blog\.naver\.com$/', $host ) ) {
			$id = '';
			// 주소 모양 둘: /아이디/글번호 · /PostView.naver?blogId=아이디
			if ( preg_match( '/(?:^|&)blogId=([A-Za-z0-9_\-]+)/', $qs, $m ) ) {
				$id = $m[1];
			} elseif ( preg_match( '#^/([A-Za-z0-9_\-]{3,})(?:/|$)#', $path, $m ) ) {
				$id = $m[1];
			}
			return '네이버 블로그' . ( $id ? ' ' . $id : '' );
		}
		$map = array(
			'cafe.naver.com'     => '네이버 카페',
			'search.naver.com'   => '네이버 검색',
			'naver.com'          => '네이버',
			'search.daum.net'    => '다음 검색',
			'daum.net'           => '다음',
			'google.'            => '구글',
			'bing.com'           => '빙',
			'kakao.com'          => '카카오',
			'tistory.com'        => '티스토리',
			'youtube.com'        => '유튜브',
			'facebook.com'       => '페이스북',
			'instagram.com'      => '인스타그램',
			't.co'               => 'X(트위터)',
		);
		foreach ( $map as $needle => $label ) {
			if ( false !== strpos( $host, $needle ) ) {
				return $label;
			}
		}
		$mine = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( $host === $mine ) {
			return '사이트 안에서 이동';
		}
		return preg_replace( '/^(www|m)\./', '', $host );
	}

	/** User-Agent → «안드로이드 · 네이버 앱» 같은 짧은 말. */
	public static function ua_label( $ua ) {
		$ua = (string) $ua;
		if ( '' === $ua ) {
			return '';
		}
		if ( false !== stripos( $ua, 'iPhone' ) )        { $os = '아이폰'; }
		elseif ( false !== stripos( $ua, 'iPad' ) )      { $os = '아이패드'; }
		elseif ( false !== stripos( $ua, 'Android' ) )   { $os = '안드로이드'; }
		elseif ( false !== stripos( $ua, 'Windows' ) )   { $os = '윈도우'; }
		elseif ( false !== stripos( $ua, 'Macintosh' ) ) { $os = '맥'; }
		elseif ( false !== stripos( $ua, 'Linux' ) )     { $os = '리눅스'; }
		else                                             { $os = '기타'; }

		if ( false !== stripos( $ua, 'NAVER(' ) )            { $app = '네이버 앱'; }
		elseif ( false !== stripos( $ua, 'KAKAOTALK' ) )     { $app = '카카오톡'; }
		elseif ( false !== stripos( $ua, 'DaumApps' ) )      { $app = '다음 앱'; }
		elseif ( false !== stripos( $ua, 'FBAN' ) || false !== stripos( $ua, 'FBAV' ) ) { $app = '페이스북 앱'; }
		elseif ( false !== stripos( $ua, 'Instagram' ) )     { $app = '인스타그램 앱'; }
		elseif ( false !== stripos( $ua, 'SamsungBrowser' ) ){ $app = '삼성 인터넷'; }
		elseif ( false !== stripos( $ua, 'Whale' ) )         { $app = '웨일'; }
		elseif ( false !== stripos( $ua, 'Edg' ) )           { $app = '엣지'; }
		elseif ( preg_match( '/; wv\)/', $ua ) )             { $app = '앱 안 브라우저'; }
		elseif ( false !== stripos( $ua, 'CriOS' ) || false !== stripos( $ua, 'Chrome' ) ) { $app = '크롬'; }
		elseif ( false !== stripos( $ua, 'Firefox' ) )       { $app = '파이어폭스'; }
		elseif ( false !== stripos( $ua, 'Safari' ) )        { $app = '사파리'; }
		else                                                 { $app = '기타'; }
		return $os . ' · ' . $app;
	}

	protected function cf_block( $ip, $token, $zone ) {
		wp_remote_post( "https://api.cloudflare.com/client/v4/zones/{$zone}/firewall/access_rules/rules", array(
			'timeout' => 8,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
			'body' => wp_json_encode( array(
				'mode'          => 'block',
				'configuration' => array( 'target' => 'ip', 'value' => $ip ),
				'notes'         => 'WP Site Pack ad-protector',
			) ),
		) );
	}

	/** 만료된 차단 자동 해제(하루 1회 게이트). */
	public function maybe_purge_expired() {
		if ( get_transient( 'wsp_adp_purge' ) ) {
			return;
		}
		set_transient( 'wsp_adp_purge', 1, DAY_IN_SECONDS );
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE expires_at IS NOT NULL AND expires_at <= %s",
			current_time( 'mysql' )
		) );
		// 재기 표는 60일치만(하루치 숫자 wsp_adp_daily 와 같은 기간).
		$ct = $this->clicks_table();
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$ct}'" ) === $ct ) { // phpcs:ignore WordPress.DB
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$ct} WHERE clicked_at < %s", gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 60 * DAY_IN_SECONDS ) ) );
		}
	}

	public function sanitize( $input ) {
		$s = $this->settings();

		// 차단 기록 전체 삭제 요청(오탐 복구용).
		if ( ! empty( $input['clear_blocks'] ) ) {
			global $wpdb;
			$table = $this->table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "TRUNCATE TABLE {$table}" );
			}
			// 방문자 브라우저에 적혀 있는 차단 표시도 다음 방문 때 지워지게 한다.
			update_option( 'wsp_adp_epoch', $this->epoch() + 1, false );
		}

		// 차단 기록 한 줄의 [해제] · [영구 차단] 단추(값 = 줄 번호).
		if ( ! empty( $input['adp_unblock'] ) || ! empty( $input['adp_perma'] ) ) {
			global $wpdb;
			$table = $this->table();
			if ( ! empty( $input['adp_unblock'] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $table, array( 'id' => (int) $input['adp_unblock'] ), array( '%d' ) );
				// 그 방문자 브라우저에 적혀 있는 차단 표시도 풀리게 한다. (IP 가 바뀌어 브라우저 쪽에서만 막혀 있던
				// 다른 방문자도 같이 풀린다 — 서버가 막고 있는 IP 는 다음 방문 때 다시 표시가 선다.)
				update_option( 'wsp_adp_epoch', $this->epoch() + 1, false );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET expires_at = NULL WHERE id = %d", (int) $input['adp_perma'] ) );
			}
		}

		$parse_ips = function ( $raw ) {
			$out = array();
			foreach ( preg_split( '/[\s,]+/', (string) $raw ) as $line ) {
				$line = trim( $line );
				if ( $line && filter_var( $line, FILTER_VALIDATE_IP ) ) {
					$out[] = $line;
				}
			}
			return array_values( array_unique( $out ) );
		};
		$parse_cc = function ( $raw ) {
			$out = array();
			// 화면은 라벨마다 숨은 칸(block_countries[])으로 보낸다. 예전 모양(쉼표로 이은 글자)도 받는다.
			if ( is_array( $raw ) ) {
				$raw = implode( ',', array_map( 'strval', $raw ) );
			}
			foreach ( preg_split( '/[\s,]+/', strtoupper( (string) $raw ) ) as $c ) {
				$c = trim( $c );
				// 정확히 2글자 알파벳(ISO 3166-1 alpha-2)만 허용 — 'xx1' 같은 잘못된 입력은 버림.
				if ( preg_match( '/^[A-Z]{2}$/', $c ) ) {
					$out[] = $c;
				}
			}
			return array_values( array_unique( $out ) );
		};

		return array(
			'max_clicks'      => max( 1, min( 100, (int) ( $input['max_clicks'] ?? 1 ) ) ),
			'hide_hours'      => max( 1, min( 720, (int) ( $input['hide_hours'] ?? 24 ) ) ),
			'window_min'      => max( 1, min( 1440, (int) ( $input['window_min'] ?? 30 ) ) ),
			'unblock_days'    => max( 0, min( 3650, (int) ( $input['unblock_days'] ?? 30 ) ) ),
			'no_blog_ads'     => empty( $input['no_blog_ads'] ) ? 0 : 1,
			'use_cf'          => empty( $input['use_cf'] ) ? 0 : 1,
			'cf_token'        => isset( $input['cf_token'] ) ? sanitize_text_field( (string) $input['cf_token'] ) : '',
			'cf_zone'         => isset( $input['cf_zone'] ) ? sanitize_text_field( (string) $input['cf_zone'] ) : '',
			'proxy_cdn'       => empty( $input['proxy_cdn'] ) ? 0 : 1,
			'show_modal'      => empty( $input['show_modal'] ) ? 0 : 1,
			'allow_ips'       => $parse_ips( $input['allow_ips'] ?? '' ),
			'block_ips'       => $parse_ips( $input['block_ips'] ?? '' ),
			'block_countries' => $parse_cc( $input['block_countries'] ?? '' ),
			'modal_text'      => isset( $input['modal_text'] ) ? sanitize_textarea_field( (string) $input['modal_text'] ) : $s['modal_text'],
		);
	}

	/** 차단 국가 고르기에 쓰는 나라 이름(코드 => 한글 이름, 가나다순). */
	protected function countries() {
		$file = WSP_DIR . 'includes/modules/ad-protector/countries.php';
		$list = file_exists( $file ) ? include $file : array();
		return is_array( $list ) ? $list : array();
	}

	protected function recent_blocks( $limit = 50 ) {
		global $wpdb;
		$table = $this->table();
		// 테이블 미생성 상태(모듈 방금 켬) 대비.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} ORDER BY blocked_at DESC LIMIT %d", $limit
		), ARRAY_A );
	}

	/** 옛 차단 기록(0.5.4 까지)에는 지역·통신사가 없다 — 화면을 열 때 한 번에 채운다(묶음 조회 한 번). */
	protected function backfill_ip_info( $rows ) {
		$need = array();
		foreach ( $rows as $r ) {
			if ( '' === (string) ( $r['isp'] ?? '' ) && '' === (string) ( $r['net'] ?? '' ) && ! empty( $r['ip'] ) ) {
				$need[] = $r['ip'];
			}
		}
		if ( ! $need || get_transient( 'wsp_adp_fill' ) ) {
			return $rows;
		}
		set_transient( 'wsp_adp_fill', 1, 5 * MINUTE_IN_SECONDS ); // 조회가 실패해도 화면을 열 때마다 두드리지 않게.
		$info = $this->ip_info( $need );
		if ( ! $info ) {
			return $rows;
		}
		global $wpdb;
		foreach ( $rows as $i => $r ) {
			if ( isset( $info[ $r['ip'] ] ) && '' === (string) ( $r['isp'] ?? '' ) && '' === (string) ( $r['net'] ?? '' ) ) {
				$x = $info[ $r['ip'] ];
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update( $this->table(), array( 'region' => $x['region'], 'city' => $x['city'], 'isp' => $x['isp'], 'net' => $x['net'] ), array( 'id' => (int) $r['id'] ) );
				$rows[ $i ] = array_merge( $r, array( 'region' => $x['region'], 'city' => $x['city'], 'isp' => $x['isp'], 'net' => $x['net'] ) );
			}
		}
		return $rows;
	}

	public function render_settings() {
		$s      = $this->settings();
		$names  = $this->countries();
		$now_ip = $this->client_ip();
		$blocks = $this->backfill_ip_info( $this->recent_blocks( 100 ) );
		$daily  = get_option( 'wsp_adp_daily', array() );
		$daily  = is_array( $daily ) ? $daily : array();
		$today  = current_time( 'Y-m-d' );
		$yday   = gmdate( 'Y-m-d', current_time( 'timestamp' ) - DAY_IN_SECONDS );
		$num    = function ( $day, $k ) use ( $daily ) {
			return isset( $daily[ $day ][ $k ] ) ? (int) $daily[ $day ][ $k ] : 0;
		};
		$active = 0;
		$now    = current_time( 'mysql' );
		foreach ( $blocks as $b ) {
			if ( empty( $b['expires_at'] ) || $b['expires_at'] > $now ) {
				$active++;
			}
		}
		$stats_on = WSP_Stats_Bridge::has_client_ip() || WSP_Stats_Bridge::has_geo();
		?>
		<div class="wsp-adp">
			<div class="wsp-adp-stats">
				<div class="wsp-adp-stat"><b><?php echo (int) ( $num( $today, 'clicks' ) + $num( $today, 'refused' ) ); ?></b><span>오늘 감지한 광고 클릭</span></div>
				<div class="wsp-adp-stat"><b><?php echo (int) $num( $today, 'blocks' ); ?></b><span>오늘 새로 차단</span></div>
				<div class="wsp-adp-stat"><b><?php echo (int) ( $num( $yday, 'clicks' ) + $num( $yday, 'refused' ) ); ?></b><span>어제 감지한 클릭</span></div>
				<div class="wsp-adp-stat"><b><?php echo (int) $num( $yday, 'blocks' ); ?></b><span>어제 새로 차단</span></div>
				<div class="wsp-adp-stat"><b><?php echo (int) $active; ?></b><span>지금 차단 중</span></div>
				<div class="wsp-adp-meta">
					내 IP <code><?php echo esc_html( $now_ip ? $now_ip : '알 수 없음' ); ?></code><br>
					방문자통계 <?php echo $stats_on ? '연결됨' : '미연결'; ?>
				</div>
			</div>

			<div class="wsp-adp-grid">
				<div class="wsp-adp-card">
					<h3>차단 기준</h3>
					<div class="wsp-adp-f">
						<label>광고 숨김</label>
						<div>
							<input type="number" name="max_clicks" min="1" max="100" value="<?php echo esc_attr( $s['max_clicks'] ); ?>"> 회 클릭되면
							<input type="number" name="hide_hours" min="1" max="720" value="<?php echo esc_attr( $s['hide_hours'] ); ?>"> 시간 동안 광고 숨김
						</div>
					</div>
					<div class="wsp-adp-f">
						<label>차단</label>
						<div>
							숨긴 뒤 <input type="number" name="window_min" min="1" max="1440" value="<?php echo esc_attr( $s['window_min'] ); ?>"> 분 안에 또 클릭하면
							<input type="number" name="unblock_days" min="0" max="3650" value="<?php echo esc_attr( $s['unblock_days'] ); ?>"> 일 차단
							<em>0 입력 시 영구 차단</em>
						</div>
					</div>
					<div class="wsp-adp-f">
						<label for="wsp-adp-modal">안내창 띄우기</label>
						<div class="wsp-adp-check">
							<input type="checkbox" id="wsp-adp-modal" name="show_modal" value="1" <?php checked( $s['show_modal'], 1 ); ?>>
							<input type="text" class="wsp-wide" name="modal_text" aria-label="안내 문구" value="<?php echo esc_attr( $s['modal_text'] ); ?>">
						</div>
					</div>
					<div class="wsp-adp-f">
						<label for="wsp-adp-noblog">블로그 유입</label>
						<div class="wsp-adp-check">
							<input type="checkbox" id="wsp-adp-noblog" name="no_blog_ads" value="1" <?php checked( $s['no_blog_ads'], 1 ); ?>>
							<label for="wsp-adp-noblog">네이버 블로그에서 온 방문자에게 광고 안 부르기</label>
						</div>
					</div>
				</div>

				<div class="wsp-adp-card">
					<h3>IP · 국가</h3>
					<div class="wsp-adp-f">
						<label>허용 IP</label>
						<div><input type="text" class="wsp-wide" name="allow_ips" placeholder="쉼표로 나눔" value="<?php echo esc_attr( implode( ', ', (array) $s['allow_ips'] ) ); ?>"></div>
					</div>
					<div class="wsp-adp-f">
						<label>차단 IP</label>
						<div><input type="text" class="wsp-wide" name="block_ips" placeholder="쉼표로 나눔" value="<?php echo esc_attr( implode( ', ', (array) $s['block_ips'] ) ); ?>"></div>
					</div>
					<div class="wsp-adp-f">
						<label>차단 국가</label>
						<div class="wsp-picker" data-name="block_countries[]">
							<select class="wsp-picker-select">
								<option value="">나라 고르기…</option>
								<?php foreach ( $names as $code => $label ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $label . ' (' . $code . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
							<div class="wsp-picker-list">
								<?php foreach ( (array) $s['block_countries'] as $code ) : ?>
									<span class="wsp-label" data-value="<?php echo esc_attr( $code ); ?>">
										<?php echo esc_html( ( isset( $names[ $code ] ) ? $names[ $code ] : $code ) . ' (' . $code . ')' ); ?>
										<button type="button" class="wsp-label-x" aria-label="빼기">×</button>
										<input type="hidden" name="block_countries[]" value="<?php echo esc_attr( $code ); ?>">
									</span>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				</div>
			</div>

			<?php
			// «프록시/CDN 뒤에 있음»: 켜면 방문자의 진짜 IP 를 전달 헤더(CF-Connecting-IP 등)에서 읽는다. 끄면 서버가 직접 본 접속 주소만 쓴다 —
			// 이 값은 아무나 지어낼 수 없어 더 안전하다. CDN 뒤인데 꺼 두면 방문자가 모두 같은 IP 로 보여 엉뚱한 차단이 난다.
			$cdn_open = ! empty( $s['proxy_cdn'] ) || ! empty( $s['use_cf'] );
			?>
			<details class="wsp-adp-more" <?php echo $cdn_open ? 'open' : ''; ?>>
				<summary>CDN · Cloudflare 를 쓰는 사이트만</summary>
				<div class="wsp-adp-inline">
					<label><input type="checkbox" name="proxy_cdn" value="1" <?php checked( $s['proxy_cdn'], 1 ); ?>> 프록시/CDN 뒤에 있음 <em>(방문자 IP 를 전달 헤더에서 읽음)</em></label>
					<label><input type="checkbox" name="use_cf" value="1" <?php checked( $s['use_cf'], 1 ); ?>> 차단 IP 를 Cloudflare 에서도 차단</label>
					<label>API 토큰 <input type="text" name="cf_token" value="<?php echo esc_attr( $s['cf_token'] ); ?>"></label>
					<label>Zone ID <input type="text" name="cf_zone" value="<?php echo esc_attr( $s['cf_zone'] ); ?>"></label>
				</div>
			</details>

			<div class="wsp-adp-loghead">
				<h3>차단 기록 <span><?php echo (int) count( $blocks ); ?>건<?php echo count( $blocks ) >= 100 ? ' (최근 100건)' : ''; ?></span></h3>
				<?php if ( $blocks ) : ?>
					<label class="wsp-adp-clear"><input type="checkbox" name="clear_blocks" value="1"> 저장할 때 차단 기록 전체 삭제(모두 해제)</label>
				<?php endif; ?>
			</div>
			<?php if ( empty( $blocks ) ) : ?>
				<p class="wsp-adp-empty">아직 차단 기록이 없습니다.</p>
			<?php else : ?>
				<div class="wsp-adp-tablewrap">
				<table class="wsp-adp-table">
					<thead><tr>
						<th>차단 시각</th><th>IP</th><th>지역 · 통신사</th><th>유입</th><th>눌린 글</th><th>기기</th><th>클릭</th><th>해제 예정</th><th></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $blocks as $b ) :
						$perma = empty( $b['expires_at'] );
						$place = trim( ( $b['region'] ?? '' ) . ' ' . ( ( $b['city'] ?? '' ) !== ( $b['region'] ?? '' ) ? ( $b['city'] ?? '' ) : '' ) );
						$cc    = (string) $b['country'];
						$net   = (string) ( $b['net'] ?? '' );
						$page  = (string) ( $b['page'] ?? '' );
						$ptext = $page ? urldecode( $page ) : '';
						?>
						<tr class="<?php echo $perma ? 'is-perma' : ''; ?>">
							<td class="nowrap"><?php echo esc_html( mysql2date( 'm-d H:i', $b['blocked_at'] ) ); ?></td>
							<td class="nowrap"><code><?php echo esc_html( $b['ip'] ); ?></code></td>
							<td>
								<?php echo esc_html( $place ? $place : ( $cc && isset( $names[ $cc ] ) ? $names[ $cc ] : ( $cc ? $cc : '—' ) ) ); ?>
								<?php if ( $place && $cc && 'KR' !== $cc ) : ?><span class="wsp-adp-tag warn"><?php echo esc_html( isset( $names[ $cc ] ) ? $names[ $cc ] : $cc ); ?></span><?php endif; ?>
								<?php if ( ! empty( $b['isp'] ) ) : ?><br><small><?php echo esc_html( $b['isp'] ); ?></small><?php endif; ?>
								<?php foreach ( array_filter( explode( ',', $net ) ) as $n ) : if ( '일반' === $n ) { continue; } ?>
									<span class="wsp-adp-tag <?php echo '모바일' === $n ? '' : 'warn'; ?>"><?php echo esc_html( $n ); ?></span>
								<?php endforeach; ?>
							</td>
							<td><?php echo esc_html( ! empty( $b['src'] ) ? $b['src'] : '—' ); ?></td>
							<td class="wsp-adp-page"><?php if ( $page ) : ?><a href="<?php echo esc_url( home_url( $page ) ); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr( $ptext ); ?>"><?php echo esc_html( $ptext ); ?></a><?php else : ?>—<?php endif; ?></td>
							<td class="nowrap"><?php echo esc_html( ! empty( $b['ua'] ) ? $b['ua'] : '—' ); ?></td>
							<td class="nowrap"><?php echo (int) $b['clicks']; ?>회<?php if ( 'browser' === ( $b['how'] ?? '' ) ) : ?> <span class="wsp-adp-tag" title="IP 가 바뀌었지만 같은 브라우저로 센 것">브라우저</span><?php endif; ?></td>
							<td class="nowrap"><?php echo $perma ? '<strong>영구</strong>' : esc_html( mysql2date( 'm-d', $b['expires_at'] ) ); ?></td>
							<td class="nowrap wsp-adp-act">
								<button type="submit" class="button button-small" name="adp_unblock" value="<?php echo (int) $b['id']; ?>">해제</button>
								<?php if ( ! $perma ) : ?>
									<button type="submit" class="button button-small wsp-adp-perma" name="adp_perma" value="<?php echo (int) $b['id']; ?>">영구 차단</button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
