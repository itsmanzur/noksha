(function () {
  var cfg = window.bepariFront || {};
  var landing = document.querySelector('.bpr-landing');
  if (!landing) {
    return;
  }

  /* 100vw includes the scrollbar; wide/full sections and colour bands use --bpr-vw to stay centred on what is visible. */
  function viewportWidth() {
    document.documentElement.style.setProperty('--bpr-vw', document.documentElement.clientWidth + 'px');
  }
  viewportWidth();
  window.addEventListener('resize', viewportWidth);

  var lang = cfg.lang === 'bn' ? 'bn' : 'en';
  var strings = cfg.strings || {};

  /* ---- Session & attribution ---- */

  var sessionKey = 'bepari_sid';
  var attrKey = 'bepari_attr';
  var session = '';

  try {
    session = window.localStorage.getItem(sessionKey) || '';
    if (!session) {
      session = Math.random().toString(36).slice(2) + Date.now().toString(36);
      window.localStorage.setItem(sessionKey, session);
    }
  } catch (e) {
    session = 'sess' + Date.now().toString(36);
  }

  function cookie(name) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/([.$?*|{}()[\]\\/+^])/g, '\\$1') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  function readAttribution() {
    var params = typeof URLSearchParams !== 'undefined'
      ? new URLSearchParams(window.location.search)
      : null;
    var keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'ttclid', 'gclid'];
    var next = {};
    try {
      next = JSON.parse(window.sessionStorage.getItem(attrKey) || '{}') || {};
    } catch (err) {
      next = {};
    }
    keys.forEach(function (key) {
      var value = params ? params.get(key) : '';
      if (value) {
        next[key] = value;
      }
    });
    var fbp = cookie('_fbp');
    var fbc = cookie('_fbc');
    if (fbp) {
      next.fbp = fbp;
    }
    if (fbc) {
      next.fbc = fbc;
    }
    if (next.fbclid && !next.fbc) {
      next.fbc = 'fb.1.' + Date.now() + '.' + next.fbclid;
    }
    try {
      window.sessionStorage.setItem(attrKey, JSON.stringify(next));
    } catch (err) {}
    return next;
  }

  var attribution = readAttribution();

  function eventId() {
    return 'bpr_' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
  }

  /* ---- Pixels ---- */

  function trackPixels(name, payload) {
    payload = payload || {};
    try {
      if (typeof window.fbq === 'function' && cfg.pixels && cfg.pixels.meta) {
        if (payload.event_id) {
          window.fbq('track', name, payload, { eventID: payload.event_id });
        } else {
          window.fbq('track', name, payload);
        }
      }
    } catch (err) {}
    try {
      if (typeof window.ttq === 'object' && window.ttq && typeof window.ttq.track === 'function' && cfg.pixels && cfg.pixels.tiktok) {
        var map = { ViewContent: 'ViewContent', InitiateCheckout: 'InitiateCheckout', Purchase: 'CompletePayment' };
        window.ttq.track(map[name] || name, {
          value: payload.value,
          currency: payload.currency || 'BDT',
          content_name: payload.content_name,
          content_ids: payload.content_ids,
          contents: payload.contents,
          quantity: payload.num_items
        });
      }
    } catch (err) {}
    try {
      if (typeof window.gtag === 'function' && cfg.pixels && cfg.pixels.ga4) {
        var gaName = name === 'ViewContent' ? 'view_item' : (name === 'InitiateCheckout' ? 'begin_checkout' : 'purchase');
        window.gtag('event', gaName, {
          currency: payload.currency || 'BDT',
          value: payload.value,
          transaction_id: payload.order_number || payload.event_id,
          items: [{
            item_id: (payload.content_ids && payload.content_ids[0]) || String(cfg.pageId || ''),
            item_name: payload.content_name || cfg.productName || '',
            quantity: payload.num_items || 1
          }]
        });
      }
    } catch (err) {}
  }

  // The id the ad platform knows this product (or the chosen option) by.
  function currentContentId() {
    var select = document.querySelector('[data-variation]');
    var ids = cfg.contentIds || {};
    if (select && ids[String(select.value)]) {
      return String(ids[String(select.value)]);
    }
    return String(cfg.contentId || cfg.pageId || '');
  }

  /* ---- Several products: what the buyer ticked ---- */

  function itemOf(id) {
    var found = null;
    (cfg.items || []).forEach(function (item) {
      if (Number(item.id) === id) {
        found = item;
      }
    });
    return found;
  }

  function pickQty(item, value) {
    return Math.max(1, Math.min(Number(item.maxQty) || 1, Math.floor(Number(value)) || 1));
  }

  function pickedLines() {
    var out = [];
    landing.querySelectorAll('[data-pick]').forEach(function (card) {
      var check = card.querySelector('[data-pick-check]');
      var item = itemOf(Number(card.getAttribute('data-pick')));
      // A required product's box is ticked and locked; it still counts.
      if (!check || !check.checked || !item || (check.disabled && !item.required)) {
        return;
      }
      var input = card.querySelector('[data-pick-qty]');
      out.push({ id: Number(item.id), item: item, qty: pickQty(item, input && input.value) });
    });
    return out;
  }

  function pickPieces(lines) {
    return lines.reduce(function (sum, line) { return sum + line.qty; }, 0);
  }

  function pickTotal(lines) {
    return lines.reduce(function (sum, line) { return sum + Number(line.item.price || 0) * line.qty; }, 0);
  }

  // What the server is told: ids and quantities only.
  function orderItems() {
    return pickedLines().map(function (line) { return { id: line.id, qty: line.qty }; });
  }

  function productPayload(extra) {
    var count = Number((document.querySelector('[name="qty"]') || {}).value) || 1;
    var base = {
      content_name: cfg.productName || '',
      content_ids: [currentContentId()],
      contents: [{ id: currentContentId(), quantity: count, item_price: Number(cfg.price || 0) }],
      content_type: 'product',
      currency: 'BDT',
      value: Number(cfg.price || 0),
      num_items: 1
    };
    var lines = cfg.multi ? pickedLines() : [];
    if (lines.length) {
      base.content_name = lines[0].item.name;
      base.content_ids = lines.map(function (line) { return String(line.item.contentId); });
      base.contents = lines.map(function (line) { return { id: String(line.item.contentId), quantity: line.qty, item_price: Number(line.item.price || 0) }; });
      base.value = pickTotal(lines);
      base.num_items = pickPieces(lines);
    }
    Object.keys(extra || {}).forEach(function (key) {
      base[key] = extra[key];
    });
    return base;
  }

  /* ---- HTTP ---- */

  function post(path, body) {
    return window.fetch(cfg.root + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      keepalive: true,
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) {
          var failure = new Error(data.message || 'Error');
          failure.payload = data;
          throw failure;
        }
        return data;
      });
    });
  }

  /* ---- PageView ---- */

  if (!cfg.preview && cfg.pageId) {
    var seen = 'bepari_seen_' + cfg.pageId;
    try {
      if (!window.sessionStorage.getItem(seen)) {
        window.sessionStorage.setItem(seen, '1');
        post('events', {
          nonce: cfg.nonce,
          page_id: cfg.pageId,
          event: 'page_view',
          session_id: session,
          variant: cfg.variant || ''
        }).catch(function () {});
      }
    } catch (err) {
      post('events', {
        nonce: cfg.nonce,
        page_id: cfg.pageId,
        event: 'page_view',
        session_id: session,
        variant: cfg.variant || ''
      }).catch(function () {});
    }
    // The confirmation after an order is not another product view.
    if (!landing.querySelector('[data-bpr-purchase]')) {
      trackPixels('ViewContent', productPayload());
    }
  }

  /* ---- How far visitors scroll: which sections were seen, sent once when they leave ---- */

  if (!cfg.preview && cfg.pageId && 'IntersectionObserver' in window) {
    var reached = {};
    var reachedCount = 0;
    var reachSent = 0;
    var reachObserver = new window.IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        var id = entry.target.getAttribute('data-bpr-sec');
        if (entry.isIntersecting && id && !reached[id]) {
          reached[id] = true;
          reachedCount += 1;
          reachObserver.unobserve(entry.target);
        }
      });
    }, { threshold: 0.4 });
    document.querySelectorAll('[data-bpr-sec]').forEach(function (node) {
      reachObserver.observe(node);
    });
    var sendReach = function () {
      if (reachedCount === reachSent) {
        return;
      }
      reachSent = reachedCount;
      post('events', {
        nonce: cfg.nonce,
        page_id: cfg.pageId,
        event: 'reach',
        session_id: session,
        sections: Object.keys(reached)
      }).catch(function () {});
    };
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') {
        sendReach();
      }
    });
    window.addEventListener('pagehide', sendReach);
  }

  if (cfg.purchase && !cfg.preview) {
    var purchaseSeenKey = 'bepari_purchase_' + (cfg.purchase.event_id || cfg.purchase.order_number || '');
    try {
      if (!window.sessionStorage.getItem(purchaseSeenKey)) {
        window.sessionStorage.setItem(purchaseSeenKey, '1');
        trackPixels('Purchase', cfg.purchase);
      }
    } catch (err) {
      trackPixels('Purchase', cfg.purchase);
    }
  }

  /* ---- Helpers ---- */

  function pad2(n) {
    n = String(n);
    return n.length < 2 ? '0' + n : n;
  }

  function money(amount) {
    if (!amount) {
      return strings.free || 'Free';
    }
    var digits = Math.round(amount) === amount ? 0 : 2;
    return '৳' + amount.toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits });
  }

  function invalidPhoneMessage() {
    if (strings.invalidPhone) {
      return strings.invalidPhone;
    }
    return lang === 'bn'
      ? 'সঠিক বাংলাদেশি মোবাইল নম্বর দিন। ০১ দিয়ে শুরু, ১১ সংখ্যা।'
      : 'Enter a valid Bangladeshi mobile number: 11 digits starting with 01.';
  }

  /* Bangla digits (০১৭…) become English ones (017…). */
  function englishDigits(value) {
    return String(value || '').replace(/[০-৯]/g, function (ch) {
      return String(ch.charCodeAt(0) - 0x09E6);
    });
  }

  function digitsOnly(value) {
    return englishDigits(value).replace(/\D+/g, '');
  }

  function isValidBdPhone(value) {
    var d = digitsOnly(value);
    return /^01[0-9]{9}$/.test(d);
  }

  function refreshNonceIfStale() {
    var created = Number(cfg.nonceCreatedAt || 0);
    var age = (Date.now() / 1000) - created;
    if (!cfg.root || (created && age < 36000)) {
      return Promise.resolve();
    }
    return window.fetch(cfg.root + 'nonce', { credentials: 'same-origin' })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data && data.nonce) {
          cfg.nonce = data.nonce;
          cfg.nonceCreatedAt = data.createdAt || Math.floor(Date.now() / 1000);
        }
      })
      .catch(function () {});
  }

  function copyText(text) {
    text = String(text || '');
    if (!text) {
      return Promise.resolve(false);
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text).then(function () { return true; }).catch(function () { return fallbackCopy(text); });
    }
    return Promise.resolve(fallbackCopy(text));
  }

  function fallbackCopy(text) {
    try {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'absolute';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      var ok = document.execCommand('copy');
      document.body.removeChild(ta);
      return ok;
    } catch (err) {
      return false;
    }
  }

  var ERROR_FIELD_MAP = {
    invalid_phone: 'phone',
    invalid_name: 'name',
    invalid_email: 'email',
    invalid_address: 'address',
    invalid_geo: 'division_id',
    trx_required: 'trx_id',
    advance_required: 'advance_trx',
    invalid_payment: 'payment_method',
    otp_required: 'otp_code'
  };

  function errorCodeToField(code) {
    if (!code) {
      return '';
    }
    var bare = String(code).replace(/^bepari_/, '');
    return ERROR_FIELD_MAP[bare] || '';
  }

  /* ---- Countdown ---- */

  document.querySelectorAll('.bpr-count').forEach(function (node) {
    var ends = new Date(node.getAttribute('data-ends')).getTime();
    function tick() {
      if (!ends || isNaN(ends)) {
        return;
      }
      var diff = Math.max(0, ends - Date.now());
      var parts = {
        days: Math.floor(diff / 86400000),
        hours: Math.floor(diff / 3600000) % 24,
        minutes: Math.floor(diff / 60000) % 60,
        seconds: Math.floor(diff / 1000) % 60
      };
      Object.keys(parts).forEach(function (unit) {
        var el = node.querySelector('[data-unit="' + unit + '"]');
        if (el) {
          el.textContent = pad2(parts[unit]);
        }
      });
    }
    tick();
    window.setInterval(tick, 1000);
  });

  /* ---- FAQ accordion ---- */

  document.querySelectorAll('.bpr-faq').forEach(function (faqRoot) {
    var oneOpen = faqRoot.hasAttribute('data-one-open') || faqRoot.classList.contains('bpr-faq-one');
    faqRoot.querySelectorAll('.bpr-faq-item > button').forEach(function (button) {
      button.addEventListener('click', function () {
        var open = button.getAttribute('aria-expanded') === 'true';
        if (oneOpen && !open) {
          faqRoot.querySelectorAll('.bpr-faq-item > button[aria-expanded="true"]').forEach(function (other) {
            if (other !== button) {
              other.setAttribute('aria-expanded', 'false');
              if (other.nextElementSibling) {
                other.nextElementSibling.hidden = true;
              }
            }
          });
        }
        button.setAttribute('aria-expanded', open ? 'false' : 'true');
        if (button.nextElementSibling) {
          button.nextElementSibling.hidden = open;
        }
      });
    });
  });

  /* ---- Tabs ---- */

  document.querySelectorAll('.bpr-tabs').forEach(function (root) {
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
    function show(tab, focus) {
      tabs.forEach(function (other) {
        var on = other === tab;
        other.setAttribute('aria-selected', on ? 'true' : 'false');
        other.tabIndex = on ? 0 : -1;
        var panel = document.getElementById(other.getAttribute('aria-controls'));
        if (panel) {
          panel.hidden = !on;
        }
      });
      if (focus) {
        tab.focus();
      }
    }
    tabs.forEach(function (tab, index) {
      tab.addEventListener('click', function () { show(tab, false); });
      tab.addEventListener('keydown', function (event) {
        var step = event.key === 'ArrowRight' ? 1 : (event.key === 'ArrowLeft' ? -1 : 0);
        if (step) {
          event.preventDefault();
          show(tabs[(index + step + tabs.length) % tabs.length], true);
        }
      });
    });
  });

  /* ---- Sticky CTA ---- */

  var stickyBar = document.querySelector('.bpr-sticky-cta');
  if (stickyBar) {
    var observeTarget = document.getElementById('bpr-order') || landing.querySelector('.bpr-form');
    if (observeTarget && typeof IntersectionObserver !== 'undefined') {
      var stickyHidden = false;
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          stickyHidden = entry.isIntersecting;
          stickyBar.classList.toggle('is-hidden', stickyHidden);
          stickyBar.setAttribute('aria-hidden', stickyHidden ? 'true' : 'false');
        });
      }, { threshold: 0.12 });
      io.observe(observeTarget);
    }
    stickyBar.addEventListener('click', function (event) {
      var link = event.target.closest('a[href="#bpr-order"], button[data-scroll-order]');
      if (!link && event.target.closest('.bpr-sticky-cta')) {
        link = stickyBar.querySelector('a[href="#bpr-order"], button[data-scroll-order]');
      }
      var target = document.getElementById('bpr-order') || landing.querySelector('.bpr-form');
      if (target) {
        event.preventDefault();
        try {
          target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (err) {
          target.scrollIntoView(true);
        }
        var focusable = target.querySelector('input, select, textarea, button');
        if (focusable) {
          window.setTimeout(function () { focusable.focus(); }, 400);
        }
      }
    });
  }

  /* ---- Copy buttons ---- */

  document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var from = btn.getAttribute('data-copy-from');
      var source = from ? document.querySelector(from) : btn;
      var attr = btn.getAttribute('data-copy-attr');
      var text = attr && source ? source.getAttribute(attr) : (source ? (source.textContent || source.value) : btn.getAttribute('data-copy'));
      if (!text && btn.getAttribute('data-copy')) {
        text = btn.getAttribute('data-copy');
      }
      copyText(text).then(function (ok) {
        if (ok) {
          btn.classList.add('is-copied');
          window.setTimeout(function () { btn.classList.remove('is-copied'); }, 1500);
        }
      });
    });
  });

  var form = landing.querySelector('.bpr-form');
  if (!form) {
    applyWhen({});
    return;
  }

  var errorBox = form.querySelector('.bpr-form-error');
  var phoneInput = form.querySelector('[name="phone"]');
  var nameInput = form.querySelector('[name="name"]');
  var qty = landing.querySelector('[name="qty"]');
  // The add-on boxes are in the order summary, beside the form, not inside it.
  var bumpInputs = Array.prototype.slice.call(landing.querySelectorAll('[name="bump"]'));
  var bumpInput = bumpInputs[0] || null;

  /* ---- Advance on cash on delivery: sent now by bKash or Nagad ---- */

  var advanceBox = form.querySelector('[data-advance]');
  var advanceTrx = form.querySelector('[name="advance_trx"]');
  var currentAdvance = 0;
  // Set when the server asks this buyer (a risky one) to pay first.
  var forcedAdvance = 0;
  // The discount for paying everything now, as last shown (sent with the order to compare).
  var currentPrepaid = 0;

  // The same rule as the server (Prepaid::amount): bKash, Nagad or online, off the products.
  function prepaidFor(products) {
    var rule = cfg.prepaid;
    var method = chosenMethod();
    if (!rule || rule.type === 'off' || ['manual_bkash', 'manual_nagad', 'sslcommerz'].indexOf(method) === -1 || products <= 0) {
      return 0;
    }
    var off = rule.type === 'percent' ? Math.round(products * Number(rule.amount)) / 100 : Number(rule.amount) || 0;
    return Math.round(Math.min(off, products) * 100) / 100;
  }

  function chosenMethod() {
    var checked = form.querySelector('input[name="payment_method"]:checked');
    return checked ? checked.value : '';
  }

  // The same rule as the server (Advance::amount); for risky buyers the server decides.
  function advanceFor(total, shipping) {
    var rule = cfg.advance;
    if (!rule || !advanceBox || chosenMethod() !== 'cod') {
      return 0;
    }
    var applies = rule.who === 'all';
    if (rule.who === 'outside') {
      var area = form.querySelector('[name="shipping_zone"]:checked');
      var districtId = district ? String(district.value || '') : '';
      applies = area ? area.value !== 'inside_dhaka' : districtId !== String(rule.dhaka);
    }
    var amount = applies ? (rule.mode === 'delivery' ? shipping : Number(rule.amount) || 0) : 0;
    if (forcedAdvance > 0) {
      amount = forcedAdvance;
    }
    return Math.round(Math.max(0, Math.min(amount, total)) * 100) / 100;
  }

  function showAdvance(total, shipping) {
    var advance = advanceFor(total, shipping);
    currentAdvance = advance;
    var taka = function (amount) {
      return amount > 0 ? money(amount) : '৳0';
    };
    if (advanceBox) {
      advanceBox.hidden = advance <= 0;
      var title = advanceBox.querySelector('[data-advance-title]');
      if (title) {
        title.textContent = String(strings.advanceTitle || '%s').replace('%s', taka(advance));
      }
    }
    if (advanceTrx) {
      advanceTrx.required = advance > 0;
    }
    landing.querySelectorAll('[data-advance-row]').forEach(function (row) {
      row.hidden = advance <= 0;
    });
    var nowEl = landing.querySelector('[data-advance-now]');
    var laterEl = landing.querySelector('[data-advance-later]');
    if (nowEl) {
      nowEl.textContent = taka(advance);
    }
    if (laterEl) {
      laterEl.textContent = taka(Math.max(0, total - advance));
    }
  }

  function chosenBumps() {
    return bumpInputs.filter(function (input) { return input.checked; }).map(function (input) {
      return Number(input.getAttribute('data-bump-index')) || 0;
    });
  }

  var division = form.querySelector('[data-geo="division"]');
  var district = form.querySelector('[data-geo="district"]');
  var upazila = form.querySelector('[data-geo="upazila"]');

  var geo = { divisions: [] };
  var geoLoaded = false;
  var geoLoading = null;

  function placeholder(select) {
    var option = select && select.querySelector('option');
    return option ? option.textContent : '';
  }

  function clearChildren(node) {
    if (!node) {
      return;
    }
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function clearSelect(select) {
    clearChildren(select);
  }

  function fill(select, items, label) {
    if (!select) {
      return;
    }
    var current = select.value;
    clearSelect(select);
    var first = document.createElement('option');
    first.value = '';
    first.textContent = label || '';
    select.appendChild(first);
    items.forEach(function (item) {
      var option = document.createElement('option');
      option.value = item.id;
      option.textContent = item[lang] || item.en || item.id;
      select.appendChild(option);
    });
    var found = false;
    for (var i = 0; i < select.options.length; i += 1) {
      if (select.options[i].value === current) {
        found = true;
        break;
      }
    }
    if (found) {
      select.value = current;
    }
    syncComboboxFromSelect(select);
  }

  function districtsOf(id) {
    var found = null;
    geo.divisions.forEach(function (item) {
      if (item.id === id) {
        found = item;
      }
    });
    return found ? found.districts : [];
  }

  function upazilasOf(divisionId, districtId) {
    var list = districtsOf(divisionId);
    var found = null;
    list.forEach(function (item) {
      if (item.id === districtId) {
        found = item;
      }
    });
    return found ? found.upazilas : [];
  }

  /* ---- Delivery from the store's WooCommerce zones (when the page uses them) ---- */

  var wcShip = { cost: null, timer: 0, seq: 0 };

  function usesWcShipping() {
    return cfg.shippingSource === 'woocommerce' || cfg.shippingSource === 'auto';
  }

  function refreshWcShipping() {
    if (!usesWcShipping() || cfg.preview) {
      return;
    }
    window.clearTimeout(wcShip.timer);
    wcShip.timer = window.setTimeout(function () {
      var districtId = district ? String(district.value || '') : '';
      if (!districtId) {
        wcShip.cost = null;
        updateTotals();
        return;
      }
      var seq = ++wcShip.seq;
      var params = 'page_id=' + encodeURIComponent(cfg.pageId)
        + '&district_id=' + encodeURIComponent(districtId)
        + '&qty=' + encodeURIComponent(String(Number(qty && qty.value) || 1))
        + '&variation_id=' + encodeURIComponent(String(variationSelect ? Number(variationSelect.value) || 0 : 0))
        + '&coupon=' + encodeURIComponent(couponApplied || '')
        + chosenBumps().map(function (i) { return '&bumps[]=' + i; }).join('')
        + (cfg.multi ? orderItems().map(function (row) { return '&items[]=' + row.id + ':' + row.qty; }).join('') : '')
        + '&_=' + Date.now();
      window.fetch(cfg.root + 'shipping?' + params, { credentials: 'same-origin' })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (quote) {
          if (seq !== wcShip.seq || !quote) {
            return;
          }
          wcShip.cost = quote.cost == null ? null : Number(quote.cost);
          if (wcShip.cost == null && cfg.shippingSource === 'woocommerce' && quote.ready !== false) {
            showFormError(strings.noDelivery || 'No delivery to this area', 'district_id');
          }
          updateTotals();
        })
        .catch(function () {});
    }, 250);
  }

  /* Goods in the order after quantity steps, before coupon and delivery. */
  function goodsTotal() {
    var count = Math.max(1, Math.min(maxQty(), Number(qty && qty.value) || 1));
    var lines = Number(cfg.price || 0) * count;
    if (cfg.multi) {
      var picked = pickedLines();
      count = pickPieces(picked);
      lines = pickTotal(picked);
    }
    return lines + bumpPrice() - Math.min(tierDiscount(count), lines);
  }

  function freeShipOver() {
    return Number(cfg.freeShippingOver) || 0;
  }

  function currentShipping() {
    var charge = baseShipping();
    var over = freeShipOver();
    return over > 0 && goodsTotal() >= over ? 0 : charge;
  }

  function baseShipping() {
    // The buyer picks the delivery area.
    if (cfg.areas && cfg.areas.length) {
      var area = form.querySelector('[name="shipping_zone"]:checked');
      return area ? Number(area.getAttribute('data-price')) || 0 : 0;
    }
    if (usesWcShipping() && wcShip.cost != null) {
      return wcShip.cost;
    }
    var districtId = district ? String(district.value || '') : '';
    var upazilaId = upazila ? String(upazila.value || '') : '';
    var zones = Array.isArray(cfg.shippingZones) ? cfg.shippingZones : [];
    var fallback = Number(cfg.shippingDefault != null ? cfg.shippingDefault : (cfg.shippingOutside != null ? cfg.shippingOutside : cfg.shipping)) || 0;
    if (zones.length) {
      var i;
      for (i = 0; i < zones.length; i += 1) {
        var zone = zones[i] || {};
        var upazilas = (zone.upazilaIds || []).map(String);
        if (upazilaId && upazilas.indexOf(upazilaId) !== -1) {
          return Number(zone.price != null ? zone.price : fallback) || 0;
        }
      }
      for (i = 0; i < zones.length; i += 1) {
        zone = zones[i] || {};
        var districts = (zone.districtIds || []).map(String);
        if (districtId && districts.indexOf(districtId) !== -1) {
          return Number(zone.price != null ? zone.price : fallback) || 0;
        }
      }
      for (i = 0; i < zones.length; i += 1) {
        zone = zones[i] || {};
        if (!(zone.districtIds || []).length && !(zone.upazilaIds || []).length) {
          return Number(zone.price != null ? zone.price : fallback) || 0;
        }
      }
      return fallback;
    }
    if (districtId && districtId === String(cfg.dhakaDistrictId || '47')) {
      return Number(cfg.shippingInside != null ? cfg.shippingInside : cfg.shipping) || 0;
    }
    return Number(cfg.shippingOutside != null ? cfg.shippingOutside : cfg.shipping) || 0;
  }

  /* ---- Coupon: WooCommerce works out the discount; this only shows it ---- */

  var couponInput = landing.querySelector('[name="coupon_code"]');
  var couponButton = landing.querySelector('[data-coupon-apply]');
  var couponMsg = landing.querySelector('[data-coupon-msg]');
  var couponDiscount = 0;
  var couponApplied = '';
  var couponTimer = 0;

  function setCouponMessage(text, ok) {
    if (!couponMsg) {
      return;
    }
    couponMsg.hidden = !text;
    couponMsg.textContent = text || '';
    couponMsg.className = 'bpr-coupon-msg ' + (ok ? 'is-ok' : 'is-error');
  }

  function applyCoupon() {
    var code = couponInput ? couponInput.value.trim() : '';
    if (!code) {
      couponDiscount = 0;
      couponApplied = '';
      setCouponMessage('', true);
      updateTotals();
      return;
    }
    if (couponButton) {
      couponButton.disabled = true;
    }
    post('coupon', {
      nonce: cfg.nonce,
      page_id: cfg.pageId,
      code: code,
      qty: Number(qty && qty.value) || 1,
      variation_id: variationSelect ? Number(variationSelect.value) || 0 : 0,
      bumps: chosenBumps(),
      items: cfg.multi ? orderItems() : []
    }).then(function (result) {
      couponDiscount = Number(result.discount) || 0;
      couponApplied = result.code || code;
      setCouponMessage((strings.couponApplied || 'Coupon applied') + ': ' + couponApplied, true);
      updateTotals();
      refreshWcShipping();
    }).catch(function (error) {
      couponDiscount = 0;
      couponApplied = '';
      setCouponMessage(error.message || strings.couponInvalid || 'Invalid coupon', false);
      updateTotals();
    }).then(function () {
      if (couponButton) {
        couponButton.disabled = false;
      }
    });
  }

  // The discount depends on quantity, option and add-on; ask again when they change.
  function refreshCoupon() {
    if (!couponApplied) {
      return;
    }
    window.clearTimeout(couponTimer);
    couponTimer = window.setTimeout(applyCoupon, 350);
  }

  if (couponButton) {
    couponButton.addEventListener('click', applyCoupon);
  }
  if (couponInput) {
    couponInput.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
        applyCoupon();
      }
    });
  }

  function maxQty() {
    return Math.max(1, Math.min(10, Number(cfg.maxQty) || 10));
  }

  /* ---- Gallery: a thumbnail shows its picture in the main image ---- */

  landing.querySelectorAll('.bpr-thumb').forEach(function (thumb) {
    thumb.addEventListener('click', function () {
      var main = landing.querySelector('.bpr-hero-media > img');
      var url = thumb.getAttribute('data-bpr-image');
      if (!main || !url) {
        return;
      }
      main.src = url;
      main.removeAttribute('srcset');
      landing.querySelectorAll('.bpr-thumb').forEach(function (other) {
        other.classList.remove('is-active');
        other.removeAttribute('aria-current');
      });
      thumb.classList.add('is-active');
      thumb.setAttribute('aria-current', 'true');
    });
  });

  /* ---- WooCommerce variations: price, image and stock follow the choice ---- */

  var variationSelect = landing.querySelector('[data-variation]');

  function applyVariation() {
    if (!variationSelect || !Array.isArray(cfg.variations)) {
      return;
    }
    var id = Number(variationSelect.value);
    var chosen = null;
    cfg.variations.forEach(function (row) {
      if (Number(row.id) === id) {
        chosen = row;
      }
    });
    if (!chosen) {
      return;
    }
    cfg.variationId = id;
    cfg.price = Number(chosen.price) || 0;
    // Backorders allowed: the stock count is no limit, the same as on the server.
    var limit = chosen.backorders ? null : chosen.stock;
    cfg.maxQty = limit == null ? 10 : Math.max(1, Math.min(10, Number(limit)));
    if (qty) {
      qty.max = String(cfg.maxQty);
    }
    renderStockHint(limit);
    setTokens(cfg.price, Number(chosen.regularPrice) || 0, limit);
    landing.querySelectorAll('.bpr-price-now').forEach(function (el) {
      el.textContent = money(cfg.price);
    });
    landing.querySelectorAll('.bpr-price-was').forEach(function (el) {
      var regular = Number(chosen.regularPrice) || 0;
      if (regular > cfg.price) {
        el.textContent = money(regular);
      } else {
        el.textContent = '';
      }
    });
    var sticky = landing.querySelector('.bpr-sticky-cta-price');
    if (sticky) {
      sticky.textContent = money(cfg.price);
    }
    if (chosen.imageUrl) {
      // Only the big picture changes, not the small thumbnails under it.
      landing.querySelectorAll('.bpr-hero-media > img, .bpr-gallery > img').forEach(function (img) {
        img.src = chosen.imageUrl;
        img.removeAttribute('srcset');
      });
      landing.querySelectorAll('.bpr-thumb').forEach(function (thumb) {
        thumb.classList.remove('is-active');
        thumb.removeAttribute('aria-current');
      });
    }
    updateTotals();
  }

  if (variationSelect) {
    variationSelect.addEventListener('change', applyVariation);
    variationSelect.addEventListener('change', refreshCoupon);
    variationSelect.addEventListener('change', refreshWcShipping);
  }

  function renderStockHint(stock) {
    var hint = landing.querySelector('[data-stock-hint]');
    if (!hint || !cfg.stockHint || !cfg.stockHint.enabled) {
      return;
    }
    var left = stock == null ? 0 : Number(stock);
    var show = left > 0 && left <= Number(cfg.stockHint.max || 10);
    hint.hidden = !show;
    hint.textContent = show ? String(strings.stockLeft || '%d left').replace('%d', String(left)) : '';
  }

  // "Show when" sections: checked again here with the live price, stock and clock.
  var whenState;
  function applyWhen(change) {
    whenState = whenState || { sale: null, available: null };
    Object.keys(change || {}).forEach(function (key) {
      whenState[key] = change[key];
    });
    var now = Date.now() / 1000;
    landing.querySelectorAll('[data-bpr-when]').forEach(function (el) {
      if (el.hasAttribute('data-bpr-when-preview')) {
        return;
      }
      var when = el.getAttribute('data-bpr-when');
      var show = null;
      if (when === 'dates') {
        var from = Number(el.getAttribute('data-bpr-from') || 0);
        var to = Number(el.getAttribute('data-bpr-to') || 0);
        show = (!from || now >= from) && (!to || now < to);
      } else if ((when === 'sale' || when === 'not_sale') && whenState.sale !== null) {
        show = when === 'sale' ? whenState.sale : !whenState.sale;
      } else if ((when === 'in_stock' || when === 'sold_out') && whenState.available !== null) {
        show = when === 'in_stock' ? whenState.available : !whenState.available;
      }
      if (show !== null) {
        el.hidden = !show;
      }
    });
  }

  // {price}, {old_price}, {save}, {save_percent} and {stock} written in the page's text.
  function setTokens(price, regular, stock) {
    var onSale = regular > price && price > 0;
    applyWhen({ sale: onSale });
    var values = {
      price: price > 0 ? money(price) : '',
      old_price: onSale ? money(regular) : '',
      save: onSale ? money(regular - price) : '',
      save_percent: onSale ? Math.round((1 - price / regular) * 100) + '%' : ''
    };
    if (stock !== undefined) {
      values.stock = stock == null ? '' : String(stock);
    }
    Object.keys(values).forEach(function (key) {
      landing.querySelectorAll('[data-bpr-token="' + key + '"]').forEach(function (el) {
        el.textContent = values[key];
      });
    });
  }

  function setPriceText(price, regular) {
    landing.querySelectorAll('.bpr-price-now').forEach(function (el) {
      el.textContent = money(price);
    });
    landing.querySelectorAll('.bpr-price-was').forEach(function (el) {
      el.textContent = regular > price ? money(regular) : '';
    });
    var sticky = landing.querySelector('.bpr-sticky-cta-price');
    if (sticky) {
      sticky.textContent = money(price);
    }
  }

  // A page cache may have served old HTML. Ask once for the live price and stock.
  function refreshLive() {
    if (cfg.preview || !cfg.pageId || !window.fetch) {
      return;
    }
    window.fetch(cfg.root + 'live?page_id=' + encodeURIComponent(cfg.pageId) + '&_=' + Date.now(), { credentials: 'same-origin' })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (live) {
        if (live && Array.isArray(live.tiers)) {
          cfg.tiers = live.tiers;
          renderTiers();
          updateTotals();
        }
        if (!live || live.source !== 'woocommerce') {
          return;
        }
        if (cfg.multi) {
          (live.items || []).forEach(updateItem);
          updateTotals();
        }
        if (Array.isArray(live.bumps) && Array.isArray(cfg.bumps)) {
          live.bumps.forEach(function (row, index) {
            if (cfg.bumps[index]) {
              cfg.bumps[index].enabled = Boolean(row.enabled);
              cfg.bumps[index].price = Number(row.price) || 0;
            }
          });
        }
        if (variationSelect && Array.isArray(live.variations) && live.variations.length) {
          cfg.variations = live.variations.map(function (row) {
            var old = null;
            (cfg.variations || []).forEach(function (item) {
              if (Number(item.id) === Number(row.id)) {
                old = item;
              }
            });
            return Object.assign({}, old || {}, row);
          });
          Array.prototype.forEach.call(variationSelect.options, function (option) {
            cfg.variations.forEach(function (row) {
              if (Number(row.id) === Number(option.value)) {
                option.disabled = !row.inStock;
              }
            });
          });
          applyVariation();
        } else if (!cfg.multi) {
          cfg.price = Number(live.price) || cfg.price;
          cfg.maxQty = live.stock == null || live.backorders ? 10 : Math.max(1, Math.min(10, Number(live.stock)));
          if (qty) {
            qty.max = String(cfg.maxQty);
          }
          setPriceText(cfg.price, Number(live.compareAt) || 0);
          setTokens(cfg.price, Number(live.compareAt) || 0, live.backorders ? null : live.stock);
          renderStockHint(live.backorders ? null : live.stock);
          updateTotals();
        }
        applyWhen({ available: Boolean(live.available) });
        if (!live.available) {
          var submit = form.querySelector('[type="submit"]');
          if (submit) {
            submit.disabled = true;
          }
          showFormError(strings.outOfStock || 'Out of stock', '');
        }
      })
      .catch(function () {});
  }

  /* ---- Quantity steps: "buy 2 or more, save 50" ---- */

  // The largest step the quantity reaches (steps come smallest first).
  function tierDiscount(count) {
    var best = 0;
    (cfg.tiers || []).forEach(function (tier) {
      if (count >= Number(tier.qty)) {
        best = Number(tier.discount) || 0;
      }
    });
    return best;
  }

  function markTiers(count) {
    var applied = 0;
    (cfg.tiers || []).forEach(function (tier) {
      if (count >= Number(tier.qty)) {
        applied = Number(tier.qty);
      }
    });
    landing.querySelectorAll('[data-tier-qty]').forEach(function (button) {
      var on = Number(button.getAttribute('data-tier-qty')) === applied;
      button.classList.toggle('is-active', on);
      button.setAttribute('aria-pressed', on ? 'true' : 'false');
      button.disabled = Number(button.getAttribute('data-tier-qty')) > maxQty();
    });
  }

  // Bundle cards: highlight the one matching the quantity; prices follow the price shown.
  function markBundles(count) {
    var price = Number(cfg.price || 0);
    landing.querySelectorAll('[data-bundle-qty]').forEach(function (card) {
      var n = Number(card.getAttribute('data-bundle-qty'));
      var off = n > 1 ? tierDiscount(n) : 0;
      card.setAttribute('aria-pressed', n === count ? 'true' : 'false');
      card.classList.toggle('is-active', n === count);
      card.disabled = n > maxQty();
      var pay = card.querySelector('[data-bundle-pay]');
      var full = card.querySelector('[data-bundle-full]');
      var save = card.querySelector('[data-bundle-save]');
      if (pay) {
        pay.textContent = money(Math.max(0, price * n - off));
      }
      if (full) {
        full.textContent = money(price * n);
      }
      if (save) {
        save.textContent = String(strings.bundleSave || '%s').replace('%s', money(off));
      }
    });
  }

  landing.querySelectorAll('[data-bundle-qty]').forEach(function (card) {
    card.addEventListener('click', function () {
      if (!qty) {
        return;
      }
      qty.value = card.getAttribute('data-bundle-qty');
      // The same as typing a quantity: totals, coupon and delivery follow.
      qty.dispatchEvent(new Event('change', { bubbles: true }));
    });
  });

  function renderTiers() {
    var box = landing.querySelector('[data-tiers]');
    var row = landing.querySelector('[data-tiers-row]');
    if (!box || !row) {
      return;
    }
    while (row.firstChild) {
      row.removeChild(row.firstChild);
    }
    (cfg.tiers || []).forEach(function (tier) {
      // With several products the step counts all pieces: a label, not a button.
      var button = document.createElement(cfg.multi ? 'span' : 'button');
      button.className = 'bpr-tier';
      if (!cfg.multi) {
        button.type = 'button';
        button.setAttribute('data-tier-qty', String(tier.qty));
      }
      button.textContent = String(strings.tierLabel || '%1$d · %2$s')
        .replace('%1$d', String(tier.qty))
        .replace('%2$s', money(Number(tier.discount) || 0));
      row.appendChild(button);
    });
    box.hidden = !(cfg.tiers || []).length;
    bindTiers();
  }

  function bindTiers() {
    landing.querySelectorAll('[data-tier-qty]').forEach(function (button) {
      if (button.getAttribute('data-bound')) {
        return;
      }
      button.setAttribute('data-bound', '1');
      button.addEventListener('click', function () {
        setQty(Number(button.getAttribute('data-tier-qty')));
        refreshCoupon();
      });
    });
  }

  // Fields the page owner added: custom[id] -> value.
  function collectCustom() {
    var out = {};
    form.querySelectorAll('[name^="custom["]').forEach(function (el) {
      out[el.name.slice(7, -1)] = el.value;
    });
    return out;
  }

  function bumpPrice() {
    var list = cfg.bumps || [];
    return chosenBumps().reduce(function (sum, index) {
      var bump = list[index];
      return sum + (bump && bump.enabled ? Number(bump.price) || 0 : 0);
    }, 0);
  }

  // The order summary's list of ticked products.
  function renderLines(picked) {
    var list = landing.querySelector('[data-lines]');
    if (!list) {
      return;
    }
    clearChildren(list);
    picked.forEach(function (line) {
      var row = document.createElement('li');
      if (line.item.imageUrl) {
        var image = document.createElement('img');
        image.src = line.item.imageUrl;
        image.alt = '';
        image.width = 44;
        image.height = 44;
        row.appendChild(image);
      }
      var name = document.createElement('span');
      name.className = 'bpr-line-name';
      name.textContent = line.item.name + ' ';
      var count = document.createElement('em');
      count.textContent = '× ' + line.qty;
      name.appendChild(count);
      var amount = document.createElement('strong');
      amount.textContent = money(Number(line.item.price || 0) * line.qty);
      row.appendChild(name);
      row.appendChild(amount);
      list.appendChild(row);
    });
    if (!picked.length) {
      var empty = document.createElement('li');
      empty.className = 'bpr-lines-empty';
      empty.textContent = strings.chooseProduct || 'Choose a product';
      list.appendChild(empty);
    }
  }

  // Price and stock of one card, from the live check or a refused order.
  function updateItem(row) {
    var item = itemOf(Number(row.id));
    var card = landing.querySelector('[data-pick="' + Number(row.id) + '"]');
    if (!item || !card) {
      return;
    }
    item.price = Number(row.price) || item.price;
    var price = card.querySelector('[data-pick-price]');
    if (price) {
      price.textContent = money(item.price);
    }
    var was = card.querySelector('[data-pick-was]');
    if (was && row.regularPrice !== undefined) {
      var regular = Number(row.regularPrice) || 0;
      was.hidden = regular <= item.price;
      was.textContent = regular > item.price ? money(regular) : '';
    }
    if (row.available === undefined) {
      return;
    }
    item.available = Boolean(row.available);
    item.maxQty = Number(row.maxQty) || 0;
    var check = card.querySelector('[data-pick-check]');
    var input = card.querySelector('[data-pick-qty]');
    if (check) {
      check.disabled = !item.available || Boolean(item.required);
      check.checked = item.available && (check.checked || Boolean(item.required));
    }
    if (input) {
      input.max = String(item.maxQty);
      input.value = String(pickQty(item, input.value));
    }
    card.classList.toggle('is-sold-out', !item.available);
    card.classList.toggle('is-picked', Boolean(check && check.checked));
  }

  function updateTotals() {
    var picked = cfg.multi ? pickedLines() : [];
    var count = Math.max(1, Math.min(maxQty(), Number(qty && qty.value) || 1));
    if (qty) {
      qty.value = String(count);
    }
    var lines = Number(cfg.price || 0) * count;
    if (cfg.multi) {
      count = pickPieces(picked);
      lines = pickTotal(picked);
      renderLines(picked);
      var stickyPrice = landing.querySelector('.bpr-sticky-cta-price');
      if (stickyPrice) {
        stickyPrice.textContent = lines > 0 ? money(lines) : '';
      }
    }
    var sub = lines + bumpPrice();
    var shipping = currentShipping();
    var tier = Math.min(tierDiscount(count), lines);
    var discount = Math.min(couponDiscount, sub - tier);
    var tierRow = landing.querySelector('[data-tier-row]');
    var tierEl = landing.querySelector('[data-tier]');
    if (tierRow && tierEl) {
      tierRow.hidden = tier <= 0;
      tierEl.textContent = '−' + money(tier);
    }
    markTiers(count);
    markBundles(count);
    var subEl = landing.querySelector('[data-subtotal]');
    var shipEl = landing.querySelector('[data-shipping]');
    var totalEl = landing.querySelector('[data-total]');
    if (subEl) {
      subEl.textContent = sub > 0 ? money(sub) : '৳0';
    }
    if (shipEl) {
      shipEl.textContent = money(shipping);
    }
    // The charge also shows by the order button, once the buyer has said where it goes.
    var shipHint = landing.querySelector('[data-ship-hint]');
    if (shipHint) {
      var located = (district && district.value) || form.querySelector('[name="shipping_zone"]:checked');
      shipHint.hidden = !located;
      if (located) {
        shipHint.textContent = shipping > 0
          ? String(shipHint.getAttribute('data-text') || '').replace('{price}', money(shipping))
          : String(shipHint.getAttribute('data-free') || '');
      }
    }
    var discountRow = landing.querySelector('[data-discount-row]');
    var discountEl = landing.querySelector('[data-discount]');
    if (discountRow && discountEl) {
      discountRow.hidden = discount <= 0;
      discountEl.textContent = '−' + money(discount);
    }
    var prepaid = prepaidFor(sub - tier);
    currentPrepaid = prepaid;
    var prepaidRow = landing.querySelector('[data-prepaid-row]');
    var prepaidEl = landing.querySelector('[data-prepaid]');
    if (prepaidRow && prepaidEl) {
      prepaidRow.hidden = prepaid <= 0;
      prepaidEl.textContent = '−' + money(prepaid);
    }
    discount += prepaid;
    if (totalEl) {
      totalEl.textContent = money(sub - tier - discount + shipping);
      totalEl.classList.add('bpr-total-pop');
      window.setTimeout(function () { totalEl.classList.remove('bpr-total-pop'); }, 320);
    }
    var payNow = sub - tier - discount + shipping;
    landing.querySelectorAll('[data-wallet-amount]').forEach(function (node) {
      node.textContent = money(payNow);
    });
    showAdvance(sub - tier - discount + shipping, shipping);
    renderFreeShip(sub - tier);
  }

  /* A bar that says how far the order is from free delivery. */
  function renderFreeShip(goods) {
    var box = landing.querySelector('[data-freeship]');
    var over = freeShipOver();
    if (!box || over <= 0) {
      return;
    }
    var left = over - goods;
    var bar = box.querySelector('i');
    var text = box.querySelector('p');
    box.classList.toggle('is-done', left <= 0);
    if (bar) {
      bar.style.width = Math.max(0, Math.min(100, goods / over * 100)) + '%';
    }
    if (text) {
      text.textContent = left <= 0
        ? (strings.freeShipDone || '')
        : String(strings.freeShipMore || '').replace('{amount}', money(left));
    }
  }

  /* ---- Geo combobox ---- */

  function comboboxRoot(select) {
    if (!select) {
      return null;
    }
    return select.closest('.bpr-combobox');
  }

  function syncComboboxFromSelect(select) {
    var root = comboboxRoot(select);
    if (!root) {
      return;
    }
    var display = root.querySelector('.bpr-combobox-display, [data-combobox-display]');
    var search = root.querySelector('.bpr-combobox-search, [data-combobox-search]');
    var opt = select.options[select.selectedIndex];
    var text = opt && opt.value ? opt.textContent : '';
    if (display) {
      display.textContent = text;
    }
    if (search && !root.classList.contains('is-open')) {
      search.value = text;
    }
    renderComboboxList(select);
  }

  function renderComboboxList(select) {
    var root = comboboxRoot(select);
    if (!root) {
      return;
    }
    var list = root.querySelector('.bpr-combobox-list, [data-combobox-list], ul[role="listbox"]');
    if (!list) {
      return;
    }
    var search = root.querySelector('.bpr-combobox-search, [data-combobox-search]');
    var q = search ? String(search.value || '').trim().toLowerCase() : '';
    clearChildren(list);
    for (var i = 0; i < select.options.length; i += 1) {
      var option = select.options[i];
      if (!option.value) {
        continue;
      }
      var label = option.textContent || '';
      if (q && label.toLowerCase().indexOf(q) === -1) {
        continue;
      }
      var li = document.createElement('li');
      li.setAttribute('role', 'option');
      li.setAttribute('data-value', option.value);
      li.textContent = label;
      if (select.value === option.value) {
        li.setAttribute('aria-selected', 'true');
      }
      list.appendChild(li);
    }
  }

  function bindCombobox(select) {
    var root = comboboxRoot(select);
    if (!root || root.getAttribute('data-combobox-bound') === '1') {
      return;
    }
    root.setAttribute('data-combobox-bound', '1');
    var search = root.querySelector('.bpr-combobox-search, [data-combobox-search]');
    var list = root.querySelector('.bpr-combobox-list, [data-combobox-list], ul[role="listbox"]');
    if (!search || !list) {
      return;
    }
    function open() {
      root.classList.add('is-open');
      if (list.hasAttribute('hidden')) {
        list.hidden = false;
      }
      renderComboboxList(select);
    }
    function close() {
      root.classList.remove('is-open');
      list.hidden = true;
      syncComboboxFromSelect(select);
    }
    search.addEventListener('focus', function () {
      ensureGeo().then(open);
    });
    search.addEventListener('input', function () {
      open();
    });
    list.addEventListener('click', function (event) {
      var item = event.target.closest('[data-value]');
      if (!item) {
        return;
      }
      select.value = item.getAttribute('data-value') || '';
      if (typeof Event === 'function') {
        select.dispatchEvent(new Event('change', { bubbles: true }));
      } else {
        var ev = document.createEvent('Event');
        ev.initEvent('change', true, true);
        select.dispatchEvent(ev);
      }
      close();
    });
    document.addEventListener('click', function (event) {
      if (!root.contains(event.target)) {
        close();
      }
    });
    syncComboboxFromSelect(select);
  }

  function initGeoSelects() {
    if (!division) {
      return;
    }
    var divisionLabel = placeholder(division);
    var districtLabel = placeholder(district);
    var upazilaLabel = placeholder(upazila);
    fill(division, geo.divisions, divisionLabel);
    division.addEventListener('change', function () {
      fill(district, districtsOf(division.value), districtLabel);
      fill(upazila, [], upazilaLabel);
      updateTotals();
      refreshWcShipping();
    });
    if (district) {
      district.addEventListener('change', function () {
        fill(upazila, upazilasOf(division.value, district.value), upazilaLabel);
        updateTotals();
        refreshWcShipping();
      });
    }
    [division, district, upazila].forEach(function (sel) {
      if (sel) {
        bindCombobox(sel);
      }
    });
  }

  function ensureGeo() {
    if (geoLoaded) {
      return Promise.resolve();
    }
    if (geoLoading) {
      return geoLoading;
    }
    if (!cfg.geoUrl || !division) {
      geoLoaded = true;
      return Promise.resolve();
    }
    geoLoading = window.fetch(cfg.geoUrl)
      .then(function (res) { return res.json(); })
      .then(function (data) {
        geo.divisions = data.divisions || [];
        geoLoaded = true;
        initGeoSelects();
      })
      .catch(function () {
        geoLoaded = true;
      });
    return geoLoading;
  }

  function bindGeoLazy() {
    var nonceBound = false;
    form.addEventListener('focusin', function (event) {
      if (!nonceBound) {
        nonceBound = true;
        refreshNonceIfStale();
      }
      ensureGeo();
    });
    landing.querySelectorAll('[data-geo]').forEach(function (node) {
      node.addEventListener('focus', function () { ensureGeo(); });
    });
  }

  bindGeoLazy();

  /* ---- Checkout start ---- */

  var started = false;
  var checkoutTracked = false;
  var checkoutEventId = eventId();

  function startCheckout() {
    if (cfg.preview) {
      return;
    }
    // With several products the ad platforms hear of it once one is picked: before that there is no value to send.
    if (!checkoutTracked && (!cfg.multi || pickedLines().length)) {
      checkoutTracked = true;
      trackPixels('InitiateCheckout', productPayload({
        event_id: checkoutEventId,
        value: goodsTotal() + currentShipping()
      }));
    }
    if (started) {
      return;
    }
    started = true;
    post('events', {
      nonce: cfg.nonce,
      page_id: cfg.pageId,
      event: 'checkout_start',
      session_id: session,
      variant: cfg.variant || ''
    }).catch(function () {
      started = false;
    });
  }

  form.addEventListener('focusin', startCheckout);

  /* ---- Product cards ---- */

  function picksChanged() {
    // "Choose a product" is answered once something is ticked.
    if (errorBox && errorBox.textContent === strings.chooseProduct && pickedLines().length) {
      errorBox.hidden = true;
    }
    updateTotals();
    refreshCoupon();
    refreshWcShipping();
    startCheckout();
  }

  landing.querySelectorAll('[data-pick]').forEach(function (card) {
    var check = card.querySelector('[data-pick-check]');
    var input = card.querySelector('[data-pick-qty]');
    if (!check) {
      return;
    }
    // Changing a quantity also ticks the product.
    function setPick(value) {
      var item = itemOf(Number(card.getAttribute('data-pick')));
      if (!item || !input || (check.disabled && !(item.required && item.available))) {
        return;
      }
      input.value = String(pickQty(item, value));
      check.checked = true;
      card.classList.add('is-picked');
      picksChanged();
    }
    check.addEventListener('change', function () {
      card.classList.toggle('is-picked', check.checked);
      picksChanged();
    });
    if (input) {
      input.addEventListener('change', function () { setPick(input.value); });
    }
    var dec = card.querySelector('[data-pick-dec]');
    var inc = card.querySelector('[data-pick-inc]');
    if (dec) {
      dec.addEventListener('click', function () { setPick((Number(input.value) || 1) - 1); });
    }
    if (inc) {
      inc.addEventListener('click', function () { setPick((Number(input.value) || 1) + 1); });
    }
  });
  form.querySelectorAll('[name="shipping_zone"]').forEach(function (input) {
    input.addEventListener('change', updateTotals);
  });

  /* ---- Quantity stepper ---- */

  function setQty(next) {
    if (!qty) {
      return;
    }
    var val = Math.max(1, Math.min(maxQty(), Number(next) || 1));
    qty.value = String(val);
    updateTotals();
  }

  landing.querySelectorAll('[data-qty-dec]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      setQty((Number(qty && qty.value) || 1) - 1);
    });
  });
  landing.querySelectorAll('[data-qty-inc]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      setQty((Number(qty && qty.value) || 1) + 1);
    });
  });
  if (qty) {
    qty.addEventListener('input', updateTotals);
    qty.addEventListener('change', updateTotals);
    qty.addEventListener('input', refreshCoupon);
    qty.addEventListener('change', refreshCoupon);
    qty.addEventListener('change', refreshWcShipping);
  }
  bumpInputs.forEach(function (input) {
    input.addEventListener('change', updateTotals);
    input.addEventListener('change', refreshCoupon);
    input.addEventListener('change', refreshWcShipping);
  });
  bindTiers();
  updateTotals();
  applyWhen({});
  refreshLive();

  /* ---- Phone validation ---- */

  var phoneErrorEl = null;

  function phoneLabelWrap() {
    if (!phoneInput) {
      return null;
    }
    return phoneInput.closest('label') || phoneInput.parentElement;
  }

  function ensurePhoneErrorEl() {
    var wrap = phoneLabelWrap();
    if (!wrap) {
      return null;
    }
    if (!phoneErrorEl) {
      phoneErrorEl = wrap.querySelector('.bpr-field-error');
      if (!phoneErrorEl) {
        phoneErrorEl = document.createElement('span');
        phoneErrorEl.className = 'bpr-field-error';
        phoneErrorEl.setAttribute('role', 'alert');
        phoneErrorEl.hidden = true;
        wrap.appendChild(phoneErrorEl);
      }
    }
    return phoneErrorEl;
  }

  function setPhoneError(show) {
    var el = ensurePhoneErrorEl();
    if (!el) {
      return;
    }
    if (show) {
      el.textContent = invalidPhoneMessage();
      el.hidden = false;
      phoneInput.setAttribute('aria-invalid', 'true');
    } else {
      el.hidden = true;
      el.textContent = '';
      phoneInput.removeAttribute('aria-invalid');
    }
  }

  function validatePhoneLive() {
    if (!phoneInput) {
      return true;
    }
    var raw = String(phoneInput.value || '').trim();
    if (raw === '') {
      setPhoneError(false);
      return false;
    }
    var ok = isValidBdPhone(raw);
    setPhoneError(!ok);
    return ok;
  }

  if (phoneInput) {
    phoneInput.addEventListener('input', function () {
      // Typed with a Bangla keyboard: show the English digits the courier needs.
      var fixed = englishDigits(phoneInput.value);
      if (fixed !== phoneInput.value) {
        phoneInput.value = fixed;
      }
    });
    phoneInput.addEventListener('input', validatePhoneLive);
    phoneInput.addEventListener('blur', validatePhoneLive);
  }

  /* ---- Lead capture (blur only) ---- */

  function captureLead() {
    if (cfg.preview || !phoneInput) {
      return;
    }
    if (!isValidBdPhone(phoneInput.value)) {
      return;
    }
    post('leads/capture', {
      nonce: cfg.nonce,
      page_id: cfg.pageId,
      session_id: session,
      phone: phoneInput.value || '',
      name: nameInput ? (nameInput.value || '') : ''
    }).catch(function () {});
  }

  if (phoneInput) {
    phoneInput.addEventListener('blur', captureLead);
  }

  /* ---- Payment panels ---- */

  var trx = form.querySelector('.bpr-trx');
  var walletPanels = form.querySelectorAll('.bpr-wallet');

  function togglePaymentPanels() {
    var checked = form.querySelector('input[name="payment_method"]:checked');
    var method = checked ? checked.value : '';
    var isManual = method.indexOf('manual_') === 0;
    if (trx) {
      trx.hidden = !isManual;
    }
    walletPanels.forEach(function (panel) {
      var key = panel.getAttribute('data-wallet') || panel.getAttribute('data-payment') || '';
      panel.hidden = !isManual || (key !== '' && key !== method);
    });
    // The advance is only for cash on delivery.
    updateTotals();
  }

  form.querySelectorAll('input[name="payment_method"]').forEach(function (input) {
    input.addEventListener('change', togglePaymentPanels);
  });
  togglePaymentPanels();

  /* ---- OTP ---- */

  var otpBox = form.querySelector('.bpr-otp');
  var otpSend = form.querySelector('[data-otp-send]');
  var otpHidden = form.querySelector('[name="otp_code"]');
  var otpDigitsWrap = form.querySelector('.bpr-otp-digits');
  var otpResendSec = 60;
  var otpTimer = null;
  var otpRemaining = 0;

  function showOtp() {
    if (otpBox) {
      otpBox.hidden = false;
    }
  }

  function syncOtpHidden() {
    if (!otpHidden || !otpDigitsWrap) {
      return;
    }
    var parts = [];
    otpDigitsWrap.querySelectorAll('input').forEach(function (input) {
      parts.push(digitsOnly(input.value).slice(0, 1));
    });
    otpHidden.value = parts.join('');
  }

  function bindOtpDigits() {
    if (!otpDigitsWrap) {
      return;
    }
    var inputs = otpDigitsWrap.querySelectorAll('input');
    if (otpHidden && otpHidden.type !== 'hidden') {
      otpHidden.tabIndex = -1;
      otpHidden.setAttribute('aria-hidden', 'true');
    }
    inputs.forEach(function (input, index) {
      input.setAttribute('inputmode', 'numeric');
      input.setAttribute('maxlength', '1');
      input.setAttribute('autocomplete', index === 0 ? 'one-time-code' : 'off');
      input.addEventListener('input', function () {
        var v = digitsOnly(input.value).slice(-1);
        input.value = v;
        syncOtpHidden();
        if (v && inputs[index + 1]) {
          inputs[index + 1].focus();
        }
      });
      input.addEventListener('keydown', function (event) {
        if (event.key === 'Backspace' && !input.value && inputs[index - 1]) {
          inputs[index - 1].focus();
        }
      });
      input.addEventListener('paste', function (event) {
        var text = '';
        if (event.clipboardData) {
          text = event.clipboardData.getData('text') || '';
        }
        var chars = digitsOnly(text).slice(0, inputs.length);
        if (!chars) {
          return;
        }
        event.preventDefault();
        for (var i = 0; i < inputs.length; i += 1) {
          inputs[i].value = chars.charAt(i) || '';
        }
        syncOtpHidden();
        var focusIndex = Math.min(chars.length, inputs.length - 1);
        inputs[focusIndex].focus();
      });
    });
  }

  function otpSendLabel(seconds) {
    if (seconds > 0) {
      return (strings.otpResendIn || (lang === 'bn' ? 'পাঠানো হয়েছে' : 'Sent')) + ' (' + seconds + 's)';
    }
    return strings.otpSend || (lang === 'bn' ? 'কোড পাঠান' : 'Send code');
  }

  function tickOtpResend() {
    if (!otpSend) {
      return;
    }
    otpRemaining -= 1;
    if (otpRemaining <= 0) {
      window.clearInterval(otpTimer);
      otpTimer = null;
      otpSend.disabled = false;
      otpSend.textContent = otpSendLabel(0);
      return;
    }
    otpSend.textContent = otpSendLabel(otpRemaining);
  }

  function startOtpResendTimer() {
    if (!otpSend) {
      return;
    }
    otpRemaining = otpResendSec;
    otpSend.disabled = true;
    otpSend.textContent = otpSendLabel(otpRemaining);
    if (otpTimer) {
      window.clearInterval(otpTimer);
    }
    otpTimer = window.setInterval(tickOtpResend, 1000);
  }

  function sendOtp() {
    if (cfg.preview || !phoneInput || (otpSend && otpSend.disabled)) {
      return;
    }
    if (!isValidBdPhone(phoneInput.value)) {
      setPhoneError(true);
      phoneInput.focus();
      return;
    }
    post('otp/send', {
      nonce: cfg.nonce,
      phone: phoneInput.value || '',
      lang: cfg.lang || 'en'
    }).then(function () {
      showOtp();
      startOtpResendTimer();
      if (errorBox) {
        errorBox.hidden = false;
        errorBox.textContent = strings.otpSent || (lang === 'bn' ? 'কোড পাঠানো হয়েছে' : 'Code sent');
      }
    }).catch(function (error) {
      if (errorBox) {
        errorBox.hidden = false;
        errorBox.textContent = error.message || 'Error';
        errorBox.focus();
      }
    });
  }

  if (otpSend) {
    otpSend.addEventListener('click', sendOtp);
  }
  bindOtpDigits();
  if (cfg.otpMode === 'always' && cfg.otpReady) {
    showOtp();
  }

  /* ---- Form errors ---- */

  function clearFieldErrors() {
    form.querySelectorAll('.is-invalid, [aria-invalid="true"]').forEach(function (el) {
      el.classList.remove('is-invalid');
      if (el.getAttribute('aria-invalid') === 'true' && el !== phoneInput) {
        el.removeAttribute('aria-invalid');
      }
    });
    form.querySelectorAll('.bpr-field-error').forEach(function (el) {
      if (el !== phoneErrorEl) {
        el.hidden = true;
        el.textContent = '';
      }
    });
  }

  function markFieldInvalid(name) {
    if (!name) {
      return;
    }
    if (name === 'payment_method') {
      var pm = form.querySelector('input[name="payment_method"]:checked') || form.querySelector('input[name="payment_method"]');
      if (pm) {
        pm.classList.add('is-invalid');
        pm.setAttribute('aria-invalid', 'true');
      }
      return;
    }
    if (name === 'otp_code' && otpDigitsWrap) {
      otpDigitsWrap.classList.add('is-invalid');
      var first = otpDigitsWrap.querySelector('input');
      if (first) {
        first.focus();
      }
      return;
    }
    var field = form.querySelector('[name="' + name + '"]');
    if (field) {
      field.classList.add('is-invalid');
      field.setAttribute('aria-invalid', 'true');
      field.focus();
    }
  }

  function showFormError(message, fieldName) {
    clearFieldErrors();
    if (errorBox) {
      errorBox.hidden = false;
      errorBox.textContent = message || 'Error';
      if (typeof errorBox.focus === 'function') {
        errorBox.setAttribute('tabindex', '-1');
        errorBox.focus();
      }
    }
    if (fieldName) {
      markFieldInvalid(fieldName);
    }
    showInvalidStep();
  }

  /* ---- Two-step form: details, then payment ---- */

  var formSteps = form.querySelectorAll('[data-step]');
  function stepOf(el) {
    var step = el && el.closest ? el.closest('[data-step]') : null;
    return step ? Number(step.getAttribute('data-step')) : 0;
  }
  function goStep(n, focus) {
    if (!formSteps.length) {
      return;
    }
    formSteps.forEach(function (step) {
      step.hidden = Number(step.getAttribute('data-step')) !== n;
    });
    form.querySelectorAll('[data-step-label]').forEach(function (label) {
      label.hidden = Number(label.getAttribute('data-step-label')) !== n;
    });
    if (focus) {
      var target = form.querySelector('[data-step="' + n + '"] input:not([type="hidden"]):not([tabindex="-1"]), [data-step="' + n + '"] select, [data-step="' + n + '"] textarea');
      if (form.scrollIntoView) {
        form.scrollIntoView({ block: 'start', behavior: 'smooth' });
      }
      if (target && target.focus) {
        target.focus({ preventScroll: true });
      }
    }
  }
  // Show the step that holds the first field with a problem.
  function showInvalidStep() {
    var bad = form.querySelector('.is-invalid, [aria-invalid="true"]');
    var n = stepOf(bad);
    if (n) {
      goStep(n, false);
    }
  }
  if (formSteps.length) {
    var nextButton = form.querySelector('[data-step-next]');
    var backButton = form.querySelector('[data-step-back]');
    if (nextButton) {
      nextButton.addEventListener('click', function () {
        if (!clientValidate(form.querySelector('[data-step="1"]'))) {
          return;
        }
        if (errorBox) {
          errorBox.hidden = true;
        }
        captureLead();
        goStep(2, true);
      });
    }
    if (backButton) {
      backButton.addEventListener('click', function () {
        goStep(1, true);
      });
    }
  }

  function clientValidate(scope) {
    var root = scope || form;
    var messages = [];
    clearFieldErrors();

    if (cfg.multi && !pickedLines().length) {
      messages.push(strings.chooseProduct || 'Choose a product');
    }

    var required = root.querySelectorAll('[required]');
    for (var i = 0; i < required.length; i += 1) {
      var el = required[i];
      if (el.type === 'radio') {
        continue;
      }
      if (!String(el.value || '').trim()) {
        messages.push((el.labels && el.labels[0] ? el.labels[0].textContent : el.name) + (lang === 'bn' ? ' প্রয়োজন' : ' is required'));
        el.classList.add('is-invalid');
      }
    }

    if (phoneInput && root.contains(phoneInput) && String(phoneInput.value || '').trim() && !isValidBdPhone(phoneInput.value)) {
      setPhoneError(true);
      messages.push(invalidPhoneMessage());
    }

    if (messages.length) {
      showFormError(messages.join(' '), phoneInput && root.contains(phoneInput) && !isValidBdPhone(phoneInput.value) ? 'phone' : '');
      return false;
    }
    return true;
  }

  /* ---- Submit ---- */

  function renderThanks(result) {
    form.replaceChildren();
    var box = document.createElement('div');
    box.className = 'bpr-thanks';

    var heading = document.createElement('h3');
    heading.textContent = result.heading || strings.thankYou || (lang === 'bn' ? 'ধন্যবাদ' : 'Thank you');

    var text = document.createElement('p');
    text.textContent = result.message || strings.thankYouText || '';

    box.appendChild(heading);
    box.appendChild(text);

    if (result.orderNumber) {
      var orderRow = document.createElement('p');
      orderRow.className = 'bpr-thanks-order';
      var label = document.createElement('strong');
      label.textContent = (strings.orderNumber || (lang === 'bn' ? 'অর্ডার নং' : 'Order')) + ' ';
      var code = document.createElement('span');
      code.className = 'bpr-order-number';
      code.textContent = result.orderNumber;
      orderRow.appendChild(label);
      orderRow.appendChild(code);

      var copyBtn = document.createElement('button');
      copyBtn.type = 'button';
      copyBtn.className = 'bpr-btn-ghost';
      copyBtn.setAttribute('data-copy', result.orderNumber);
      copyBtn.textContent = lang === 'bn' ? 'কপি' : 'Copy';
      copyBtn.addEventListener('click', function () {
        copyText(result.orderNumber);
        copyBtn.classList.add('is-copied');
        window.setTimeout(function () { copyBtn.classList.remove('is-copied'); }, 1500);
      });

      orderRow.appendChild(copyBtn);
      box.appendChild(orderRow);
    }

    form.appendChild(box);
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (cfg.preview) {
      showFormError(strings.previewOnly || (lang === 'bn' ? 'প্রিভিউ মোডে অর্ডার সম্ভব নয়।' : 'Orders are disabled in preview.'));
      return;
    }
    if (!clientValidate()) {
      return;
    }
    syncOtpHidden();
    startCheckout();

    var button = form.querySelector('[type="submit"]');
    var labelHtml = button ? button.innerHTML : '';
    if (button) {
      button.disabled = true;
      button.classList.add('bpr-is-loading');
      if (strings.placing) {
        button.setAttribute('data-label', button.textContent || '');
        button.textContent = strings.placing;
      }
    }

    var data = new window.FormData(form);
    if (qty) {
      data.set('qty', qty.value);
    }
    var purchaseEventId = eventId();
    // Meta's script sets its _fbp and _fbc cookies after this page's script has started, so read them again now.
    attribution = readAttribution();
    var picked = cfg.multi ? pickedLines() : [];
    var pieces = cfg.multi ? pickPieces(picked) : Number(data.get('qty') || 1);

    post('checkout', {
      nonce: cfg.nonce,
      page_id: cfg.pageId,
      session_id: session,
      event_id: purchaseEventId,
      attribution: attribution,
      variant: cfg.variant || '',
      bumps: chosenBumps(),
      variation_id: variationSelect ? Number(variationSelect.value) || 0 : 0,
      // The code that was checked and is shown in the totals, not whatever is in the box now.
      coupon: couponApplied,
      custom: collectCustom(),
      expected_price: Number(cfg.price) || 0,
      expected_shipping: currentShipping(),
      items: cfg.multi ? orderItems() : [],
      expected_items_total: cfg.multi ? pickTotal(picked) : 0,
      shipping_zone: data.get('shipping_zone') || '',
      advance_method: data.get('advance_method') || '',
      advance_trx: advanceTrx ? advanceTrx.value.trim() : '',
      expected_advance: currentAdvance,
      expected_prepaid: currentPrepaid,
      expected_tier_discount: Math.min(tierDiscount(pieces), cfg.multi ? pickTotal(picked) : (Number(cfg.price) || 0) * pieces),
      expected_bumps_total: bumpPrice(),
      otp_code: data.get('otp_code') || '',
      name: data.get('name') || '',
      phone: data.get('phone') || '',
      email: data.get('email') || '',
      division_id: data.get('division_id') || '',
      district_id: data.get('district_id') || '',
      upazila_id: data.get('upazila_id') || '',
      address: data.get('address') || '',
      note: data.get('note') || '',
      payment_method: data.get('payment_method') || '',
      trx_id: data.get('trx_id') || '',
      qty: pieces,
      company_website: data.get('company_website') || ''
    }).then(function (result) {
      if (result.redirect) {
        window.location.href = result.redirect;
        return;
      }
      // The confirmation page sends Purchase itself: leaving this page could lose the event.
      if (result.purchase && !result.thanksUrl) {
        var pKey = 'bepari_purchase_' + (result.purchase.event_id || result.eventId || result.orderNumber || '');
        try {
          if (!window.sessionStorage.getItem(pKey)) {
            window.sessionStorage.setItem(pKey, '1');
            trackPixels('Purchase', result.purchase);
          }
        } catch (err) {
          trackPixels('Purchase', result.purchase);
        }
      }
      if (result.thanksUrl) {
        window.location.href = result.thanksUrl;
        return;
      }
      renderThanks(result);
    }).catch(function (error) {
      var payload = error.payload || {};
      var code = payload.code || '';
      if (code === 'bepari_otp_required' || (payload.data && payload.data.otp_required)) {
        showOtp();
        if (!(data.get('otp_code') || '')) {
          sendOtp();
        }
      }
      if (code === 'bepari_advance_required' && payload.data) {
        // The server asks this buyer to send an advance first (or a different amount).
        forcedAdvance = Number(payload.data.advance) || 0;
        updateTotals();
      }
      if (code === 'bepari_price_changed' && payload.data) {
        // The page was out of date. Show the new total so the buyer can confirm it.
        cfg.price = Number(payload.data.price) || cfg.price;
        if (Array.isArray(payload.data.bump_prices) && Array.isArray(cfg.bumps)) {
          payload.data.bump_prices.forEach(function (price, index) {
            if (cfg.bumps[index]) {
              cfg.bumps[index].price = Number(price) || 0;
            }
          });
        }
        if (cfg.multi) {
          Object.keys(payload.data.item_prices || {}).forEach(function (id) {
            updateItem({ id: id, price: payload.data.item_prices[id] });
          });
        } else {
          landing.querySelectorAll('.bpr-price-now').forEach(function (el) {
            el.textContent = money(cfg.price);
          });
        }
        var area = form.querySelector('[name="shipping_zone"]:checked');
        if (area && payload.data.shipping != null) {
          area.setAttribute('data-price', String(payload.data.shipping));
          var charge = area.parentNode.querySelector('em');
          if (charge) {
            charge.textContent = money(Number(payload.data.shipping));
          }
        }
        if (payload.data.shipping != null && usesWcShipping()) {
          wcShip.cost = Number(payload.data.shipping);
        }
        if (Array.isArray(payload.data.tiers)) {
          cfg.tiers = payload.data.tiers;
          renderTiers();
        }
        updateTotals();
      }
      var field = errorCodeToField(code) || (payload.data && payload.data.field) || '';
      showFormError(error.message || 'Error', field);
      if (button) {
        button.disabled = false;
        button.classList.remove('bpr-is-loading');
        if (button.getAttribute('data-label')) {
          button.textContent = button.getAttribute('data-label');
        } else if (labelHtml) {
          button.innerHTML = labelHtml;
        }
      }
    });
  });
})();

