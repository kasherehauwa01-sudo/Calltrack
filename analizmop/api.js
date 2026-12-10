
// Удаляем остатки прежней вкладки даже при смешивании новой статики со старым HTML в кэше.
function removeLegacyHelpTab() {
  document.querySelectorAll('[data-tab="help"], #helpView').forEach((element) => element.remove());
}

// Страница могла остаться в браузерном кэше от версии, где существовали только
// manager/admin. Внешний скрипт добавляет новую роль и в такой старый HTML.
function ensureSupervisorRoleOption() {
  const select = document.getElementById('webUserRole');
  if (!select || select.querySelector('option[value="supervisor"]')) return;
  const option = document.createElement('option');
  option.value = 'supervisor';
  option.textContent = 'Руководитель';
  const adminOption = select.querySelector('option[value="admin"]');
  select.insertBefore(option, adminOption);
}

function setEmailPasswordEditMode(editExisting) {
  const input = document.getElementById('emailPassword');
  const checkbox = document.getElementById('emailChangePassword');
  const row = document.getElementById('emailChangePasswordRow');
  if (!input || !checkbox || !row) return;
  input.value = '';
  checkbox.checked = false;
  row.hidden = !editExisting;
  input.disabled = editExisting;
}

// Старый HTML разрешал password manager подставлять основной пароль почты и
// незаметно заменять им сохранённый пароль приложения при редактировании.
function ensureEmailPasswordControl() {
  const input = document.getElementById('emailPassword');
  if (!input) return;
  input.autocomplete = 'off';
  input.setAttribute('data-1p-ignore', '');
  input.setAttribute('data-lpignore', 'true');
  let row = document.getElementById('emailChangePasswordRow');
  if (!row) {
    row = document.createElement('label');
    row.className = 'inline-check';
    row.id = 'emailChangePasswordRow';
    row.hidden = true;
    row.innerHTML = '<input id="emailChangePassword" type="checkbox" /> Изменить сохранённый пароль';
    input.closest('label')?.insertAdjacentElement('afterend', row);
  }
  const checkbox = document.getElementById('emailChangePassword');
  if (checkbox && !checkbox.dataset.bound) {
    checkbox.dataset.bound = '1';
    checkbox.addEventListener('change', () => {
      input.disabled = !checkbox.checked;
      if (checkbox.checked) input.focus(); else input.value = '';
    });
  }
  setEmailPasswordEditMode(true);
}

function repairCachedDashboardMarkup() {
  removeLegacyHelpTab();
  ensureSupervisorRoleOption();
  ensureEmailPasswordControl();
}

document.addEventListener('click', (event) => {
  if (event.target.closest('[data-email-edit]')) setTimeout(() => setEmailPasswordEditMode(true), 0);
  if (event.target.closest('#emailAddMailboxBtn')) setTimeout(() => setEmailPasswordEditMode(false), 0);
});

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', repairCachedDashboardMarkup, { once: true });
} else {
  repairCachedDashboardMarkup();
}

