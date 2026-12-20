// ── Session Lifecycle (Remember Me check) ───────────────
(function checkSessionPersistence() {
  const isRemembered = localStorage.getItem('ft_remember_me') === 'true';
  const isSessionActive = sessionStorage.getItem('ft_session_active') === 'true';

  // If user did NOT choose Remember Me, and the browser session was terminated:
  if (!isRemembered && !isSessionActive && localStorage.getItem('ft_user')) {
    localStorage.removeItem('ft_user');
    localStorage.removeItem('ft_admin');
  }
})();

// ═══════════════════════════════════════════════════════
// Privacy & accessibility helpers (shared by every page)
// ═══════════════════════════════════════════════════════

// ── Old browser data that must not stay around ────────
// ft_users was an old local copy of accounts (the old "forgot password" page even
// wrote plain-text passwords into it). Accounts now live only on the server.
['ft_users', 'ft_custom_exercises', 'ft_ai_key'].forEach(k => localStorage.removeItem(k));

// ── Preference storage, following the cookie choice ───
// "Preferences" (theme, dismissed hints) are kept in localStorage only when the
// visitor allowed them in the cookie banner. Otherwise they last only for this
// browser tab (sessionStorage) and nothing stays on the device afterwards.
const FT_PREFERENCE_KEYS = ['ft_theme', 'ft_nudge_metrics_dismissed'];
function canStorePreferences() {
  try {
    const c = JSON.parse(localStorage.getItem('ft_cookie_consent') || 'null');
    return !!(c && c.version === 2 && c.preferences === true);
  } catch (e) { return false; }
}
function prefGet(key) {
  return canStorePreferences() ? localStorage.getItem(key) : sessionStorage.getItem(key);
}
function prefSet(key, value) {
  if (canStorePreferences()) {
    localStorage.setItem(key, value);
  } else {
    localStorage.removeItem(key);
    sessionStorage.setItem(key, value);
  }
}
window.FTPrefs = { get: prefGet, set: prefSet, allowed: canStorePreferences, keys: FT_PREFERENCE_KEYS };
if (!canStorePreferences()) FT_PREFERENCE_KEYS.forEach(k => localStorage.removeItem(k));

// ── Reduced motion ────────────────────────────────────
function prefersReducedMotion() {
  return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
}
window.prefersReducedMotion = prefersReducedMotion;

// ── Saved cards (browser only) ────────────────────────
// Only the brand, last 4 digits and expiry are ever stored — never the full
// number, the CVV or the name. Stored per user: { "<userId>": [card, ...] }.
const FTCards = (function () {
  const KEY = 'ft_saved_cards';
  function readAll() {
    try {
      const v = JSON.parse(localStorage.getItem(KEY) || '{}');
      // Old format was an array (with the cardholder name) for nobody in particular: drop it
      return (v && !Array.isArray(v) && typeof v === 'object') ? v : {};
    } catch (e) { return {}; }
  }
  function writeAll(all) {
    const clean = {};
    Object.keys(all).forEach(uid => { if (all[uid] && all[uid].length) clean[uid] = all[uid]; });
    if (Object.keys(clean).length) localStorage.setItem(KEY, JSON.stringify(clean));
    else localStorage.removeItem(KEY);
  }
  function sanitize(c) {
    return {
      brand: String(c.brand || 'Card').slice(0, 20),
      last4: String(c.last4 || '').replace(/\D/g, '').slice(-4),
      expiry: String(c.expiry || '').replace(/[^\d/]/g, '').slice(0, 5)
    };
  }
  function brandOf(number) {
    const n = String(number || '').replace(/\D/g, '');
    if (/^4/.test(n)) return 'Visa';
    if (/^(5[1-5]|2[2-7])/.test(n)) return 'Mastercard';
    if (/^3[47]/.test(n)) return 'American Express';
    if (/^6(011|5)/.test(n)) return 'Discover';
    return 'Card';
  }
  const api = {
    brandOf,
    list(userId) { return (readAll()[String(userId)] || []).map(sanitize); },
    add(userId, card) {
      const all = readAll(); const uid = String(userId);
      const c = sanitize(card);
      const list = (all[uid] || []).map(sanitize).filter(x => !(x.last4 === c.last4 && x.brand === c.brand));
      list.push(c); all[uid] = list; writeAll(all); return c;
    },
    remove(userId, index) {
      const all = readAll(); const uid = String(userId);
      all[uid] = (all[uid] || []).filter((_, i) => i !== index); writeAll(all);
    },
    clear(userId) { const all = readAll(); delete all[String(userId)]; writeAll(all); }
  };
  // Clean up the old format right away (it held cardholder names)
  try { if (Array.isArray(JSON.parse(localStorage.getItem(KEY) || 'null'))) localStorage.removeItem(KEY); } catch (e) { localStorage.removeItem(KEY); }
  return api;
})();
window.FTCards = FTCards;

// ── Screen-reader announcements ───────────────────────
function getLiveRegion(assertive) {
  const id = assertive ? 'ftLiveAlert' : 'ftLiveStatus';
  let el = document.getElementById(id);
  if (!el && document.body) {
    el = document.createElement('div');
    el.id = id;
    el.className = 'visually-hidden';
    el.setAttribute('role', assertive ? 'alert' : 'status');
    el.setAttribute('aria-live', assertive ? 'assertive' : 'polite');
    el.setAttribute('aria-atomic', 'true');
    document.body.appendChild(el);
  }
  return el;
}
function announce(message, assertive = false) {
  const el = getLiveRegion(assertive);
  if (!el) return;
  el.textContent = '';
  setTimeout(() => { el.textContent = message; }, 50); // re-announce the same text too
}
window.announce = announce;