/* ---- Lively motion: reveal sections as they scroll into view ---- */
(function () {
  var cfg = window.bepariFront || {};
  var landing = document.querySelector('.bpr-landing.bpr-motion-lively');
  if (!landing || cfg.preview || typeof IntersectionObserver === 'undefined') {
    return;
  }
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return;
  }
  var items = Array.prototype.filter.call(landing.children, function (el) {
    return !el.classList.contains('bpr-hero') && !el.classList.contains('bpr-sticky-cta') && !el.classList.contains('bpr-wa-float') && el.tagName !== 'SCRIPT' && el.tagName !== 'STYLE';
  });
  var io = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (entry.isIntersecting) {
        entry.target.classList.add('bpr-in');
        io.unobserve(entry.target);
      }
    });
  }, { threshold: 0.1, rootMargin: '0px 0px -6% 0px' });
  items.forEach(function (el) {
    el.classList.add('bpr-reveal');
    io.observe(el);
  });
  /* Safety net: never leave content hidden if the observer is slow. */
  window.setTimeout(function () {
    items.forEach(function (el) { el.classList.add('bpr-in'); });
  }, 6000);
})();

/* ---- The offer after the order: one tap adds it to the same order ---- */
(function () {
  var cfg = window.bepariFront || {};
  document.querySelectorAll('[data-upsell]').forEach(function (box) {
    var buttons = box.querySelectorAll('button');
    var msg = box.querySelector('[data-upsell-msg]');
    function answer(value) {
      if (cfg.preview || !window.fetch) {
        return;
      }
      buttons.forEach(function (button) { button.disabled = true; });
      window.fetch(cfg.root + 'upsell', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({
          nonce: cfg.nonce,
          number: box.getAttribute('data-order'),
          key: box.getAttribute('data-key'),
          answer: value
        })
      }).then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (data) {
          return { ok: res.ok, data: data };
        });
      }).then(function (result) {
        if (value !== 'yes' && result.ok) {
          box.hidden = true;
          return;
        }
        if (msg) {
          msg.hidden = false;
          msg.textContent = result.data.message || '';
        }
        var actions = box.querySelector('[data-upsell-actions]');
        if (actions) {
          actions.hidden = true;
        }
        if (result.ok) {
          box.classList.add('is-added');
          var total = document.querySelector('[data-thanks-total]');
          if (total && result.data.totalText) {
            total.textContent = result.data.totalText;
          }
        }
      }).catch(function () {
        buttons.forEach(function (button) { button.disabled = false; });
      });
    }
    var yes = box.querySelector('[data-upsell-yes]');
    var no = box.querySelector('[data-upsell-no]');
    if (yes) {
      yes.addEventListener('click', function () { answer('yes'); });
    }
    if (no) {
      no.addEventListener('click', function () { answer('no'); });
    }
  });
})();