// Общие API-методы дашборда используются встроенным скриптом админ-панели.
window.calltrackApi = window.calltrackApi || {};
window.calltrackApi.csrfToken = '';
window.calltrackApi.withCsrf = function withCsrf(headers = {}) {
  return window.calltrackApi.csrfToken ? { ...headers, 'X-CSRF-Token': window.calltrackApi.csrfToken } : { ...headers };
};
window.calltrackApi.endpoints = Object.assign({
  calls: '/vr/calltrack/api/get_calls.php',
  clientMaxHistory: '/vr/calltrack/api/client_max_history.php',
  personalContacts: '/vr/calltrack/api/get_personal_contacts.php',
  personalContact: '/vr/calltrack/api/personal_contact.php',
  deleteCalls: '/vr/calltrack/api/delete_calls.php',
  deletePersonalContacts: '/vr/calltrack/api/delete_personal_contacts.php',
  updates: '/vr/calltrack/api/admin_updates.php',
  email: '/vr/calltrack/api/admin_email.php',
  update: '/vr/calltrack/api/update.php',
  users: '/vr/calltrack/api/get_users.php',
  clientDirectory: '/vr/calltrack/api/client_directory.php',
  testClients: '/vr/calltrack/api/test_clients.php',
  clientsCache: '/vr/calltrack/api/admin_clients_cache.php',
  userCommand: '/vr/calltrack/api/user_command.php',
  installLatestUpdate: '/vr/calltrack/api/admin_install_update.php',
  webAuth: '/vr/calltrack/api/web_auth_api.php',
  webUsers: '/vr/calltrack/api/web_users.php',
  clientSales: '/vr/calltrack/api/client_sales.php',
  saleDetail: '/vr/calltrack/api/sale_detail.php'
}, window.calltrackApi.endpoints || {});
window.calltrackApi.requestJson = async function requestJson(url, options = {}) {
  const method = String(options.method || 'GET').toUpperCase();
  const headers = new Headers(options.headers || {});
  if (!['GET', 'HEAD', 'OPTIONS'].includes(method) && window.calltrackApi.csrfToken && !headers.has('X-CSRF-Token')) {
    headers.set('X-CSRF-Token', window.calltrackApi.csrfToken);
  }
  const response = await fetch(url, { credentials: 'same-origin', ...options, headers });
  const text = await response.text();

  let payload = {};

  try {
    payload = text ? JSON.parse(text) : {};
  } catch (e) {
    console.error("BAD JSON:", text);
    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`);
    }
    throw new Error('API вернул некорректный JSON');
  }

  if (!response.ok) {
    throw new Error(payload?.message || `HTTP ${response.status}`);
  }

  if (payload && payload.status === 'error') {
    throw new Error(payload.message || 'API error');
  }

  return payload;
};

window.calltrackApi.webAuth = async function webAuth(action = 'me', data = null) {
  const endpoint = window.calltrackApi.endpoints.webAuth;
  const separator = endpoint.includes('?') ? '&' : '?';
  const needsPost = data !== null || action === 'logout';
  const payload = await window.calltrackApi.requestJson(`${endpoint}${separator}action=${encodeURIComponent(action)}`, {
    method: needsPost ? 'POST' : 'GET',
    headers: needsPost ? { 'Content-Type': 'application/json; charset=utf-8' } : {},
    body: needsPost ? JSON.stringify(data || {}) : undefined,
    credentials: 'same-origin',
    cache: 'no-store'
  });
  if (typeof payload.csrf_token === 'string') window.calltrackApi.csrfToken = payload.csrf_token;
  if (action === 'logout') window.calltrackApi.csrfToken = '';
  return payload.data || null;
};

window.calltrackApi.getWebUsers = async function getWebUsers() {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.webUsers, { credentials: 'same-origin', cache: 'no-store' });
};

window.calltrackApi.saveWebUser = async function saveWebUser(data) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.webUsers, { method: 'POST', headers: { 'Content-Type': 'application/json; charset=utf-8' }, body: JSON.stringify(data), credentials: 'same-origin' });
};

window.calltrackApi.deleteWebUser = async function deleteWebUser(id) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.webUsers, { method: 'DELETE', headers: { 'Content-Type': 'application/json; charset=utf-8' }, body: JSON.stringify({ id }), credentials: 'same-origin' });
};

window.calltrackApi.loadCalls = window.calltrackApi.loadCalls || (async function loadDashboardCalls() {
  const separator = window.calltrackApi.endpoints.calls.includes('?') ? '&' : '?';
  const baseUrl = `${window.calltrackApi.endpoints.calls}${separator}period=all&limit=0`;
  try {
    return await window.calltrackApi.requestJson(baseUrl, { cache: 'no-store' });
  } catch (error) {
    // Справочник новых менеджеров дополняет фильтры, но не должен лишать
    // пользователя самих звонков при несовместимой production-схеме.
    console.warn('Повторная загрузка звонков без справочника менеджеров:', error);
    return window.calltrackApi.requestJson(`${baseUrl}&include_managers=0`, { cache: 'no-store' });
  }
});

window.calltrackApi.testClientPhone = window.calltrackApi.testClientPhone || (async function testClientPhone(phone) {
  const endpoint = window.calltrackApi.endpoints.testClients;
  const separator = endpoint.includes('?') ? '&' : '?';
  const payload = await window.calltrackApi.requestJson(`${endpoint}${separator}phone=${encodeURIComponent(phone)}`);
  return payload.data || null;
});

window.calltrackApi.lookupClientNames = window.calltrackApi.lookupClientNames || (async function lookupClientNames(phones = [], emails = []) {
  const payload = await window.calltrackApi.requestJson(window.calltrackApi.endpoints.clientDirectory, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ phones, emails })
  });
  return { names: payload.data || {}, clients: payload.clients || {}, emailClients: payload.email_clients || {} };
});

window.calltrackApi.getClientSales = async function getClientSales(manager, dateFrom, dateTo) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.clientSales, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ manager, date_from: dateFrom, date_to: dateTo }),
    cache: 'no-store'
  });
};

const saleDetailRequests = new Map();
window.calltrackApi.getSaleDetail = function getSaleDetail(id) {
  const key = String(id);
  if (saleDetailRequests.has(key)) return saleDetailRequests.get(key);
  const endpoint = window.calltrackApi.endpoints.saleDetail;
  const separator = endpoint.includes('?') ? '&' : '?';
  const request = window.calltrackApi.requestJson(`${endpoint}${separator}id=${encodeURIComponent(id)}`, { cache: 'no-store' })
    .then((payload) => payload.data || null)
    .catch((error) => { saleDetailRequests.delete(key); throw error; });
  saleDetailRequests.set(key, request);
  return request;
};

window.calltrackApi.clientsCacheStatus = async function clientsCacheStatus() {
  const payload = await window.calltrackApi.requestJson(window.calltrackApi.endpoints.clientsCache, {
    cache: 'no-store'
  });
  return payload.data || {};
};

window.calltrackApi.refreshClientsCache = async function refreshClientsCache(mode = 'delta') {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.clientsCache, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ mode })
  });
};

window.calltrackApi.installLatestUpdateForAll = async function installLatestUpdateForAll() {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.installLatestUpdate, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: '{}'
  });
};

window.calltrackApi.getPersonalContacts = window.calltrackApi.getPersonalContacts || (async function getDashboardPersonalContacts() {
  const payload = await window.calltrackApi.requestJson(window.calltrackApi.endpoints.personalContacts);
  const rows = Array.isArray(payload.data) ? payload.data : [];
  return rows.map((row) => ({
    id_db: row.id_db || row.id || '',
    user_phone: row.user_phone || '',
    manager: row.manager || '',
    contact_phone: row.contact_phone || '',
    personal_flag: row.personal_flag ?? '',
    updated_at: row.updated_at || ''
  }));
});

window.calltrackApi.updatePersonalContactFlag = window.calltrackApi.updatePersonalContactFlag || (async function updateDashboardPersonalContactFlag(idDb, personalFlag) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.personalContact, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ id_db: idDb, personal_flag: personalFlag })
  });
});
window.calltrackApi.deletePersonalContacts = window.calltrackApi.deletePersonalContacts || (async function deleteDashboardPersonalContacts(ids) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.deletePersonalContacts, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ ids })
  });
});

window.calltrackApi.deleteCalls = window.calltrackApi.deleteCalls || (async function deleteDashboardCalls({ ids = [], call_ids = [] } = {}) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.deleteCalls, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ ids, call_ids })
  });
});

window.calltrackApi.getUpdates = window.calltrackApi.getUpdates || (async function getDashboardUpdates() {
  const payload = await window.calltrackApi.requestJson(window.calltrackApi.endpoints.updates, { credentials: 'same-origin', cache: 'no-store' });
  return Array.isArray(payload.data) ? payload.data : [];
});

window.calltrackApi.saveUpdate = window.calltrackApi.saveUpdate || (async function saveDashboardUpdate(formData) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.updates, {
    method: 'POST',
    body: formData,
    credentials: 'same-origin'
  });
});

window.calltrackApi.deleteUpdate = window.calltrackApi.deleteUpdate || (async function deleteDashboardUpdate(id) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.updates, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ action: 'delete', id }),
    credentials: 'same-origin'
  });
});

window.calltrackApi.getEmailMessages = window.calltrackApi.getEmailMessages || (async function getEmailMessages(params = {}) {
  const query = new URLSearchParams(params);
  const separator = window.calltrackApi.endpoints.email.includes('?') ? '&' : '?';
  const payload = await window.calltrackApi.requestJson(`${window.calltrackApi.endpoints.email}${query.toString() ? separator + query.toString() : ''}`, { cache: 'no-store' });
  return Array.isArray(payload.data) ? payload.data : [];
});

window.calltrackApi.getEmailSettings = window.calltrackApi.getEmailSettings || (async function getEmailSettings() {
  const separator = window.calltrackApi.endpoints.email.includes('?') ? '&' : '?';
  const payload = await window.calltrackApi.requestJson(`${window.calltrackApi.endpoints.email}${separator}action=settings`, { cache: 'no-store' });
  return Array.isArray(payload.data) ? payload.data : [];
});

window.calltrackApi.syncEmail = window.calltrackApi.syncEmail || (async function syncEmail() {
  const separator = window.calltrackApi.endpoints.email.includes('?') ? '&' : '?';
  const payload = await window.calltrackApi.requestJson(`${window.calltrackApi.endpoints.email}${separator}action=sync`, { method: 'POST', body: '{}' });
  return payload.data || { imported: 0, mailboxes: 0, errors: [] };
});

window.calltrackApi.getEmailMessage = window.calltrackApi.getEmailMessage || (async function getEmailMessage(id) {
  const separator = window.calltrackApi.endpoints.email.includes('?') ? '&' : '?';
  const payload = await window.calltrackApi.requestJson(`${window.calltrackApi.endpoints.email}${separator}action=detail&id=${encodeURIComponent(id)}`);
  return payload.data || null;
});

window.calltrackApi.saveEmailSettings = window.calltrackApi.saveEmailSettings || (async function saveEmailSettings(data) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.email, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify(data)
  });
});

window.calltrackApi.testEmailSettings = window.calltrackApi.testEmailSettings || (async function testEmailSettings(data) {
  const separator = window.calltrackApi.endpoints.email.includes('?') ? '&' : '?';
  const payload = await window.calltrackApi.requestJson(`${window.calltrackApi.endpoints.email}${separator}action=test`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify(data)
  });
  return payload.data || {};
});

window.calltrackApi.deleteEmailSettings = window.calltrackApi.deleteEmailSettings || (async function deleteEmailSettings(id) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.email, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ action: 'delete', id })
  });
});

window.calltrackApi.getUsers = window.calltrackApi.getUsers || (async function getDashboardUsers() {
  const payload = await window.calltrackApi.requestJson(window.calltrackApi.endpoints.users);
  return Array.isArray(payload.data) ? payload.data : [];
});

window.calltrackApi.sendUserCommand = window.calltrackApi.sendUserCommand || (async function sendDashboardUserCommand(userPhone, command, meta = {}) {
  return window.calltrackApi.requestJson(window.calltrackApi.endpoints.userCommand, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ user_phone: userPhone, command, ...meta })
  });
});


const API_BASE = '../api/';
const state = { rows: [], total: null, personalContacts: [], chart: null, selected: new Set(), personalContactsLoaded: false };

const $ = (id) => document.getElementById(id);
const statusEl = $('status');
const bodyEl = $('callsBody');
const deleteSelectedBtn = $('deleteSelectedBtn');
const personalContactsBodyEl = $('personalContactsBody');
const personalContactsStatusEl = $('personalContactsStatus');

function setStatus(message) { statusEl.textContent = message || ''; }
function setPersonalContactsStatus(message) { personalContactsStatusEl.textContent = message || ''; }
function esc(value) {
  return String(value ?? '').replace(/[&<>'"]/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[ch]));
}
function formatDateDisplay(value) {
  if (!value) return '';
  const raw = String(value).trim();
  const match = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!match) return raw;
  return `${match[3]}.${match[2]}.${match[1]}`;
}
function formatDateTimeDisplay(value) {
  if (!value) return '';
  const date = formatDateDisplay(value);
  const time = String(value).match(/(?:T|\s)(\d{1,2}:\d{2}(?::\d{2})?)/);
  return time ? `${date} ${time[1]}` : date;
}
function query(params) {
  const sp = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && String(value).trim() !== '') sp.set(key, String(value).trim());
  });
  return sp.toString();
}
async function requestJson(endpoint, options = {}) {
  const method = String(options.method || 'GET').toUpperCase();
  const headers = !['GET', 'HEAD', 'OPTIONS'].includes(method)
    ? window.calltrackApi.withCsrf(options.headers || {})
    : (options.headers || {});
  const response = await fetch(API_BASE + endpoint, { credentials: 'same-origin', ...options, headers });
  const text = await response.text();
  let payload;
  try { payload = text ? JSON.parse(text) : {}; } catch (error) { throw new Error(`Некорректный JSON от ${endpoint}: ${text.slice(0, 200)}`); }
  if (!response.ok || payload.status === 'error') throw new Error(payload.message || `HTTP ${response.status}`);
  return payload;
}

async function getCalls(filters) {
  const payload = await requestJson(`get_calls.php?${query(filters)}`);
  state.total = Number.isFinite(Number(payload.total)) ? Number(payload.total) : null;
  return Array.isArray(payload.data) ? payload.data : [];
}
async function getPersonalContacts() {
  const payload = await requestJson('get_personal_contacts.php');
  return Array.isArray(payload.data) ? payload.data : [];
}
async function deleteCall(idDb) {
  return requestJson('delete_call.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ id_db: idDb })
  });
}
async function deleteCalls(ids) {
  return requestJson('delete_calls.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ ids })
  });
}
async function updatePersonalContactFlag(idDb, personalFlag) {
  return requestJson('personal_contact.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ id_db: idDb, personal_flag: personalFlag })
  });
}
async function deletePersonalContacts(ids) {
  return requestJson('delete_personal_contacts.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ ids })
  });
}

function durationSec(value) {
  const n = Number(value || 0);
  return Number.isFinite(n) ? n : 0;
}
function fmtSec(sec) {
  const m = Math.floor(sec / 60), s = sec % 60;
  return `${m}:${String(s).padStart(2, '0')}`;
}
function typeKind(type) {
  const text = String(type || '').toLowerCase();
  if (text.includes('вход')) return 'incoming';
  if (text.includes('исход')) return 'outgoing';
  return 'missed';
}
function renderKpi(rows) {
  let incoming = 0, outgoing = 0, missed = 0, totalSec = 0;
  rows.forEach((row) => {
    const kind = typeKind(row.call_type);
    if (kind === 'incoming') incoming++; else if (kind === 'outgoing') outgoing++; else missed++;
    totalSec += durationSec(row.duration);
  });
  const items = [
    ['📞', rows.length, 'Всего звонков'],
    ['📥', incoming, 'Входящие'],
    ['📤', outgoing, 'Исходящие'],
    ['❌', missed, 'Пропущенные'],
    ['⏱', fmtSec(rows.length ? Math.round(totalSec / rows.length) : 0), 'Средняя длительность']
  ];
  $('kpi').innerHTML = items.map(([icon, value, label]) => `<div class="card"><div class="val">${icon} ${value}</div><div class="label">${label}</div></div>`).join('');
}
function renderChart(rows) {
  const byDay = {};
  rows.forEach((row) => { byDay[formatDateDisplay(row.call_date) || 'Без даты'] = (byDay[formatDateDisplay(row.call_date) || 'Без даты'] || 0) + 1; });
  const labels = Object.keys(byDay).sort();
  if (state.chart) state.chart.destroy();
  state.chart = new Chart($('callsByDay'), {
    type: 'line',
    data: { labels, datasets: [{ label: 'Звонки', data: labels.map((day) => byDay[day]), borderColor: '#2563eb', backgroundColor: 'rgba(37,99,235,.18)', fill: true, tension: .3 }] },
    options: { responsive: true, maintainAspectRatio: false }
  });
}
function renderTable(rows) {
  state.selected.clear();
  $('selectAll').checked = false;
  deleteSelectedBtn.disabled = true;
  bodyEl.innerHTML = rows.map((row) => `
    <tr data-id="${esc(row.id_db)}">
      <td><input type="checkbox" class="rowCheck" value="${esc(row.id_db)}" /></td>
      <td>${esc(row.id_db)}</td>
      <td>${esc(formatDateDisplay(row.call_date))}</td>
      <td>${esc(row.call_time)}</td>
      <td>${esc(row.phone)}</td>
      <td>${esc(row.call_type)}</td>
      <td>${esc(row.duration)}</td>
      <td>${esc(row.manager)}</td>
      <td>${esc(row.client)}</td>
      <td>${esc(row.comment)}</td>
      <td>${esc(row.tag)}</td>
      <td>${esc(row.reminder)}</td>
      <td>${esc(row.reminder_text)}</td>
      <td>${esc(row.call_id)}</td>
      <td>${esc(row.user_phone)}</td>
      <td><button class="danger deleteOne" data-id="${esc(row.id_db)}">Удалить</button></td>
    </tr>`).join('');
}
function render(rows) { renderKpi(rows); renderChart(rows); renderTable(rows); }
function renderPersonalContacts(rows) {
  if (!rows.length) {
    personalContactsBodyEl.innerHTML = '<tr><td colspan="6" class="empty">Нет данных</td></tr>';
    return;
  }

  personalContactsBodyEl.innerHTML = rows.map((row) => {
    const isPersonal = Number(row.personal_flag) === 1;
    return `
      <tr>
        <td>${esc(row.id_db)}</td><td>${esc(row.user_phone)}</td><td>${esc(row.manager)}</td><td>${esc(row.contact_phone)}</td>
        <td><span class="badge ${isPersonal ? 'yes' : 'no'}">${isPersonal ? 'Личный' : 'Рабочий'}</span></td>
        <td>${esc(formatDateTimeDisplay(row.updated_at))}</td>
      </tr>`;
  }).join('');
}

async function loadPersonalContacts() {
  setPersonalContactsStatus('Загрузка...');
  const rows = await getPersonalContacts();
  state.personalContacts = rows;
  state.personalContactsLoaded = true;
  renderPersonalContacts(rows);
  setPersonalContactsStatus(`Загружено: ${rows.length}`);
}

function showTab(tabName) {
  const isRegistry = tabName === 'registry';
  $('registryPanel').hidden = !isRegistry;
  $('personalContactsPanel').hidden = isRegistry;
  document.querySelectorAll('.tabBtn').forEach((button) => {
    button.classList.toggle('active', button.dataset.tab === tabName);
  });
  if (!isRegistry && !state.personalContactsLoaded) {
    loadPersonalContacts().catch((error) => { console.error(error); setPersonalContactsStatus(`Ошибка: ${error.message}`); alert(error.message); });
  }
}

async function loadData() {
  setStatus('Загрузка...');
  const rows = await getCalls({ period: $('period').value, manager: $('manager').value, phone: $('phone').value, user_phone: $('userPhone').value });
  state.rows = rows;
  render(rows);
  setStatus(state.total && state.total > rows.length ? `Всего: ${state.total}. Загружено: ${rows.length}` : `Загружено: ${rows.length}`);
}

document.addEventListener('DOMContentLoaded', () => {
  // Старый standalone-экран админки может отсутствовать на новой странице дашборда.
  if (!$('loadBtn') || !$('selectAll') || !bodyEl || !deleteSelectedBtn) return;
  document.querySelectorAll('.tabBtn').forEach((button) => {
    button.addEventListener('click', () => showTab(button.dataset.tab));
  });
  $('loadBtn').addEventListener('click', () => loadData().catch((error) => { console.error(error); setStatus(`Ошибка: ${error.message}`); alert(error.message); }));
  const loadPersonalContactsBtn = $('loadPersonalContactsBtn');
  if (loadPersonalContactsBtn) {
    loadPersonalContactsBtn.addEventListener('click', () => loadPersonalContacts().catch((error) => { console.error(error); setPersonalContactsStatus(`Ошибка: ${error.message}`); alert(error.message); }));
  }
  $('selectAll').addEventListener('change', (event) => {
    document.querySelectorAll('.rowCheck').forEach((checkbox) => {
      checkbox.checked = event.target.checked;
      if (checkbox.checked) state.selected.add(checkbox.value); else state.selected.delete(checkbox.value);
    });
    deleteSelectedBtn.disabled = state.selected.size === 0;
  });
  bodyEl.addEventListener('change', (event) => {
    if (!event.target.classList.contains('rowCheck')) return;
    if (event.target.checked) state.selected.add(event.target.value); else state.selected.delete(event.target.value);
    deleteSelectedBtn.disabled = state.selected.size === 0;
  });
  bodyEl.addEventListener('click', async (event) => {
    if (!event.target.classList.contains('deleteOne')) return;
    const id = event.target.dataset.id;
    if (!confirm(`Удалить звонок #${id}?`)) return;
    await deleteCall(id);
    await loadData();
  });
  deleteSelectedBtn.addEventListener('click', async () => {
    const ids = Array.from(state.selected);
    if (!ids.length || !confirm(`Удалить выбранные звонки: ${ids.length}?`)) return;
    await deleteCalls(ids);
    await loadData();
  });
  loadData().catch((error) => { console.error(error); setStatus(`Ошибка: ${error.message}`); });
});

