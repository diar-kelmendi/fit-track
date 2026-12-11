// ═══════════════════════════════════════════════════════
// FitTrack — Cookie & storage choices
//
// What FitTrack really stores (see pages/cookies.html):
//   NECESSARY (always on — the site cannot work without them, or you asked for them)
//     PHPSESSID (cookie)       login session, deleted when the browser closes
//     ft_user, ft_admin        copy of your account data while you are logged in
//     ft_remember_me, ft_session_active, ft_login_notice
//     ft_saved_cards           only if you tick "Save card": brand, last 4 digits, expiry
//     ft_cookie_consent        this choice
//   PREFERENCES (optional)
//     ft_theme                 dark / light mode
//     ft_nudge_metrics_dismissed   you closed the "add your body metrics" hint
//
// "Necessary only" really works: preference keys are removed from localStorage
// and only kept for the current tab (sessionStorage), so nothing optional stays
// on the device. There is no analytics, advertising or tracking of any kind.
// ═══════════════════════════════════════════════════════

(function () {
  'use strict';

  var STORAGE_KEY = 'ft_cookie_consent';
  var VERSION = 2; // bump when the categories change → the visitor is asked again
  var PREFERENCE_KEYS = ['ft_theme', 'ft_nudge_metrics_dismissed'];

  var isPagesDir = window.location.pathname.indexOf('/pages/') !== -1;
  var policyHref = isPagesDir ? 'cookies.html' : 'pages/cookies.html';
  var lastOpener = null;

  function reducedMotion() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  function injectStyles() {
    if (document.getElementById('ft-cookie-consent-style')) return;
    var style = document.createElement('style');
    style.id = 'ft-cookie-consent-style';
    style.textContent = [
      '#ftCookieCard { position: fixed; bottom: 24px; left: 24px; z-index: 999999; box-sizing: border-box;',
      '  width: calc(100% - 48px); max-width: 460px; max-height: calc(100vh - 48px); overflow-y: auto;',
      '  background: #0d2020; color: #e9ebe6; border: 1px solid rgba(188,255,0,0.45); border-radius: 12px;',
      '  box-shadow: 0 24px 60px rgba(0,0,0,0.85); padding: 1.4rem;',
      '  font-family: "DM Sans", -apple-system, "Segoe UI", Roboto, sans-serif; font-size: 14px; line-height: 1.55;',
      '  opacity: 0; transform: translateY(16px); transition: opacity .3s ease, transform .3s ease; }',
      '#ftCookieCard.ft-cookie-visible { opacity: 1; transform: none; }',
      '#ftCookieCard h2 { font-family: "Bebas Neue", sans-serif; font-size: 1.45rem; letter-spacing: .05em; margin: 0 0 .5rem; color: #e9ebe6; }',
      '#ftCookieCard p { margin: 0 0 1rem; color: #c9ccc2; font-size: .86rem; }',
      '#ftCookieCard a { color: #bcff00; text-decoration: underline; text-underline-offset: 3px; }',
      '.ft-cc-btns { display: grid; grid-template-columns: 1fr 1fr; gap: .6rem; }',
      '.ft-cc-btn { display: block; width: 100%; box-sizing: border-box; padding: .65rem .8rem; border-radius: 4px; cursor: pointer;',
      '  font: 700 .8rem "DM Sans", sans-serif; letter-spacing: .04em; text-transform: uppercase; text-align: center;',
      '  background: transparent; color: #e9ebe6; border: 2px solid #bcff00; }',
      '.ft-cc-btn:hover { background: rgba(188,255,0,0.12); }',
      '.ft-cc-btn-wide { grid-column: 1 / -1; }',
      '.ft-cc-link { background: none; border: 0; padding: .3rem 0; margin-top: .7rem; cursor: pointer;',
      '  color: #e9ebe6; font: 600 .8rem "DM Sans", sans-serif; text-decoration: underline; text-underline-offset: 3px; }',
      '.ft-cc-drawer { margin-top: .9rem; padding-top: .9rem; border-top: 1px solid rgba(150,153,140,0.35); }',
      '.ft-cc-drawer[hidden] { display: none; }',
      '.ft-cc-item { display: flex; gap: .75rem; align-items: flex-start; padding: .55rem 0; }',
      '.ft-cc-item input { width: 20px; height: 20px; margin-top: .15rem; flex-shrink: 0; accent-color: #bcff00; cursor: pointer; }',
      '.ft-cc-item input:disabled { cursor: not-allowed; }',
      '.ft-cc-item label { cursor: pointer; }',
      '.ft-cc-item-title { display: block; font-weight: 700; color: #e9ebe6; font-size: .86rem; }',
      '.ft-cc-item-desc { display: block; color: #c9ccc2; font-size: .78rem; line-height: 1.45; }',
      '#ftCookieCard :focus-visible { outline: 3px solid #bcff00 !important; outline-offset: 2px !important; }',
      /* Light theme */
      '[data-theme="light"] #ftCookieCard { background: #ffffff; color: #030712; border-color: #0057d9; box-shadow: 0 24px 60px rgba(0,0,0,0.2); }',
      '[data-theme="light"] #ftCookieCard h2, [data-theme="light"] .ft-cc-item-title { color: #030712; }',
      '[data-theme="light"] #ftCookieCard p, [data-theme="light"] .ft-cc-item-desc { color: #374151; }',
      '[data-theme="light"] #ftCookieCard a { color: #0057d9; }',
      '[data-theme="light"] .ft-cc-btn { color: #030712; border-color: #0057d9; }',
      '[data-theme="light"] .ft-cc-btn:hover { background: rgba(0,87,217,0.08); }',
      '[data-theme="light"] .ft-cc-link { color: #030712; }',
      '[data-theme="light"] .ft-cc-item input { accent-color: #0057d9; }',
      '[data-theme="light"] #ftCookieCard :focus-visible { outline-color: #0052cc !important; }',
      '@media (max-width: 600px) { #ftCookieCard { left: 12px; bottom: 12px; width: calc(100% - 24px); padding: 1.1rem; } }',
      '@media (prefers-reduced-motion: reduce) { #ftCookieCard { transition: none; transform: none; } }'
    ].join('\n');
    document.head.appendChild(style);
  }

  function getConsent() {
    try {
      var c = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');
      return (c && c.version === VERSION) ? c : null;
    } catch (e) { return null; }
  }

  // Move preference keys to where the choice says they may live
  function applyChoice(allowPreferences) {
    PREFERENCE_KEYS.forEach(function (k) {
      try {
        if (allowPreferences) {
          var v = sessionStorage.getItem(k);
          if (v !== null && localStorage.getItem(k) === null) localStorage.setItem(k, v);
        } else {
          var lv = localStorage.getItem(k);
          if (lv !== null) sessionStorage.setItem(k, lv); // keep it for this tab only
          localStorage.removeItem(k);
        }
      } catch (e) {}
    });
  }

  function saveConsent(allowPreferences) {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify({
        version: VERSION, necessary: true, preferences: !!allowPreferences, timestamp: new Date().toISOString()
      }));
    } catch (e) {}
    applyChoice(!!allowPreferences);
    if (window.announce) window.announce(allowPreferences ? 'Choice saved: necessary storage and preferences.' : 'Choice saved: necessary storage only.');
  }

  function buildCard(showDrawer) {
    var saved = getConsent();
    var card = document.createElement('section');
    card.id = 'ftCookieCard';
    card.setAttribute('role', 'region');
    card.setAttribute('aria-labelledby', 'ftCcTitle');
    card.innerHTML = [
      '<h2 id="ftCcTitle">Cookies &amp; storage</h2>',
      '<p>FitTrack uses one cookie to keep you logged in and stores a few things in your browser that the site needs. ',
      'Remembering your <strong>theme</strong> (dark/light) is optional. There is no analytics, advertising or tracking. ',
      '<a href="' + policyHref + '">Read the cookie notice</a>.</p>',
      '<div class="ft-cc-btns">',
      '  <button type="button" class="ft-cc-btn" id="ftCcNecessary">Necessary only</button>',
      '  <button type="button" class="ft-cc-btn" id="ftCcAccept">Allow preferences</button>',
      '</div>',
      '<button type="button" class="ft-cc-link" id="ftCcToggle" aria-expanded="false" aria-controls="ftCcDrawer">Choose in detail</button>',
      '<div class="ft-cc-drawer" id="ftCcDrawer" hidden>',
      '  <div class="ft-cc-item">',
      '    <input type="checkbox" id="ftPrefNecessary" checked disabled aria-describedby="ftPrefNecessaryDesc">',
      '    <label for="ftPrefNecessary"><span class="ft-cc-item-title">Necessary (always on)</span>',
      '      <span class="ft-cc-item-desc" id="ftPrefNecessaryDesc">Login session cookie, your account copy while logged in, “Remember me”, cards you chose to save (brand, last 4 digits, expiry only) and this choice.</span></label>',
      '  </div>',
      '  <div class="ft-cc-item">',
      '    <input type="checkbox" id="ftPrefPreferences" aria-describedby="ftPrefPreferencesDesc">',
      '    <label for="ftPrefPreferences"><span class="ft-cc-item-title">Preferences</span>',
      '      <span class="ft-cc-item-desc" id="ftPrefPreferencesDesc">Remember dark/light mode and hints you closed. If off, they are forgotten when you close the tab.</span></label>',
      '  </div>',
      '  <div class="ft-cc-btns" style="margin-top:.6rem;">',
      '    <button type="button" class="ft-cc-btn ft-cc-btn-wide" id="ftCcSave">Save my choice</button>',
      '  </div>',
      '</div>'
    ].join('');

    var pref = card.querySelector('#ftPrefPreferences');
    if (saved) pref.checked = !!saved.preferences;

    var drawer = card.querySelector('#ftCcDrawer');
    var toggle = card.querySelector('#ftCcToggle');
    function setDrawer(open) {
      drawer.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      toggle.textContent = open ? 'Hide details' : 'Choose in detail';
    }
    toggle.addEventListener('click', function () { setDrawer(drawer.hidden); });
    card.querySelector('#ftCcNecessary').addEventListener('click', function () { saveConsent(false); dismiss(card); });
    card.querySelector('#ftCcAccept').addEventListener('click', function () { saveConsent(true); dismiss(card); });
    card.querySelector('#ftCcSave').addEventListener('click', function () { saveConsent(pref.checked); dismiss(card); });
    // Esc closes the card only when it was opened from "Cookie settings" (a choice already exists)
    card.addEventListener('keydown', function (e) { if (e.key === 'Escape' && getConsent()) dismiss(card); });
    if (showDrawer) setDrawer(true);
    return card;
  }

  // Keep focused elements from being hidden behind the card (WCAG 2.4.11)
  function reserveSpace(card) {
    document.documentElement.style.scrollPaddingBottom = card ? (card.offsetHeight + 40) + 'px' : '';
  }

  function show(openDrawer, moveFocus) {
    injectStyles();
    var old = document.getElementById('ftCookieCard');
    if (old) old.remove();
    var card = buildCard(openDrawer);
    // First in the page (after the skip link) so keyboard users reach it first
    var skip = document.querySelector('.skip-link');
    if (skip && skip.parentNode === document.body) skip.insertAdjacentElement('afterend', card);
    else document.body.insertBefore(card, document.body.firstChild);
    reserveSpace(card);
    var reveal = function () { card.classList.add('ft-cookie-visible'); };
    if (reducedMotion()) reveal(); else setTimeout(reveal, 30);
    if (moveFocus) setTimeout(function () { (card.querySelector('#ftPrefPreferences') || card.querySelector('button')).focus(); }, 60);
  }

  function dismiss(card) {
    if (!card) return;
    var hadFocus = card.contains(document.activeElement);
    reserveSpace(null);
    var remove = function () { if (card.parentNode) card.parentNode.removeChild(card); };
    if (reducedMotion()) remove();
    else { card.classList.remove('ft-cookie-visible'); setTimeout(remove, 320); }
    if (hadFocus) {
      var target = (lastOpener && document.contains(lastOpener)) ? lastOpener : document.querySelector('.skip-link + *, main, [role="main"]');
      if (target && target.focus) target.focus();
    }
    lastOpener = null;
  }

  // "Cookie settings" buttons (footer, cookie notice page)
  window.openCookieSettings = function () {
    lastOpener = document.activeElement;
    show(true, true);
  };

  // ?cookies=1 or ?reset_cookies=1 → ask again (testing)
  if (/[?&](reset_)?cookies=1/.test(window.location.search)) {
    try { localStorage.removeItem(STORAGE_KEY); } catch (e) {}
  }

  function autoInit() {
    var consent = getConsent();
    if (consent) { applyChoice(!!consent.preferences); return; }
    // No (current) choice yet: nothing optional is kept until the visitor decides
    applyChoice(false);
    setTimeout(function () { show(false, false); }, reducedMotion() ? 0 : 500);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', autoInit);
  else autoInit();
})();
