/* WP Site Pack — 애드 프로텍터. 광고 클릭 감지 + 차단 상태 처리.
 *
 * 🔴 페이지 HTML 은 캐시(Breeze)+CDN 으로 25분쯤 여러 사람에게 그대로 나간다.
 *    그래서 HTML 에서 받는 값(WSP_ADP)은 ajax 주소·액션 이름처럼 **누구에게나 같은 것**뿐이고,
 *    "이 사람이 차단 대상인가" 와 nonce·허용 횟수는 페이지가 뜬 뒤 admin-ajax 로 물어서 받는다.
 *
 * 🔴 광고는 다른 출처의 iframe 이다 — 그 안에서 일어난 mousedown·touchstart·click 은
 *    우리 문서에 **오지 않는다.** 0.5.0 까지는 «광고 위 mousedown» 을 조건으로 걸어 두어서
 *    클릭을 거의 하나도 못 셌다(21곳 두 달 반에 차단 1건). 우리가 볼 수 있는 것은
 *    «포커스가 광고 iframe 으로 넘어갔다» 는 사실뿐이라 그것으로 센다:
 *      ① 창 blur 때 activeElement 가 광고 iframe            (PC·안드로이드)
 *      ② 0.4초마다 activeElement 확인 (blur 가 안 오는 경우 — 다른 iframe 에서 광고로 넘어감 등)
 *      ③ 페이지가 가려질 때(pagehide·visibilitychange) activeElement 가 광고 iframe
 *         (blur 가 안 오는 모바일 브라우저 — 광고를 눌러 다른 화면으로 넘어가는 순간)
 *
 * 🔴 두 단계다(0.5.8 · 사장님 결정 2026-12-04).
 *      숨김 — 이 브라우저에서 max 회 클릭되면 **다음 페이지부터** hide 초(기본 24시간) 동안 광고를 안 부른다.
 *             보던 페이지에 떠 있는 광고는 그대로 둔다 — CSS 로 가리는 것은 애드센스가 금한다(0.5.15).
 *             브라우저(localStorage)가 스스로 세어 바로 적어 둔다 — 서버 답을 기다리지 않는다. 차단 기록에 안 남는다.
 *      차단 — 숨긴 뒤 같은 IP 에서 또 클릭이 오면(브라우저를 바꾸거나 기록을 지우고 다시 누름) 서버가 IP 를 차단한다.
 *    숨기거나 차단되면 localStorage 에 만료 시각을 적어 두고, 다음 페이지부터는 머리의 작은 스크립트가
 *    광고 요청 자체를 멈춘다(pauseAdRequests · 전면광고도 안 불린다 — 2026-12-04 bankserch 실측 광고 요청 0).
 *    🔴 숨긴 그 페이지에 이미 준비돼 있던 전면광고는 한 번 뜰 수 있다(구글이 강제로 표시 — CSS 로 안 숨는다).
 *       걷어내면(`ins[data-vignette-loaded]` remove) 글 링크가 한 번 먹통이 된다(실측) — 그래서 건드리지 않는다.
 *       숨긴 뒤에는 이 페이지에서 더 보고하지 않으므로(stopped) 그 전면광고를 눌러도 차단으로 넘어가지 않는다.
 */