// Aggregate-only history; ownership is derived from the persisted interaction by the server.
window.calltrackApi.loadClientMaxHistory = async function loadClientMaxHistory(reference, range = {}) {
  const payload = await window.calltrackApi.requestJson(window.calltrackApi.endpoints.clientMaxHistory, {
    method: 'POST', headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({sales_client_key:reference.sales_client_key || undefined, client_id: reference.client_id || undefined, call_id: reference.call_id || undefined, email_id: reference.email_id || undefined, ...range})
  });
  return Array.isArray(payload.data) ? payload.data : [];
};

window.calltrackApi.loadClientMaxTimeline = async function loadClientMaxTimeline(manager, from, to) {
  const payload = await window.calltrackApi.requestJson('/vr/calltrack/api/client_max_timeline.php', {
    method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({manager,from,to})
  });
  return Array.isArray(payload.data) ? payload.data : [];
};

window.calltrackApi.loadClients = async function loadClients(params,options={}) {
  return window.calltrackApi.requestJson('/vr/calltrack/api/clients_list.php?'+new URLSearchParams(params),{cache:'no-store',signal:options.signal});
};
window.calltrackApi.loadClientEvents = async function loadClientEvents(clientId) {
  return window.calltrackApi.requestJson('/vr/calltrack/api/client_events.php',{
    method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(typeof clientId==='object'?clientId:{client_id:clientId})
  });
};
