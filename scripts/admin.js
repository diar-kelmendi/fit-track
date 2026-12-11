// ═══════════════════════════════════════════════════════
// FitTrack — Admin panel
// The server (backend/api/admin.php) enforces every rule; this file only
// shows/hides buttons to match what the server allows.
// ═══════════════════════════════════════════════════════
document.addEventListener('DOMContentLoaded', async () => {
  if (!isLoggedIn()) {
    window.location.href = 'login.html';
    return;
  }

  if (!isAdmin()) {
    showUnauthorizedWarning();
    return;
  }

  // Load database exercises first so stats and list are populated correctly
  await fetchAdminExercises();

  initAdminTabs();
  initDashboard();
  initUsersTab();
  initExercisesTab();

  window.addEventListener('themeChanged', () => {
    // Re-render dashboard charts with new theme colors
    if (lastDashboard) renderCharts(lastDashboard);
  });

  // Close modals with Escape
  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    closeEditUser(); closeUserAction(); closeAddExercise();
  });
});

function showUnauthorizedWarning() {
  document.body.innerHTML = `
    <div style="position:fixed;top:0;left:0;width:100vw;height:100vh;background:rgba(6,20,20,0.96);display:flex;align-items:center;justify-content:center;z-index:999999;padding:1.5rem;backdrop-filter:blur(10px);">
      <div style="background:#0f1715;border:1px solid rgba(255,51,102,0.4);border-radius:20px;padding:2.5rem;max-width:480px;width:100%;text-align:center;box-shadow:0 25px 60px rgba(0,0,0,0.9);animation:fadeIn 0.3s ease;">
        <div style="font-size:4rem;margin-bottom:1rem;line-height:1;">⚠️</div>
        <h2 style="font-family:'Bebas Neue',sans-serif;font-size:2.2rem;color:var(--danger);letter-spacing:1px;margin-bottom:0.5rem;text-transform:uppercase;">Access Denied</h2>
        <p style="color:var(--laurel);font-size:0.95rem;line-height:1.6;margin-bottom:2rem;">
          It is illegal to access the Admin Control Panel without proper administrator privileges. This unauthorized attempt has been blocked.
        </p>
        <button onclick="window.location.href='index.html'" class="btn-pear-full" style="background:#ff3366;border-color:#ff3366;color:#fff;font-weight:600;padding:0.75rem 1.5rem;font-size:0.95rem;">Return to Safety</button>
      </div>
    </div>
  `;
}

/** fetch + JSON with the admin panel's common error handling. Returns data or null. */
async function adminFetch(url, options = {}) {
  try {
    const res = await fetch(url, { credentials: 'include', ...options });
    const data = await res.json();
    if (data.error) {
      if (res.status === 401 || data.error.includes('Not authenticated')) {
        showToast('Session expired. Please log in again.', 'error');
        setTimeout(() => { window.location.href = 'login.html'; }, 1000);
        return null;
      }
      if (data.banned) { refreshCurrentUser(); return null; }
      if (data.error.includes('Admin access required')) { showUnauthorizedWarning(); return null; }
      showToast(data.error, 'error');
      return null;
    }
    return data;
  } catch (err) {
    console.error(err);
    showToast('Network error. Please try again.', 'error');
    return null;
  }
}