// ── Form field errors (visible text + announced) ──────
function setFieldError(input, message) {
  if (!input) return;
  if (!input.id) input.id = 'fld' + Math.random().toString(36).slice(2, 8);
  const errId = input.id + '-error';
  let el = document.getElementById(errId);
  if (!el) {
    if (!message) return;
    el = document.createElement('div');
    el.id = errId;
    el.className = 'field-error';
    const anchor = input.closest('.password-wrap, .card-number-wrap, .input-wrap') || input;
    anchor.insertAdjacentElement('afterend', el);
  }
  if (message) {
    el.textContent = 'Error: ' + message;
    el.hidden = false;
    input.setAttribute('aria-invalid', 'true');
    const ids = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    if (!ids.includes(errId)) input.setAttribute('aria-describedby', ids.concat(errId).join(' '));
  } else {
    el.textContent = '';
    el.hidden = true;
    input.removeAttribute('aria-invalid');
  }
}
function clearFieldErrors(root) {
  (root || document).querySelectorAll('[aria-invalid="true"]').forEach(i => setFieldError(i, ''));
}
window.setFieldError = setFieldError;
window.clearFieldErrors = clearFieldErrors;

// ── Dialogs: focus trap, Esc to close, focus goes back to the opener ──
// Every modal on the site is an overlay that gets the class "open". This watches
// those overlays, so each page keeps its own open/close code.
const FTDialog = (function () {
  const SEL = '.admin-overlay, .ex-modal-overlay, .payment-overlay, .success-overlay, .ft-dialog-overlay';
  const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
  const openers = new WeakMap();
  const isVisible = el => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length) && getComputedStyle(el).visibility !== 'hidden';
  const box = ov => ov.querySelector('[role="dialog"], [role="alertdialog"]') || ov.firstElementChild || ov;
  const focusables = ov => [...ov.querySelectorAll(FOCUSABLE)].filter(el => isVisible(el) && !el.closest('[hidden]'));

  function prepare(ov) {
    const b = box(ov);
    if (!b.hasAttribute('role')) b.setAttribute('role', 'dialog');
    b.setAttribute('aria-modal', 'true');
    if (!b.hasAttribute('tabindex')) b.setAttribute('tabindex', '-1');
    if (!b.hasAttribute('aria-labelledby') && !b.hasAttribute('aria-label')) {
      const t = b.querySelector('h1, h2, h3, [class*="title"]');
      if (t) {
        if (!t.id) t.id = 'dlgTitle' + Math.random().toString(36).slice(2, 8);
        b.setAttribute('aria-labelledby', t.id);
      }
    }
    // Icon-only close buttons (✕) need a name
    ov.querySelectorAll('button').forEach(btn => {
      if (!btn.getAttribute('aria-label') && /^[✕×✖x]$/i.test(btn.textContent.trim())) btn.setAttribute('aria-label', 'Close');
    });
  }
  function onOpen(ov) {
    prepare(ov);
    const active = document.activeElement;
    if (active && active !== document.body && !ov.contains(active)) openers.set(ov, active);
    setTimeout(() => {
      if (!ov.classList.contains('open') || ov.contains(document.activeElement)) return;
      const auto = ov.querySelector('[data-autofocus]');
      const target = (auto && isVisible(auto)) ? auto
        : (focusables(ov).find(el => !/close/i.test(el.className) && el.tagName !== 'A') || box(ov));
      target.focus();
    }, 60);
  }
  function onClose(ov) {
    const opener = openers.get(ov);
    openers.delete(ov);
    if (opener && document.contains(opener) && isVisible(opener)) opener.focus();
  }
  function close(ov) {
    const btn = [...ov.querySelectorAll('[data-dialog-close], .admin-modal-close, .payment-close, .ex-modal-close, .admin-modal-cancel')].find(isVisible);
    if (btn) btn.click(); else ov.classList.remove('open');
  }
  function topOpen() {
    const open = [...document.querySelectorAll(SEL)].filter(o => o.classList.contains('open'));
    return open[open.length - 1] || null;
  }
  document.addEventListener('keydown', e => {
    const ov = topOpen();
    if (!ov) return;
    if (e.key === 'Escape') { e.preventDefault(); close(ov); return; }
    if (e.key !== 'Tab') return;
    const f = focusables(ov);
    if (!f.length) { e.preventDefault(); box(ov).focus(); return; }
    const first = f[0], last = f[f.length - 1];
    if (e.shiftKey && (document.activeElement === first || !ov.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && (document.activeElement === last || !ov.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
  });
  const observer = new MutationObserver(muts => muts.forEach(m => {
    const ov = m.target;
    const was = (m.oldValue || '').split(/\s+/).includes('open');
    const is = ov.classList.contains('open');
    if (is && !was) onOpen(ov); else if (!is && was) onClose(ov);
  }));
  function watch() {
    document.querySelectorAll(SEL).forEach(ov => {
      if (ov.dataset.ftDialog) return;
      ov.dataset.ftDialog = '1';
      prepare(ov);
      observer.observe(ov, { attributes: true, attributeFilter: ['class'], attributeOldValue: true });
      if (ov.classList.contains('open')) onOpen(ov);
    });
  }
  return { watch, close };
})();
window.FTDialog = FTDialog;

// ── Skip link + main landmark ─────────────────────────
function addSkipLink() {
  if (document.querySelector('.skip-link')) return;
  let main = document.querySelector('main, [role="main"]');
  if (!main) {
    const nav = document.querySelector('nav.ft-navbar, nav');
    main = nav ? nav.nextElementSibling : null;
    while (main && /^(SCRIPT|STYLE)$/.test(main.tagName)) main = main.nextElementSibling;
    if (!main) return;
    main.setAttribute('role', 'main');
  }
  if (!main.id) main.id = 'main-content';
  if (!main.hasAttribute('tabindex')) main.setAttribute('tabindex', '-1');
  const a = document.createElement('a');
  a.className = 'skip-link';
  a.href = '#' + main.id;
  a.textContent = 'Skip to main content';
  document.body.insertBefore(a, document.body.firstChild);
}

// ── Plan badge colours (theme-aware, see --plan-* in style.css) ──
const PLAN_COLOR_VARS = { free: 'var(--plan-free)', starter: 'var(--plan-starter)', pro: 'var(--plan-pro)', elite: 'var(--plan-elite)' };
window.PLAN_COLOR_VARS = PLAN_COLOR_VARS;

// ── Subscription helpers ──────────────────────────────
function getUserSubscription() {
  const user = getUser();
  if (!user) return null;
  const sub = user.subscription;
  if (!sub) return { plan: 'free' };
  // Check if expired
  if (sub.expiresAt && new Date(sub.expiresAt) < new Date()) return { plan: 'free' };
  return sub;
}

function getPlanLevel(plan) {
  const levels = { free: 0, starter: 1, pro: 2, elite: 3 };
  return levels[plan] || 0;
}

function hasAccess(requiredPlan) {
  if (isAdmin()) return true;
  const sub = getUserSubscription();
  return getPlanLevel(sub?.plan || 'free') >= getPlanLevel(requiredPlan);
}

function getAIMessagesRemaining() {
  if (isAdmin()) return 999999;
  const user = getUser();
  if (!user || !user.subscription) return 0;
  const sub = user.subscription;
  if (sub.expiresAt && new Date(sub.expiresAt) < new Date()) return 0;
  const limit = sub.aiMessagesLimit || 0;
  const used = sub.aiMessagesUsed || 0;
  return Math.max(0, limit - used);
}

function incrementAIMessages() {
  if (isAdmin()) return;
  const user = getUser();
  if (!user || !user.subscription) return;
  user.subscription.aiMessagesUsed = (user.subscription.aiMessagesUsed || 0) + 1;
  saveUser(user);
  
  // Update DB asynchronously
  fetch('../backend/api/auth.php?action=increment_ai', { method: 'POST', credentials: 'include' }).catch(() => {});
}

// ── Small helpers ──────────────────────────────────────
// Escape text before putting it into innerHTML (names, muscles... typed by people)
function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
window.escapeHtml = escapeHtml;

// ── Exercise helpers (built-in + admin-added from DB) ──
// Admin exercises are fetched from the database and shown exactly like built-in ones.
// They get id = 100000 + database id, so their ids never collide with built-in
// exercises (1..n) and never change when built-in exercises are added.
const ADMIN_EXERCISE_ID_OFFSET = 100000;
window._adminExercises = [];
window._adminExercisesLoaded = false;

function getCustomExercises() {
  return window._adminExercises || [];
}

async function fetchAdminExercises() {
  // Exercises used to be kept in localStorage; they now live in the database
  localStorage.removeItem('ft_custom_exercises');
  try {
    const res = await fetch('../backend/api/admin_exercises.php', { credentials: 'include' });
    const data = await res.json();
    if (data.exercises) {
      window._adminExercises = data.exercises.map(ex => ({
        id: ADMIN_EXERCISE_ID_OFFSET + ex.id,
        _dbId: ex.id,
        isAdminExercise: true,
        cat: ex.category,
        difficulty: ex.difficulty,
        name: ex.name,
        muscles: ex.muscles || '',
        sets: ex.sets_count,
        reps: ex.reps || '',
        rest: ex.rest || '',
        desc: ex.description || '',
        steps: Array.isArray(ex.steps) ? ex.steps : [],
        image: ex.image || null,
        muscle_image: ex.muscle_image || null,
        muscle_image_auto: !!ex.muscle_image_auto
      }));
      window._adminExercisesLoaded = true;
    }
  } catch (err) {
    console.error('Failed to fetch admin exercises:', err);
  }
}
window.fetchAdminExercises = fetchAdminExercises;

function getAllExercises() {
  const builtIn = (typeof EXERCISES_DB !== 'undefined') ? EXERCISES_DB : [];
  return [...builtIn, ...getCustomExercises()];
}

function getExerciseCount() {
  return getAllExercises().length;
}

// ── UI helpers ────────────────────────────────────────
function applyLockedBlur(containerSelector, title, desc, btnText, btnHref) {
  const container = document.querySelector(containerSelector);
  if (!container) return;
  
  const pos = window.getComputedStyle(container).position;
  if (pos === 'static') {
    container.style.position = 'relative';
  }
  
 // Disable interactions with the blurred content — for the mouse AND the keyboard / screen readers
  container.style.pointerEvents = 'none';
  [...container.children].forEach(ch => ch.setAttribute('inert', ''));
  
  const overlay = document.createElement('div');
  overlay.className = 'goals-locked-overlay';
  overlay.style.pointerEvents = 'auto'; // Re-enable clicks for the overlay itself
  
  overlay.innerHTML = `
    <div class="goals-locked-icon" aria-hidden="true">🔒</div>
    <div class="goals-locked-title">${title}</div>
    <div class="goals-locked-desc">${desc}</div>
    <a href="${btnHref}" class="btn-pear mt-3" style="padding:0.5rem 1.5rem;font-size:0.85rem;">${btnText}</a>
  `;
  
  container.appendChild(overlay);
}

function saveUser(user) {
  if (!user) return;
  localStorage.setItem('ft_user', JSON.stringify(user));
  sessionStorage.setItem('ft_user', JSON.stringify(user));
}
window.saveUser = saveUser;

// Ask the server for the current user (this is also where renewals / expiry are
// applied, since there is no cron job). Keeps the stored copy up to date and logs
// the user out locally if the account was banned, deleted or the session ended.
async function refreshCurrentUser() {
  if (!(localStorage.getItem('ft_user') || sessionStorage.getItem('ft_user'))) return null;
  try {
    const res = await fetch('../backend/api/auth.php?action=me', { credentials: 'include' });
    const data = await res.json();
    if (data.user) {
      saveUser(data.user);
      if (data.user.is_admin) { localStorage.setItem('ft_admin', 'true'); sessionStorage.setItem('ft_admin', 'true'); }
      else { localStorage.removeItem('ft_admin'); sessionStorage.removeItem('ft_admin'); }
      return data.user;
    }
    // Banned, deleted or the server session ended: log out on this device too
    clearLocalLogin();
    if (data.banned) {
      sessionStorage.setItem('ft_login_notice', 'This account has been banned. See our Terms & Conditions.');
      window.location.href = 'login.html';
    } else {
      window.location.reload(); // show the page as a guest
    }
  } catch (e) { /* offline: keep the stored copy */ }
  return null;
}
window.refreshCurrentUser = refreshCurrentUser;

function clearLocalLogin() {
  ['ft_user', 'ft_admin', 'ft_remember_me'].forEach(k => localStorage.removeItem(k));
  ['ft_user', 'ft_admin', 'ft_session_active'].forEach(k => sessionStorage.removeItem(k));
}

function isAdmin() {
  const data = localStorage.getItem('ft_user') || sessionStorage.getItem('ft_user');
  if (data) {
    try {
      const user = JSON.parse(data);
      if (user && (user.is_admin === true || user.is_admin === 1 || user.is_admin === '1')) return true;
    } catch(e) {}
  }
  return localStorage.getItem('ft_admin') === 'true' || sessionStorage.getItem('ft_admin') === 'true';
}

window.addEventListener('scroll', () => {
  const navbar = document.querySelector('.ft-navbar');
  if (navbar) navbar.classList.toggle('scrolled', window.scrollY > 40);
});

const revealObserver = new IntersectionObserver((entries) => {
  entries.forEach(entry => {
    if (entry.isIntersecting) entry.target.classList.add('visible');
  });
}, { threshold: 0.1 });

document.querySelectorAll('.reveal').forEach(el => revealObserver.observe(el));

// ── Theme initialization ──────────────────────────────
// Saved in localStorage only if "Preferences" were allowed in the cookie banner
const savedTheme = prefGet('ft_theme') || 'dark';
document.documentElement.setAttribute('data-theme', savedTheme);

function updateThemeButton(theme) {
  const btn = document.getElementById('floatingThemeBtn');
  if (!btn) return;
  btn.innerHTML = `<span aria-hidden="true">${theme === 'light' ? '🌙' : '☀️'}</span>`;
  const label = theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode';
  btn.setAttribute('aria-label', label);
  btn.title = label;
}

function applyTheme(newTheme) {
  document.documentElement.setAttribute('data-theme', newTheme);
  prefSet('ft_theme', newTheme);
  updateThemeButton(newTheme);
  window.dispatchEvent(new CustomEvent('themeChanged', { detail: newTheme }));
}

function toggleThemeWithAnimation() {
  const newTheme = document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
  // To Light mode: go down. To Dark mode: go up.
  const direction = newTheme === 'light' ? 'down' : 'up';

  // No wipe animation when the visitor asked for reduced motion
  if (document.startViewTransition && !prefersReducedMotion()) {
    document.documentElement.classList.add(`theme-transitioning-${direction}`);
    const transition = document.startViewTransition(() => applyTheme(newTheme));
    transition.finished.catch(() => {}).finally(() => {
      document.documentElement.classList.remove(`theme-transitioning-${direction}`);
    });
    transition.ready.catch(() => {});
    transition.updateCallbackDone.catch(() => {});
  } else {
    applyTheme(newTheme);
  }
  announce(newTheme === 'light' ? 'Light mode on' : 'Dark mode on');
}

function isLoggedIn() {
  return !!localStorage.getItem('ft_user') || !!sessionStorage.getItem('ft_user') || isAdmin();
}

function getUser() {
  const data = localStorage.getItem('ft_user') || sessionStorage.getItem('ft_user');
  if (data) {
    try { return JSON.parse(data); } catch(e) {}
  }
  return null;
}

function updateNavForUser() {
  const user = getUser();
  const guestBadge = document.querySelector('.guest-badge');
  const navUsername = document.querySelector('.nav-username');
  if (user) {
    if (guestBadge) guestBadge.textContent = user.firstname;
    if (navUsername) navUsername.textContent = user.firstname;
  }
}

function checkPasswordStrength(password) {
  const checks = {
    length: password.length >= 8,
    upper: /[A-Z]/.test(password),
    lower: /[a-z]/.test(password),
    number: /[0-9]/.test(password),
    special: /[^A-Za-z0-9]/.test(password)
  };
  const score = Object.values(checks).filter(Boolean).length;
  return { score, checks };
}

function updateStrengthUI(password) {
  const bar = document.querySelector('.strength-fill');
  const label = document.querySelector('.strength-label');
  if (!bar || !label) return;

  const { score, checks } = checkPasswordStrength(password);
  const colors = ['', '#ff4444', '#ff8c00', '#bcff00', '#bcff00', '#00ff88'];
  const labels = ['', 'Weak', 'Fair', 'Good', 'Strong', 'Very Strong'];

  bar.style.width = (score / 5 * 100) + '%';
  bar.style.background = colors[score] || 'transparent';
  label.textContent = password ? labels[score] || '' : '';

  document.querySelectorAll('.check-item[data-check]').forEach(item => {
    const key = item.dataset.check;
    item.classList.toggle('valid', checks[key]);
    item.querySelector('.check-icon').textContent = checks[key] ? '✓' : '○';
  });
}

function navigateTo(url, delay = 600) {
  if (prefersReducedMotion()) { window.location.href = url; return; }
  document.body.classList.add('page-exit');
  setTimeout(() => { window.location.href = url; }, delay);
}

const signupForm = document.getElementById('signupForm');
if (signupForm) {
  signupForm.addEventListener('submit', (e) => {
    e.preventDefault();

    const firstname = document.getElementById('signup-firstname').value.trim();
    const lastname = document.getElementById('signup-lastname').value.trim();
    const dob = document.getElementById('signup-dob').value;
    const country = document.getElementById('signup-country').value;
    const email = document.getElementById('signup-email').value.trim();
    const password = document.getElementById('signup-password').value;
    const confirm = document.getElementById('signup-confirm').value;
    const terms = document.getElementById('terms-check').checked;
    const $ = id => document.getElementById(id);
    clearFieldErrors(signupForm);
    const fail = (fieldId, msg) => { setFieldError($(fieldId), msg); showToast(msg, 'error'); $(fieldId)?.focus(); };

    const required = [['signup-firstname', firstname, 'Please enter your first name.'], ['signup-lastname', lastname, 'Please enter your last name.'],
      ['signup-dob', dob, 'Please enter your date of birth.'], ['signup-country', country, 'Please choose your country.'],
      ['signup-email', email, 'Please enter your email address.'], ['signup-password', password, 'Please choose a password.']];
    const missing = required.filter(r => !r[1]);
    if (missing.length) {
      missing.forEach(r => setFieldError($(r[0]), r[2]));
      showToast('Please fill in all fields.', 'error');
      $(missing[0][0]).focus();
      return;
    }

    const birthDate = new Date(dob);
    const today = new Date();
    let age = today.getFullYear() - birthDate.getFullYear();
    const monthDiff = today.getMonth() - birthDate.getMonth();
    if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birthDate.getDate())) age--;

    // The server checks this too (minimum age 16)
    if (isNaN(age) || age < 16) { fail('signup-dob', 'You must be at least 16 years old to sign up.'); return; }
    if (checkPasswordStrength(password).score < 2) { fail('signup-password', 'Password is too weak.'); return; }
    if (password !== confirm) { fail('signup-confirm', 'Passwords do not match.'); return; }
    if (!terms) { showToast('Please read and accept the Terms & Conditions.', 'error'); document.getElementById('openTermsBtn')?.focus(); return; }

    const submitBtn = signupForm.querySelector('button[type="submit"]');
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Signing up...'; }

    fetch('../backend/api/auth.php?action=signup', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ firstname, lastname, dob, country, email, password, accepted_terms: terms })
    })
    .then(res => res.json())
    .then(data => {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Create Account'; }
      if (data.error) {
        const fieldMap = { dob: 'signup-dob' };
        if (data.field && fieldMap[data.field]) setFieldError(document.getElementById(fieldMap[data.field]), data.error);
        showToast(data.error, 'error');
      } else {
        showToast(`Account created! Please log in.`, 'success');
        setTimeout(() => navigateTo('login.html'), 1500);
      }
    })
    .catch(err => {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Create Account'; }
      showToast('Network error. Please try again.', 'error');
    });
  });
}

