/* Frontend controller for Phone Screen Inventory & Telegram Bot Web Dashboard */

(() => {
  'use strict';

  const state = {
    settings: {
      bot_token: '',
      channel_id: '',
      shop_name: 'متجر شاشات الهواتف',
      contact_phone: '',
      currency: 'دج',
      welcome_message: '',
      auto_start_bot: true,
      admin_chat_id: '',
    },
    screens: [],
    orders: [],
    invoices: [],
    sales: [],
    brands: [],
    constants: {
      quality_options: [],
      brand_suggestions: [],
      order_status_labels: {},
      invoice_type_labels: {},
    },
    selectedScreenId: null,
    selectedOrderId: null,
    selectedInvoiceId: null,
    viewingInvoiceId: null,
    invoiceLines: [],
    lastPendingCount: null,
    isAdmin: true,
    debts: [],
    lowStock: [],
    scanStream: null,
    scanTimer: null,
    autoStartTried: false,
  };

  const $ = (id) => document.getElementById(id);

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatPrice(val, currency = state.settings.currency || 'دج') {
    const num = Number(val) || 0;
    return `${num.toLocaleString('en-US')} ${currency}`.trim();
  }

  function showToast(message, type = 'info') {
    const container = $('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.textContent = message;
    container.appendChild(toast);
    setTimeout(() => {
      toast.remove();
    }, 3600);
  }

  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  async function apiGet(action, params = {}) {
    const qs = new URLSearchParams({ action, ...params });
    const res = await fetch(`api.php?${qs.toString()}`, { cache: 'no-store' });
    const data = await res.json();
    if (res.status === 401 || data.auth_required) {
      window.location.href = 'login.php';
      throw new Error(data.error || 'يلزم تسجيل الدخول');
    }
    if (!res.ok || !data.ok) {
      throw new Error(data.error || 'حدث خطأ في الاتصال بالخادم');
    }
    return data;
  }

  async function apiPost(action, body = {}) {
    const res = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json; charset=utf-8',
        'X-CSRF-Token': getCsrfToken(),
      },
      body: JSON.stringify(body),
    });
    const data = await res.json();
    if (res.status === 401 || data.auth_required) {
      window.location.href = 'login.php';
      throw new Error(data.error || 'يلزم تسجيل الدخول');
    }
    if (!res.ok || !data.ok) {
      throw new Error(data.error || 'حدث خطأ أثناء تنفيذ العملية');
    }
    return data;
  }

  // --- Modals ---
  function openModal(id) {
    $(id).classList.add('open');
  }

  function closeModal(id) {
    $(id).classList.remove('open');
  }

  document.querySelectorAll('[data-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => closeModal(btn.getAttribute('data-close-modal')));
  });

  document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
    backdrop.addEventListener('click', (e) => {
      if (e.target === backdrop) {
        backdrop.classList.remove('open');
      }
    });
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.modal-backdrop.open').forEach((m) => m.classList.remove('open'));
    }
  });

  // --- Tabs ---
  document.querySelectorAll('.tab-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      const target = btn.getAttribute('data-tab');
      document.querySelectorAll('.tab-btn').forEach((b) => b.classList.remove('active'));
      document.querySelectorAll('.tab-panel').forEach((p) => p.classList.remove('active'));
      btn.classList.add('active');
      $(`tab-${target}`).classList.add('active');
      onTabActivated(target);
    });
  });

  // --- Render Helpers ---
  function renderStats(stats) {
    if (!stats) return;
    $('stat-total-skus').textContent = stats.total_skus ?? 0;
    $('stat-available').textContent = stats.available_skus ?? 0;
    $('stat-out').textContent = stats.out_of_stock_skus ?? 0;
    $('stat-units').textContent = stats.total_units ?? 0;
  }

  function renderBotRuntime(rt) {
    if (!rt) return;
    const running = !!rt.running;
    const label = rt.status_label || (running ? 'متصل' : 'متوقف');
    const statBot = $('stat-bot');
    statBot.textContent = label;
    statBot.className = `stat-value ${running ? 'status-running' : 'status-stopped'}`;

    $('btn-start-bot').disabled = running;
    $('btn-stop-bot').disabled = !running;
    $('bot-detail-lbl').textContent = running
      ? `الحالة الحالية: ${label}`
      : 'الحالة: متوقف — اضغط تشغيل ليبدأ البوت بالرد على استفسارات الزبائن.';
  }

  function renderBrandsDropdown(brands) {
    state.brands = brands || [];
    const sel = $('inv-brand-filter');
    const current = sel.value;
    sel.innerHTML = '<option value="">كل الماركات</option>';
    state.brands.forEach((b) => {
      const opt = document.createElement('option');
      opt.value = b;
      opt.textContent = b;
      sel.appendChild(opt);
    });
    if (state.brands.includes(current)) {
      sel.value = current;
    }
  }

  function renderInventoryTable() {
    const tbody = $('inventory-tbody');
    if (!state.screens.length) {
      renderLowStockBanner();
      tbody.innerHTML = '<tr><td colspan="9" class="text-center" style="color:var(--text-muted); padding:24px;">لا توجد شاشات مطابقة للبحث حالياً.</td></tr>';
      return;
    }

    renderLowStockBanner();
    renderDebtScreenOptions();
    tbody.innerHTML = state.screens
      .map((item) => {
        const selected = item.id === state.selectedScreenId ? 'selected-row' : '';
        const statusBadge = item.is_available
          ? '<span class="badge badge-avail">✅ متوفرة</span>'
          : '<span class="badge badge-out">❌ غير متوفرة</span>';
        return `
          <tr class="${selected}" data-screen-id="${item.id}">
            <td class="text-center">${item.id}</td>
            <td>${item.image_path ? `<img class="screen-thumb" src="${escapeHtml(item.image_path)}" alt="" loading="lazy" />` : ''}<strong>${escapeHtml(item.brand)}</strong></td>
            <td>${escapeHtml(item.model)}</td>
            <td>${escapeHtml(item.quality)}</td>
            <td class="text-center nowrap"><strong>${escapeHtml(formatPrice(item.price_dzd))}</strong></td>
            <td class="text-center"><strong>${item.quantity}</strong></td>
            <td class="text-center">${statusBadge}</td>
            <td>${escapeHtml(item.notes)}</td>
            <td class="text-center nowrap">
              <div class="row-actions">
                <button type="button" class="btn btn-sm btn-warning" data-row-sell="${item.id}" title="بيع قطعة (-1)">-1</button>
                <button type="button" class="btn btn-sm btn-secondary" data-row-restock="${item.id}" title="زيادة قطعة (+1)">+1</button>
                <button type="button" class="btn btn-sm" data-row-edit="${item.id}" title="تعديل">✏️</button>
                <button type="button" class="btn btn-sm" data-row-img="${item.id}" title="صورة الشاشة">🖼</button>
                <button type="button" class="btn btn-sm" data-row-label="${item.id}" title="ملصق QR">🏷</button>
                <button type="button" class="btn btn-sm admin-only" data-row-pub="${item.id}" title="نشر في القناة">📢</button>
                <button type="button" class="btn btn-sm btn-success admin-only" data-row-bcast="${item.id}" title="إرسال للمشتركين">📣</button>
                <button type="button" class="btn btn-sm btn-danger admin-only" data-row-del="${item.id}" title="حذف">🗑</button>
              </div>
            </td>
          </tr>
        `;
      })
      .join('');
  }

  function renderLowStockBanner() {
    const box = $('low-stock-banner');
    if (!box) return;
    const thr = Number(state.settings.low_stock_threshold ?? 2);
    const unfiltered = !$('inv-search').value && !$('inv-brand-filter').value && !$('inv-only-avail').checked;
    if (unfiltered) {
      state.lowStock = state.screens.filter((s) => Number(s.quantity) <= thr);
    }
    if (!state.lowStock.length) {
      box.hidden = true;
      box.innerHTML = '';
      return;
    }
    const items = state.lowStock
      .slice(0, 12)
      .map((s) => `${Number(s.quantity) === 0 ? '🔴' : '🟠'} ${escapeHtml(s.display_name)} (${Number(s.quantity) === 0 ? 'نفدت' : s.quantity})`)
      .join(' &nbsp;•&nbsp; ');
    box.innerHTML = `⚠️ <strong>مخزون منخفض (${state.lowStock.length}):</strong> ${items}`;
    box.hidden = false;
  }

  function renderDebtScreenOptions() {
    const sel = $('debt-screen');
    if (!sel) return;
    const current = sel.value;
    sel.innerHTML = '<option value="">— دين بدون شاشة —</option>' + state.screens
      .filter((s) => Number(s.quantity) > 0)
      .map((s) => `<option value="${s.id}">${escapeHtml(s.display_name)} — ${escapeHtml(s.quality)} (${s.quantity})</option>`)
      .join('');
    sel.value = current;
  }

  function renderPendingOrdersBadge(count) {
    const btn = $('tab-btn-orders');
    btn.textContent = count > 0 ? `🛒 الطلبات (${count})` : '🛒 الطلبات';
    state.lastPendingCount = count;
  }

  function renderOrdersTable() {
    const tbody = $('orders-tbody');
    if (!state.orders.length) {
      tbody.innerHTML = '<tr><td colspan="10" class="text-center" style="color:var(--text-muted); padding:24px;">لا توجد طلبات حالياً.</td></tr>';
      return;
    }

    tbody.innerHTML = state.orders
      .map((order) => {
        const selected = order.id === state.selectedOrderId ? 'selected-row' : '';
        const customerDisplay = order.customer_username
          ? `@${order.customer_username}`
          : (order.customer_name || String(order.customer_chat_id));
        const badgeClass = `badge-${order.status}`;
        return `
          <tr class="${selected}" data-order-id="${order.id}">
            <td class="text-center"><strong>#${order.id}</strong></td>
            <td class="text-center nowrap">${escapeHtml(order.created_at)}</td>
            <td><strong>${escapeHtml(order.screen_name)}</strong></td>
            <td>${escapeHtml(order.quality)}</td>
            <td class="text-center nowrap">${escapeHtml(formatPrice(order.price_dzd))}</td>
            <td>${escapeHtml(customerDisplay)}</td>
            <td class="text-center nowrap">${escapeHtml(order.customer_phone)}</td>
            <td>${escapeHtml(order.customer_address || '—')}</td>
            <td class="text-center"><span class="badge ${badgeClass}">${escapeHtml(order.status_label)}</span></td>
            <td class="text-center nowrap">
              <div class="row-actions">
                <button type="button" class="btn btn-sm btn-success" data-ord-status="confirmed" data-ord-id="${order.id}" title="تأكيد">✅</button>
                <button type="button" class="btn btn-sm" data-ord-status="delivered" data-ord-id="${order.id}" title="تم التسليم">📦</button>
                <button type="button" class="btn btn-sm btn-warning" data-ord-status="cancelled" data-ord-id="${order.id}" title="إلغاء">❌</button>
                <button type="button" class="btn btn-sm btn-danger" data-ord-del="${order.id}" title="حذف">🗑</button>
              </div>
            </td>
          </tr>
        `;
      })
      .join('');
  }

  function renderProfitStats(pstats) {
    if (!pstats) return;
    $('prof-sales').textContent = formatPrice(pstats.total_sales_revenue);
    const realizedEl = $('prof-realized');
    realizedEl.textContent = formatPrice(pstats.total_realized_profit);
    realizedEl.className = `stat-value ${pstats.total_realized_profit >= 0 ? 'profit-positive' : 'profit-negative'}`;
    $('prof-purchases').textContent = formatPrice(pstats.total_purchases);
    $('prof-expected').textContent = formatPrice(pstats.inventory_expected_profit);
  }

  function renderInvoicesTable() {
    const tbody = $('invoices-tbody');
    if (!state.invoices.length) {
      tbody.innerHTML = '<tr><td colspan="9" class="text-center" style="color:var(--text-muted); padding:24px;">لا توجد فواتير مسجلة حالياً.</td></tr>';
      return;
    }

    tbody.innerHTML = state.invoices
      .map((inv) => {
        const selected = inv.id === state.selectedInvoiceId ? 'selected-row' : '';
        const itemCount = (inv.items || []).reduce((acc, it) => acc + (Number(it.quantity) || 0), 0);
        const isSale = inv.invoice_type === 'sale';
        const profitHtml = isSale
          ? `<span class="badge ${inv.total_profit_dzd >= 0 ? 'badge-avail' : 'badge-out'}">${escapeHtml(formatPrice(inv.total_profit_dzd))}</span>`
          : '—';
        return `
          <tr class="${selected}" data-invoice-id="${inv.id}">
            <td class="text-center"><strong>${escapeHtml(inv.invoice_number)}</strong></td>
            <td class="text-center nowrap">${escapeHtml(inv.created_at)}</td>
            <td class="text-center">${escapeHtml(inv.type_label)}</td>
            <td>${escapeHtml(inv.party_name)}</td>
            <td class="text-center nowrap">${escapeHtml(inv.party_phone || '—')}</td>
            <td class="text-center">${itemCount}</td>
            <td class="text-center nowrap"><strong>${escapeHtml(formatPrice(inv.total_amount_dzd))}</strong></td>
            <td class="text-center nowrap">${profitHtml}</td>
            <td class="text-center nowrap">
              <div class="row-actions">
                <button type="button" class="btn btn-sm btn-secondary" data-inv-view="${inv.id}" title="عرض وطباعة">👁</button>
                <button type="button" class="btn btn-sm btn-success" data-inv-broadcast="${inv.id}" title="إرسال مدخلات الفاتورة للمشتركين كسلع جديدة">📣</button>
                <button type="button" class="btn btn-sm btn-danger" data-inv-del="${inv.id}" title="حذف">🗑</button>
              </div>
            </td>
          </tr>
        `;
      })
      .join('');
  }

  function renderSalesTable() {
    const tbody = $('sales-tbody');
    if (!state.sales.length) {
      tbody.innerHTML = '<tr><td colspan="8" class="text-center" style="color:var(--text-muted); padding:20px;">لا توجد مبيعات مسجلة بعد.</td></tr>';
      return;
    }

    const sourceLabels = { direct: 'بيع مباشر (-1)', invoice: 'فاتورة بيع', order: 'طلب زبون' };
    tbody.innerHTML = state.sales
      .slice(0, 50)
      .map((s) => `
        <tr>
          <td class="text-center">${s.id}</td>
          <td class="text-center nowrap">${escapeHtml(s.created_at)}</td>
          <td>${escapeHtml(s.screen_name)}</td>
          <td class="text-center">${s.quantity}</td>
          <td class="text-center nowrap">${escapeHtml(formatPrice(s.unit_cost_dzd))}</td>
          <td class="text-center nowrap">${escapeHtml(formatPrice(s.unit_price_dzd))}</td>
          <td class="text-center nowrap"><span class="badge ${s.profit_dzd >= 0 ? 'badge-avail' : 'badge-out'}">${escapeHtml(formatPrice(s.profit_dzd))}</span></td>
          <td class="text-center">${escapeHtml(sourceLabels[s.source] || s.source)}</td>
        </tr>
      `)
      .join('');
  }

  function renderLogs(logs) {
    const box = $('bot-log-view');
    if (!logs || !logs.length) {
      box.textContent = 'سيظهر هنا سجل استفسارات الزبائن ومنشورات القناة...';
      return;
    }
    const atBottom = box.scrollHeight - box.scrollTop <= box.clientHeight + 25;
    box.textContent = logs.map((l) => `[${l.created_at}] ${l.message}`).join('\n');
    if (atBottom) {
      box.scrollTop = box.scrollHeight;
    }
  }

  function renderSettingsForm(s) {
    state.settings = s;
    $('set-bot-token').value = s.bot_token || '';
    $('set-channel-id').value = s.channel_id || '';
    $('set-admin-chat-id').value = s.admin_chat_id || '';
    $('set-shop-name').value = s.shop_name || 'متجر شاشات الهواتف';
    $('set-contact-phone').value = s.contact_phone || '';
    $('set-currency').value = s.currency || 'دج';
    $('set-welcome-msg').value = s.welcome_message || '';
    $('set-auto-start').checked = !!s.auto_start_bot;
    $('set-low-stock').value = s.low_stock_threshold ?? 2;
    $('set-notify-customer').checked = s.notify_customer !== false;
    $('set-daily-backup').checked = s.daily_backup !== false;
    $('header-shop-name').textContent = `نظام إدارة وبيع شاشات الهواتف — ${s.shop_name || 'متجر شاشات الهواتف'}`;
    document.title = `نظام إدارة وبيع شاشات الهواتف — ${s.shop_name || 'متجر شاشات الهواتف'}`;
  }

  function populateDatalists() {
    const brandList = $('brand-datalist');
    brandList.innerHTML = (state.constants.brand_suggestions || [])
      .map((b) => `<option value="${escapeHtml(b)}"></option>`)
      .join('');
    const qualList = $('quality-datalist');
    qualList.innerHTML = (state.constants.quality_options || [])
      .map((q) => `<option value="${escapeHtml(q)}"></option>`)
      .join('');
  }

  function renderAuthAndUsers(auth, users = []) {
    if (!auth) return;
    state.lastAuth = auth;
    const lbl = $('auth-status-lbl');
    const cur = auth.current_user || {};
    const headerBadge = $('header-user-badge');
    if (headerBadge && cur.username) {
      headerBadge.textContent = `👤 ${cur.display_name || cur.username}`;
    }

    const accFields = [$('acc-username'), $('acc-display-name'), $('acc-new-password'), $('acc-confirm-password'), $('btn-save-account')];
    if (auth.env_auth) {
      lbl.innerHTML = '✅ الحماية مفعّلة عبر متغير البيئة <code>APP_ADMIN_PASSWORD</code> على الاستضافة.';
      accFields.forEach((el) => { if (el) el.disabled = true; });
    } else {
      lbl.textContent = `✅ مسجل الدخول بالحساب: ${cur.username || ''} (${cur.role === 'staff' ? 'موظف' : 'مدير'}).`;
      accFields.forEach((el) => { if (el) el.disabled = false; });
      $('acc-username').value = cur.username || '';
      $('acc-display-name').value = cur.display_name || '';
    }

    const tbody = $('users-tbody');
    if (!tbody) return;
    if (!users.length) {
      tbody.innerHTML = '<tr><td colspan="5" class="text-center" style="color:var(--text-muted); padding:16px;">لا توجد حسابات مسجلة في قاعدة البيانات.</td></tr>';
      return;
    }
    tbody.innerHTML = users
      .map((u) => {
        const isMe = cur.id && Number(cur.id) === Number(u.id);
        const roleLabel = u.role === 'staff' ? 'موظف' : 'مدير';
        const delBtn = isMe || users.length <= 1
          ? '<span style="color:var(--text-muted); font-size:12px;">الحساب الحالي</span>'
          : `<button type="button" class="btn btn-sm btn-danger" data-del-user="${u.id}">🗑 حذف</button>`;
        return `
          <tr>
            <td><strong>${escapeHtml(u.username)}</strong></td>
            <td>${escapeHtml(u.display_name || '—')}</td>
            <td class="text-center"><span class="badge ${u.role === 'staff' ? 'badge-pending' : 'badge-avail'}">${roleLabel}</span></td>
            <td class="text-center nowrap">${escapeHtml(u.last_login_at || '—')}</td>
            <td class="text-center">${delBtn}</td>
          </tr>
        `;
      })
      .join('');
  }

  function renderHostingReport(env) {
    if (!env) return;
    const box = $('hosting-status-box');
    const exts = env.extensions || {};
    const extItems = Object.entries(exts)
      .map(([name, ok]) => `${ok ? '✅' : '❌'} <code>${escapeHtml(name)}</code>`)
      .join(' &nbsp;|&nbsp; ');
    const bgLine = env.background_exec_supported
      ? '✅ تشغيل البوت بالخلفية مدعوم مباشرة من لوحة التحكم.'
      : '⚠️ التشغيل المباشر بالخلفية معطّل في الاستضافة — استخدم مهمة مجدولة (Cron Job) كل دقيقة.';

    box.innerHTML = `
      <div>• إصدار PHP: <strong>${escapeHtml(env.php_version)}</strong> ${env.php_ok ? '✅' : '❌ (يتطلب 8.1+)'}</div>
      <div>• الإضافات المطلوبة: ${extItems}</div>
      <div>• قاعدة البيانات (<code>${escapeHtml(env.db_path)}</code>): ${env.db_writable ? '✅ قابلة للكتابة' : '❌ غير قابلة للكتابة (تحقق من صلاحيات المجلد)'}</div>
      <div>• تشغيل البوت: ${bgLine}</div>
      <div style="margin-top:6px;">• أمر <strong>Cron Job</strong> (للاستضافات المشتركة كل دقيقة <code>* * * * *</code>):<br/>
        <code style="display:inline-block; margin-top:4px; background:#f1f5f9; padding:4px 8px; border-radius:6px; direction:ltr;">${escapeHtml(env.cron_command || '')}</code>
      </div>
    `;
  }

  // --- Data Loaders ---
  async function loadBootstrap() {
    const data = await apiGet('bootstrap', {
      search: $('inv-search').value,
      only_available: $('inv-only-avail').checked ? '1' : '0',
      brand: $('inv-brand-filter').value,
      order_status: $('order-status-filter').value,
      invoice_type: $('invoice-type-filter').value,
    });
    state.constants = data.constants || state.constants;
    state.isAdmin = ((data.auth && data.auth.current_user && data.auth.current_user.role) || 'admin') !== 'staff';
    document.body.classList.toggle('role-staff', !state.isAdmin);
    populateDatalists();
    renderSettingsForm(data.settings);
    renderAuthAndUsers(data.auth, data.users || []);
    renderHostingReport(data.environment);
    renderStats(data.stats);
    renderProfitStats(data.profit_stats);
    renderBrandsDropdown(data.brands);
    renderBotRuntime(data.bot_runtime);
    renderPendingOrdersBadge(data.pending_orders_count);
    $('sub-count-lbl').textContent = `المشتركون المسجلون في البوت: ${data.subscriber_count}`;

    state.screens = data.screens || [];
    state.orders = data.orders || [];
    state.invoices = data.invoices || [];
    state.sales = data.sales || [];
    state.debts = data.debts || [];
    renderDebts(data.debt_stats);
    state.lowStock = data.low_stock || [];

    renderInventoryTable();
    renderOrdersTable();
    renderInvoicesTable();
    renderSalesTable();
    renderLogs(data.logs || []);

    if (
      !state.autoStartTried &&
      data.settings.auto_start_bot &&
      data.settings.bot_token &&
      !data.bot_runtime.running
    ) {
      state.autoStartTried = true;
      try {
        const res = await apiPost('bot_start', {});
        renderBotRuntime(res.bot_runtime);
      } catch (_err) {
        // Ignore silent auto-start failure
      }
    }
  }

  async function refreshInventory() {
    const data = await apiGet('screens', {
      search: $('inv-search').value,
      only_available: $('inv-only-avail').checked ? '1' : '0',
      brand: $('inv-brand-filter').value,
    });
    state.screens = data.screens || [];
    renderBrandsDropdown(data.brands);
    renderStats(data.stats);
    renderInventoryTable();
  }

  async function refreshOrders() {
    const data = await apiGet('orders', { status: $('order-status-filter').value });
    state.orders = data.orders || [];
    renderPendingOrdersBadge(data.pending_orders_count);
    renderOrdersTable();
  }

  async function refreshInvoicesAndProfits() {
    if (!state.isAdmin) return;
    const [invData, salesData] = await Promise.all([
      apiGet('invoices', { type: $('invoice-type-filter').value }),
      apiGet('sales'),
    ]);
    state.invoices = invData.invoices || [];
    state.sales = salesData.sales || [];
    renderProfitStats(invData.profit_stats);
    renderInvoicesTable();
    renderSalesTable();
  }

  // --- Inventory Actions ---
  function updateScreenProfitPreview() {
    const cost = Number($('scr-cost').value) || 0;
    const price = Number($('scr-price').value) || 0;
    const profit = price - cost;
    const el = $('scr-profit-preview');
    el.textContent = formatPrice(profit);
    el.style.color = profit >= 0 ? 'var(--success)' : 'var(--danger)';
  }

  $('scr-cost').addEventListener('input', updateScreenProfitPreview);
  $('scr-price').addEventListener('input', updateScreenProfitPreview);

  function openAddScreenModal() {
    $('screen-modal-title').textContent = 'إضافة شاشة جديدة';
    $('scr-id').value = '';
    $('scr-brand').value = 'Samsung';
    $('scr-model').value = '';
    $('scr-quality').value = (state.constants.quality_options && state.constants.quality_options[0]) || 'أصلي (Original)';
    $('scr-cost').value = 0;
    $('scr-price').value = 0;
    $('scr-qty').value = 1;
    $('scr-notes').value = '';
    updateScreenProfitPreview();
    openModal('screen-modal');
    $('scr-model').focus();
  }

  function openEditScreenModal(screenId) {
    const item = state.screens.find((s) => s.id === screenId);
    if (!item) {
      showToast('يرجى تحديد شاشة من الجدول أولاً.', 'info');
      return;
    }
    $('screen-modal-title').textContent = 'تعديل شاشة';
    $('scr-id').value = item.id;
    $('scr-brand').value = item.brand;
    $('scr-model').value = item.model;
    $('scr-quality').value = item.quality;
    $('scr-cost').value = item.cost_dzd;
    $('scr-price').value = item.price_dzd;
    $('scr-qty').value = item.quantity;
    $('scr-notes').value = item.notes || '';
    updateScreenProfitPreview();
    openModal('screen-modal');
  }

  $('screen-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const id = $('scr-id').value.trim();
    const payload = {
      brand: $('scr-brand').value.trim(),
      model: $('scr-model').value.trim(),
      quality: $('scr-quality').value.trim(),
      cost_dzd: Number($('scr-cost').value) || 0,
      price_dzd: Number($('scr-price').value) || 0,
      quantity: Number($('scr-qty').value) || 0,
      notes: $('scr-notes').value.trim(),
    };
    try {
      if (id) {
        await apiPost('update_screen', { id: Number(id), ...payload });
        showToast('تم تحديث الشاشة بنجاح.', 'success');
      } else {
        await apiPost('add_screen', payload);
        showToast('تمت إضافة الشاشة بنجاح.', 'success');
      }
      closeModal('screen-modal');
      await Promise.all([refreshInventory(), refreshInvoicesAndProfits()]);
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  async function adjustScreenQty(screenId, delta) {
    if (!screenId) {
      showToast('يرجى تحديد شاشة من الجدول أولاً.', 'info');
      return;
    }
    try {
      const data = await apiPost('adjust_qty', { id: screenId, delta });
      renderStats(data.stats);
      renderProfitStats(data.profit_stats);
      await Promise.all([refreshInventory(), refreshInvoicesAndProfits()]);
      showToast(delta < 0 ? 'تم تسجيل بيع قطعة (-1).' : 'تمت زيادة الكمية (+1).', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  async function deleteScreen(screenId) {
    if (!screenId) {
      showToast('يرجى تحديد شاشة من الجدول أولاً.', 'info');
      return;
    }
    if (!confirm('هل أنت متأكد من حذف هذه الشاشة من المخزون؟')) return;
    try {
      await apiPost('delete_screen', { id: screenId });
      if (state.selectedScreenId === screenId) state.selectedScreenId = null;
      await Promise.all([refreshInventory(), refreshInvoicesAndProfits()]);
      showToast('تم حذف الشاشة.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  async function publishScreen(screenId) {
    if (!screenId) {
      showToast('يرجى تحديد شاشة لنشرها في القناة.', 'info');
      return;
    }
    try {
      const res = await apiPost('publish_screen', { screen_id: screenId });
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  async function broadcastScreen(screenId) {
    if (!screenId) {
      showToast('يرجى تحديد شاشة لإرسالها إلى المشتركين.', 'info');
      return;
    }
    try {
      const res = await apiPost('broadcast_screen', { screen_id: screenId, include_channel: false });
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  // Inventory table & toolbar events
  $('inv-search').addEventListener('input', refreshInventory);
  $('inv-brand-filter').addEventListener('change', refreshInventory);
  $('inv-only-avail').addEventListener('change', refreshInventory);

  $('btn-add-screen').addEventListener('click', openAddScreenModal);
  $('btn-edit-selected').addEventListener('click', () => openEditScreenModal(state.selectedScreenId));
  $('btn-sell-selected').addEventListener('click', () => adjustScreenQty(state.selectedScreenId, -1));
  $('btn-restock-selected').addEventListener('click', () => adjustScreenQty(state.selectedScreenId, 1));
  $('btn-publish-selected').addEventListener('click', () => publishScreen(state.selectedScreenId));
  $('btn-broadcast-selected').addEventListener('click', () => broadcastScreen(state.selectedScreenId));
  $('btn-delete-selected').addEventListener('click', () => deleteScreen(state.selectedScreenId));

  $('inventory-tbody').addEventListener('click', (e) => {
    const target = e.target.closest('button');
    if (target) {
      if (target.dataset.rowSell) return adjustScreenQty(Number(target.dataset.rowSell), -1);
      if (target.dataset.rowRestock) return adjustScreenQty(Number(target.dataset.rowRestock), 1);
      if (target.dataset.rowEdit) return openEditScreenModal(Number(target.dataset.rowEdit));
      if (target.dataset.rowPub) return publishScreen(Number(target.dataset.rowPub));
      if (target.dataset.rowBcast) return broadcastScreen(Number(target.dataset.rowBcast));
      if (target.dataset.rowDel) return deleteScreen(Number(target.dataset.rowDel));
      if (target.dataset.rowImg) return pickImageFor(Number(target.dataset.rowImg));
      if (target.dataset.rowLabel) return window.open(`label.php?id=${Number(target.dataset.rowLabel)}`, '_blank');
    }
    const row = e.target.closest('tr[data-screen-id]');
    if (row) {
      state.selectedScreenId = Number(row.dataset.screenId);
      renderInventoryTable();
    }
  });

  $('inventory-tbody').addEventListener('dblclick', (e) => {
    if (e.target.closest('button')) return;
    const row = e.target.closest('tr[data-screen-id]');
    if (row) {
      openEditScreenModal(Number(row.dataset.screenId));
    }
  });

  // --- Orders Actions ---
  async function updateOrderStatus(orderId, status) {
    if (!orderId) {
      showToast('يرجى تحديد طلب من الجدول أولاً.', 'info');
      return;
    }
    try {
      const res = await apiPost('update_order_status', { id: orderId, status });
      renderPendingOrdersBadge(res.pending_orders_count);
      renderStats(res.stats);
      renderProfitStats(res.profit_stats);
      await refreshOrders();
      await Promise.all([refreshInventory(), refreshInvoicesAndProfits()]);
      showToast('تم تحديث حالة الطلب.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  async function deleteOrder(orderId) {
    if (!orderId) {
      showToast('يرجى تحديد طلب لحذفه.', 'info');
      return;
    }
    if (!confirm(`هل أنت متأكد من حذف الطلب #${orderId}؟`)) return;
    try {
      await apiPost('delete_order', { id: orderId });
      if (state.selectedOrderId === orderId) state.selectedOrderId = null;
      await refreshOrders();
      showToast('تم حذف الطلب.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  $('order-status-filter').addEventListener('change', refreshOrders);
  $('btn-refresh-orders').addEventListener('click', refreshOrders);
  $('btn-order-confirm').addEventListener('click', () => updateOrderStatus(state.selectedOrderId, 'confirmed'));
  $('btn-order-deliver').addEventListener('click', () => updateOrderStatus(state.selectedOrderId, 'delivered'));
  $('btn-order-cancel').addEventListener('click', () => updateOrderStatus(state.selectedOrderId, 'cancelled'));
  $('btn-order-delete').addEventListener('click', () => deleteOrder(state.selectedOrderId));

  $('orders-tbody').addEventListener('click', (e) => {
    const btn = e.target.closest('button');
    if (btn) {
      if (btn.dataset.ordStatus) return updateOrderStatus(Number(btn.dataset.ordId), btn.dataset.ordStatus);
      if (btn.dataset.ordDel) return deleteOrder(Number(btn.dataset.ordDel));
    }
    const row = e.target.closest('tr[data-order-id]');
    if (row) {
      state.selectedOrderId = Number(row.dataset.orderId);
      renderOrdersTable();
    }
  });

  // --- Invoices Actions ---
  function renderInvoiceLines() {
    const invType = $('inv-type').value;
    const tbody = $('inv-lines-tbody');
    tbody.innerHTML = state.invoiceLines
      .map((line, idx) => {
        const sub = invType === 'sale' ? line.unit_price_dzd * line.quantity : line.unit_cost_dzd * line.quantity;
        return `
          <tr>
            <td>${escapeHtml(line.screen_name)}</td>
            <td>${escapeHtml(line.quality || '—')}</td>
            <td class="text-center">${line.quantity}</td>
            <td class="text-center">${escapeHtml(formatPrice(line.unit_cost_dzd))}</td>
            <td class="text-center">${escapeHtml(formatPrice(line.unit_price_dzd))}</td>
            <td class="text-center"><strong>${escapeHtml(formatPrice(sub))}</strong></td>
            <td class="text-center">
              <button type="button" class="btn btn-sm btn-danger" data-remove-line="${idx}">🗑</button>
            </td>
          </tr>
        `;
      })
      .join('');

    if (invType === 'sale') {
      const total = state.invoiceLines.reduce((s, l) => s + l.unit_price_dzd * l.quantity, 0);
      const profit = state.invoiceLines.reduce((s, l) => s + (l.unit_price_dzd - l.unit_cost_dzd) * l.quantity, 0);
      $('inv-total-lbl').textContent = `الإجمالي: ${formatPrice(total)}`;
      const profLbl = $('inv-profit-lbl');
      profLbl.style.display = '';
      profLbl.textContent = `الفائدة المتوقعة: ${formatPrice(profit)}`;
      profLbl.style.color = profit >= 0 ? 'var(--success)' : 'var(--danger)';
    } else {
      const total = state.invoiceLines.reduce((s, l) => s + l.unit_cost_dzd * l.quantity, 0);
      $('inv-total-lbl').textContent = `إجمالي الشراء: ${formatPrice(total)}`;
      $('inv-profit-lbl').style.display = 'none';
    }
  }

  async function openNewInvoiceModal(defaultType) {
    // Load full list of screens for dropdown
    const data = await apiGet('screens', { search: '', only_available: '0', brand: '' });
    const allScreens = data.screens || [];

    const sel = $('inv-line-screen');
    sel.innerHTML = '<option value="">-- اختر شاشة أو اكتب اسماً مخصصاً --</option>';
    allScreens.forEach((s) => {
      const opt = document.createElement('option');
      opt.value = s.id;
      opt.textContent = `${s.display_name} (${s.quality}) — متوفر: ${s.quantity}`;
      opt.dataset.cost = s.cost_dzd;
      opt.dataset.price = s.price_dzd;
      opt.dataset.name = s.display_name;
      opt.dataset.quality = s.quality;
      sel.appendChild(opt);
    });

    $('inv-type').value = defaultType;
    $('inv-number').value = '';
    $('inv-party').value = '';
    $('inv-phone').value = '';
    $('inv-notes').value = '';
    $('inv-update-stock').checked = true;
    $('inv-broadcast-on-save').checked = false;
    $('inv-line-custom').value = '';
    $('inv-line-qty').value = 1;
    $('inv-line-cost').value = 0;
    $('inv-line-price').value = 0;
    state.invoiceLines = [];
    renderInvoiceLines();
    openModal('invoice-modal');
    $('inv-party').focus();
  }

  $('inv-line-screen').addEventListener('change', () => {
    const sel = $('inv-line-screen');
    const opt = sel.options[sel.selectedIndex];
    if (opt && opt.value) {
      $('inv-line-cost').value = opt.dataset.cost || 0;
      $('inv-line-price').value = opt.dataset.price || 0;
      $('inv-line-custom').value = '';
    }
  });

  $('inv-type').addEventListener('change', renderInvoiceLines);

  $('btn-add-invoice-line').addEventListener('click', () => {
    const sel = $('inv-line-screen');
    const opt = sel.options[sel.selectedIndex];
    const qty = Number($('inv-line-qty').value) || 0;
    const cost = Number($('inv-line-cost').value) || 0;
    const price = Number($('inv-line-price').value) || 0;

    if (qty <= 0) {
      showToast('الكمية يجب أن تكون أكبر من صفر.', 'error');
      return;
    }

    let screenId = null;
    let screenName = '';
    let quality = '';
    if (opt && opt.value) {
      screenId = Number(opt.value);
      screenName = opt.dataset.name || opt.textContent;
      quality = opt.dataset.quality || '';
    } else {
      screenName = $('inv-line-custom').value.trim();
      if (!screenName) {
        showToast('يرجى اختيار أو كتابة اسم الشاشة.', 'info');
        return;
      }
    }

    state.invoiceLines.push({
      screen_id: screenId,
      screen_name: screenName,
      quality,
      quantity: qty,
      unit_cost_dzd: cost,
      unit_price_dzd: price,
    });
    renderInvoiceLines();
  });

  $('inv-lines-tbody').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-remove-line]');
    if (!btn) return;
    const idx = Number(btn.dataset.removeLine);
    state.invoiceLines.splice(idx, 1);
    renderInvoiceLines();
  });

  $('btn-save-invoice').addEventListener('click', async () => {
    const party = $('inv-party').value.trim();
    if (!party) {
      showToast('يرجى إدخال اسم الزبون أو المورد.', 'error');
      return;
    }
    if (!state.invoiceLines.length) {
      showToast('يرجى إضافة شاشة واحدة على الأقل.', 'error');
      return;
    }
    const shouldBroadcast = $('inv-broadcast-on-save').checked;
    try {
      const saveRes = await apiPost('create_invoice', {
        invoice_type: $('inv-type').value,
        invoice_number: $('inv-number').value.trim(),
        party_name: party,
        party_phone: $('inv-phone').value.trim(),
        notes: $('inv-notes').value.trim(),
        update_inventory: $('inv-update-stock').checked,
        items: state.invoiceLines,
      });
      closeModal('invoice-modal');
      await Promise.all([refreshInventory(), refreshInvoicesAndProfits()]);
      if (shouldBroadcast && saveRes.invoice && saveRes.invoice.id) {
        try {
          const brRes = await apiPost('broadcast_invoice', {
            invoice_id: saveRes.invoice.id,
            include_channel: false,
          });
          showToast(`تم حفظ الفاتورة. ${brRes.message}`, 'success');
        } catch (brErr) {
          showToast(`تم حفظ الفاتورة بنجاح، لكن تعذر الإرسال للبوت: ${brErr.message}`, 'error');
        }
      } else {
        showToast('تم حفظ الفاتورة بنجاح.', 'success');
      }
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  async function viewInvoiceDetails(invoiceId) {
    if (!invoiceId) {
      showToast('يرجى تحديد فاتورة أولاً.', 'info');
      return;
    }
    try {
      const data = await apiGet('invoice', { id: invoiceId });
      const inv = data.invoice;
      state.viewingInvoiceId = inv.id;
      $('inv-det-include-channel').checked = false;
      $('inv-det-title').textContent = `تفاصيل ${inv.invoice_number}`;

      const isSale = inv.invoice_type === 'sale';
      const rowsHtml = (inv.items || [])
        .map((line) => {
          const unitVal = isSale ? line.unit_price_dzd : line.unit_cost_dzd;
          const totalVal = unitVal * line.quantity;
          return `
            <tr>
              <td>${escapeHtml(line.screen_name)}</td>
              <td>${escapeHtml(line.quality || '—')}</td>
              <td class="text-center">${line.quantity}</td>
              <td class="text-center">${escapeHtml(formatPrice(unitVal))}</td>
              <td class="text-center"><strong>${escapeHtml(formatPrice(totalVal))}</strong></td>
            </tr>
          `;
        })
        .join('');

      $('inv-det-content').innerHTML = `
        <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:16px; border-bottom:1px solid var(--border); padding-bottom:12px;">
          <div>
            <h2 style="margin:0 0 4px 0;">${escapeHtml(state.settings.shop_name)}</h2>
            <div><strong>رقم الفاتورة:</strong> ${escapeHtml(inv.invoice_number)}</div>
            <div><strong>النوع:</strong> ${escapeHtml(inv.type_label)}</div>
          </div>
          <div>
            <div><strong>التاريخ:</strong> ${escapeHtml(inv.created_at)}</div>
            <div><strong>الزبون / المورد:</strong> ${escapeHtml(inv.party_name)}</div>
            ${inv.party_phone ? `<div><strong>الهاتف:</strong> ${escapeHtml(inv.party_phone)}</div>` : ''}
          </div>
        </div>
        <div class="table-wrap" style="margin-bottom:14px;">
          <table style="min-width:460px;">
            <thead>
              <tr>
                <th>الشاشة</th>
                <th>الجودة</th>
                <th class="text-center">الكمية</th>
                <th class="text-center">سعر الوحدة</th>
                <th class="text-center">المجموع</th>
              </tr>
            </thead>
            <tbody>${rowsHtml}</tbody>
          </table>
        </div>
        <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:15px;">
          <div><strong>الإجمالي: ${escapeHtml(formatPrice(inv.total_amount_dzd))}</strong></div>
          ${isSale ? `<div><strong>الفائدة: ${escapeHtml(formatPrice(inv.total_profit_dzd))}</strong></div>` : ''}
        </div>
        ${inv.notes ? `<p style="margin-top:10px; color:var(--text-muted);"><strong>ملاحظات:</strong> ${escapeHtml(inv.notes)}</p>` : ''}
      `;
      openModal('invoice-details-modal');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  async function deleteInvoice(invoiceId) {
    if (!invoiceId) {
      showToast('يرجى تحديد فاتورة لحذفها.', 'info');
      return;
    }
    if (!confirm('هل أنت متأكد من حذف هذه الفاتورة؟ (سيتم حذف سجل الفوائد المرتبط بها)')) return;
    try {
      await apiPost('delete_invoice', { id: invoiceId });
      if (state.selectedInvoiceId === invoiceId) state.selectedInvoiceId = null;
      await refreshInvoicesAndProfits();
      showToast('تم حذف الفاتورة.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  }

  async function broadcastInvoice(invoiceId, includeChannel = false, triggerBtn = null) {
    if (!invoiceId) {
      showToast('يرجى تحديد فاتورة أولاً.', 'info');
      return;
    }
    const targetMsg = includeChannel
      ? 'هل تريد إرسال مدخلات هذه الفاتورة لجميع المشتركين في البوت والقناة كدخول سلع جديدة؟'
      : 'هل تريد إرسال مدخلات هذه الفاتورة لجميع المشتركين في البوت كدخول سلع جديدة؟';
    if (!confirm(targetMsg)) return;

    if (triggerBtn) triggerBtn.disabled = true;
    try {
      const res = await apiPost('broadcast_invoice', {
        invoice_id: invoiceId,
        include_channel: includeChannel,
      });
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      if (triggerBtn) triggerBtn.disabled = false;
    }
  }

  $('btn-new-sale-invoice').addEventListener('click', () => openNewInvoiceModal('sale'));
  $('btn-new-purchase-invoice').addEventListener('click', () => openNewInvoiceModal('purchase'));
  $('btn-view-invoice').addEventListener('click', () => viewInvoiceDetails(state.selectedInvoiceId));
  $('btn-broadcast-invoice').addEventListener('click', () => broadcastInvoice(state.selectedInvoiceId, false, $('btn-broadcast-invoice')));
  $('btn-inv-det-broadcast').addEventListener('click', () => broadcastInvoice(state.viewingInvoiceId, $('inv-det-include-channel').checked, $('btn-inv-det-broadcast')));
  $('btn-delete-invoice').addEventListener('click', () => deleteInvoice(state.selectedInvoiceId));
  $('invoice-type-filter').addEventListener('change', refreshInvoicesAndProfits);

  $('invoices-tbody').addEventListener('click', (e) => {
    const btn = e.target.closest('button');
    if (btn) {
      if (btn.dataset.invView) return viewInvoiceDetails(Number(btn.dataset.invView));
      if (btn.dataset.invBroadcast) return broadcastInvoice(Number(btn.dataset.invBroadcast), false, btn);
      if (btn.dataset.invDel) return deleteInvoice(Number(btn.dataset.invDel));
    }
    const row = e.target.closest('tr[data-invoice-id]');
    if (row) {
      state.selectedInvoiceId = Number(row.dataset.invoiceId);
      renderInvoicesTable();
    }
  });

  $('invoices-tbody').addEventListener('dblclick', (e) => {
    if (e.target.closest('button')) return;
    const row = e.target.closest('tr[data-invoice-id]');
    if (row) {
      viewInvoiceDetails(Number(row.dataset.invoiceId));
    }
  });

  // --- Telegram Bot & Channel Actions ---
  $('btn-start-bot').addEventListener('click', async () => {
    try {
      $('btn-start-bot').disabled = true;
      $('bot-detail-lbl').textContent = 'جاري الاتصال بتيليقرام...';
      const res = await apiPost('bot_start', {});
      renderBotRuntime(res.bot_runtime);
      showToast('تم إرسال أمر تشغيل البوت.', 'success');
    } catch (err) {
      $('btn-start-bot').disabled = false;
      showToast(err.message, 'error');
    }
  });

  $('btn-stop-bot').addEventListener('click', async () => {
    try {
      $('btn-stop-bot').disabled = true;
      const res = await apiPost('bot_stop', {});
      renderBotRuntime(res.bot_runtime);
      showToast('تم إيقاف البوت.', 'info');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  async function publishCatalog(onlyAvailable) {
    try {
      $('btn-pub-avail').disabled = true;
      $('btn-pub-all').disabled = true;
      const res = await apiPost('publish_catalog', { only_available: onlyAvailable });
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      $('btn-pub-avail').disabled = false;
      $('btn-pub-all').disabled = false;
    }
  }

  $('btn-pub-avail').addEventListener('click', () => publishCatalog(true));
  $('btn-pub-all').addEventListener('click', () => publishCatalog(false));

  $('btn-broadcast-msg').addEventListener('click', async () => {
    const text = $('broadcast-input').value.trim();
    if (!text) {
      showToast('يرجى كتابة نص الرسالة أولاً.', 'info');
      return;
    }
    try {
      $('btn-broadcast-msg').disabled = true;
      const res = await apiPost('broadcast_message', {
        text,
        include_channel: $('broadcast-channel-chk').checked,
      });
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      $('btn-broadcast-msg').disabled = false;
    }
  });

  $('btn-broadcast-new').addEventListener('click', async () => {
    try {
      $('btn-broadcast-new').disabled = true;
      const res = await apiPost('broadcast_new_screens', {
        include_channel: $('broadcast-channel-chk').checked,
      });
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      $('btn-broadcast-new').disabled = false;
    }
  });

  $('btn-clear-logs').addEventListener('click', async () => {
    await apiPost('clear_logs', {});
    renderLogs([]);
  });

  // --- Settings Actions ---
  $('set-show-token').addEventListener('change', (e) => {
    $('set-bot-token').type = e.target.checked ? 'text' : 'password';
  });

  $('settings-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await apiPost('save_settings', {
        bot_token: $('set-bot-token').value.trim(),
        channel_id: $('set-channel-id').value.trim(),
        admin_chat_id: $('set-admin-chat-id').value.trim(),
        shop_name: $('set-shop-name').value.trim(),
        contact_phone: $('set-contact-phone').value.trim(),
        currency: $('set-currency').value.trim(),
        welcome_message: $('set-welcome-msg').value.trim(),
        auto_start_bot: $('set-auto-start').checked,
        low_stock_threshold: Number($('set-low-stock').value || 0),
        notify_customer: $('set-notify-customer').checked,
        daily_backup: $('set-daily-backup').checked,
      });
      renderSettingsForm(res.settings);
      await Promise.all([refreshInventory(), refreshInvoicesAndProfits(), refreshOrders()]);
      showToast('تم حفظ الإعدادات بنجاح.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  $('account-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await apiPost('update_my_account', {
        username: $('acc-username').value.trim(),
        display_name: $('acc-display-name').value.trim(),
        new_password: $('acc-new-password').value,
        confirm_password: $('acc-confirm-password').value,
      });
      $('acc-new-password').value = '';
      $('acc-confirm-password').value = '';
      renderAuthAndUsers(res.auth, res.users || []);
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  $('btn-add-user').addEventListener('click', async () => {
    const username = $('new-user-username').value.trim();
    const display_name = $('new-user-display').value.trim();
    const password = $('new-user-password').value;
    const role = $('new-user-role').value;
    if (!username || !password) {
      showToast('يرجى إدخال اسم المستخدم وكلمة المرور.', 'info');
      return;
    }
    try {
      const res = await apiPost('create_user', { username, display_name, password, role });
      $('new-user-username').value = '';
      $('new-user-display').value = '';
      $('new-user-password').value = '';
      renderAuthAndUsers(state.lastAuth, res.users || []);
      showToast(res.message, 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  $('users-tbody').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-del-user]');
    if (!btn) return;
    const id = Number(btn.dataset.delUser);
    if (!confirm('هل أنت متأكد من حذف هذا المستخدم؟')) return;
    try {
      const res = await apiPost('delete_user', { id });
      renderAuthAndUsers(state.lastAuth, res.users || []);
      showToast(res.message, 'info');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  $('btn-refresh-all').addEventListener('click', () => {
    loadBootstrap().then(() => showToast('تم تحديث البيانات.', 'info')).catch((e) => showToast(e.message, 'error'));
  });

  // Live polling for bot status, logs, and incoming orders
  setInterval(async () => {
    try {
      if (!state.isAdmin) {
        const od = await apiGet('orders', { status: $('order-status-filter').value });
        const prev = state.lastPendingCount;
        if (prev !== null && od.pending_orders_count !== prev) {
          state.orders = od.orders || [];
          renderOrdersTable();
          if (od.pending_orders_count > prev) showToast('وصل طلب شاشة جديد! 🛒', 'info');
        }
        renderPendingOrdersBadge(od.pending_orders_count);
        return;
      }
      const data = await apiGet('bot_status');
      renderBotRuntime(data.bot_runtime);
      $('sub-count-lbl').textContent = `المشتركون المسجلون في البوت: ${data.subscriber_count}`;
      renderLogs(data.logs || []);
      const prevPending = state.lastPendingCount;
      if (prevPending !== null && data.pending_orders_count !== prevPending) {
        await refreshOrders();
        if (data.pending_orders_count > prevPending) {
          showToast('وصل طلب شاشة جديد! 🛒', 'info');
        }
      }
      renderPendingOrdersBadge(data.pending_orders_count);
    } catch (_err) {
      // Ignore transient polling errors
    }
  }, 4000);

  // --- Tab activation ---
  function onTabActivated(tab) {
    if (tab === 'debts') loadDebts().catch((e) => showToast(e.message, 'error'));
    if (tab === 'reports') loadReport().catch((e) => showToast(e.message, 'error'));
    if (tab === 'audit') loadAudit().catch((e) => showToast(e.message, 'error'));
  }

  // --- Debts ---
  function renderDebts(stats) {
    if (stats) {
      $('debt-total-outstanding').textContent = formatPrice(stats.total_outstanding_dzd);
      $('debt-open-customers').textContent = stats.open_customers ?? 0;
    }
    const tbody = $('debts-tbody');
    if (!state.debts.length) {
      tbody.innerHTML = '<tr><td colspan="8" class="text-center" style="color:var(--text-muted); padding:20px;">لا توجد ديون مسجلة.</td></tr>';
      return;
    }
    tbody.innerHTML = state.debts
      .map((d) => `
        <tr>
          <td class="text-center">${d.id}</td>
          <td><strong>${escapeHtml(d.customer_name)}</strong><br/><small>${escapeHtml(d.customer_phone || '')}</small></td>
          <td>${escapeHtml(d.screen_name || '—')}${d.screen_id ? ` ×${d.quantity}` : ''}<br/><small>${escapeHtml(d.note || '')}</small></td>
          <td class="text-center nowrap">${escapeHtml(formatPrice(d.total_dzd))}</td>
          <td class="text-center nowrap">${escapeHtml(formatPrice(d.paid_dzd))}</td>
          <td class="text-center nowrap"><strong class="${d.is_settled ? 'profit-positive' : 'profit-negative'}">${d.is_settled ? '✅ مسدد' : escapeHtml(formatPrice(d.remaining_dzd))}</strong></td>
          <td class="text-center nowrap">${escapeHtml(d.created_at)}</td>
          <td class="text-center nowrap">
            ${d.is_settled ? '' : `<button type="button" class="btn btn-sm btn-success" data-debt-pay="${d.id}">💵 دفعة</button>`}
            <button type="button" class="btn btn-sm btn-danger admin-only" data-debt-del="${d.id}">🗑</button>
          </td>
        </tr>`)
      .join('');
  }

  async function loadDebts() {
    const res = await apiGet('debts');
    state.debts = res.debts || [];
    renderDebts(res.debt_stats);
  }

  $('debt-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await apiPost('create_debt', {
        customer_name: $('debt-name').value.trim(),
        customer_phone: $('debt-phone').value.trim(),
        screen_id: Number($('debt-screen').value || 0),
        quantity: Number($('debt-qty').value || 1),
        total_dzd: Number($('debt-total').value || 0),
        paid_dzd: Number($('debt-paid').value || 0),
        note: $('debt-note').value.trim(),
      });
      state.debts = res.debts || [];
      renderDebts(res.debt_stats);
      renderStats(res.stats);
      renderProfitStats(res.profit_stats);
      if (res.screens) {
        state.screens = res.screens;
      }
      await refreshInventory();
      $('debt-form').reset();
      $('debt-qty').value = 1;
      $('debt-paid').value = 0;
      showToast('تم تسجيل الدين.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  $('debt-screen').addEventListener('change', () => {
    const item = state.screens.find((s) => String(s.id) === $('debt-screen').value);
    if (item && !$('debt-total').value) {
      $('debt-total').value = item.price_dzd * Number($('debt-qty').value || 1);
    }
  });

  $('debts-tbody').addEventListener('click', async (e) => {
    const btn = e.target.closest('button');
    if (!btn) return;
    try {
      if (btn.dataset.debtPay) {
        const d = state.debts.find((x) => x.id === Number(btn.dataset.debtPay));
        const raw = window.prompt(`مبلغ الدفعة من ${d.customer_name} (المتبقي ${d.remaining_dzd}):`, String(d.remaining_dzd));
        if (raw === null) return;
        const res = await apiPost('add_debt_payment', { id: d.id, amount_dzd: Number(raw) });
        state.debts = res.debts || [];
        renderDebts(res.debt_stats);
        showToast('تم تسجيل الدفعة.', 'success');
      } else if (btn.dataset.debtDel) {
        if (!window.confirm('حذف سجل الدين نهائياً؟ (لا يعيد القطعة للمخزون)')) return;
        const res = await apiPost('delete_debt', { id: Number(btn.dataset.debtDel) });
        state.debts = res.debts || [];
        renderDebts(res.debt_stats);
      }
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // --- Reports ---
  function renderReportChart(series) {
    const box = $('report-chart');
    const W = 800;
    const H = 220;
    const pad = { t: 10, r: 8, b: 26, l: 8 };
    const max = Math.max(1, ...series.map((d) => Math.max(d.revenue_dzd, d.profit_dzd)));
    const slot = (W - pad.l - pad.r) / series.length;
    const bw = Math.max(2, slot * 0.38);
    const y = (v) => pad.t + (H - pad.t - pad.b) * (1 - Math.max(0, v) / max);
    const bars = series
      .map((d, i) => {
        const x = pad.l + i * slot + slot * 0.1;
        const base = H - pad.b;
        return `<g><title>${d.date}\nالمبيعات: ${d.revenue_dzd}\nالفائدة: ${d.profit_dzd}\nالقطع: ${d.units}</title>
          <rect x="${x.toFixed(1)}" y="${y(d.revenue_dzd).toFixed(1)}" width="${bw.toFixed(1)}" height="${(base - y(d.revenue_dzd)).toFixed(1)}" fill="#93c5fd" rx="1"/>
          <rect x="${(x + bw + 1).toFixed(1)}" y="${y(d.profit_dzd).toFixed(1)}" width="${bw.toFixed(1)}" height="${(base - y(d.profit_dzd)).toFixed(1)}" fill="#16a34a" rx="1"/></g>`;
      })
      .join('');
    const first = series[0] ? series[0].date : '';
    const last = series.length ? series[series.length - 1].date : '';
    box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" role="img" aria-label="مبيعات وأرباح يومية">
        <line x1="${pad.l}" y1="${H - pad.b}" x2="${W - pad.r}" y2="${H - pad.b}" stroke="#cbd5e1"/>
        ${bars}
        <text x="${pad.l}" y="${H - 8}" font-size="11" fill="#64748b">${first}</text>
        <text x="${W - pad.r}" y="${H - 8}" font-size="11" fill="#64748b" text-anchor="end">${last}</text>
      </svg>
      <div class="report-legend"><span><i style="background:#93c5fd"></i>المبيعات</span><span><i style="background:#16a34a"></i>الفائدة</span></div>`;
  }

  async function loadReport() {
    const res = await apiGet('report', { days: $('report-days').value });
    const r = res.report;
    $('rep-revenue').textContent = formatPrice(r.totals.revenue_dzd);
    $('rep-profit').textContent = formatPrice(r.totals.profit_dzd);
    $('rep-units').textContent = r.totals.units;
    renderReportChart(r.series);
    $('top-screens-tbody').innerHTML = r.top_screens.length
      ? r.top_screens
          .map((t) => `<tr><td>${escapeHtml(t.screen_name)}</td><td class="text-center">${t.units}</td><td class="text-center nowrap">${escapeHtml(formatPrice(t.revenue_dzd))}</td><td class="text-center nowrap">${escapeHtml(formatPrice(t.profit_dzd))}</td></tr>`)
          .join('')
      : '<tr><td colspan="4" class="text-center" style="color:var(--text-muted); padding:16px;">لا توجد مبيعات في هذه الفترة.</td></tr>';
  }
  $('report-days').addEventListener('change', () => loadReport().catch((e) => showToast(e.message, 'error')));

  // --- Audit log ---
  async function loadAudit() {
    const res = await apiGet('audit_log', { limit: 300 });
    $('audit-tbody').innerHTML = (res.audit || []).length
      ? res.audit
          .map((a) => `<tr><td class="text-center nowrap">${escapeHtml(a.created_at)}</td><td>${escapeHtml(a.username || '—')}</td><td><code>${escapeHtml(a.action)}</code></td><td style="word-break:break-word;">${escapeHtml(a.details)}</td></tr>`)
          .join('')
      : '<tr><td colspan="4" class="text-center" style="color:var(--text-muted); padding:16px;">لا توجد عمليات مسجلة بعد.</td></tr>';
  }
  $('btn-reload-audit').addEventListener('click', () => loadAudit().catch((e) => showToast(e.message, 'error')));

  // --- Images & labels ---
  function pickImageFor(screenId) {
    if (!screenId) {
      showToast('يرجى تحديد شاشة من الجدول أولاً.', 'info');
      return;
    }
    state.selectedScreenId = screenId;
    $('image-file-input').value = '';
    $('image-file-input').click();
  }

  $('btn-image-selected').addEventListener('click', () => pickImageFor(state.selectedScreenId));
  $('image-file-input').addEventListener('change', async () => {
    const file = $('image-file-input').files[0];
    if (!file || !state.selectedScreenId) return;
    const fd = new FormData();
    fd.append('id', String(state.selectedScreenId));
    fd.append('image', file);
    try {
      const res = await fetch('api.php?action=upload_image', {
        method: 'POST',
        headers: { 'X-CSRF-Token': getCsrfToken() },
        body: fd,
      });
      const data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || 'فشل رفع الصورة');
      await refreshInventory();
      showToast('تم حفظ صورة الشاشة. ستُرسل للزبون عند الطلب عبر البوت.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  $('btn-label-selected').addEventListener('click', () => {
    if (!state.selectedScreenId) {
      showToast('يرجى تحديد شاشة من الجدول أولاً.', 'info');
      return;
    }
    window.open(`label.php?id=${state.selectedScreenId}`, '_blank');
  });
  $('btn-label-all').addEventListener('click', () => window.open('label.php?all=1', '_blank'));

  // --- Scan / lookup by code ---
  function stopScan() {
    if (state.scanTimer) {
      clearInterval(state.scanTimer);
      state.scanTimer = null;
    }
    if (state.scanStream) {
      state.scanStream.getTracks().forEach((t) => t.stop());
      state.scanStream = null;
    }
    $('scan-video').hidden = true;
  }

  async function lookupScreenCode(code) {
    const clean = String(code || '').trim();
    if (!clean) return;
    try {
      const res = await apiGet('find_screen', { code: clean });
      const item = res.screen;
      stopScan();
      closeModal('scan-modal');
      $('inv-search').value = '';
      $('inv-brand-filter').value = '';
      $('inv-only-avail').checked = false;
      await refreshInventory();
      state.selectedScreenId = item.id;
      renderInventoryTable();
      const row = document.querySelector(`tr[data-screen-id="${item.id}"]`);
      if (row) row.scrollIntoView({ block: 'center', behavior: 'smooth' });
      showToast(`${item.display_name} — الكمية: ${item.quantity} — ${formatPrice(item.price_dzd)}`, 'success');
    } catch (err) {
      $('scan-status').textContent = err.message;
    }
  }

  $('btn-scan-code').addEventListener('click', () => {
    $('scan-input').value = '';
    $('scan-status').textContent = 'أدخل الرمز يدوياً (مثال: SCR-12) أو استعمل قارئ باركود، أو شغّل الكاميرا.';
    openModal('scan-modal');
    setTimeout(() => $('scan-input').focus(), 50);
  });
  $('btn-scan-go').addEventListener('click', () => lookupScreenCode($('scan-input').value));
  $('scan-input').addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      lookupScreenCode($('scan-input').value);
    }
  });
  document.querySelector('[data-close-modal="scan-modal"]').addEventListener('click', stopScan);

  $('btn-scan-camera').addEventListener('click', async () => {
    if (!('BarcodeDetector' in window) || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      $('scan-status').textContent = 'متصفحك لا يدعم مسح الكاميرا (يعمل في Chrome على أندرويد). يمكنك إدخال الرمز يدوياً أو استعمال قارئ باركود.';
      return;
    }
    try {
      const detector = new window.BarcodeDetector({ formats: ['qr_code', 'code_128', 'ean_13'] });
      state.scanStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
      const video = $('scan-video');
      video.srcObject = state.scanStream;
      video.hidden = false;
      await video.play();
      $('scan-status').textContent = 'وجّه الكاميرا نحو ملصق الشاشة...';
      state.scanTimer = setInterval(async () => {
        try {
          const codes = await detector.detect(video);
          if (codes.length) {
            await lookupScreenCode(codes[0].rawValue);
          }
        } catch (_e) {
          // ignore frame errors
        }
      }, 500);
    } catch (err) {
      stopScan();
      $('scan-status').textContent = 'تعذر تشغيل الكاميرا: ' + err.message;
    }
  });

  // --- Backup & low stock from settings ---
  $('btn-backup-now').addEventListener('click', async () => {
    try {
      const res = await apiPost('backup_now', {});
      showToast(res.message || 'تم إرسال النسخة الاحتياطية.', 'success');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });
  $('btn-check-low-stock').addEventListener('click', async () => {
    try {
      const res = await apiPost('check_low_stock', {});
      state.lowStock = res.low_stock || [];
      renderLowStockBanner();
      showToast(res.alerted ? `تم إرسال تنبيه عن ${res.alerted} شاشة.` : 'لا توجد شاشات جديدة منخفضة المخزون.', 'info');
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  loadBootstrap().catch((err) => showToast(err.message, 'error'));
})();