const euro = n => '€' + (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// ── Tab Navigation ────────────────────────────────────────────────────────
function initAdminTabs() {
  const navItems = document.querySelectorAll('.admin-nav-item');
  const panes = document.querySelectorAll('.admin-tab-pane');

  navItems.forEach(item => {
    item.addEventListener('click', () => {
      navItems.forEach(nav => nav.classList.remove('active'));
      panes.forEach(pane => pane.classList.remove('active'));

      item.classList.add('active');
      document.getElementById(`tab-${item.dataset.tab}`).classList.add('active');

      // Refresh data when switching tabs
      if (item.dataset.tab === 'dashboard') updateDashboardStats();
      if (item.dataset.tab === 'users') fetchUsers();

      // Auto-close mobile sidebar if open
      closeMobileSidebar();
    });
  });

  initMobileAdminNav();
}

function initMobileAdminNav() {
  const toggleBtn = document.getElementById('adminMenuToggle');
  const closeBtn = document.getElementById('adminSidebarClose');
  const sidebar = document.getElementById('adminSidebar');
  const backdrop = document.getElementById('adminBackdrop');

  if (toggleBtn && sidebar) {
    toggleBtn.addEventListener('click', () => {
      sidebar.classList.toggle('open');
      if (backdrop) backdrop.classList.toggle('open');
    });
  }
  if (closeBtn && sidebar) closeBtn.addEventListener('click', closeMobileSidebar);
  if (backdrop) backdrop.addEventListener('click', closeMobileSidebar);
}

function closeMobileSidebar() {
  const sidebar = document.getElementById('adminSidebar');
  const backdrop = document.getElementById('adminBackdrop');
  if (sidebar) sidebar.classList.remove('open');
  if (backdrop) backdrop.classList.remove('open');
}

// ── Dashboard ─────────────────────────────────────────────────────────────
// All revenue numbers come from the payments table (calculated on the server).
let usersChart, planChart, revenueChart, lastDashboard = null;

function initDashboard() {
  updateDashboardStats();
}

async function updateDashboardStats() {
  const data = await adminFetch('../backend/api/admin.php?action=dashboard');
  if (!data) return;
  lastDashboard = data;
  const st = data.stats;

  document.getElementById('statTotalUsers').textContent   = st.total_users;
  document.getElementById('statExercises').textContent    = getAllExercises().length;
  document.getElementById('statRevenue').textContent      = euro(st.total_revenue);
  document.getElementById('statRevenueMonth').textContent = euro(st.revenue_this_month);
  document.getElementById('statMrr').textContent          = euro(st.mrr);
  document.getElementById('statActiveSubs').textContent   = st.active_subs;
  document.getElementById('statCanceling').textContent    = `${st.canceling_subs} canceling (won't renew)`;

  const rows = data.revenue || [];
  document.getElementById('revenueTableBody').innerHTML = rows.length ? rows.map(r => `
      <tr>
        <td style="text-transform:capitalize;"><strong>${escapeHtml(r.plan)}</strong></td>
        <td style="text-transform:capitalize;">${escapeHtml(r.billing_cycle)}</td>
        <td class="text-end">${r.payments}</td>
        <td class="text-end">${r.renewals}</td>
        <td class="text-end">${euro(r.total)}</td>
      </tr>`).join('') + `
      <tr class="admin-total-row">
        <td colspan="4"><strong>Total</strong></td>
        <td class="text-end"><strong>${euro(st.total_revenue)}</strong></td>
      </tr>`
    : `<tr><td colspan="5" class="text-center" style="color:var(--laurel);padding:2rem;">No revenue yet.</td></tr>`;

  renderCharts(data);
}

function lastSixMonths() {
  const now = new Date();
  const out = [];
  for (let i = 5; i >= 0; i--) {
    const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
    out.push({ key: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`, label: d.toLocaleString('en-US', { month: 'short' }) });
  }
  return out;
}

function renderCharts(data) {
  const isLightMode = document.documentElement.getAttribute('data-theme') === 'light';
  const css = name => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  const textColor = css('--laurel') || (isLightMode ? '#5b6170' : '#96998c');
  const gridColor = isLightMode ? 'rgba(0,0,0,0.05)' : 'rgba(255,255,255,0.05)';
  const accent = css('--pear') || (isLightMode ? '#0057d9' : '#bcff00');

  const months = lastSixMonths();
  const signups = months.map(m => (data.users || []).filter(u => (u.joined_at || '').slice(0, 7) === m.key).length);
  const revenue = months.map(m => {
    const row = (data.revenue_by_month || []).find(r => r.month === m.key);
    return row ? row.total : 0;
  });
  const pc = data.stats.plan_counts;

  // Text alternatives for the three charts (summary + data table)
  const fillAlt = (id, rows, summary) => {
    document.getElementById(id + 'Summary').textContent = summary;
    document.getElementById(id + 'Table').innerHTML = rows.map(r => `<tr><td>${escapeHtml(r[0])}</td><td>${escapeHtml(String(r[1]))}</td></tr>`).join('');
  };
  fillAlt('newUsers', months.map((m, i) => [m.label, signups[i]]),
    `${signups.reduce((a, b) => a + b, 0)} new sign-ups in the last 6 months, most in ${months[signups.indexOf(Math.max(...signups))].label} (${Math.max(...signups)}).`);
  const planRows = [['Free', pc.free], ['Starter', pc.starter], ['Pro', pc.pro], ['Elite', pc.elite], ['Admin', pc.admin]];
  fillAlt('planDist', planRows, 'Users per plan: ' + planRows.map(r => `${r[0]} ${r[1]}`).join(', ') + '.');
  fillAlt('revenue', months.map((m, i) => [m.label, euro(revenue[i])]),
    `Simulated revenue in the last 6 months: ${euro(revenue.reduce((a, b) => a + (+b || 0), 0))} in total.`);

  const axes = {
    x: { ticks: { color: textColor }, grid: { color: gridColor } },
    y: { ticks: { color: textColor, precision: 0 }, grid: { color: gridColor }, beginAtZero: true }
  };

  if (usersChart) usersChart.destroy();
  usersChart = new Chart(document.getElementById('newUsersChart').getContext('2d'), {
    type: 'line',
    data: {
      labels: months.map(m => m.label),
      datasets: [{
        label: 'New Signups', data: signups, borderColor: accent, backgroundColor: accent + '26',
        borderWidth: 3, tension: 0.4, fill: true, pointBackgroundColor: accent, pointRadius: 4
      }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { labels: { color: textColor } } }, scales: axes }
  });

  if (planChart) planChart.destroy();
  planChart = new Chart(document.getElementById('planDistChart').getContext('2d'), {
    type: 'doughnut',
    data: {
      labels: ['Free', 'Starter', 'Pro', 'Elite', 'Admin'],
      datasets: [{
        data: [pc.free, pc.starter, pc.pro, pc.elite, pc.admin],
        backgroundColor: [css('--plan-free') || '#96998c', css('--plan-starter') || '#00d4ff', css('--plan-pro') || accent, css('--plan-elite') || '#ff9900', '#cc88ff'],
        borderWidth: 0
      }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom', labels: { color: textColor } } } }
  });

  if (revenueChart) revenueChart.destroy();
  revenueChart = new Chart(document.getElementById('revenueChart').getContext('2d'), {
    type: 'bar',
    data: { labels: months.map(m => m.label), datasets: [{ label: 'Revenue (€)', data: revenue, backgroundColor: css('--plan-elite') || '#ff9900', borderRadius: 4 }] },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => euro(c.parsed.y) } } },
      scales: { x: axes.x, y: { ...axes.y, ticks: { color: textColor, callback: v => '€' + v } } }
    }
  });
}

// ── Users Management ──────────────────────────────────────────────────────
let adminUsers = [];

function initUsersTab() {
  document.getElementById('userSearch').addEventListener('input', () => renderUsersTable(adminUsers));
  document.getElementById('editUserForm').addEventListener('submit', submitEditUser);
  document.getElementById('userActionForm').addEventListener('submit', submitUserAction);
  document.getElementById('editUserAdmin').addEventListener('change', syncEditUserFields);
  fetchUsers();
}

async function fetchUsers() {
  const data = await adminFetch('../backend/api/admin.php?action=users');
  if (!data) return;
  adminUsers = data.users || [];
  renderUsersTable(adminUsers);
}

function planBadge(plan) {
  switch (plan) {
    case 'elite':   return `<span class="ex-badge-cat admin-plan-badge badge-elite">👑 ELITE</span>`;
    case 'pro':     return `<span class="ex-badge-cat admin-plan-badge badge-pro">⚡ PRO</span>`;
    case 'starter': return `<span class="ex-badge-cat admin-plan-badge badge-starter">🚀 STARTER</span>`;
    default:        return `<span class="ex-badge-cat admin-plan-badge badge-free">🆓 FREE</span>`;
  }
}

function statusBadge(u) {
  if (u.is_banned) return `<span class="admin-status admin-status-banned">Banned</span>`;
  if (u.is_admin) return `<span class="admin-status admin-status-admin">Elite while admin</span>`;
  if (u.subscription_plan === 'free') return `<span class="admin-status">—</span>`;
  const date = u.subscription_expires ? new Date(u.subscription_expires.replace(' ', 'T')).toLocaleDateString() : '';
  if (!u.subscription_billing) return `<span class="admin-status admin-status-gift" title="Given by an admin, no payment">Gift · ends ${date}</span>`;
  if (u.subscription_canceled) return `<span class="admin-status admin-status-canceled">Canceled · ends ${date}</span>`;
  return `<span class="admin-status admin-status-active">Renews ${date} · ${escapeHtml(u.subscription_billing)}</span>`;
}

function renderUsersTable(usersToRender) {
  const query = document.getElementById('userSearch').value.toLowerCase();
  const tbody = document.getElementById('usersTableBody');

  const filtered = usersToRender.filter(u =>
    (u.firstname + ' ' + u.lastname).toLowerCase().includes(query) ||
    u.email.toLowerCase().includes(query)
  );

  if (filtered.length === 0) {
    tbody.innerHTML = `<tr><td colspan="6" class="text-center" style="color:var(--laurel);padding:2rem;">No users found.</td></tr>`;
    return;
  }

  tbody.innerHTML = filtered.map(u => {
    const p = u.permissions;
    const canEdit = p.can_change_plan || p.can_promote || p.can_demote;
    const buttons = [];
    if (canEdit) buttons.push(`<button class="btn-outline-pear btn-sm admin-row-btn" onclick="openEditUser(${u.id})">Edit</button>`);
    if (p.can_ban) buttons.push(`<button class="admin-row-btn admin-row-btn-warn" onclick="openUserAction(${u.id}, 'ban')">Ban</button>`);
    if (p.can_unban) buttons.push(`<button class="admin-row-btn" onclick="openUserAction(${u.id}, 'unban')">Unban</button>`);
    if (p.can_delete) buttons.push(`<button class="admin-row-btn admin-row-btn-danger" onclick="openUserAction(${u.id}, 'delete')">Delete</button>`);
    if (!buttons.length) {
      const why = u.is_master ? '🔒 Admin master — protected' : u.is_me ? '🔒 Your account' : '🔒 Protected';
      buttons.push(`<span class="admin-protected">${why}</span>`);
    }

    const tags = [
      u.is_master ? '<span class="admin-tag admin-tag-master">MASTER</span>' : (u.is_admin ? '<span class="admin-tag">ADMIN</span>' : ''),
      u.is_me ? '<span class="admin-tag admin-tag-me">YOU</span>' : ''
    ].join('');

    return `
      <tr class="${u.is_banned ? 'admin-row-banned' : ''}">
        <td><strong>${escapeHtml(u.firstname)} ${escapeHtml(u.lastname)}</strong> ${tags}</td>
        <td style="color:var(--laurel)">${escapeHtml(u.email)}</td>
        <td>${planBadge(u.subscription_plan)}</td>
        <td>${statusBadge(u)}</td>
        <td style="color:var(--laurel)">${u.joined_at ? new Date(u.joined_at.replace(' ', 'T')).toLocaleDateString() : 'Unknown'}</td>
        <td class="text-end"><div class="admin-row-actions">${buttons.join('')}</div></td>
      </tr>
    `;
  }).join('');
}

function findAdminUser(id) {
  return adminUsers.find(u => u.id === id);
}

function openEditUser(userId) {
  const u = findAdminUser(userId);
  if (!u) return;
  const p = u.permissions;

  document.getElementById('editUserId').value = u.id;
  document.getElementById('editUserSubtitle').textContent = `${u.firstname} ${u.lastname} · ${u.email}`;
  document.getElementById('editUserAdminPass').value = '';

  const adminSel = document.getElementById('editUserAdmin');
  adminSel.value = u.is_admin ? '1' : '0';
  // Only the options this admin may choose are enabled
  adminSel.querySelector('option[value="1"]').disabled = !u.is_admin && !p.can_promote;
  adminSel.querySelector('option[value="0"]').disabled = u.is_admin && !p.can_demote;
  adminSel.disabled = !(p.can_promote || p.can_demote);

  let adminHint = '';
  if (u.is_master) adminHint = 'The admin master can never be de-adminned.';
  else if (u.is_me && u.is_admin) adminHint = 'You cannot remove your own admin rights.';
  else if (u.is_admin) adminHint = 'Removing admin rights puts this user on the Free plan.';
  else if (u.is_banned) adminHint = 'Unban this user before making them an admin.';
  else adminHint = 'Making this user an admin cancels their paid subscription and gives them Elite while they are admin.';
  document.getElementById('editUserAdminHint').textContent = adminHint;

  document.getElementById('editUserPlan').value = u.subscription_plan;
  syncEditUserFields();
  document.getElementById('editUserModal').classList.add('open');
  setTimeout(() => document.getElementById('editUserAdminPass').focus(), 200);
}

// Admins always have Elite → plan can't be changed while "Admin" is selected
function syncEditUserFields() {
  const u = findAdminUser(parseInt(document.getElementById('editUserId').value, 10));
  if (!u) return;
  const adminSelected = document.getElementById('editUserAdmin').value === '1';
  const planSel = document.getElementById('editUserPlan');
  const hint = document.getElementById('editUserPlanHint');
  if (adminSelected) {
    planSel.value = 'elite';
    planSel.disabled = true;
    hint.textContent = 'Admins always have Elite.';
  } else if (u.is_admin) {
    planSel.value = 'free';
    planSel.disabled = true;
    hint.textContent = 'A user who loses admin rights goes back to Free.';
  } else {
    planSel.value = u.subscription_plan;
    planSel.disabled = false;
    hint.textContent = 'A plan given here is free of charge for 30 days and does not auto-renew. Free stops any paid subscription (no refund).';
  }
}

function closeEditUser() {
  document.getElementById('editUserModal').classList.remove('open');
  document.getElementById('editUserAdminPass').value = '';
}

async function submitEditUser(e) {
  e.preventDefault();
  const adminPass = document.getElementById('editUserAdminPass').value;
  if (!adminPass) { showToast('Enter your admin password to confirm.', 'error'); return; }

  const btn = document.getElementById('editUserSaveBtn');
  btn.disabled = true; btn.textContent = 'Saving...';
  const data = await adminFetch('../backend/api/admin.php?action=update_user', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      user_id: parseInt(document.getElementById('editUserId').value, 10),
      plan: document.getElementById('editUserPlan').value,
      is_admin: parseInt(document.getElementById('editUserAdmin').value, 10),
      admin_password: adminPass
    })
  });
  btn.disabled = false; btn.textContent = 'Save Changes';
  if (!data) { document.getElementById('editUserAdminPass').select(); return; }

  showToast(data.message || 'User updated.', 'success');
  closeEditUser();
  fetchUsers();
  updateDashboardStats();
}

// ── Ban / unban / delete ──────────────────────────────
const USER_ACTIONS = {
  ban: {
    icon: '⛔', title: 'Ban User', confirm: 'Ban User',
    text: u => `<strong>${escapeHtml(u.firstname)} ${escapeHtml(u.lastname)}</strong> will be logged out and cannot log in again. Their subscription stops renewing and is <strong>not refunded</strong> (see Terms &amp; Conditions).`
  },
  unban: {
    icon: '✅', title: 'Unban User', confirm: 'Unban User',
    text: u => `<strong>${escapeHtml(u.firstname)} ${escapeHtml(u.lastname)}</strong> will be able to log in again. A subscription canceled by the ban stays canceled.`
  },
  delete: {
    icon: '🗑️', title: 'Delete Account', confirm: 'Delete Permanently',
    text: u => `This permanently deletes <strong>${escapeHtml(u.firstname)} ${escapeHtml(u.lastname)}</strong> and all their data. Their subscription is canceled; past payments stay in the revenue history. This cannot be undone.`
  }
};
let pendingUserAction = null;

function openUserAction(userId, action) {
  const u = findAdminUser(userId);
  const cfg = USER_ACTIONS[action];
  if (!u || !cfg) return;
  pendingUserAction = { userId, action };
  document.getElementById('userActionIcon').textContent = cfg.icon;
  document.getElementById('userActionTitle').textContent = cfg.title;
  document.getElementById('userActionSub').textContent = u.email;
  document.getElementById('userActionText').innerHTML = cfg.text(u);
  document.getElementById('userActionConfirm').textContent = cfg.confirm;
  document.getElementById('userActionPass').value = '';
  document.getElementById('userActionModal').classList.add('open');
  setTimeout(() => document.getElementById('userActionPass').focus(), 200);
}

function closeUserAction() {
  document.getElementById('userActionModal').classList.remove('open');
  document.getElementById('userActionPass').value = '';
  pendingUserAction = null;
}

async function submitUserAction(e) {
  e.preventDefault();
  if (!pendingUserAction) return;
  const pass = document.getElementById('userActionPass').value;
  if (!pass) { showToast('Enter your admin password to confirm.', 'error'); return; }

  const btn = document.getElementById('userActionConfirm');
  const label = btn.textContent;
  btn.disabled = true; btn.textContent = 'Working...';
  const data = await adminFetch(`../backend/api/admin.php?action=${pendingUserAction.action}_user`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ user_id: pendingUserAction.userId, admin_password: pass })
  });
  btn.disabled = false; btn.textContent = label;
  if (!data) { document.getElementById('userActionPass').select(); return; }

  showToast(data.message || 'Done.', 'success');
  closeUserAction();
  fetchUsers();
  updateDashboardStats();
}

// ── Exercise Management ───────────────────────────────────────────────────
async function initExercisesTab() {
  const searchInput = document.getElementById('exerciseSearch');
  if (searchInput) searchInput.addEventListener('input', () => renderExercisesTable());

  renderExercisesTable();
  initAttachments();

  document.getElementById('addExerciseForm').addEventListener('submit', (e) => {
    e.preventDefault();
    saveNewExercise();
  });
}

function renderExercisesTable() {
  const all = getAllExercises();
  const tbody = document.getElementById('exercisesTableBody');
  const query = document.getElementById('exerciseSearch')?.value.toLowerCase() || '';

  const filtered = all.filter(ex => {
    const idMatch = ex.id.toString() === query;
    const nameMatch = ex.name.toLowerCase().includes(query);
    const muscleMatch = (ex.muscles || '').toLowerCase().includes(query);
    const catMatch = (ex.cat || '').toLowerCase().includes(query);
    return idMatch || nameMatch || muscleMatch || catMatch;
  });

  if (filtered.length === 0) {
    tbody.innerHTML = `<tr><td colspan="6" class="text-center" style="color:var(--laurel);padding:2rem;">No exercises found.</td></tr>`;
    return;
  }

  tbody.innerHTML = filtered.map(ex => {
    const isCustom = !!ex.isAdminExercise;
    const typeBadge = isCustom
      ? `<span class="ex-badge-cat" style="color:var(--info);border-color:#00d4ff40;">Admin-added</span>`
      : `<span class="ex-badge-cat" style="color:var(--laurel);border-color:rgba(150,153,140,0.4);">Built-in</span>`;
    const editBtn = isCustom
      ? `<button class="btn-outline-pear btn-sm admin-row-btn" onclick="openEditExercise(${ex.id})">Edit</button>`
      : `<span style="color:var(--laurel);font-size:0.8rem;">Protected</span>`;

    return `
      <tr>
        <td style="color:var(--laurel)">#${isCustom ? 'A' + ex._dbId : ex.id}</td>
        <td><strong>${escapeHtml(ex.name)}</strong></td>
        <td style="text-transform:capitalize;">${escapeHtml(ex.cat)}</td>
        <td style="text-transform:capitalize;">${escapeHtml(ex.difficulty)}</td>
        <td>${typeBadge}</td>
        <td class="text-end">${editBtn}</td>
      </tr>
    `;
  }).join('');
}

// ── Image attachments (like attaching a file to an e-mail) ──
// For each field we remember: a newly picked file, the image already saved on
// the server, and whether the saved one should be removed.
const ATTACH_MAX_BYTES = 5 * 1024 * 1024;
const ATTACH_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
const attachments = {
  image:        { file: null, previewUrl: null, existing: null, removed: false },
  muscle_image: { file: null, previewUrl: null, existing: null, removed: false, existingAuto: false }
};

function initAttachments() {
  document.querySelectorAll('.attach-input').forEach(input => {
    input.addEventListener('change', () => {
      if (input.files && input.files[0]) attachFile(input.dataset.field, input.files[0]);
      input.value = ''; // allow picking the same file again after removing it
    });
  });
  document.querySelectorAll('.attach-zone').forEach(zone => {
    zone.addEventListener('dragover', e => { e.preventDefault(); zone.classList.add('dragover'); });
    zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));
    zone.addEventListener('drop', e => {
      e.preventDefault();
      zone.classList.remove('dragover');
      if (e.dataTransfer.files && e.dataTransfer.files[0]) attachFile(zone.dataset.field, e.dataTransfer.files[0]);
    });
  });
}

function formatBytes(n) {
  if (n < 1024) return n + ' B';
  if (n < 1024 * 1024) return (n / 1024).toFixed(0) + ' KB';
  return (n / 1024 / 1024).toFixed(1) + ' MB';
}

function attachFile(field, file) {
  if (!ATTACH_TYPES.includes(file.type)) {
    showToast(`"${file.name}" is not a JPG, PNG, GIF or WebP image.`, 'error');
    return;
  }
  if (file.size > ATTACH_MAX_BYTES) {
    showToast(`"${file.name}" is ${formatBytes(file.size)} — the maximum is 5 MB.`, 'error');
    return;
  }
  const a = attachments[field];
  if (a.previewUrl) URL.revokeObjectURL(a.previewUrl);
  a.file = file;
  a.previewUrl = URL.createObjectURL(file);
  renderAttachments(field);
}

function removeAttachment(field) {
  const a = attachments[field];
  if (a.file) {
    // remove the newly picked file → the saved image (if any) shows again
    URL.revokeObjectURL(a.previewUrl);
    a.file = null; a.previewUrl = null;
  } else if (a.existing) {
    a.removed = true;
  }
  renderAttachments(field);
}

function undoRemoveAttachment(field) {
  attachments[field].removed = false;
  renderAttachments(field);
}

function resetAttachments(existing = {}) {
  for (const field of Object.keys(attachments)) {
    const a = attachments[field];
    if (a.previewUrl) URL.revokeObjectURL(a.previewUrl);
    a.file = null; a.previewUrl = null; a.removed = false;
    a.existing = existing[field] || null;
    if (field === 'muscle_image') a.existingAuto = !!existing.muscle_image_auto;
  }
  renderAttachments('image');
  renderAttachments('muscle_image');
}

function renderAttachments(field) {
  const a = attachments[field];
  const list = document.getElementById(`attachList-${field}`);
  const chip = (thumb, name, meta, actions, extraClass = '') => `
    <div class="attach-chip ${extraClass}">
      <img class="attach-thumb" src="${thumb}" alt="" />
      <div class="attach-info">
        <div class="attach-name" title="${escapeHtml(name)}">${escapeHtml(name)}</div>
        <div class="attach-meta">${meta}</div>
      </div>
      ${actions}
    </div>`;
  const removeBtn = `<button type="button" class="attach-remove" onclick="removeAttachment('${field}')" aria-label="Remove attachment">✕</button>`;

  if (a.file) {
    const replacing = a.existing && !a.removed ? ' · replaces the saved image' : '';
    list.innerHTML = chip(a.previewUrl, a.file.name, `${formatBytes(a.file.size)} · new${replacing}`, removeBtn);
    return;
  }
  if (a.existing && !a.removed) {
    const auto = field === 'muscle_image' && a.existingAuto;
    list.innerHTML = chip(`../${encodeURI(a.existing)}`, auto ? 'Auto-generated from "Muscles Worked"' : a.existing.split('/').pop(),
      auto ? 'Updates automatically when the muscles change · attach a file to replace it' : 'Saved image',
      auto ? '' : removeBtn);
    return;
  }
  if (a.existing && a.removed) {
    list.innerHTML = `<div class="attach-empty">Saved image will be removed when you save. <button type="button" class="attach-undo" onclick="undoRemoveAttachment('${field}')">Undo</button></div>`;
    return;
  }
  list.innerHTML = field === 'muscle_image'
    ? `<div class="attach-empty">No file attached — a muscles diagram will be generated automatically from "Muscles Worked".</div>`
    : `<div class="attach-empty">No image attached — the card shows the category icon.</div>`;
}

function openAddExercise() {
  document.getElementById('addExerciseForm').reset();
  document.getElementById('editExId').value = '';
  document.getElementById('editExDbId').value = '';
  document.getElementById('adminExModalTitle').textContent = 'Add Exercise';
  document.getElementById('adminExModalSub').textContent = 'Shows in the exercise library like the built-in ones';
  document.getElementById('deleteExBtn').style.display = 'none';
  resetAttachments();
  document.getElementById('addExerciseModal').classList.add('open');
}

function openEditExercise(id) {
  const ex = getCustomExercises().find(e => e.id === id);
  if (!ex) return;

  document.getElementById('addExerciseForm').reset();
  document.getElementById('editExId').value = ex.id;
  document.getElementById('editExDbId').value = ex._dbId;
  document.getElementById('adminExModalTitle').textContent = 'Edit Exercise';
  document.getElementById('adminExModalSub').textContent = ex.name;
  document.getElementById('deleteExBtn').style.display = 'inline-block';

  document.getElementById('addExName').value = ex.name;
  document.getElementById('addExCat').value = ex.cat || 'chest';
  document.getElementById('addExDiff').value = ex.difficulty || 'beginner';
  document.getElementById('addExSets').value = ex.sets || 3;
  document.getElementById('addExReps').value = ex.reps || '';
  document.getElementById('addExRest').value = ex.rest || '';
  document.getElementById('addExMuscles').value = ex.muscles || '';
  const desc = ex.desc === 'Custom exercise.' ? '' : (ex.desc || '');
  document.getElementById('addExDescription').value = desc;
  document.getElementById('addExDesc').value = (ex.steps || []).join('\n');

  resetAttachments({ image: ex.image, muscle_image: ex.muscle_image, muscle_image_auto: ex.muscle_image_auto });
  document.getElementById('addExerciseModal').classList.add('open');
}

function closeAddExercise() {
  document.getElementById('addExerciseModal').classList.remove('open');
}

async function saveNewExercise() {
  const editDbId = document.getElementById('editExDbId').value;
  const isEdit = editDbId !== '';

  const name = document.getElementById('addExName').value.trim();
  if (!name) { showToast('Exercise name is required.', 'error'); return; }

  const formData = new FormData();
  if (isEdit) formData.append('id', editDbId);
  formData.append('name', name);
  formData.append('category', document.getElementById('addExCat').value);
  formData.append('difficulty', document.getElementById('addExDiff').value);
  formData.append('muscles', document.getElementById('addExMuscles').value.trim());
  formData.append('sets', parseInt(document.getElementById('addExSets').value, 10) || 3);
  formData.append('reps', document.getElementById('addExReps').value.trim());
  formData.append('rest', document.getElementById('addExRest').value.trim());
  formData.append('description', document.getElementById('addExDescription').value.trim());
  formData.append('steps', document.getElementById('addExDesc').value);

  // Files: send new ones; tell the server which saved ones to remove.
  // (The server decides the file paths — the browser never sends a path.)
  if (attachments.image.file) formData.append('image', attachments.image.file);
  else if (attachments.image.removed) formData.append('remove_image', '1');
  if (attachments.muscle_image.file) formData.append('muscle_image', attachments.muscle_image.file);
  else if (attachments.muscle_image.removed) formData.append('remove_muscle_image', '1');

  const btn = document.getElementById('saveExBtn');
  btn.disabled = true; btn.textContent = 'Saving...';
  const data = await adminFetch('../backend/api/admin_exercises.php', { method: 'POST', body: formData });
  btn.disabled = false; btn.textContent = 'Save Exercise';
  if (!data) return;

  showToast(isEdit ? 'Exercise updated successfully!' : 'Exercise added — it now shows in the exercise library.', 'success');
  closeAddExercise();
  await fetchAdminExercises();
  renderExercisesTable();
  updateDashboardStats();
}

async function deleteCurrentExerciseFromEdit() {
  const editDbId = document.getElementById('editExDbId').value;
  if (!editDbId) return;
  if (await deleteCustomExercise(parseInt(editDbId, 10))) closeAddExercise();
}

async function deleteCustomExercise(dbId) {
  if (!confirm('Delete this exercise and its images? This cannot be undone.')) return false;
  const data = await adminFetch(`../backend/api/admin_exercises.php?id=${dbId}`, { method: 'DELETE' });
  if (!data) return false;
  showToast('Exercise and its images deleted.', 'success');
  await fetchAdminExercises();
  renderExercisesTable();
  updateDashboardStats();
  return true;
}