const loginForm = document.getElementById('loginForm');
if (loginForm) {
  loginForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const email = document.getElementById('login-email').value.trim();
    const password = document.getElementById('login-password').value;

    const submitBtn = loginForm.querySelector('button[type="submit"]');
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Logging in...'; }

    fetch('../backend/api/auth.php?action=login', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email, password })
    })
    .then(res => res.json())
    .then(data => {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Log In'; }
      
      if (data.error) {
        setFieldError(document.getElementById('login-password'), data.error);
        showToast(data.error, 'error');
      } else {
        clearFieldErrors(loginForm);
        const rememberMe = document.getElementById('remember-me');
        const isRemembered = rememberMe ? rememberMe.checked : false;

        // Reset auth keys first
        localStorage.removeItem('ft_user');
        localStorage.removeItem('ft_admin');
        localStorage.removeItem('ft_remember_me');
        sessionStorage.removeItem('ft_user');
        sessionStorage.removeItem('ft_admin');
        sessionStorage.removeItem('ft_session_active');

        // Store user in both places so every page can access it immediately
        localStorage.setItem('ft_user', JSON.stringify(data.user));
        sessionStorage.setItem('ft_user', JSON.stringify(data.user));

        if (data.user.is_admin) {
          localStorage.setItem('ft_admin', 'true');
          sessionStorage.setItem('ft_admin', 'true');
        }

        if (isRemembered) {
          localStorage.setItem('ft_remember_me', 'true');
        } else {
          sessionStorage.setItem('ft_session_active', 'true');
        }

        const brand = document.querySelector('.ft-brand');
        const navLinks = document.querySelector('.navbar-collapse');
        if (brand) brand.classList.add('brand-slide-left');
        if (navLinks) navLinks.classList.add('nav-reveal');

        if (data.user.is_admin) {
          showToast('Welcome, Admin!', 'success');
          setTimeout(() => navigateTo('admin.html'), 800);
        } else {
          showToast(`Welcome back, ${data.user.firstname}!`, 'success');
          setTimeout(() => navigateTo('index.html'), 1000);
        }
      }
    })
    .catch(err => {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Log In'; }
      showToast('Network error. Please try again.', 'error');
    });
  });
}