( function () {
	'use strict';

	var cfg    = window.WSP_ADP || {};
	var nonce  = '';
	var max    = 1;        // 이만큼 클릭되면 숨긴다(상태 응답이 덮어쓴다).
	var hide   = 86400;    // 숨기는 시간(초).
	var modal  = false;    // 차단 때 안내창을 띄울지(상태 응답이 정한다 · 기본 끔 — 광고만 조용히 숨긴다).
	var K_BLOCK = 'wsp_adp_b'; // 숨김·차단 만료 시각(ms).
	var K_EPOCH = 'wsp_adp_e'; // 차단 기록 «전체 삭제» 횟수 — 서버 값과 다르면 내 차단도 푼다.
	var K_CLICK = 'wsp_adp_c'; // 최근 클릭 시각 목록(JSON).

	function lsGet( k ) { try { return window.localStorage.getItem( k ); } catch ( e ) { return null; } }
	function lsSet( k, v ) { try { window.localStorage.setItem( k, v ); } catch ( e ) {} }
	function lsDel( k ) { try { window.localStorage.removeItem( k ); } catch ( e ) {} }

	function post( action, extra ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		if ( extra ) {
			Object.keys( extra ).forEach( function ( k ) { body.set( k, extra[ k ] ); } );
		}
		return fetch( cfg.ajax, {
			method: 'POST',
			body: body,
			credentials: 'same-origin',
			cache: 'no-store',
			keepalive: true // 광고를 눌러 페이지를 떠나는 중에도 보고가 끊기지 않게.
		} ).then( function ( r ) { return r.json(); } );
	}

	/** 이 방문이 처음 들어온 곳(바깥 주소). 사이트 안에서 옮겨 다녀도 처음 것을 기억한다 — 차단 기록의 «유입» 칸. */
	function firstRef() {
		var r = '';
		try { r = window.sessionStorage.getItem( 'wsp_adp_r' ) || ''; } catch ( e ) {}
		return r;
	}
	( function rememberRef() {
		try {
			if ( window.sessionStorage.getItem( 'wsp_adp_r' ) !== null ) { return; }
			var r = document.referrer || '';
			if ( r && r.indexOf( location.protocol + '//' + location.host ) === 0 ) { r = ''; }
			window.sessionStorage.setItem( 'wsp_adp_r', r.slice( 0, 300 ) );
		} catch ( e ) {}
	} )();

	function localBlocked() {
		var until = parseInt( lsGet( K_BLOCK ) || '0', 10 );
		if ( until && until > Date.now() ) { return true; }
		if ( until ) { lsDel( K_BLOCK ); }
		return false;
	}

	function setBlocked( ttlSec ) {
		var ttl = parseInt( ttlSec, 10 );
		if ( ! ttl || ttl < 60 ) { ttl = 86400; }
		lsSet( K_BLOCK, String( Date.now() + ttl * 1000 ) );
	}

	/** 표시만 남긴다 — 떠 있는 광고는 가리지 않는다(0.5.15). 다음 페이지부터 머리의 스크립트가 광고를 안 부른다. */
	function hideAds() {
		document.documentElement.classList.add( 'wsp-adp-blocked' );
	}

	/** 차단(서버가 IP 를 막음) — 광고를 숨기고, 켜 둔 경우에만 안내창. 숨김(hideAds)에는 안내창이 없다. */
	function showBlocked( text ) {
		hideAds();
		if ( ! modal ) { return; } // 안내창 끔 — 광고만 빠지고 방문자는 모른다.
		// 안내창은 한 번 방문에 한 번만(페이지마다 띄우지 않는다).
		try {
			if ( window.sessionStorage.getItem( 'wsp_adp_m' ) ) { return; }
			window.sessionStorage.setItem( 'wsp_adp_m', '1' );
		} catch ( e ) {}
		if ( document.getElementById( 'wsp-adp-modal' ) ) { return; }
		var m = document.createElement( 'div' );
		m.id = 'wsp-adp-modal';
		m.className = 'wsp-adp-modal';
		m.innerHTML = '<div class="wsp-adp-box"><button type="button" class="wsp-adp-close" aria-label="닫기">×</button><h3>안내</h3><p></p></div>';
		m.querySelector( 'p' ).textContent = text || '이 페이지의 광고 표시가 제한되었습니다.';
		m.querySelector( '.wsp-adp-close' ).addEventListener( 'click', function () { m.remove(); } );
		document.body.appendChild( m );
	}

	/** 이 브라우저의 클릭 수(숨기는 시간 안)에 방금 것을 더하고, 숨길 횟수에 닿았는지 돌려준다. */
	function countLocal() {
		var now = Date.now();
		var list = [];
		try { list = JSON.parse( lsGet( K_CLICK ) || '[]' ) || []; } catch ( e ) { list = []; }
		if ( ! Array.isArray( list ) ) { list = []; }
		list = list.filter( function ( t ) { return typeof t === 'number' && now - t < hide * 1000; } );
		list.push( now );
		lsSet( K_CLICK, JSON.stringify( list.slice( -50 ) ) );
		return list.length >= max;
	}

	/*
	 * 재기(0.5.18 · 사장님 지시 2026-12-14) — 광고 동작(부르기·숨김·차단)은 바꾸지 않고 기록만 더한다.
	 *   ① 뜬 뒤 몇 ms 만에 눌렸나: 눌린 광고 칸이 그려진 때(ins 에 data-ad-status="filled" 가 붙거나 안의 iframe 이 보인 때)부터 클릭까지.
	 *      페이지를 연 때부터 클릭까지(performance.now)도 함께.
	 *   ② 누르고 몇 ms 만에 돌아왔나: 클릭 때 sessionStorage 에 시각을 적고, 새 탭이면 이 페이지가 가려졌다가 다시 보인 때,
	 *      같은 탭이면 뒤로 가기(pageshow persisted) 또는 같은 글이 다시 열린 때까지. 30분 안에 안 오면 안 보낸다(= 안 돌아옴).
	 *   서버는 IP 없이 사이트별 표(wsp_ad_clicks)에 시각·칸 이름·두 값만 쌓는다.
	 */
	var K_BACK  = 'wsp_adp_rt';           // 누른 광고 — {cid, t, u}
	var BACK_MAX = 30 * 60 * 1000;
	var shownAt = window.WeakMap ? new WeakMap() : null;
	function stampAds( when ) {
		if ( ! shownAt ) { return; }
		// 채워진 때(filled)를 먼저 쓴다 — 애드센스는 광고를 부르는 순간 빈 iframe 부터 넣으므로 «iframe 이 보인 때» 는 그보다 이르다.
		// filled 가 안 붙는 칸(자동광고 일부)만 iframe 이 보인 때를 쓴다.
		var now = when || performance.now();
		var list = document.querySelectorAll( 'ins.adsbygoogle' );
		for ( var i = 0; i < list.length; i++ ) {
			var ins = list[ i ];
			var rec = shownAt.get( ins ) || {};
			if ( rec.f ) { continue; }
			if ( ins.getAttribute( 'data-ad-status' ) === 'filled' ) { rec.f = now; }
			var fr = ins.querySelector( 'iframe' );
			if ( ! rec.v && fr && fr.offsetHeight > 0 ) { rec.v = now; }
			if ( rec.f || rec.v ) { shownAt.set( ins, rec ); }
		}
	}
	( function watchShown() {
		if ( ! shownAt || ! window.MutationObserver ) { return; }
		var queued = false;
		new MutationObserver( function () {
			if ( queued ) { return; }
			queued = true;
			var t = performance.now(); // 바뀐 때 — 훑는 것은 조금 뒤에 몰아서
			setTimeout( function () { queued = false; stampAds( t ); }, 50 );
		} ).observe( document.documentElement, { subtree: true, childList: true, attributes: true, attributeFilter: [ 'data-ad-status' ] } );
		stampAds();
	} )();

	/** 광고 칸 이름 — 칸 앞의 HTML 주석(<!-- re_bp1 -->), 없으면 슬롯 번호, 자동광고는 종류. */
	function slotName( ins ) {
		if ( ! ins ) { return 'unknown'; }
		var n = ins.previousSibling;
		for ( var i = 0; n && i < 4; i++, n = n.previousSibling ) {
			if ( n.nodeType === 8 ) { return String( n.nodeValue || '' ).trim().slice( 0, 60 ); }
			if ( n.nodeType === 1 && n.tagName !== 'SCRIPT' ) { break; }
		}
		if ( ins.hasAttribute( 'data-vignette-loaded' ) ) { return 'auto:vignette'; }
		if ( ins.hasAttribute( 'data-anchor-status' ) || ins.hasAttribute( 'data-anchor-shown' ) ) { return 'auto:anchor'; }
		var slot = ins.getAttribute( 'data-ad-slot' );
		return slot ? 'slot:' + slot.slice( 0, 30 ) : 'auto';
	}

	var meta = {}; // 이번 클릭 보고에 붙여 보낼 재기 값
	function noteClick( el ) {
		var ins = el && el.closest ? el.closest( 'ins' ) : null;
		var now = performance.now();
		stampAds();
		var rec = ins && shownAt ? shownAt.get( ins ) : null;
		var at = rec ? ( rec.f || rec.v ) : undefined;
		var cid = '';
		for ( var i = 0; i < 16; i++ ) { cid += Math.floor( Math.random() * 16 ).toString( 16 ); }
		meta = { slot: slotName( ins ), pms: Math.round( now ), sms: undefined === at ? '' : Math.max( 0, Math.round( now - at ) ), cid: cid };
		try { window.sessionStorage.setItem( K_BACK, JSON.stringify( { cid: cid, t: Date.now(), u: location.pathname } ) ); } catch ( e ) {}
		// 가려지는 순간(모바일에서 광고를 눌러 넘어감)에 센 클릭이면 이미 «떠난» 상태다.
		leftSinceClick = document.visibilityState === 'hidden';
	}

	var leftSinceClick = false; // 누른 뒤 이 페이지가 한 번 가려졌나(새 탭·앱으로 넘어감)
	/** 돌아왔다 — 누른 시각부터 지금까지를 보낸다(한 번만). */
	function reportBack() {
		var rec = null;
		try { rec = JSON.parse( window.sessionStorage.getItem( K_BACK ) || 'null' ); } catch ( e ) { rec = null; }
		if ( ! rec || ! rec.cid || ! rec.t ) { return; }
		var ms = Date.now() - rec.t;
		if ( rec.u !== location.pathname || ms < 0 || ms > BACK_MAX ) {
			try { window.sessionStorage.removeItem( K_BACK ); } catch ( e ) {}
			return;
		}
		if ( ! nonce ) { return; } // 새로 열린 페이지 — 상태 응답(nonce)을 받은 뒤 다시 부른다.
		try { window.sessionStorage.removeItem( K_BACK ); } catch ( e ) {}
		post( cfg.back || 'wsp_ad_back', { nonce: nonce, cid: rec.cid, ms: ms } ).catch( function () {} );
	}
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) { leftSinceClick = true; return; }
		if ( leftSinceClick ) { leftSinceClick = false; reportBack(); }
	} );
	window.addEventListener( 'pageshow', function ( e ) { if ( e.persisted ) { reportBack(); } } );

	var stopped    = false; // 숨겼거나 차단됐거나 보고 상한을 넘었다 — 이 페이지에서는 더 보지도 보내지도 않는다.
	var lastReport = 0;
	function reportClick( el ) {
		if ( stopped ) { return; }
		var now = Date.now();
		if ( now - lastReport < 1000 ) { return; } // 같은 클릭이 두 길로 잡히는 것 · 연타 방지.
		lastReport = now;
		noteClick( el );
		// 숨길 횟수에 닿았으면 서버 답을 기다리지 않고 바로 숨긴다(페이지를 떠나는 중이어도 표시는 남는다).
		if ( countLocal() ) {
			stopped = true;
			setBlocked( hide );
			hideAds();
		}
		send( false );
	}

	function send( retried ) {
		post( cfg.click, { nonce: nonce, ref: firstRef(), slot: meta.slot || '', pms: meta.pms || 0, sms: meta.sms, cid: meta.cid || '' } ).then( function ( res ) {
			if ( ! res ) { return; }
			if ( res.success && res.data && res.data.blocked ) {
				stopped = true; // 차단된 뒤에는 이 페이지에서 더 보고하지 않는다.
				setBlocked( res.data.ttl );
				showBlocked( res.data.text );
				return;
			}
			// 서버(IP) 쪽 집계로 숨길 횟수에 닿았다 — 이 브라우저가 아직 안 숨겼으면 숨긴다.
			if ( res.success && res.data && res.data.hide ) {
				stopped = true;
				if ( ! localBlocked() ) { setBlocked( res.data.ttl || hide ); }
				hideAds();
				return;
			}
			// nonce 가 만료된 경우 — 새로 받아 딱 한 번 다시 보낸다(집계가 조용히 사라지지 않게).
			if ( ! retried && ! res.success && res.data && res.data.renew ) {
				post( cfg.status ).then( function ( s ) {
					if ( s && s.success && s.data && s.data.nonce ) {
						nonce = s.data.nonce;
						send( true );
					}
				} ).catch( function () {} );
			}
		} ).catch( function () {} );
	}

	/**
	 * 전면광고(vignette) iframe 인가.
	 * 🔴 전면광고는 포커스만으로 세면 안 된다(2026-12-04 apt-view·ssomeday 실측):
	 *    ① 뜨는 순간 광고가 **스스로 포커스를 가져간다** — 아무것도 안 눌러도 «광고 클릭» 이 된다(0.5.5 까지 그렇게 셌다).
	 *    ② «광고 닫기»(`#dismiss-button`) 단추가 **광고 iframe 안**에 있다 — 닫기만 눌러도 포커스가 넘어간다.
	 *    (하단 고정 광고의 닫기 탭은 iframe 밖이라 괜찮다.)
	 */
	function isVignette( el ) {
		return !! ( el && el.tagName === 'IFRAME' && el.closest && el.closest( 'ins[data-vignette-loaded]' ) );
	}

	function isAdFrame( el ) {
		if ( ! el || el.tagName !== 'IFRAME' ) { return false; }
		// 전면광고는 여기서 세지 않는다 — 따로 가른다(isVignette · watchClicks 의 «전면광고» 부분).
		if ( isVignette( el ) ) { return false; }
		if ( el.closest && el.closest( '.adsbygoogle' ) ) { return true; }
		var id  = el.id || '';
		var src = el.getAttribute( 'src' ) || '';
		return /^(aswift_|google_ads|ad_iframe)/.test( id )
			|| /googlesyndication\.com|doubleclick\.net|googleads\./.test( src );
	}

	/**
	 * 사람이 이 페이지(광고 iframe 안 포함)를 한 번이라도 눌렀나.
	 * 🔴 네이버 앱에서는 글이 뜨자마자 광고가 **스스로 포커스를 쥔다** — 안 누른 방문자를 클릭으로 세어 24시간 광고를 숨겼다
	 *    (2026-12-07 여섯 사이트: 클릭 678건 중 324건이 글이 뜬 지 3초 안 · 그중 313건이 네이버 앱 · rewrite 는 애드센스의 2.4배).
	 *    광고 iframe 안을 누르면 브라우저가 바깥 페이지에도 «사람이 눌렀다» 를 알려 준다. 화면을 밀기만 한 것은 누른 것이 아니다.
	 *    한 번 켜지면 안 꺼지는 hasBeenActive 를 본다 — isActive 는 광고가 새 창을 열면 바로 꺼진다.
	 */
	function humanPressed() {
		var ua = navigator.userActivation;
		return ! ua || ua.hasBeenActive; // 모르는 브라우저는 예전처럼 센다.
	}

	// 한 페이지에서 보내는 클릭 보고의 상한. 무엇이 잘못되더라도 서버를 두드리는 고리가 되지 않게 한다.
	var MAX_REPORTS = 3;

	function watchClicks() {
		var counted  = null;  // 방금 센 광고 iframe — 포커스가 거기 머무는 동안은 다시 세지 않는다.
		var released = null;  // 우리가 포커스를 빼낸 iframe 과 그 시각.
		var sticky   = [];    // 포커스를 빼내도 곧바로 되가져가는 iframe — 이 페이지에서는 더 세지 않는다.
		var reports  = 0;
		var timer    = 0;

		function stop() {
			stopped = true;
			if ( timer ) { clearInterval( timer ); timer = 0; }
		}

		/*
		 * 전면광고 — 누른 다음에 무슨 일이 일어나는지로 가른다.
		 *   뜨자마자 광고가 쥔 포커스는 한 번 빼낸다(armed). 그 뒤 포커스가 다시 들어오면 사람이 안을 누른 것(pending).
		 *   닫기 → 구글이 원래 가려던 **우리 사이트 주소**로 옮긴다(실측: navigate → beforeunload → pagehide).
		 *   광고 → 바깥 주소로 가거나(navigate 가 다른 출처) 새 창·앱이 열려 이 페이지가 가려진다(pagehide 없이 hidden).
		 *   어디로 가는지 모르는 브라우저(Navigation API 없음)에서 페이지를 떠나면 세지 않는다 — 오탐보다 놓침이 낫다.
		 */
		var vig     = { el: null, armed: false, at: 0, pending: false, sticky: false };
		var navSame = false; // 이 페이지가 우리 사이트 안으로 옮겨 가는 중(전면광고 닫기)
		var navAway = false; // 바깥으로 옮겨 가는 중(광고)
		var left    = false; // 이 페이지를 떠나는 중
		var hasNav  = !! ( window.navigation && window.navigation.addEventListener );
		if ( hasNav ) {
			window.navigation.addEventListener( 'navigate', function ( e ) {
				try {
					if ( new URL( e.destination.url ).origin === location.origin ) { navSame = true; } else { navAway = true; }
				} catch ( x ) {}
			} );
		}

		function vignetteShown( el ) {
			var ins = el && el.closest ? el.closest( 'ins' ) : null;
			return !! ( ins && ins.offsetHeight > 0 && window.getComputedStyle( ins ).display !== 'none' );
		}

		function unfocus( ae ) {
			try {
				if ( document.activeElement === ae ) { ae.blur(); }
				if ( document.activeElement === ae ) { window.focus(); }
				if ( document.activeElement === ae && document.body ) {
					if ( ! document.body.hasAttribute( 'tabindex' ) ) { document.body.setAttribute( 'tabindex', '-1' ); }
					document.body.focus( { preventScroll: true } );
				}
			} catch ( e ) {}
			return document.activeElement !== ae;
		}

		function checkVignette( ae ) {
			if ( vig.el !== ae ) { vig = { el: ae, armed: false, at: 0, pending: false, sticky: false }; }
			if ( vig.sticky || vig.pending ) { return; }
			if ( ! vig.armed ) {
				// 뜨자마자 광고가 스스로 쥔 포커스 — 사람이 누른 것이 아니다. 한 번 빼낸다.
				if ( unfocus( ae ) ) { vig.armed = true; vig.at = Date.now(); } else { vig.sticky = true; }
				return;
			}
			// 빼낸 지 1초 안에 되가져갔으면 사람이 아니다 — 이 전면광고는 더 보지 않는다.
			if ( Date.now() - vig.at < 1000 ) { vig.sticky = true; return; }
			vig.pending = true; // 사람이 안을 눌렀다 — 닫기인지 광고인지는 다음 일로 가른다.
		}

		// 페이지가 가려지거나 떠날 때 — 눌러 둔 전면광고가 광고였는지 정한다.
		function vignetteLeave( how ) {
			if ( stopped || ! vig.pending ) { return; }
			if ( 'pagehide' === how ) {
				left = true;
				if ( navSame && ! navAway ) { vig.pending = false; return; } // 닫기 → 우리 글로 간다.
				if ( ! hasNav ) { vig.pending = false; return; }              // 어디로 가는지 모른다 — 세지 않는다.
			} else if ( left || navSame ) {
				return; // 떠나는 중의 hidden — pagehide 쪽이 정한다.
			}
			vig.pending = false;
			reports++;
			if ( reports > MAX_REPORTS ) { stop(); return; }
			reportClick( vig.el );
		}

		function check() {
			if ( stopped ) { return; }
			var ae = document.activeElement;
			if ( isVignette( ae ) ) { counted = null; checkVignette( ae ); return; }
			if ( vig.pending && ! vignetteShown( vig.el ) ) { vig.pending = false; } // 닫히고 그 자리에 머묾.
			if ( ! isAdFrame( ae ) ) { counted = null; return; }
			if ( ae === counted || sticky.indexOf( ae ) !== -1 ) { return; }
			if ( ! humanPressed() ) { return; } // 광고가 스스로 쥔 포커스 — 그대로 두고, 사람이 누르면 그때 센다.
			// 🔴 우리가 포커스를 빼낸 지 1초 안에 같은 iframe 이 다시 포커스를 쥐고 있으면 사람이 누른 것이 아니다 —
			//    네이버 앱(안드로이드 웹뷰) 등에서 iframe.blur() 가 듣지 않거나 광고가 포커스를 되가져간다.
			//    0.5.1 은 이것을 새 클릭으로 세어, 한 번 누른 방문자가 2초마다 보고를 보내고 곧바로 차단됐다.
			if ( released && released.el === ae && Date.now() - released.at < 1000 ) {
				sticky.push( ae );
				counted = ae;
				return;
			}
			counted = ae;
			reports++;
			if ( reports > MAX_REPORTS ) { stop(); return; }
			reportClick( ae );
			// 포커스가 광고 안에 남아 있으면 같은 광고를 또 눌러도 알 길이 없다.
			// 조금 뒤 포커스를 문서로 한 번 돌려놓아 다음 클릭도 셀 수 있게 한다(광고 동작에는 영향 없음).
			setTimeout( function () { release( ae ); }, 1500 );
		}

		// 포커스를 광고 밖으로 한 번 돌려놓는다. 실제로 빠져나온 것을 확인한 뒤에만 «다시 셀 수 있음» 으로 바꾼다.
		function release( ae ) {
			if ( stopped ) { return; }
			if ( document.visibilityState !== 'visible' ) {
				// 광고를 따라 다른 화면에 가 있다 — 돌아왔을 때 다시 시도한다.
				var back = function () {
					if ( document.visibilityState !== 'visible' ) { return; }
					document.removeEventListener( 'visibilitychange', back );
					setTimeout( function () { release( ae ); }, 300 );
				};
				document.addEventListener( 'visibilitychange', back );
				return;
			}
			if ( unfocus( ae ) ) {
				released = { el: ae, at: Date.now() };
				counted = null;
			} else {
				sticky.push( ae ); // 못 빼냈다 — 이 iframe 은 이 페이지에서 더 세지 않는다.
			}
		}

		window.addEventListener( 'blur', function () { setTimeout( check, 0 ); } );
		window.addEventListener( 'pagehide', function () { check(); vignetteLeave( 'pagehide' ); } );
		document.addEventListener( 'visibilitychange', function () {
			if ( document.visibilityState === 'hidden' ) {
				check();
				// pagehide 가 뒤따르는지(떠나는 중인지) 본 뒤에 정한다 — 떠나는 페이지에서는 이 타이머가 돌지 않는다.
				setTimeout( function () { vignetteLeave( 'hidden' ); }, 0 );
			}
		} );
		// blur 가 오지 않는 경우(다른 iframe — 유튜브 등 — 에 포커스가 있다가 광고로 넘어감 ·
		// 일부 모바일 브라우저)를 위해 포커스가 어디 있는지 가볍게 들여다본다.
		timer = setInterval( function () {
			if ( document.visibilityState === 'visible' ) { check(); }
		}, 400 );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		if ( ! cfg.ajax || ! cfg.status || ! cfg.click ) { return; }
		// 이 요청 하나가 정한다: 차단 여부 · 안내 문구 · nonce · 숨길 횟수 · 숨기는 시간.
		post( cfg.status ).then( function ( res ) {
			if ( ! res || ! res.success || ! res.data ) { return; }
			var d = res.data;
			nonce = d.nonce || '';
			if ( d.max ) { max = parseInt( d.max, 10 ) || max; }
			if ( d.hide ) { hide = parseInt( d.hide, 10 ) || hide; }
			modal = !! ( d.modal && parseInt( d.modal, 10 ) );
			if ( 'off' === d.state ) { return; } // 로그인 편집자 등 — 추적하지 않음.
			reportBack(); // 광고를 누르고 같은 탭에서 뒤로 와 이 글이 새로 열렸으면(②).

			// 관리자가 «차단 기록 전체 삭제» 를 했으면 이 브라우저에 적어 둔 차단·클릭도 지운다.
			var epoch = String( d.epoch || 0 );
			if ( lsGet( K_EPOCH ) !== epoch ) {
				lsDel( K_BLOCK );
				lsDel( K_CLICK );
				lsSet( K_EPOCH, epoch );
			}

			if ( 'blocked' === d.state ) { setBlocked( d.ttl ); showBlocked( d.text ); return; }
			if ( 'allow' === d.state ) { lsDel( K_BLOCK ); lsDel( K_CLICK ); return; } // 허용 IP.
			if ( localBlocked() ) { hideAds(); return; } // 숨김 중(또는 IP 가 바뀐 차단) — 안내창 없이 광고만 뺀다.
			document.documentElement.classList.remove( 'wsp-adp-blocked' );
			watchClicks();
		} ).catch( function () {} );
	} );
} )();
