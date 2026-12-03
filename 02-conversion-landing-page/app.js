/* Andes Studio landing page — estimator, validation, webhook lead capture.
 * Vanilla JS, no dependencies. Pure logic is exported for testing in Node. */
(function (root) {
  'use strict';

  var CONFIG = {
    // Set the endpoint via <meta name="lead-webhook-url" content="https://..."> or here.
    webhookUrl: '',
    timeoutMs: 8000
  };

  var BASE_PRICES = { landing: 900, website: 2400, store: 4800, automation: 1800 };
  var PRICE_PER_PAGE = { landing: 150, website: 220, store: 120, automation: 90 };
  var ADDON_PRICES = { seo: 450, integrations: 700, copy: 500 };
  var BASE_WEEKS = { landing: 1, website: 3, store: 5, automation: 2 };
  var CONVERSION_RATE = 0.015; // illustrative 1.5% visitor -> customer

  var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

  /* ---------- Pure logic ---------- */
  function estimateProject(input) {
    var type = BASE_PRICES[input.type] ? input.type : 'landing';
    var pages = Math.max(1, Math.min(30, parseInt(input.pages, 10) || 1));
    var addons = input.addons || [];
    var price = BASE_PRICES[type] + PRICE_PER_PAGE[type] * (pages - 1);
    addons.forEach(function (a) { if (ADDON_PRICES[a]) { price += ADDON_PRICES[a]; } });
    var rush = addons.indexOf('rush') !== -1;
    if (rush) { price *= 1.2; }
    price = Math.round(price / 50) * 50;

    var weeks = BASE_WEEKS[type] + Math.floor(pages / 8) + (addons.indexOf('integrations') !== -1 ? 1 : 0);
    if (rush) { weeks = Math.max(1, Math.ceil(weeks * 0.7)); }

    var visitors = Math.max(0, Number(input.visitors) || 0);
    var value = Math.max(0, Number(input.value) || 0);
    // Assume the project lifts conversions by 0.5 percentage points on top of baseline.
    var extraCustomers = visitors * 0.005;
    var monthlyGain = extraCustomers * value;
    var paybackMonths = monthlyGain > 0 ? Math.ceil((price / monthlyGain) * 10) / 10 : null;

    return { price: price, weeks: weeks, monthlyGain: Math.round(monthlyGain), paybackMonths: paybackMonths };
  }

  function validateLead(data) {
    var errors = {};
    var name = (data.name || '').trim();
    var email = (data.email || '').trim();
    var phone = (data.phone || '').trim();
    var message = (data.message || '').trim();
    if (name.length < 2) { errors.name = 'Please enter your full name.'; }
    if (!email) { errors.email = 'Please enter your email address.'; }
    else if (!EMAIL_RE.test(email)) { errors.email = 'Please enter a valid email address.'; }
    if (phone && !/^\+?[0-9 ()\-.]{7,20}$/.test(phone)) { errors.phone = 'Use digits, spaces, + or dashes (7–20 characters).'; }
    if (message.length < 10) { errors.message = 'Please share at least 10 characters about your project.'; }
    if (!data.consent) { errors.consent = 'Please confirm that we may contact you.'; }
    return errors;
  }

  function buildPayload(data, extra) {
    extra = extra || {};
    return {
      name: data.name.trim(),
      email: data.email.trim().toLowerCase(),
      phone: (data.phone || '').trim(),
      company: (data.company || '').trim(),
      budget: data.budget || '',
      timeline: data.timeline || '',
      message: data.message.trim(),
      estimate: extra.estimate || null,
      page_url: extra.pageUrl || '',
      submitted_at: new Date().toISOString()
    };
  }

  function submitLead(payload, config, fetchImpl) {
    var url = (config && config.webhookUrl) || '';
    if (!url) {
      return Promise.resolve({ ok: true, demo: true });
    }
    var doFetch = fetchImpl || root.fetch;
    var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var timer = controller ? setTimeout(function () { controller.abort(); }, config.timeoutMs || 8000) : null;
    return doFetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: controller ? controller.signal : undefined
    }).then(function (res) {
      if (timer) { clearTimeout(timer); }
      if (!res.ok) { throw new Error('Webhook responded with status ' + res.status); }
      return { ok: true, demo: false };
    }, function (err) {
      if (timer) { clearTimeout(timer); }
      throw err;
    });
  }

  function formatUSD(n) {
    return '$' + Math.round(n).toLocaleString('en-US');
  }

  var api = {
    estimateProject: estimateProject,
    validateLead: validateLead,
    buildPayload: buildPayload,
    submitLead: submitLead,
    CONFIG: CONFIG
  };
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (typeof document === 'undefined') { return; }

  /* ---------- DOM wiring ---------- */
  var $ = function (id) { return document.getElementById(id); };
  var lastEstimate = null;

  function initConfig() {
    var meta = document.querySelector('meta[name="lead-webhook-url"]');
    if (meta && meta.content.trim()) { CONFIG.webhookUrl = meta.content.trim(); }
  }

  function initEstimator() {
    var form = $('estimator-form');
    if (!form) { return; }
    function render() {
      var addons = Array.prototype.map.call(form.querySelectorAll('input[name="addons"]:checked'), function (el) { return el.value; });
      lastEstimate = estimateProject({
        type: form.elements['type'].value, pages: form.elements['pages'].value, addons: addons,
        visitors: form.elements['visitors'].value, value: form.elements['value'].value
      });
      $('est-pages-out').textContent = form.elements['pages'].value;
      $('estimate-price').textContent = formatUSD(lastEstimate.price);
      $('estimate-timeline').textContent = 'Estimated delivery: ' + lastEstimate.weeks + (lastEstimate.weeks === 1 ? ' week' : ' weeks');
      $('estimate-roi').textContent = lastEstimate.paybackMonths
        ? 'Potential extra revenue: ' + formatUSD(lastEstimate.monthlyGain) + '/month — payback in about ' + lastEstimate.paybackMonths + ' months.'
        : 'Add visitors and customer value to see a payback estimate.';
    }
    form.addEventListener('input', render);
    form.addEventListener('change', render);
    form.addEventListener('submit', function (e) { e.preventDefault(); });
    render();
  }

  function initAccordion() {
    var triggers = document.querySelectorAll('.accordion-trigger');
    Array.prototype.forEach.call(triggers, function (btn, i) {
      btn.addEventListener('click', function () {
        var open = btn.getAttribute('aria-expanded') === 'true';
        btn.setAttribute('aria-expanded', String(!open));
        $(btn.getAttribute('aria-controls')).hidden = open;
      });
      btn.addEventListener('keydown', function (e) {
        var next = null;
        if (e.key === 'ArrowDown') { next = triggers[(i + 1) % triggers.length]; }
        else if (e.key === 'ArrowUp') { next = triggers[(i - 1 + triggers.length) % triggers.length]; }
        else if (e.key === 'Home') { next = triggers[0]; }
        else if (e.key === 'End') { next = triggers[triggers.length - 1]; }
        if (next) { e.preventDefault(); next.focus(); }
      });
    });
  }

  function initLeadForm() {
    var form = $('lead-form');
    if (!form) { return; }
    var status = $('form-status');
    var fields = ['name', 'email', 'phone', 'message', 'consent'];

    function showErrors(errors) {
      fields.forEach(function (f) {
        var input = $('lead-' + f);
        var out = $('lead-' + f + '-error');
        if (out) { out.textContent = errors[f] || ''; }
        if (input) {
          if (errors[f]) { input.setAttribute('aria-invalid', 'true'); } else { input.removeAttribute('aria-invalid'); }
        }
      });
    }
    function read() {
      return {
        name: form.elements['name'].value, email: form.elements['email'].value, phone: form.elements['phone'].value,
        company: form.elements['company'].value, budget: form.elements['budget'].value, timeline: form.elements['timeline'].value,
        message: form.elements['message'].value, consent: form.elements['consent'].checked
      };
    }

    fields.forEach(function (f) {
      var input = $('lead-' + f);
      if (!input) { return; }
      input.addEventListener('blur', function () {
        var errors = {};
        fields.forEach(function (k) {
          var out = $('lead-' + k + '-error');
          if (out && out.textContent) { errors[k] = out.textContent; }
        });
        var fresh = validateLead(read())[f];
        if (fresh) { errors[f] = fresh; } else { delete errors[f]; }
        showErrors(errors);
      });
    });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      status.className = 'form-status';
      status.textContent = '';
      if (form.elements['website'].value) { return; } // honeypot: silently drop bot submissions

      var data = read();
      var errors = validateLead(data);
      showErrors(errors);
      var firstInvalid = fields.filter(function (f) { return errors[f]; })[0];
      if (firstInvalid) { $('lead-' + firstInvalid).focus(); status.textContent = 'Please fix the highlighted fields.'; status.classList.add('fail'); return; }

      var btn = $('lead-submit');
      btn.disabled = true;
      status.textContent = 'Sending…';
      var payload = buildPayload(data, { estimate: lastEstimate, pageUrl: root.location.href });

      submitLead(payload, CONFIG).then(function (result) {
        status.classList.add('success');
        status.textContent = result.demo
          ? 'Demo mode: thanks! No endpoint is configured, so nothing was sent. Payload logged to the console.'
          : 'Thank you! We received your request and will reply within one business day.';
        if (result.demo && root.console) { root.console.info('[Andes Studio demo] lead payload:', payload); }
        form.reset();
      }).catch(function () {
        status.classList.add('fail');
        status.textContent = 'Sorry, something went wrong. Please try again or email hello@andes-studio.example.';
      }).then(function () { btn.disabled = false; });
    });
  }

  function init() {
    initConfig();
    var y = $('year'); if (y) { y.textContent = new Date().getFullYear(); }
    initEstimator();
    initAccordion();
    initLeadForm();
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})(typeof window !== 'undefined' ? window : globalThis);