// User menu in the navbar: button with aria-expanded, Esc closes it
function setupNavDropdown() {
  const btn = document.getElementById('navUserBtn');
  const dd = document.getElementById('navDropdown');
  if (!btn || !dd) return;
  const setOpen = open => {
    dd.classList.toggle('open', open);
    btn.setAttribute('aria-expanded', String(open));
  };
  btn.addEventListener('click', e => {
    e.stopPropagation();
    const open = !dd.classList.contains('open');
    setOpen(open);
    if (open) dd.querySelector('a, button')?.focus();
  });
  document.addEventListener('click', () => setOpen(false));
  dd.addEventListener('keydown', e => {
    if (e.key === 'Escape') { setOpen(false); btn.focus(); }
  });
  btn.addEventListener('keydown', e => { if (e.key === 'Escape') setOpen(false); });
  // Close when keyboard focus leaves the menu
  dd.addEventListener('focusout', e => {
    if (!dd.contains(e.relatedTarget) && e.relatedTarget !== btn) setOpen(false);
  });
}

function logout() {
  fetch('../backend/api/auth.php?action=logout', { method: 'POST', credentials: 'include' })
    .finally(() => {
      clearLocalLogin();
      navigateTo('index.html');
    });
}

// Visible message + announced to screen readers. The type is shown as a word
// and an icon, not only by colour.
function showToast(message, type = 'info') {
  const existing = document.querySelector('.ft-toast');
  if (existing) existing.remove();

  const meta = {
    success: { icon: '✓', word: 'Success' },
    error:   { icon: '⚠', word: 'Error' },
    info:    { icon: 'ℹ', word: 'Info' }
  }[type] || { icon: 'ℹ', word: 'Info' };

  const toast = document.createElement('div');
  toast.className = `ft-toast ft-toast-${type}`;
  toast.innerHTML = `<span class="ft-toast-icon" aria-hidden="true">${meta.icon}</span><span><strong>${meta.word}:</strong> </span>`;
  toast.lastElementChild.appendChild(document.createTextNode(message));
  document.body.appendChild(toast);
  announce(`${meta.word}: ${message}`, type === 'error');
  // Errors stay longer; hovering keeps the message open
  let timer = setTimeout(() => toast.remove(), type === 'error' ? 8000 : 5000);
  toast.addEventListener('mouseenter', () => clearTimeout(timer));
  toast.addEventListener('mouseleave', () => { timer = setTimeout(() => toast.remove(), 2000); });
}

