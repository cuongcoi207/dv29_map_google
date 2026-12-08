/**
 * BDS Map – phiên bản Google Maps.
 *  - Xin quyền vị trí khi vào trang; nếu đồng ý: zoom về vị trí người dùng và chỉ hiện dự án trong bán kính.
 *  - Nếu từ chối / không hỗ trợ: hiển thị toàn bộ dự án.
 *  - Marker dạng thẻ giá, gom cụm "N tin", danh sách bên trái đồng bộ với vùng nhìn của bản đồ.
 *
 * Bảo mật: dữ liệu từ API luôn được gán bằng textContent / thuộc tính DOM (không dùng innerHTML).
 */
(function () {
  'use strict';

  var cfg = window.BDS_MAP || {};
  var T = Object.assign({
    loading: 'Đang tải bản đồ…',
    needLogin: 'Phiên đăng nhập đã hết hạn hoặc bạn chưa đăng nhập. Vui lòng tải lại trang và đăng nhập.',
    error: 'Không tải được dữ liệu bản đồ. Vui lòng tải lại trang.',
    keyError: 'Google Maps không hoạt động: API key sai, chưa bật Maps JavaScript API hoặc chưa bật thanh toán.',
    noKey: 'Chưa cấu hình Google Maps API key.',
    empty: 'Chưa có dự án nào có tọa độ.',
    contact: 'Liên hệ',
    price: 'Giá',
    area: 'Diện tích',
    view: 'Xem chi tiết',
    sold: 'Đã bán',
    listCount: 'dự án trong khu vực này',
    listEmpty: 'Không có dự án nào trong vùng bản đồ này. Hãy kéo hoặc thu nhỏ bản đồ.',
    nearbyOn: 'Đang hiển thị dự án trong bán kính {r} km quanh bạn.',
    nearbyNone: 'Không có dự án nào trong bán kính {r} km quanh bạn, đang hiển thị tất cả.',
    myLocation: 'Vị trí của tôi',
    locFail: 'Không lấy được vị trí của bạn. Hãy thử lại.',
    locating: 'Đang lấy vị trí…',
    locHint: 'Bấm nút "Vị trí của tôi" để xem các dự án quanh bạn.',
    myLocationAria: 'Lấy vị trí hiện tại của tôi để xem dự án xung quanh',
    locUnavailable: 'Không xác định được vị trí. Hãy bật Dịch vụ vị trí của Windows (Cài đặt → Quyền riêng tư và bảo mật → Vị trí) và kiểm tra kết nối mạng.',
    locTimeout: 'Quá thời gian chờ vị trí. Hãy bấm lại để thử lần nữa.',
    locUnsupported: 'Trình duyệt hoặc kết nối hiện tại không hỗ trợ định vị (cần trình duyệt mới và địa chỉ https).',
    away: 'cách bạn',
    locBlocked: 'Quyền vị trí đang bị chặn: có thể do cài đặt trình duyệt hoặc do quản trị viên máy tính (Windows) khóa. Bấm biểu tượng bên trái thanh địa chỉ → Vị trí → Cho phép; nếu không đổi được, hãy nhờ người quản trị máy.',
    satellite: 'Vệ tinh',
    street: 'Bản đồ'
  }, cfg.i18n || {});

  var MAX_LIST = 100;     // số thẻ tối đa vẽ trong danh sách
  var MAX_FIT_ZOOM = 15;  // không zoom sát hơn mức này khi tự động căn bản đồ

  /* ---------- Helpers ---------- */

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null && text !== '') node.textContent = text;
    return node;
  }

  function safeUrl(url) {
    try {
      var u = new URL(url, window.location.href);
      return (u.protocol === 'http:' || u.protocol === 'https:') ? u.href : '#';
    } catch (e) {
      return '#';
    }
  }

  function toNum(v) {
    var n = parseFloat(v);
    return isFinite(n) ? n : null;
  }

  function haversineKm(lat1, lng1, lat2, lng2) {
    var rad = Math.PI / 180;
    var dLat = (lat2 - lat1) * rad;
    var dLng = (lng2 - lng1) * rad;
    var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
      Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 6371 * 2 * Math.asin(Math.sqrt(a));
  }

  function fmtKm(km) {
    if (km < 1) return Math.max(10, Math.round(km * 100) * 10) + ' m';
    return (Math.round(km * 10) / 10).toString().replace('.', ',') + ' km';
  }

  function debounce(fn, ms) {
    var t;
    return function () {
      clearTimeout(t);
      t = setTimeout(fn, ms);
    };
  }

  function delay(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  function setStatus(root, text, isError) {
    var s = root.querySelector('.bdsg__status');
    if (!text) {
      if (s) s.remove();
      return;
    }
    if (!s) {
      s = el('div', 'bdsg__status');
      root.appendChild(s);
    }
    s.textContent = text;
    s.classList.toggle('is-error', !!isError);
  }

  /* ---------- Nạp Google Maps (không cần wp_footer, không đụng tới plugin cache) ---------- */

  function loadGoogleMaps() {
    if (window.google && google.maps && google.maps.importLibrary) return Promise.resolve();
    return new Promise(function (resolve, reject) {
      window.__bdsGmapsReady = resolve;
      var q = new URLSearchParams({
        key: cfg.apiKey,
        v: 'weekly',
        loading: 'async',
        language: 'vi',
        region: 'VN',
        callback: '__bdsGmapsReady'
      });
      var s = document.createElement('script');
      s.src = 'https://maps.googleapis.com/maps/api/js?' + q.toString();
      s.async = true;
      s.onerror = function () { reject(new Error('Không tải được Google Maps JS')); };
      document.head.appendChild(s);
    });
  }

  /* ---------- Chẩn đoán lỗi Google Maps (chi tiết chỉ hiện cho quản trị viên) ---------- */

  // Gợi ý theo mã lỗi mà Google ghi ra Console ("Google Maps JavaScript API error: <Mã>").
  var GOOGLE_ERROR_HINTS = {
    InvalidKeyMapError: 'API key không đúng (sai ký tự hoặc key đã bị xóa). Kiểm tra lại BDS_MAP_GOOGLE_KEY trong wp-config.php.',
    MissingKeyMapError: 'Trang không có API key. Kiểm tra BDS_MAP_GOOGLE_KEY trong wp-config.php.',
    ApiNotActivatedMapError: 'Dự án chứa key này chưa bật "Maps JavaScript API", hoặc key đang giới hạn API và không có Maps JavaScript API trong danh sách.',
    RefererNotAllowedMapError: 'Key giới hạn theo HTTP referrer nhưng địa chỉ trang này chưa được phép. Thêm "{origin}/*" vào danh sách referrer của key (nếu truy cập cả bản có www thì thêm cả bản đó).',
    BillingNotEnabledMapError: 'Dự án chứa key này chưa liên kết với tài khoản thanh toán đang hoạt động.',
    ExpiredKeyMapError: 'API key đã hết hạn.',
    ProjectDeniedMapError: 'Dự án bị từ chối hoặc bị tạm khóa. Xem thông báo trong Google Cloud Console.',
    OverQuotaMapError: 'Dự án đã vượt hạn mức sử dụng.',
    RequestDeniedMapError: 'Yêu cầu bị từ chối. Xem Console của trình duyệt (F12) để biết chi tiết.',
    NotLoadingAPIFromGoogleMapsError: 'Maps JavaScript API không được nạp từ maps.googleapis.com.'
  };

  var lastGoogleError = '';
  var stopWatchingGoogle = function () {};

  // CHẾ ĐỘ TRUY VẾT (chỉ quản trị viên, và chỉ khi địa chỉ trang có ?bds_debug=1).
  // Mặc định TẮT: khi tắt, file này KHÔNG đụng tới console nên mọi lỗi trong Console hiện đúng nguồn thật.
  // (Bọc console.error làm Console gán nhầm mọi lỗi của trang về dòng "original.apply" của file này.)
  var debugOn = !!cfg.debug && /[?&]bds_debug=1(?:&|$)/.test(window.location.search);

  var debugLines = [];
  var debugBox = null;

  function debugRender() {
    if (!document.body) return;
    if (!debugBox) {
      debugBox = document.createElement('pre');
      debugBox.setAttribute('data-bds-debug', '1');
      debugBox.style.cssText = 'position:fixed;left:8px;bottom:8px;z-index:2147483647;max-width:min(560px,92vw);' +
        'max-height:42vh;overflow:auto;margin:0;padding:10px 12px;border-radius:8px;background:#14232b;color:#e8f1f5;' +
        'font:12px/1.5 ui-monospace,Consolas,monospace;white-space:pre-wrap;word-break:break-word;box-shadow:0 4px 18px rgba(0,0,0,.45)';
      document.body.appendChild(debugBox);
    }
    debugBox.textContent = 'BDS Map – truy vết (bds_debug=1)\n' + debugLines.join('\n');
  }

  function debugLog(line) {
    debugLines.push(line);
    try { if (window.console && console.info) console.info('[BDS Map][debug]', line); } catch (e) { /* bỏ qua */ }
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', debugRender);
    } else {
      debugRender();
    }
  }

  // Lấy "ai đã gọi" từ stack: khung đầu tiên KHÔNG thuộc file bds-map.js.
  function callerFromStack(stack) {
    var lines = String(stack || '').split('\n').slice(1);
    for (var i = 0; i < lines.length; i++) {
      var m = /(https?:\/\/[^\s)]+?):(\d+):(\d+)/.exec(lines[i]);
      if (!m) continue;
      if (/bds-map\.js/.test(m[1])) continue;
      return m[1].replace(/^https?:\/\/[^/]+/, '').replace(/\?.*$/, '') + ':' + m[2] + ':' + m[3];
    }
    return 'bds-map.js (code của bản đồ này)';
  }

  function textOf(args) {
    try {
      return Array.prototype.map.call(args, function (a) {
        return a && a.message ? a.message : String(a);
      }).join(' ');
    } catch (e) { return ''; }
  }

  (function watch() {
    if (!debugOn || !window.console) return;

    // 1) console.error / console.warn: ghi lại NGUỒN THẬT của các thông báo liên quan tới quyền.
    ['error', 'warn'].forEach(function (level) {
      var original = console[level];
      var wrapper = function () {
        try {
          var text = textOf(arguments);
          var g = /Google Maps JavaScript API (?:error|warning): (\w+)/.exec(text);
          if (g && level === 'error') lastGoogleError = g[1];
          if (/permission|denied|not allowed|blocked/i.test(text)) {
            debugLog('console.' + level + '("' + text.slice(0, 110) + '") ← ' + callerFromStack(new Error().stack));
          }
        } catch (e) { /* bỏ qua */ }
        return original.apply(console, arguments);
      };
      console[level] = wrapper;
      if (level === 'error') {
        stopWatchingGoogle = function () {
          if (console.error === wrapper) console.error = original;
          stopWatchingGoogle = function () {};
        };
      }
    });
    // Ở chế độ truy vết giữ bộ bắt lâu hơn để kịp thấy các lỗi xuất hiện muộn.
    setTimeout(function () { stopWatchingGoogle(); }, 45000);

    // 2) Mọi lời gọi định vị trên trang (kể cả của theme / plugin khác) và kết quả của nó.
    if (navigator.geolocation) {
      ['getCurrentPosition', 'watchPosition'].forEach(function (name) {
        var nativeFn = navigator.geolocation[name];
        if (typeof nativeFn !== 'function') return;
        navigator.geolocation[name] = function (ok, fail, opts) {
          var who = callerFromStack(new Error().stack);
          debugLog('geolocation.' + name + '() ← ' + who);
          var wrappedFail = function (err) {
            debugLog('   ↳ kết quả cho ' + who + ': LỖI code=' + (err && err.code) + ' message="' + (err && err.message) + '"');
            if (typeof fail === 'function') return fail.apply(this, arguments);
          };
          var wrappedOk = function () {
            debugLog('   ↳ kết quả cho ' + who + ': THÀNH CÔNG');
            if (typeof ok === 'function') return ok.apply(this, arguments);
          };
          return nativeFn.call(navigator.geolocation, wrappedOk, wrappedFail, opts);
        };
      });
    }

    // 3) Lỗi không bắt (đồng bộ và promise) có chữ "permission".
    window.addEventListener('error', function (e) {
      if (/permission|denied|not allowed/i.test(String(e.message))) {
        debugLog('window.onerror("' + String(e.message).slice(0, 110) + '") ← ' +
          String(e.filename || '').replace(/^https?:\/\/[^/]+/, '').replace(/\?.*$/, '') + ':' + e.lineno + ':' + e.colno);
      }
    });
    window.addEventListener('unhandledrejection', function (e) {
      var reason = e.reason || {};
      var msg = reason.message || String(reason);
      if (/permission|denied|not allowed/i.test(msg)) {
        debugLog('Promise bị từ chối: "' + String(msg).slice(0, 110) + '" ← ' + callerFromStack(reason.stack));
      }
    });

    // 5) Yêu cầu mạng tới Google: cho biết Google TỪ CHỐI yêu cầu nào (mã HTTP, grpc-status 7 = PERMISSION_DENIED).
    //    Chỉ ghi địa chỉ (bỏ phần ?key=...) nên không lộ API key.
    var googleLogged = 0;
    function isGoogleApi(u) { return /googleapis\.com|gstatic\.com|google\.com\/maps/i.test(String(u)); }
    function shortUrl(u) {
      try { var x = new URL(u, window.location.href); return x.host + x.pathname; } catch (e) { return String(u).split('?')[0]; }
    }
    function reportGoogle(kind, url, status, header, bodyText) {
      try {
        var grpc = header('grpc-status');
        var isRpc = /\$rpc/.test(url);
        var hit = /PERMISSION_DENIED|permission denied/i.exec(bodyText || '');
        var denied = !!hit;
        if (status >= 400 || status === 0 || (grpc && grpc !== '0') || denied || isRpc) {
          if (googleLogged >= 30) return;
          googleLogged++;
          debugLog(kind + ' ' + status + (grpc ? ' grpc-status=' + grpc : '') + (denied ? ' [NỘI DUNG CÓ "PERMISSION_DENIED"]' : '') + ' ← ' + shortUrl(url));
          if (denied) {
            // In ĐOẠN QUANH chữ khớp (không phải đầu phản hồi) để thấy chính xác trường nào mang trạng thái từ chối.
            var from = Math.max(0, hit.index - 110);
            debugLog('   ↳ chữ "' + hit[0] + '" ở vị trí ' + hit.index + '/' + String(bodyText).length + ': …' +
              String(bodyText).slice(from, hit.index + 110).replace(/\s+/g, ' ') + '…');
          }
        }
      } catch (e) { /* bỏ qua */ }
    }
    if (typeof window.fetch === 'function') {
      var nativeFetch = window.fetch;
      window.fetch = function (input) {
        var url = typeof input === 'string' ? input : (input && input.url) || '';
        var promise = nativeFetch.apply(this, arguments);
        if (isGoogleApi(url)) {
          promise.then(function (res) {
            var done = function (text) {
              reportGoogle('fetch', url, res.status, function (h) { return res.headers && res.headers.get(h); }, text);
            };
            if (/\$rpc/.test(url)) {
              res.clone().text().then(done, function () { done(''); });
            } else {
              done('');
            }
          }, function (err) {
            debugLog('fetch THẤT BẠI (' + (err && err.message) + ') ← ' + shortUrl(url));
          });
        }
        return promise;
      };
    }
    if (window.XMLHttpRequest && XMLHttpRequest.prototype && XMLHttpRequest.prototype.open) {
      var nativeOpen = XMLHttpRequest.prototype.open;
      XMLHttpRequest.prototype.open = function (method, url) {
        try {
          if (isGoogleApi(url)) {
            var xhr = this;
            xhr.addEventListener('loadend', function () {
              var text = '';
              try { if (xhr.responseType === '' || xhr.responseType === 'text') text = xhr.responseText; } catch (e) { /* bỏ qua */ }
              reportGoogle('xhr', String(url), xhr.status, function (h) { try { return xhr.getResponseHeader(h); } catch (e) { return null; } }, text);
            });
          }
        } catch (e) { /* bỏ qua */ }
        return nativeOpen.apply(this, arguments);
      };
    }

    // 4) Thông tin môi trường liên quan tới quyền vị trí.
    var policy = document.permissionsPolicy || document.featurePolicy;
    debugLog('Trang chạy https (isSecureContext): ' + window.isSecureContext);
    debugLog('Permissions-Policy cho phép geolocation: ' +
      (policy && typeof policy.allowsFeature === 'function' ? policy.allowsFeature('geolocation') : 'không rõ'));
    if (navigator.permissions && navigator.permissions.query) {
      navigator.permissions.query({ name: 'geolocation' }).then(function (r) {
        debugLog('Trạng thái quyền vị trí của trình duyệt: ' + r.state);
      }, function (err) {
        debugLog('Không đọc được trạng thái quyền vị trí: ' + (err && err.message));
      });
    }
  })();

  // Google gọi hàm này khi key sai / chưa bật API / chưa bật thanh toán / bị chặn referrer.
  window.gm_authFailure = function () {
    // Đợi một chút để Google kịp ghi mã lỗi ra console trước khi ta đọc.
    setTimeout(function () {
      var msg = T.keyError;
      if (cfg.debug) {
        if (lastGoogleError) {
          var hint = (GOOGLE_ERROR_HINTS[lastGoogleError] || '').replace('{origin}', window.location.origin);
          msg += ' [' + lastGoogleError + ']' + (hint ? ' ' + hint : '');
        } else {
          msg += debugOn
            ? ' Mở Console của trình duyệt (F12) để xem mã lỗi.'
            : ' Thêm ?bds_debug=1 vào địa chỉ trang rồi tải lại để hiện mã lỗi cụ thể ngay trên bản đồ.';
        }
      }
      document.querySelectorAll('.bdsg').forEach(function (root) {
        setStatus(root, msg, true);
      });
      stopWatchingGoogle();
    }, 80);
  };

  function importLibs() {
    return Promise.all([
      google.maps.importLibrary('core'),
      google.maps.importLibrary('maps'),
      google.maps.importLibrary('marker')
    ]).then(function (r) {
      return { core: r[0], maps: r[1], marker: r[2] };
    });
  }

  /* ---------- Vị trí người dùng ---------- */

  // Mã lỗi lần lấy vị trí gần nhất: 0 = không lỗi, 1 = bị từ chối/chặn, 2 = không xác định được vị trí,
  // 3 = quá thời gian, -1 = trình duyệt không hỗ trợ hoặc trang không chạy trên https.
  var lastLocError = 0;

  function getLocation() {
    return new Promise(function (resolve) {
      if (!navigator.geolocation || window.isSecureContext === false) {
        lastLocError = -1;
        return resolve(null);
      }
      navigator.geolocation.getCurrentPosition(
        function (p) { lastLocError = 0; resolve({ lat: p.coords.latitude, lng: p.coords.longitude }); },
        function (err) { lastLocError = (err && err.code) || 0; resolve(null); },
        { enableHighAccuracy: false, timeout: 15000, maximumAge: 300000 }
      );
    });
  }

  function locErrorText() {
    if (lastLocError === 1) return T.locBlocked;
    if (lastLocError === 2) return T.locUnavailable;
    if (lastLocError === 3) return T.locTimeout;
    if (lastLocError === -1) return T.locUnsupported;
    return T.locFail;
  }

  // Biểu tượng "định vị" (hình ngắm) dựng bằng DOM, không dùng innerHTML.
  function locateIcon() {
    var ns = 'http://www.w3.org/2000/svg';
    function node(name, attrs) {
      var n = document.createElementNS(ns, name);
      Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
      return n;
    }
    var svg = node('svg', { viewBox: '0 0 24 24', width: '16', height: '16', fill: 'none', stroke: 'currentColor',
      'stroke-width': '2', 'stroke-linecap': 'round', 'aria-hidden': 'true', focusable: 'false' });
    svg.appendChild(node('circle', { cx: '12', cy: '12', r: '7' }));
    svg.appendChild(node('circle', { cx: '12', cy: '12', r: '2.5', fill: 'currentColor', stroke: 'none' }));
    [['12', '2', '12', '5'], ['12', '19', '12', '22'], ['2', '12', '5', '12'], ['19', '12', '22', '12']].forEach(function (l) {
      svg.appendChild(node('line', { x1: l[0], y1: l[1], x2: l[2], y2: l[3] }));
    });
    return svg;
  }

  function permissionState() {
    if (!navigator.permissions || !navigator.permissions.query) return Promise.resolve('prompt');
    return navigator.permissions.query({ name: 'geolocation' }).then(
      function (r) { return r.state; },
      function () { return 'prompt'; }
    );
  }

  // 401/403 từ API = chưa đăng nhập / hết phiên => báo rõ thay vì lỗi chung chung.
  function errorText(err) {
    return err && (err.status === 401 || err.status === 403) ? T.needLogin : T.error;
  }

  /* ---------- Dữ liệu ---------- */

  function fetchItems(limit) {
    var url = new URL(cfg.endpoint || '/wp-json/bds-map/v1/locations', window.location.href);
    url.searchParams.set('limit', limit);

    var headers = { Accept: 'application/json' };
    if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce; // chỉ có khi đã đăng nhập

    return fetch(url.toString(), { headers: headers, credentials: 'same-origin' })
      .then(function (res) {
        if (!res.ok) {
          var httpErr = new Error('HTTP ' + res.status);
          httpErr.status = res.status;
          throw httpErr;
        }
        return res.json();
      })
      .then(function (data) {
        var out = [];
        (Array.isArray(data) ? data : []).forEach(function (it) {
          var lat = toNum(it.lat);
          var lng = toNum(it.lng);
          if (lat === null || lng === null) return;
          out.push({
            id: it.id,
            title: it.title || '',
            url: it.url,
            thumbnail: it.thumbnail || '',
            priceLabel: it.price_label || T.contact,
            areaLabel: it.area_label || '',
            sold: !!it.sold,
            lat: lat,
            lng: lng,
            dist: null
          });
        });
        return out;
      });
  }

  /* ---------- Giao diện ---------- */

  function buildPopup(item, onClose) {
    var href = safeUrl(item.url);
    var card = el('div', 'bdsg-card');

    var close = el('button', 'bdsg-card__close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', 'Đóng');
    close.addEventListener('click', onClose);
    card.appendChild(close);

    var thumb = el('a', 'bdsg-card__thumb');
    thumb.href = href;
    if (item.thumbnail) {
      var img = document.createElement('img');
      img.src = safeUrl(item.thumbnail);
      img.alt = item.title;
      img.loading = 'lazy';
      thumb.appendChild(img);
    } else {
      thumb.classList.add('is-empty');
    }
    if (item.sold) thumb.appendChild(el('span', 'bdsg-badge', T.sold));
    card.appendChild(thumb);

    var body = el('div', 'bdsg-card__body');
    var title = el('a', 'bdsg-card__title', item.title);
    title.href = href;
    body.appendChild(title);

    var meta = el('dl', 'bdsg-card__meta');
    meta.appendChild(el('dt', null, T.price));
    meta.appendChild(el('dd', 'bdsg-card__price', item.priceLabel));
    if (item.areaLabel) {
      meta.appendChild(el('dt', null, T.area));
      meta.appendChild(el('dd', null, item.areaLabel));
    }
    body.appendChild(meta);

    var cta = el('a', 'bdsg-card__cta', T.view);
    cta.href = href;
    body.appendChild(cta);

    card.appendChild(body);
    return card;
  }

  function buildListItem(item) {
    var href = safeUrl(item.url);
    var row = el('article', 'bdsg-item');
    row.dataset.id = String(item.id);

    var thumb = el('a', 'bdsg-item__thumb');
    thumb.href = href;
    if (item.thumbnail) {
      var img = document.createElement('img');
      img.src = safeUrl(item.thumbnail);
      img.alt = item.title;
      img.loading = 'lazy';
      thumb.appendChild(img);
    }
    if (item.sold) thumb.appendChild(el('span', 'bdsg-badge', T.sold));
    row.appendChild(thumb);

    var body = el('div', 'bdsg-item__body');
    var title = el('a', 'bdsg-item__title', item.title);
    title.href = href;
    body.appendChild(title);

    var meta = el('div', 'bdsg-item__meta');
    meta.appendChild(el('span', 'bdsg-item__price', item.priceLabel));
    if (item.areaLabel) meta.appendChild(el('span', null, item.areaLabel));
    if (item.dist !== null) meta.appendChild(el('span', 'bdsg-item__dist', T.away + ' ' + fmtKm(item.dist)));
    body.appendChild(meta);

    row.appendChild(body);
    return row;
  }

  /* ---------- Khởi tạo 1 bản đồ ---------- */

  async function start(root) {
    if (!cfg.apiKey) {
      setStatus(root, T.noKey, true);
      return;
    }

    var radiusKm = parseFloat(root.dataset.radius) || 20;
    var showList = root.dataset.list !== '0';
    var fullscreen = root.dataset.fullscreen === '1';
    var limit = parseInt(root.dataset.limit, 10) || 500;
    var center = (root.dataset.center || '16.047,108.206').split(',').map(parseFloat);
    var zoom = parseInt(root.dataset.zoom, 10) || 6;
    var startSatellite = root.dataset.base !== 'street';

    // Map ID đang dùng. Ở chế độ truy vết có thể thử nhanh ID khác mà không sửa wp-config:
    //   /ban-do/?bds_debug=1&bds_mapid=DEMO_MAP_ID
    var mapIdInUse = cfg.mapId || 'DEMO_MAP_ID';
    if (debugOn) {
      var override = /[?&]bds_mapid=([A-Za-z0-9_-]{1,64})(?:&|$)/.exec(window.location.search);
      if (override) mapIdInUse = override[1];
      debugLog('Map ID đang dùng: ' + mapIdInUse + (override ? ' (ghi đè bằng địa chỉ trang)' : ''));
    }

    setStatus(root, T.loading);

    // Hiện hộp thoại xin quyền vị trí ngay khi vào trang (song song với việc tải bản đồ).
    // Công tắc BDS_MAP_AUTO_LOCATE trong wp-config.php: tắt thì KHÔNG hỏi vị trí khi mở trang, chỉ hỏi khi bấm nút.
    var autoLocate = cfg.autoLocate === undefined ? true : !!cfg.autoLocate;
    var locPromise = autoLocate ? getLocation() : Promise.resolve(null);

    var libs, items;
    try {
      var res = await Promise.all([loadGoogleMaps().then(importLibs), fetchItems(limit)]);
      libs = res[0];
      items = res[1];
    } catch (err) {
      console.error('[BDS Map]', err);
      setStatus(root, errorText(err), true);
      return;
    }
    if (!items.length) {
      setStatus(root, T.empty);
      return;
    }

    var LatLngBounds = libs.core.LatLngBounds;
    var ControlPosition = libs.core.ControlPosition;
    var Marker = libs.marker.AdvancedMarkerElement;

    /* --- Khung giao diện --- */
    var listWrap = null, listHead = null, listBody = null;
    if (showList) {
      listWrap = el('aside', 'bdsg__list');
      listHead = el('div', 'bdsg-list__head');
      listBody = el('div', 'bdsg-list__body');
      listWrap.appendChild(listHead);
      listWrap.appendChild(listBody);
      root.insertBefore(listWrap, root.firstChild);
    }
    var mapEl = el('div', 'bdsg__map');
    root.insertBefore(mapEl, listWrap ? listWrap.nextSibling : root.firstChild);
    var note = el('div', 'bdsg__note');
    note.hidden = true;
    root.appendChild(note);
    setStatus(root, '');

    function fitHeight() {
      if (!fullscreen) return;
      if (window.innerWidth <= 768) { root.style.height = ''; return; }
      var top = root.getBoundingClientRect().top + window.pageYOffset;
      root.style.height = Math.max(480, window.innerHeight - top) + 'px';
    }
    fitHeight();
    window.addEventListener('resize', fitHeight);

    var noteTimer;
    function showNote(text, ms) {
      note.textContent = text;
      note.hidden = false;
      clearTimeout(noteTimer);
      noteTimer = setTimeout(function () { note.hidden = true; }, ms || 7000);
    }

    /* --- Bản đồ --- */
    var map = new libs.maps.Map(mapEl, {
      center: { lat: center[0], lng: center[1] },
      zoom: zoom,
      mapId: mapIdInUse,
      gestureHandling: 'greedy',
      mapTypeId: startSatellite ? 'hybrid' : 'roadmap', // hybrid = ảnh vệ tinh kèm nhãn đường / địa danh
      mapTypeControl: false,                              // dùng nút "Vệ tinh | Bản đồ" riêng bên dưới
      streetViewControl: false,
      fullscreenControl: false,
      clickableIcons: false
    });
    window.addEventListener('load', function () { fitHeight(); });

    if (debugOn) {
      if (google.maps.version) debugLog('Google Maps JavaScript API phiên bản: ' + google.maps.version);
      map.addListener('mapcapabilities_changed', function () {
        try {
          var c = map.getMapCapabilities();
          debugLog('Khả năng của bản đồ: advancedMarkers=' + c.isAdvancedMarkersAvailable + ', dataDrivenStyling=' + c.isDataDrivenStylingAvailable);
        } catch (e) { /* bỏ qua */ }
      });
      map.addListener('renderingtype_changed', function () {
        try { debugLog('Kiểu render đã xác định: ' + map.getRenderingType()); } catch (e) { /* bỏ qua */ }
      });
      var firstIdle = map.addListener('idle', function () {
        firstIdle.remove();
        try { debugLog('Kiểu render: ' + map.getRenderingType() + ' | mapTypeId: ' + map.getMapTypeId()); } catch (e) { /* bỏ qua */ }
      });
    }

    /* --- Nút chuyển nền: Vệ tinh | Bản đồ --- */
    var baseBtns = {};
    var baseBox = el('div', 'bdsg-basetoggle');
    baseBox.setAttribute('role', 'group');
    baseBox.setAttribute('aria-label', 'Kiểu bản đồ');
    [['hybrid', T.satellite], ['roadmap', T.street]].forEach(function (pair) {
      var b = el('button', null, pair[1]);
      b.type = 'button';
      b.addEventListener('click', function () { map.setMapTypeId(pair[0]); });
      baseBtns[pair[0]] = b;
      baseBox.appendChild(b);
    });
    function syncBaseToggle() {
      var id = map.getMapTypeId();
      var sat = id === 'hybrid' || id === 'satellite';
      baseBtns.hybrid.setAttribute('aria-pressed', String(sat));
      baseBtns.roadmap.setAttribute('aria-pressed', String(!sat));
      root.classList.toggle('is-satellite', sat);
    }
    map.addListener('maptypeid_changed', syncBaseToggle);
    map.controls[ControlPosition.TOP_RIGHT].push(baseBox);
    syncBaseToggle();

    var info = new libs.maps.InfoWindow({ maxWidth: 300, headerDisabled: true });
    var state = { user: null, visible: items.slice(), active: null, meMarker: null, circle: null };
    var listIndex = {};

    /* --- Marker (tạo 1 lần cho mỗi dự án) --- */
    items.forEach(function (item) {
      var pin = el('div', 'bdsg-pin' + (item.sold ? ' is-sold' : ''));
      pin.appendChild(el('span', 'bdsg-pin__tag', item.priceLabel));
      item.pin = pin;
      item.marker = new Marker({
        position: { lat: item.lat, lng: item.lng },
        content: pin,
        title: item.title,
        gmpClickable: true
      });
      pin.addEventListener('click', function (e) {
        e.stopPropagation();
        openItem(item, false);
      });
      pin.addEventListener('mouseenter', function () { item.marker.zIndex = 5000; });
      pin.addEventListener('mouseleave', function () { item.marker.zIndex = item === state.active ? 6000 : null; });
    });

    var clusterer = new markerClusterer.MarkerClusterer({
      map: map,
      markers: [],
      algorithm: new markerClusterer.SuperClusterAlgorithm({ radius: 80, maxZoom: 16 }),
      renderer: {
        render: function (cluster) {
          var bubble = el('div', 'bdsg-cluster', cluster.count + ' tin');
          return new Marker({ position: cluster.position, content: bubble, zIndex: 1000 + cluster.count });
        }
      }
    });

    function refreshMarkers() {
      clusterer.clearMarkers();
      clusterer.addMarkers(state.visible.map(function (it) { return it.marker; }));
    }

    /* --- Popup & trạng thái "đang chọn" --- */
    function setActive(item) {
      if (state.active) {
        state.active.pin.classList.remove('is-active');
        state.active.marker.zIndex = null;
        var prevRow = listIndex[state.active.id];
        if (prevRow) prevRow.classList.remove('is-active');
      }
      state.active = item;
      if (item) {
        item.pin.classList.add('is-active');
        item.marker.zIndex = 6000;
        var row = listIndex[item.id];
        if (row) row.classList.add('is-active');
      }
    }

    function openItem(item, fromList) {
      setActive(item);
      var pos = { lat: item.lat, lng: item.lng };
      info.setContent(buildPopup(item, function () { info.close(); setActive(null); }));
      info.setPosition(pos);
      info.setOptions({ pixelOffset: new libs.core.Size(0, -40) });
      info.open({ map: map });

      if (fromList) {
        if (map.getZoom() < 16) map.setZoom(16);
        map.panTo(pos);
      } else if (listIndex[item.id]) {
        listIndex[item.id].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      }
    }

    map.addListener('click', function () {
      info.close();
      setActive(null);
    });

    /* --- Danh sách bên trái: chỉ các dự án nằm trong vùng nhìn hiện tại --- */
    function updateList() {
      if (!showList) return;
      var bounds = map.getBounds();
      var inView = bounds ? state.visible.filter(function (it) {
        return bounds.contains({ lat: it.lat, lng: it.lng });
      }) : state.visible.slice();

      if (state.user) {
        inView.sort(function (a, b) { return a.dist - b.dist; });
      }

      listHead.textContent = '';
      listHead.appendChild(el('strong', null, String(inView.length)));
      listHead.appendChild(document.createTextNode(' ' + T.listCount));

      listBody.textContent = '';
      listIndex = {};
      if (!inView.length) {
        listBody.appendChild(el('p', 'bdsg-list__empty', T.listEmpty));
        return;
      }
      var frag = document.createDocumentFragment();
      inView.slice(0, MAX_LIST).forEach(function (item) {
        var row = buildListItem(item);
        if (item === state.active) row.classList.add('is-active');
        row.addEventListener('mouseenter', function () { item.pin.classList.add('is-hover'); });
        row.addEventListener('mouseleave', function () { item.pin.classList.remove('is-hover'); });
        row.addEventListener('click', function (e) {
          if (e.target.closest('a')) return; // bấm vào link thì đi tới trang chi tiết
          openItem(item, true);
        });
        listIndex[item.id] = row;
        frag.appendChild(row);
      });
      listBody.appendChild(frag);
    }
    map.addListener('idle', debounce(updateList, 150));

    /* --- Căn bản đồ --- */
    function capZoomOnce() {
      var h = map.addListener('idle', function () {
        h.remove();
        if (map.getZoom() > MAX_FIT_ZOOM) map.setZoom(MAX_FIT_ZOOM);
      });
    }

    function fitTo(list, extraPoint) {
      var b = new LatLngBounds();
      list.forEach(function (it) { b.extend({ lat: it.lat, lng: it.lng }); });
      if (extraPoint) b.extend(extraPoint);
      capZoomOnce();
      map.fitBounds(b, 60);
    }

    function showAll() {
      state.visible = items.slice();
      refreshMarkers();
      fitTo(items);
      updateList();
    }

    /* --- Áp dụng vị trí người dùng --- */
    function applyLocation(pos) {
      state.user = pos;
      items.forEach(function (it) { it.dist = haversineKm(pos.lat, pos.lng, it.lat, it.lng); });

      var near = items.filter(function (it) { return it.dist <= radiusKm; });
      var r = String(radiusKm).replace('.', ',');

      // chấm xanh + vòng tròn bán kính
      if (state.meMarker) state.meMarker.map = null;
      state.meMarker = new Marker({
        map: map,
        position: pos,
        content: el('div', 'bdsg-me'),
        title: T.myLocation,
        zIndex: 7000
      });
      if (state.circle) state.circle.setMap(null);
      state.circle = new libs.maps.Circle({
        map: map,
        center: pos,
        radius: radiusKm * 1000,
        strokeColor: '#1a73e8',
        strokeOpacity: 0.35,
        strokeWeight: 1,
        fillColor: '#1a73e8',
        fillOpacity: 0.04,
        clickable: false
      });

      info.close();
      setActive(null);

      if (near.length) {
        state.visible = near;
        refreshMarkers();
        fitTo(near, pos);
        showNote(T.nearbyOn.replace('{r}', r));
      } else {
        state.visible = items.slice();
        refreshMarkers();
        fitTo(items, pos);
        showNote(T.nearbyNone.replace('{r}', r));
      }
      updateList();
      if (locBtn) locBtn.classList.add('is-active'); // đã có vị trí
    }

    /* --- Nút "Vị trí của tôi": người dùng chủ động bấm để cấp / làm mới vị trí --- */
    var locBtn = el('button', 'bdsg-locbtn');
    locBtn.type = 'button';
    locBtn.setAttribute('aria-label', T.myLocationAria);
    locBtn.appendChild(locateIcon());
    var locLabel = el('span', null, T.myLocation);
    locBtn.appendChild(locLabel);
    locBtn.addEventListener('click', function () {
      if (locBtn.disabled) return;
      locBtn.disabled = true;
      locLabel.textContent = T.locating;
      getLocation().then(function (pos) {
        locBtn.disabled = false;
        locLabel.textContent = T.myLocation;
        if (pos) {
          applyLocation(pos);
        } else {
          showNote(locErrorText(), 12000);
        }
      });
    });
    // Góc trên-trái: không bị khung chat / nút nổi ở góc dưới bên phải của website che mất.
    map.controls[ControlPosition.TOP_LEFT].push(locBtn);

    /* --- Hiển thị lần đầu --- */
    if (!autoLocate) {
      // Không tự hỏi vị trí: hiện tất cả dự án và nhắc người dùng bấm nút nếu muốn xem dự án quanh mình.
      showAll();
      showNote(T.locHint);
      return;
    }

    // Nếu người dùng đã cấp quyền từ trước thì đợi vị trí (rất nhanh) để tránh nháy từ "tất cả" sang "gần bạn".
    var state0 = await permissionState();
    var early = null;
    if (state0 === 'granted') {
      early = await Promise.race([locPromise, delay(3000).then(function () { return null; })]);
    }
    if (early) applyLocation(early); else showAll();
    if (!early && state0 === 'denied') showNote(T.locBlocked, 12000);

    // Trường hợp hộp thoại đang chờ: khi người dùng bấm "Cho phép" thì áp dụng ngay.
    locPromise.then(function (pos) {
      if (pos && !state.user) applyLocation(pos);
    });
  }

  function boot() {
    document.querySelectorAll('.bdsg').forEach(function (root) {
      start(root).catch(function (err) {
        console.error('[BDS Map]', err);
        setStatus(root, errorText(err), true);
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();