/* ---- Video section: load the player only after a tap (keeps pages light) ---- */
(function () {
  var cfg = window.bepariFront || {};
  if (cfg.preview) {
    return;
  }
  document.querySelectorAll('.bpr-video-frame[data-bpr-video]').forEach(function (frame) {
    var button = frame.querySelector('.bpr-video-play');
    if (!button) {
      return;
    }
    button.addEventListener('click', function () {
      var id = frame.getAttribute('data-id') || '';
      var kind = frame.getAttribute('data-bpr-video');
      if (!/^[\w-]+$/.test(id)) {
        return;
      }
      var frameEl = document.createElement('iframe');
      var hash = frame.getAttribute('data-hash') || '';
      frameEl.src = kind === 'vimeo'
        ? 'https://player.vimeo.com/video/' + id + '?autoplay=1' + (/^[0-9a-f]+$/.test(hash) ? '&h=' + hash : '')
        : 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1&rel=0';
      frameEl.allow = 'autoplay; fullscreen; picture-in-picture';
      frameEl.allowFullscreen = true;
      frameEl.title = button.getAttribute('aria-label') || 'Video';
      frame.innerHTML = '';
      frame.appendChild(frameEl);
    });
  });
})();
/* ---- "Someone just ordered": real recent orders, first name and district only ---- */
(function () {
  var cfg = window.bepariFront || {};
  var landing = document.querySelector('.bpr-landing');
  var proof = cfg.proof;
  if (cfg.preview || !landing || !proof) {
    return;
  }
  try {
    if (window.sessionStorage.getItem('bpr_proof_off') === '1') {
      return;
    }
  } catch (e) {}
  var strings = cfg.strings || {};
  var BN = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

  function num(n) {
    var text = String(n);
    return cfg.lang === 'bn' ? text.replace(/\d/g, function (d) { return BN[Number(d)]; }) : text;
  }

  function ago(seconds) {
    if (seconds < 90) {
      return strings.proofNow || '';
    }
    if (seconds < 3600) {
      return String(strings.proofMin || '').replace('{n}', num(Math.round(seconds / 60)));
    }
    if (seconds < 86400) {
      return String(strings.proofHour || '').replace('{n}', num(Math.round(seconds / 3600)));
    }
    return String(strings.proofDay || '').replace('{n}', num(Math.round(seconds / 86400)));
  }

  window.fetch(cfg.root + 'recent?page_id=' + encodeURIComponent(cfg.pageId), { credentials: 'same-origin' })
    .then(function (res) { return res.ok ? res.json() : null; })
    .then(function (data) {
      var orders = data && Array.isArray(data.orders) ? data.orders : [];
      if (orders.length < (Number(proof.min) || 3)) {
        return;
      }
      start(orders);
    })
    .catch(function () {});

  function start(orders) {
    var box = document.createElement('div');
    box.className = 'bpr-proof';
    box.setAttribute('role', 'status');
    box.setAttribute('aria-live', 'polite');
    box.hidden = true;
    var text = document.createElement('p');
    var when = document.createElement('small');
    var close = document.createElement('button');
    close.type = 'button';
    close.setAttribute('aria-label', strings.proofClose || 'Close');
    close.textContent = '×';
    box.appendChild(text);
    box.appendChild(when);
    box.appendChild(close);
    landing.appendChild(box);

    var index = 0;
    var shown = 0;
    var timer = 0;
    var stopped = false;

    close.addEventListener('click', function () {
      stopped = true;
      window.clearTimeout(timer);
      box.classList.remove('is-in');
      window.setTimeout(function () { box.hidden = true; }, 300);
      try {
        window.sessionStorage.setItem('bpr_proof_off', '1');
      } catch (e) {}
    });

    function show() {
      if (stopped || shown >= 6) {
        return;
      }
      var order = orders[index % orders.length];
      index += 1;
      shown += 1;
      var template = order.place ? strings.proofOrdered : strings.proofOrderedNoPlace;
      text.textContent = String(template || '').replace('{name}', order.name).replace('{place}', order.place || '');
      when.textContent = ago(Number(order.ago) || 0);
      box.hidden = false;
      window.requestAnimationFrame(function () { box.classList.add('is-in'); });
      timer = window.setTimeout(function () {
        box.classList.remove('is-in');
        timer = window.setTimeout(function () {
          box.hidden = true;
          timer = window.setTimeout(show, (Number(proof.gap) || 18) * 1000);
        }, 350);
      }, 6000);
    }

    timer = window.setTimeout(show, (Number(proof.delay) || 6) * 1000);
  }
})();

// Before / after photos: the range input moves the divider.
(function () {
  document.querySelectorAll('[data-bpr-ba]').forEach(function (frame) {
    var input = frame.querySelector('input[type="range"]');
    if (!input) {
      return;
    }
    function move() {
      frame.style.setProperty('--bpr-ba', input.value + '%');
    }
    input.addEventListener('input', move);
    move();
  });
})();