function requireLogin(featureName = 'this feature') {
  if (isLoggedIn()) return true;
  const modal = document.getElementById('guestModal');
  if (modal) {
    document.getElementById('guestModalFeature').textContent = featureName;
    new bootstrap.Modal(modal).show();
  }
  return false;
}

function requirePlan(requiredPlan, featureName = 'this feature') {
  if (!isLoggedIn()) {
    requireLogin(featureName);
    return false;
  }
  if (!hasAccess(requiredPlan)) {
    showUpgradePrompt(requiredPlan, featureName);
    return false;
  }
  return true;
}

function showUpgradePrompt(requiredPlan, featureName) {
  const planNames = { starter: 'Starter', pro: 'Pro', elite: 'Elite' };
  showToast(`${featureName} requires the ${planNames[requiredPlan]} plan or higher. Upgrade now!`, 'error');
  setTimeout(() => navigateTo('pricing.html'), 2000);
}

// ── BMI nav visibility ────────────────────────────────
function injectBMINav() {
  const item = document.getElementById('bmiNavItem');
  if (!item) return;
  item.style.display = '';
}

// ── Floating AI bubble ────────────────────────────────
function initFloatingAI() {
  const isAiPage = window.location.pathname.includes('ai.html');
  const isAdminPage = window.location.pathname.includes('admin.html');
  if (isAiPage || isAdminPage) return;
  if (!isLoggedIn()) return;

  const sub = getUserSubscription();
  if (!hasAccess('starter')) return;

  const bubble = document.createElement('div');
  bubble.id = 'floatingAIBubble';
  bubble.innerHTML = `
    <button class="ai-float-btn" id="aiFloatBtn" title="Ask AI Trainer">
      <span class="ai-float-icon">🤖</span>
      <span class="ai-float-pulse"></span>
    </button>
    <div class="ai-float-panel" id="aiFloatPanel">
      <div class="ai-float-header">
        <div class="ai-float-title">🤖 FitTrack AI</div>
        <div class="ai-float-sub">Quick question? Ask me anything.</div>
        <button class="ai-float-close" id="aiFloatClose">✕</button>
      </div>
      <div class="ai-float-messages" id="aiFloatMessages">
        <div class="ai-float-msg ai-float-msg-bot">
          <div class="ai-float-bubble">Hey! Quick fitness question? I'm here. For full plans, visit the <a href="ai.html" style="color:var(--pear);">AI Trainer page</a>.</div>
        </div>
      </div>
      <div class="ai-float-input-wrap">
        <input type="text" id="aiFloatInput" class="ai-float-input" placeholder="Ask a quick question..." />
        <button class="ai-float-send" id="aiFloatSend">➤</button>
      </div>
    </div>
  `;
  document.body.appendChild(bubble);

  document.getElementById('aiFloatBtn').addEventListener('click', () => {
    document.getElementById('aiFloatPanel').classList.toggle('open');
  });

  document.getElementById('aiFloatClose').addEventListener('click', () => {
    document.getElementById('aiFloatPanel').classList.remove('open');
  });

  document.getElementById('aiFloatSend').addEventListener('click', sendFloatMessage);
  document.getElementById('aiFloatInput').addEventListener('keydown', (e) => {
    if (e.key === 'Enter') sendFloatMessage();
  });
}

async function sendFloatMessage() {
  const input = document.getElementById('aiFloatInput');
  const msg = input.value.trim();
  if (!msg) return;

  const remaining = getAIMessagesRemaining();
  if (remaining <= 0) {
    appendFloatMessage('bot', 'You have used all your AI messages for this month. <a href="pricing.html" style="color:var(--pear);">Upgrade your plan</a> to get more.');
    return;
  }

  input.value = '';
  appendFloatMessage('user', msg);

  const typing = document.createElement('div');
  typing.className = 'ai-float-msg ai-float-msg-bot ai-float-typing';
  typing.innerHTML = '<div class="ai-float-bubble"><span class="ai-typing-dots"><span></span><span></span><span></span></span></div>';
  document.getElementById('aiFloatMessages').appendChild(typing);
  document.getElementById('aiFloatMessages').scrollTop = 99999;

  try {
    const response = await fetch('../backend/api/ai.php', {
      method: 'POST',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({
        model: 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning',
        max_tokens: 300,
        temperature: 0.6,
        top_p: 0.7,
        messages: [
          { role: 'system', content: 'You are FitTrack AI, a quick fitness assistant. Give short, helpful answers under 100 words. No markdown.' },
          { role: 'user', content: msg }
        ]
      })
    });

    const data = await response.json();
    typing.remove();
    incrementAIMessages();

    if (data.error) throw new Error(data.error.message || 'API Error');
    appendFloatMessage('bot', data.choices[0].message.content);

  } catch (err) {
    typing.remove();
    appendFloatMessage('bot', 'Sorry, I couldn\'t connect right now. Try the full <a href="ai.html" style="color:var(--pear);">AI Trainer page</a>.');
  }
}

function appendFloatMessage(role, text) {
  const msgs = document.getElementById('aiFloatMessages');
  const div = document.createElement('div');
  div.className = `ai-float-msg ai-float-msg-${role}`;
  div.innerHTML = `<div class="ai-float-bubble">${text}</div>`;
  msgs.appendChild(div);
  msgs.scrollTop = msgs.scrollHeight;
}

// Site switches from the backend config: { demo: DEMO_MODE, ai: AI_ENABLED }.
// Asked once per browser tab, then remembered. If the server can't be reached,
// assume a normal site (ai.php still refuses on its own when AI is off).
let siteInfoPromise = null;
function getSiteInfo() {
  if (!siteInfoPromise) {
    siteInfoPromise = (async () => {
      try {
        const cached = JSON.parse(sessionStorage.getItem('ft_site') || 'null');
        if (cached && typeof cached.ai === 'boolean') return cached;
      } catch (e) { /* ignore a broken cache */ }
      try {
        const res = await fetch('../backend/api/site.php', { credentials: 'include' });
        const data = await res.json();
        const info = { demo: data.demo === true, ai: data.ai !== false };
        sessionStorage.setItem('ft_site', JSON.stringify(info));
        return info;
      } catch (e) {
        return { demo: false, ai: true };
      }
    })();
  }
  return siteInfoPromise;
}
window.getSiteInfo = getSiteInfo;

// AI_ENABLED = false: hide every link to the AI Trainer (nav, footer, buttons) — see .ft-ai-off in style.css
async function applyAiSwitch() {
  if (!(await getSiteInfo()).ai) document.documentElement.classList.add('ft-ai-off');
}

// "Demo site: data resets every night." — shown only on the public demo copy (DEMO_MODE)
async function showDemoNotice() {
  if (!(await getSiteInfo()).demo || document.querySelector('.ft-demo-note')) return;
  const note = document.createElement('p');
  note.className = 'ft-demo-note';
  note.setAttribute('role', 'note');
  note.textContent = 'Demo site: data resets every night.';
  const host = document.querySelector('.ft-footer-bottom') || document.querySelector('.auth-legal-footer');
  if (host) host.appendChild(note);
  else { note.classList.add('ft-demo-note-standalone'); document.body.appendChild(note); }
}

document.addEventListener('DOMContentLoaded', () => {

  showDemoNotice();
  applyAiSwitch();

  // Sync the stored user with the server in the background, then fix the
  // navbar plan badge if the plan changed on the server (renewal, expiry, admin change)
  refreshCurrentUser().then(fresh => {
    const badge = document.querySelector('#nav-auth-area .nav-plan-badge');
    if (!fresh || !badge || fresh.is_admin) return;
    const plan = getUserSubscription()?.plan || 'free';
    badge.textContent = plan.toUpperCase();
    badge.style.color = PLAN_COLOR_VARS[plan] || PLAN_COLOR_VARS.free;
  });

  // A message left for the login page (e.g. "account banned")
  const notice = sessionStorage.getItem('ft_login_notice');
  if (notice && document.getElementById('loginForm')) {
    sessionStorage.removeItem('ft_login_notice');
    setTimeout(() => showToast(notice, 'error'), 300);
  }

  updateNavForUser();
  injectBMINav();
  document.querySelectorAll('.reveal').forEach(el => revealObserver.observe(el));

  addSkipLink();
  FTDialog.watch();

  // Floating Theme Button
  const themeBtn = document.createElement('button');
  themeBtn.type = 'button';
  themeBtn.id = 'floatingThemeBtn';
  themeBtn.className = 'theme-toggle-btn';
  themeBtn.onclick = toggleThemeWithAnimation;
  document.body.appendChild(themeBtn);
  updateThemeButton(document.documentElement.getAttribute('data-theme'));

  const authArea = document.getElementById('nav-auth-area');
  if (authArea) {
    const user = getUser();
    if (isAdmin()) {
      authArea.innerHTML = `
        <div class="nav-user-dropdown">
          <button type="button" class="nav-user-btn" id="navUserBtn" aria-haspopup="true" aria-expanded="false" aria-controls="navDropdown">
            <div class="nav-user-avatar" style="background:#0052cc;color:#fff;" aria-hidden="true">⚡</div>
            <span class="nav-user-name">${escapeHtml((user?.firstname || 'Admin').toUpperCase())}</span>
            <span class="nav-plan-badge" style="color:var(--pear);">${user?.is_master ? 'MASTER' : 'ADMIN'}</span>
            <span class="nav-user-chevron" aria-hidden="true">▾</span>
          </button>
          <div class="nav-dropdown-menu" id="navDropdown">
            <a href="admin.html" class="nav-dropdown-item"><span aria-hidden="true">⚡</span> Admin Panel</a>
            <a href="settings.html" class="nav-dropdown-item"><span aria-hidden="true">⚙</span> Settings</a>
            <div class="nav-dropdown-divider"></div>
            <button type="button" onclick="logout()" class="nav-dropdown-item nav-dropdown-btn danger"><span aria-hidden="true">↩</span> Log Out</button>
          </div>
        </div>
      `;

      setupNavDropdown();
    } else if (user) {
      const sub = getUserSubscription();
      const planColor = PLAN_COLOR_VARS[sub?.plan || 'free'] || PLAN_COLOR_VARS.free;

      authArea.innerHTML = `
        <div class="nav-user-dropdown">
          <button type="button" class="nav-user-btn" id="navUserBtn" aria-haspopup="true" aria-expanded="false" aria-controls="navDropdown">
            <div class="nav-user-avatar" aria-hidden="true">${escapeHtml((user.firstname || '?')[0])}${escapeHtml((user.lastname || '')[0] || '')}</div>
            <span class="nav-user-name">${escapeHtml(user.firstname.toUpperCase())}</span>
            <span class="nav-plan-badge" style="color:${planColor};"><span class="visually-hidden">Plan: </span>${(sub?.plan || 'free').toUpperCase()}</span>
            <span class="nav-user-chevron" aria-hidden="true">▾</span>
          </button>
          <div class="nav-dropdown-menu" id="navDropdown">
            <a href="settings.html" class="nav-dropdown-item"><span aria-hidden="true">⚙</span> Settings</a>
            <a href="pricing.html" class="nav-dropdown-item"><span aria-hidden="true">💎</span> Upgrade Plan</a>
            <div class="nav-dropdown-divider"></div>
            <button type="button" onclick="logout()" class="nav-dropdown-item nav-dropdown-btn danger"><span aria-hidden="true">↩</span> Log Out</button>
          </div>
        </div>
      `;

      setupNavDropdown();

    } else {
      authArea.innerHTML = `
        <span class="guest-badge">Guest</span>
        <a href="login.html" class="btn-outline-pear" style="padding:0.4rem 1rem;font-size:0.8rem;">Log In</a>
        <a href="signup.html" class="btn-pear" style="padding:0.4rem 1rem;font-size:0.8rem;">Sign Up</a>
      `;
    }
  }

  const isAuthPage = document.getElementById('loginForm') || document.getElementById('signupForm');
  if (isAuthPage && isLoggedIn()) {
    navigateTo('index.html');
  }

  // Show / hide password buttons: named and their state announced
  document.querySelectorAll('.password-toggle').forEach(btn => {
    if (btn.dataset.ftToggle) return;
    btn.dataset.ftToggle = '1';
    btn.type = 'button';
    btn.setAttribute('aria-label', 'Show password');
    btn.setAttribute('aria-pressed', 'false');
    btn.addEventListener('click', () => {
      const input = btn.parentElement.querySelector('input');
      const isPass = input.type === 'password';
      input.type = isPass ? 'text' : 'password';
      btn.setAttribute('aria-pressed', String(isPass));
      btn.setAttribute('aria-label', isPass ? 'Hide password' : 'Show password');
      if (btn.querySelector('i.bi')) btn.innerHTML = isPass ? '<i class="bi bi-eye-slash" aria-hidden="true"></i>' : '<i class="bi bi-eye" aria-hidden="true"></i>';
    });
  });

  // Password match: shown as text, not only as a border colour
  const confirmInput = document.getElementById('signup-confirm');
  const pwdInput = document.getElementById('signup-password');
  if (confirmInput && pwdInput) {
    pwdInput.addEventListener('input', () => updateStrengthUI(pwdInput.value));
    confirmInput.addEventListener('input', () => {
      if (confirmInput.value && pwdInput.value) {
        const ok = confirmInput.value === pwdInput.value;
        confirmInput.style.borderColor = ok ? 'var(--pear)' : 'var(--danger)';
        setFieldError(confirmInput, ok ? '' : 'Passwords do not match.');
      } else {
        setFieldError(confirmInput, '');
      }
    });
  }

  document.querySelectorAll('a[href]').forEach(link => {
    const href = link.getAttribute('href');
    if (
      href &&
      !href.startsWith('#') &&
      !href.startsWith('http') &&
      !href.startsWith('mailto') &&
      link.target !== '_blank'
    ) {
      link.addEventListener('click', (e) => {
        e.preventDefault();
        navigateTo(href);
      });
    }
  });

  // Init floating AI bubble on all pages except ai.html
  // initFloatingAI();

  // ── Dynamic exercise count injection ────────────────
  const exCount = getExerciseCount();
  const countTargets = [
    { id: 'exerciseCountHero', text: exCount },
    { id: 'exerciseCountAboutStat', text: exCount + '+' },
    { id: 'exerciseCountAboutFeature', text: exCount + '+ Exercise Library' },
  ];
  countTargets.forEach(t => {
    const el = document.getElementById(t.id);
    if (el) el.textContent = t.text;
  });
  // Also update feature card text that mentions exercise count
  const featureExEl = document.getElementById('exerciseCountFeatureCard');
  if (featureExEl) featureExEl.textContent = `${exCount} exercises across 14 muscle groups. Filter by difficulty, save your favourites.`;
});