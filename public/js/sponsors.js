const SponsorsView = {
  STATUSES: ['Pending', 'Active', 'Inactive', 'No Reply', 'Blacklist'],

  data: [],
  type: 0,
  status: '',
  search: '',
  sortCol: null,
  sortDir: 'asc',
  expandedId: null,
  _tabs: {},
  _searchTimer: null,
  _initialized: false,

  typeName() {
    return this.type === 1 ? t('contributor_singular') : t('sponsor_singular');
  },

  typeNamePlural() {
    return this.type === 1 ? t('contributor_plural') : t('sponsor_plural');
  },

  singularFor(type) {
    return type == 1 ? t('contributor_singular') : t('sponsor_singular');
  },

  async load() {
    try {
      this.data = await API.getSponsors({ type: this.type, status: this.status, search: this.search });
      this.render();
    } catch (e) {
      const c = document.getElementById('sponsors-view');
      if (c) c.innerHTML = '<div class="sponsor-empty">Failed to load ' + this.typeNamePlural() + ': ' + this.esc(e.message) + '</div>';
    }
  },

  switchType(type) {
    this.type = type === 1 ? 1 : 0;
    this.expandedId = null;
    this._tabs = {};
    sessionStorage.setItem('sponsor-type', String(this.type));
    this.load();
  },

  render() {
    const container = document.getElementById('sponsors-view');
    if (!container) return;

    const typeName = this.typeName();
    let html = '<div class="sponsors-toolbar">';
    html += '<div class="sponsor-type-tabs">';
    html += `<button class="tab-btn${this.type === 0 ? ' active' : ''}" data-sponsor-type="0">${t('view_sponsors')}</button>`;
    html += `<button class="tab-btn${this.type === 1 ? ' active' : ''}" data-sponsor-type="1">${t('contributor_plural')}</button>`;
    html += '</div>';
    html += '<div class="sponsor-actions">';
    if (APP.canEdit) html += `<button class="btn btn-primary btn-sm" id="sponsor-add-btn">+ Add ${typeName}</button>`;
    html += '</div></div>';

    html += '<div class="sponsors-filter-bar">';
    html += '<select id="sponsor-status-filter">';
    html += '<option value="">All Statuses</option>';
    for (const st of this.STATUSES) {
      html += `<option value="${st}"${this.status === st ? ' selected' : ''}>${st}</option>`;
    }
    html += '</select>';
    html += '<div class="search-wrapper">';
    html += '<input type="text" id="sponsor-search" placeholder="Search company, contact or email..." value="' + this.esc(this.search) + '">';
    html += '<button class="search-clear" id="sponsor-search-clear" style="display:' + (this.search ? '' : 'none') + '" aria-label="Clear search">&times;</button>';
    html += '</div>';
    html += '<span class="sponsor-count">' + this.data.length + ' contact' + (this.data.length === 1 ? '' : 's') + '</span>';
    html += '</div>';

    if (!this.data.length) {
      html += '<div class="sponsor-empty">No ' + this.typeNamePlural() + ' found' + (this.search || this.status ? ' matching your filters' : ' yet.') + '</div>';
      container.innerHTML = html;
      return;
    }

    const countHeader = this.type === 0 ? 'Orders' : 'Articles';
    const sortClass = (col) => this.sortCol === col ? ` class="sort-${this.sortDir}"` : '';
    html += '<table class="data-table sponsor-table">';
    html += '<thead><tr>';
    html += '<th style="width:24px"></th>';
    html += `<th data-col="name"${sortClass('name')}>Company</th>`;
    html += `<th data-col="contact"${sortClass('contact')}>Contact</th>`;
    html += '<th>Emails</th>';
    html += `<th data-col="status"${sortClass('status')}>Status</th>`;
    html += '<th>Article Price</th><th>Link Price</th>';
    html += `<th data-col="count"${sortClass('count')}>${countHeader}</th>`;
    html += '</tr></thead><tbody>';

    const rows = [...this.data];
    if (this.sortCol) {
      rows.sort((a, b) => {
        const dir = this.sortDir === 'asc' ? 1 : -1;
        let va, vb;
        if (this.sortCol === 'name') { va = (a.name || a.contact_name || '').toLowerCase(); vb = (b.name || b.contact_name || '').toLowerCase(); }
        else if (this.sortCol === 'contact') { va = (a.contact_name || '').toLowerCase(); vb = (b.contact_name || '').toLowerCase(); }
        else if (this.sortCol === 'status') {
          const rank = (v) => v ? this.STATUSES.indexOf(v) : this.STATUSES.length;
          va = rank(a.status); vb = rank(b.status);
        } else if (this.sortCol === 'count') {
          va = this.type === 0 ? (a.order_count || 0) : (a.article_count || 0);
          vb = this.type === 0 ? (b.order_count || 0) : (b.article_count || 0);
        }
        if (va === vb) return 0;
        return va < vb ? -dir : dir;
      });
    }

    const expandedSet = new Set();
    for (const s of rows) {
      const expanded = this.expandedId === s.sponsor_id && !expandedSet.has(s.sponsor_id);
      if (expanded) expandedSet.add(s.sponsor_id);
      const statusSlug = (s.status || 'Pending').toLowerCase().replace(/\s+/g, '-');
      const count = this.type === 0 ? (s.order_count || 0) : (s.article_count || 0);
      const companyName = s.name || s.contact_name || '-';
      const multiHint = (parseInt(s.contact_count, 10) || 1) > 1 ? ` <span class="sponsor-contact-count">(${s.contact_count} contacts)</span>` : '';
      html += `<tr class="sponsor-main-row" data-sponsor-id="${s.sponsor_id}">`;
      html += `<td class="sponsor-toggle">${expanded ? '&#9660;' : '&#9654;'}</td>`;
      html += `<td class="sponsor-name-cell"><strong>${this.esc(companyName)}</strong>${multiHint}</td>`;
      html += `<td>${this.esc(s.contact_name || '-')}</td>`;
      html += `<td class="sponsor-emails">${this.esc(s.emails || '')}</td>`;
      html += `<td><span class="sponsor-status status-${statusSlug}">${this.esc(s.status || 'Pending')}</span></td>`;
      html += `<td>${this.esc(s.article_price || '-')}</td>`;
      html += `<td>${this.esc(s.link_price || '-')}</td>`;
      html += `<td>${count}</td>`;
      html += '</tr>';
      if (expanded) {
        html += `<tr class="sponsor-detail-row" data-sponsor-id="${s.sponsor_id}"><td colspan="8"><div class="sponsor-detail-body"><div class="sponsor-loading">Loading...</div></div></td></tr>`;
      }
    }

    html += '</tbody></table>';
    container.innerHTML = html;

    if (this.expandedId) {
      const bodyEl = container.querySelector('.sponsor-detail-body');
      if (bodyEl) this.loadDetail(this.expandedId, bodyEl);
    }
  },

  async loadDetail(id, bodyEl) {
    try {
      const s = await API.getSponsor(id);
      bodyEl.innerHTML = this.editFormHtml(s, true);
      this.applyTypeVisibility(bodyEl);
    } catch (e) {
      bodyEl.innerHTML = '<div class="sponsor-empty">Failed to load details: ' + this.esc(e.message) + '</div>';
    }
  },

  editFormHtml(s, tabbed) {
    const isNew = !s.id;
    const contactRows = (s.contacts && s.contacts.length ? s.contacts : [null]).map(c => this.contactRowHtml(c)).join('');

    const orderRows = (s.orders || []).map(o => this.orderRowHtml(o)).join('');
    const noteRows = (s.notes || []).map(n => this.noteRowHtml(n)).join('');
    const articleRows = (s.articles || []).map(a => this.articleRowHtml(a)).join('');

    const fieldsHtml = `
        <div class="sponsor-fields-grid">
          <div class="form-group">
            <label>Company</label>
            <input name="sponsor-name" value="${this.esc(s.name || '')}" placeholder="Optional — blank means the contact is the company">
          </div>
          <div class="form-group">
            <label>Type</label>
            <select name="sponsor-type" class="sponsor-type-select">
              <option value="0"${s.type != 1 ? ' selected' : ''}>${t('sponsor_singular')}</option>
              <option value="1"${s.type == 1 ? ' selected' : ''}>${t('contributor_singular')}</option>
            </select>
          </div>
          <div class="form-group sponsor-price-fields">
            <label>Article Price</label>
            <input name="sponsor-article-price" value="${this.esc(s.article_price || '')}">
          </div>
          <div class="form-group sponsor-price-fields">
            <label>Link Price</label>
            <input name="sponsor-link-price" value="${this.esc(s.link_price || '')}">
          </div>
          <div class="form-group sponsor-blacklist-field">
            <label class="sponsor-checkbox">
              <input type="checkbox" name="sponsor-blacklisted"${s.blacklisted ? ' checked' : ''}> Blacklisted
              <span class="sponsor-checkbox-hint">Applies to everyone at this company</span>
            </label>
          </div>
        </div>`;

    const contactsHtml = `
        <div class="sponsor-section sponsor-contacts-section">
          <h4>Contacts <span class="section-required">*</span></h4>
          <div class="contact-rows">
            ${contactRows}
          </div>
          <button type="button" class="btn btn-ghost btn-sm contact-add">+ Add Contact</button>
          <input type="hidden" class="deleted-ids" data-kind="contacts">
        </div>`;

    const orderHtml = `
        <div class="sponsor-section sponsor-order-section">
          <h4>Order History</h4>
          <table class="inner-data-table">
            <thead><tr>
              <th>Order Date</th><th>Reference</th><th>Destination URL</th><th>Article URL</th><th>Details</th><th style="width:24px"></th>
            </tr></thead>
            <tbody class="order-rows">
              ${orderRows || `<tr class="order-row"><td colspan="6" class="no-rows">No orders yet.</td></tr>`}
            </tbody>
          </table>
          <button type="button" class="btn btn-ghost btn-sm order-add">+ Add Order</button>
          <input type="hidden" class="deleted-ids" data-kind="orders">
        </div>`;

    const noteHtml = `
        <div class="sponsor-section sponsor-note-section">
          <h4>Notes Log</h4>
          <div class="sponsor-note-rows note-rows">
            ${noteRows || '<div class="no-rows">No notes yet.</div>'}
          </div>
          <button type="button" class="btn btn-ghost btn-sm note-add">+ Add Note</button>
          <input type="hidden" class="deleted-ids" data-kind="notes">
        </div>`;

    const articleHtml = `
        <div class="sponsor-section sponsor-article-section">
          <h4>Articles Tracking</h4>
          <table class="inner-data-table">
            <thead><tr>
              <th>Received</th><th>Live Date</th><th>Title</th><th>URL</th><th style="width:24px"></th>
            </tr></thead>
            <tbody class="article-rows">
              ${articleRows || `<tr class="article-row"><td colspan="5" class="no-rows">No articles yet.</td></tr>`}
            </tbody>
          </table>
          <button type="button" class="btn btn-ghost btn-sm article-add">+ Add Article</button>
          <input type="hidden" class="deleted-ids" data-kind="articles">
        </div>`;

    const actionsHtml = `
        <div class="sponsor-form-actions">
          <button type="button" class="btn btn-danger btn-sm sponsor-delete-btn"${isNew ? ' style="display:none"' : ''}>Delete</button>
          <div style="flex:1"></div>
          <button type="button" class="btn btn-primary btn-sm sponsor-save-btn">${isNew ? 'Create' : 'Update'}</button>
        </div>`;

    if (!tabbed) {
      return `
      <div class="sponsor-edit-form" data-sponsor-id="${s.id || ''}">
        ${fieldsHtml}
        ${contactsHtml}
        ${orderHtml}
        ${noteHtml}
        ${articleHtml}
        ${actionsHtml}
      </div>`;
    }

    const activeTab = this._tabs[s.id] || 'details';
    const tabBtn = (name, label, cls) =>
      `<button type="button" class="tab-btn${cls || ''}${activeTab === name ? ' active' : ''}" data-sp-tab="${name}">${label}</button>`;
    const pane = (name, inner, extraCls) =>
      `<div class="tab-content sponsor-pane${extraCls || ''}${activeTab === name ? ' active' : ''}" data-sp-pane="${name}">${inner}</div>`;

    return `
      <div class="sponsor-edit-form" data-sponsor-id="${s.id || ''}">
        <div class="tabs sponsor-tabs" role="tablist">
          ${tabBtn('details', 'Details')}
          ${tabBtn('orders', 'Order History', ' sponsor-order-tab')}
          ${tabBtn('articles', 'Articles', ' sponsor-article-tab')}
          ${tabBtn('notes', 'Notes')}
        </div>
        ${pane('details', fieldsHtml + contactsHtml)}
        ${pane('orders', orderHtml, ' sponsor-order-pane')}
        ${pane('articles', articleHtml, ' sponsor-article-pane')}
        ${pane('notes', noteHtml)}
        ${actionsHtml}
      </div>`;
  },

  contactRowHtml(c) {
    c = c || {};
    const statusOptions = this.STATUSES.map(st =>
      `<option value="${st}"${c.status === st ? ' selected' : ''}>${st}</option>`).join('');
    return `<div class="contact-row"${c.id ? ` data-contact-id="${c.id}"` : ''}>
      <div class="contact-row-header">
        <input name="contact-name" placeholder="Contact name *" value="${this.esc(c.contact_name || '')}">
        <select name="contact-status">${statusOptions}</select>
        <button type="button" class="row-remove" data-remove-kind="contact" title="Remove contact">&times;</button>
      </div>
      <textarea name="contact-emails" rows="2" placeholder="Emails (one per line)">${this.esc((c.emails || []).join('\n'))}</textarea>
    </div>`;
  },

  orderRowHtml(o) {
    o = o || {};
    const linked = !!o.project_id;
    const linkedBadge = linked ? '<span class="sponsor-linked-badge" title="Created from a project — reference and notes sync from it">&#8635; Project</span>' : '';
    return `<tr class="order-row"${o.id ? ` data-order-id="${o.id}"` : ''}>
      <td><input name="order-date" type="date" value="${this.esc(o.order_date || '')}"></td>
      <td><input name="order-reference" value="${this.esc(o.order_reference || '')}"${linked ? ' readonly' : ''}>${linkedBadge}</td>
      <td><input name="order-destination" value="${this.esc(o.order_destination || '')}"></td>
      <td><input name="order-article-url" value="${this.esc(o.order_article_url || '')}"></td>
      <td><textarea name="order-content" rows="2"${linked ? ' readonly' : ''}>${this.esc(o.order_content || '')}</textarea></td>
      <td><button type="button" class="row-remove" data-remove-kind="order">&times;</button></td>
    </tr>`;
  },

  noteRowHtml(n) {
    n = n || {};
    return `<div class="note-row"${n.id ? ` data-note-id="${n.id}"` : ''}>
      <input name="note-date" type="date" class="note-date" value="${this.esc(n.note_date || '')}">
      <input name="note-content" class="note-content" value="${this.esc(n.note_content || '')}">
      <button type="button" class="row-remove" data-remove-kind="note">&times;</button>
    </div>`;
  },

  articleRowHtml(a) {
    a = a || {};
    const linked = !!a.project_id;
    const linkedBadge = linked ? '<span class="sponsor-linked-badge" title="Created from a project — title and live date sync from it">&#8635; Project</span>' : '';
    return `<tr class="article-row"${a.id ? ` data-article-id="${a.id}"` : ''}>
      <td><input name="article-received" type="date" value="${this.esc(a.date_received || '')}"></td>
      <td><input name="article-live" type="date" value="${this.esc(a.date_live || '')}"${linked ? ' readonly' : ''}></td>
      <td><input name="article-title" value="${this.esc(a.article_title || '')}"${linked ? ' readonly' : ''}>${linkedBadge}</td>
      <td><input name="article-url" value="${this.esc(a.article_url || '')}"></td>
      <td><button type="button" class="row-remove" data-remove-kind="article">&times;</button></td>
    </tr>`;
  },

  applyTypeVisibility(root) {
    const select = root.querySelector('.sponsor-type-select');
    if (!select) return;
    const isContributor = select.value === '1';
    root.querySelectorAll('.sponsor-price-fields').forEach(el => { el.style.display = isContributor ? 'none' : ''; });

    const tabbed = root.querySelector('.sponsor-tabs');
    if (tabbed) {
      root.querySelectorAll('.sponsor-order-tab').forEach(el => { el.style.display = isContributor ? 'none' : ''; });
      root.querySelectorAll('.sponsor-order-pane').forEach(el => { el.style.display = isContributor ? 'none' : ''; });
      root.querySelectorAll('.sponsor-article-tab').forEach(el => { el.style.display = isContributor ? '' : 'none'; });
      root.querySelectorAll('.sponsor-article-pane').forEach(el => { el.style.display = isContributor ? '' : 'none'; });
      const activeBtn = root.querySelector('.sponsor-tabs .tab-btn.active');
      if (activeBtn && activeBtn.style.display === 'none') {
        this.switchTab(root, 'details');
      }
      return;
    }

    const orderSection = root.querySelector('.sponsor-order-section');
    const articleSection = root.querySelector('.sponsor-article-section');
    if (orderSection) orderSection.style.display = isContributor ? 'none' : '';
    if (articleSection) articleSection.style.display = isContributor ? '' : 'none';
  },

  switchTab(root, name) {
    const form = root.closest('.sponsor-edit-form') || root;
    form.querySelectorAll('.sponsor-tabs .tab-btn').forEach(b => b.classList.toggle('active', b.dataset.spTab === name));
    form.querySelectorAll('.sponsor-pane').forEach(p => p.classList.toggle('active', p.dataset.spPane === name));
    const id = form.dataset.sponsorId;
    if (id) this._tabs[id] = name;
  },

  serializeForm(root) {
    const val = (sel) => {
      const el = root.querySelector(sel);
      return el ? el.value : '';
    };

    const payload = {
      name: val('input[name="sponsor-name"]').trim() || null,
      blacklisted: !!root.querySelector('input[name="sponsor-blacklisted"]')?.checked,
      type: parseInt(val('select[name="sponsor-type"]')) === 1 ? 1 : 0,
      article_price: val('input[name="sponsor-article-price"]') || null,
      link_price: val('input[name="sponsor-link-price"]') || null,
      contacts: [],
      delete_contacts: [],
      notes: [],
      delete_notes: [],
      orders: [],
      delete_orders: [],
      articles: [],
      delete_articles: [],
    };

    root.querySelectorAll('.contact-row').forEach(row => {
      const name = row.querySelector('input[name="contact-name"]').value.trim();
      if (!name) return;
      const item = {
        contact_name: name,
        status: row.querySelector('select[name="contact-status"]').value,
        emails: row.querySelector('textarea[name="contact-emails"]').value.split(/[\r\n,]+/),
      };
      if (row.dataset.contactId) item.id = parseInt(row.dataset.contactId);
      payload.contacts.push(item);
    });

    root.querySelectorAll('.note-row').forEach(row => {
      const content = row.querySelector('input[name="note-content"]').value.trim();
      const date = row.querySelector('input[name="note-date"]').value;
      if (!content && !date) return;
      const item = { note_date: date || null, note_content: content || null };
      if (row.dataset.noteId) item.id = parseInt(row.dataset.noteId);
      payload.notes.push(item);
    });

    root.querySelectorAll('.order-row').forEach(row => {
      const get = (n) => row.querySelector(`input[name="${n}"], textarea[name="${n}"]`)?.value || '';
      const item = {
        order_date: get('order-date') || null,
        order_reference: get('order-reference') || null,
        order_destination: get('order-destination') || null,
        order_article_url: get('order-article-url') || null,
        order_content: get('order-content') || null,
      };
      if (!item.order_date && !item.order_reference && !item.order_destination && !item.order_article_url && !item.order_content) return;
      if (row.dataset.orderId) item.id = parseInt(row.dataset.orderId);
      payload.orders.push(item);
    });

    root.querySelectorAll('.article-row').forEach(row => {
      const get = (n) => row.querySelector(`input[name="${n}"]`)?.value || '';
      const title = get('article-title');
      if (!title && !get('article-received') && !get('article-live') && !get('article-url')) return;
      const item = {
        date_received: get('article-received') || null,
        date_live: get('article-live') || null,
        article_title: title || null,
        article_url: get('article-url') || null,
      };
      if (row.dataset.articleId) item.id = parseInt(row.dataset.articleId);
      payload.articles.push(item);
    });

    root.querySelectorAll('.deleted-ids').forEach(hidden => {
      const kind = hidden.dataset.kind;
      const ids = hidden.value.split(',').map(s => s.trim()).filter(Boolean).map(Number);
      if (kind === 'contacts') payload.delete_contacts = ids;
      else if (kind === 'notes') payload.delete_notes = ids;
      else if (kind === 'orders') payload.delete_orders = ids;
      else if (kind === 'articles') payload.delete_articles = ids;
    });

    return payload;
  },

  async saveForm(root) {
    const form = root.closest('.sponsor-edit-form') || root;
    const id = form.dataset.sponsorId;
    const payload = this.serializeForm(form);
    if (!payload.contacts.length) {
      APP.toast('At least one contact is required', 'error');
      return;
    }
    try {
      if (id) {
        await API.updateSponsor(id, payload);
        APP.toast(this.singularFor(payload.type) + ' updated', 'success');
      } else {
        await API.createSponsor(payload);
        APP.toast(this.singularFor(payload.type) + ' created', 'success');
        this.closeModal();
      }
      await this.load();
    } catch (e) {
      APP.toast('Failed to save: ' + e.message, 'error');
    }
  },

  async deleteSponsor(id) {
    const s = this.data.find(x => x.sponsor_id == id);
    const name = s ? (s.name || s.contact_name) : this.typeName().toLowerCase();
    if (!await APP.confirm('Delete "' + name + '"? This will remove all of its contacts, emails, notes, orders and articles.', { okText: 'Delete', okClass: 'btn-danger' })) return;
    try {
      await API.deleteSponsor(id);
      APP.toast(this.singularFor(s ? s.type : this.type) + ' deleted', 'success');
      this.expandedId = null;
      delete this._tabs[id];
      await this.load();
    } catch (e) {
      APP.toast('Failed to delete: ' + e.message, 'error');
    }
  },

  openAddModal() {
    const title = document.getElementById('sponsor-modal-title');
    const body = document.getElementById('sponsor-form-body');
    title.textContent = 'Add ' + this.typeName();
    body.innerHTML = this.editFormHtml({ type: this.type });
    this.applyTypeVisibility(body);
    document.getElementById('sponsor-modal').style.display = '';
  },

  closeModal() {
    document.getElementById('sponsor-modal').style.display = 'none';
  },

  removeRow(btn) {
    const kind = btn.dataset.removeKind;
    let row, idAttr;
    if (kind === 'contact') { row = btn.closest('.contact-row'); idAttr = 'contactId'; }
    else if (kind === 'note') { row = btn.closest('.note-row'); idAttr = 'noteId'; }
    else if (kind === 'order') { row = btn.closest('.order-row'); idAttr = 'orderId'; }
    else if (kind === 'article') { row = btn.closest('.article-row'); idAttr = 'articleId'; }
    if (!row) return;

    const form = row.closest('.sponsor-edit-form');
    if (form && row.dataset[idAttr]) {
      const hidden = form.querySelector(`.deleted-ids[data-kind="${kind === 'contact' ? 'contacts' : kind + 's'}"]`);
      if (hidden) {
        const ids = hidden.value ? hidden.value.split(',').filter(Boolean) : [];
        ids.push(row.dataset[idAttr]);
        hidden.value = ids.join(',');
      }
    }
    row.remove();
    const container = row.parentElement;
    if (container && !container.querySelector(kind === 'contact' ? '.contact-row' : (kind === 'note' ? '.note-row' : `.${kind}-row`))) {
      if (kind === 'contact') {
        container.insertAdjacentHTML('beforeend', this.contactRowHtml(null));
      } else {
        const placeholder = kind === 'note'
          ? '<div class="no-rows">No notes yet.</div>'
          : `<tr class="${kind}-row"><td colspan="${kind === 'article' ? 5 : 6}" class="no-rows">No ${kind}s yet.</td></tr>`;
        container.insertAdjacentHTML('beforeend', placeholder);
      }
    }
  },

  addRow(kind, root) {
    const html = kind === 'note'
      ? this.noteRowHtml(null)
      : kind === 'order' ? this.orderRowHtml(null)
      : kind === 'article' ? this.articleRowHtml(null)
      : this.contactRowHtml(null);
    const tbody = root.querySelector(kind === 'note' ? '.note-rows' : kind === 'contact' ? '.contact-rows' : `.${kind}-rows`);
    if (!tbody) return;
    const placeholder = tbody.querySelector('.no-rows');
    if (placeholder) placeholder.remove();
    tbody.insertAdjacentHTML('beforeend', html);
    const inputs = tbody.lastElementChild.querySelectorAll('input, select, textarea');
    if (inputs.length) inputs[0].focus();
  },

  initEvents() {
    if (this._initialized) return;
    this._initialized = true;

    const container = document.getElementById('sponsors-view');
    if (!container) return;

    container.addEventListener('click', (e) => {
      const typeTab = e.target.closest('.sponsor-type-tabs .tab-btn');
      if (typeTab) { this.switchType(parseInt(typeTab.dataset.sponsorType)); return; }

      const detailTab = e.target.closest('.sponsor-tabs .tab-btn');
      if (detailTab) { this.switchTab(detailTab.closest('.sponsor-edit-form'), detailTab.dataset.spTab); return; }

      const addBtn = e.target.closest('#sponsor-add-btn');
      if (addBtn) { this.openAddModal(); return; }

      const sortTh = e.target.closest('.sponsor-table th[data-col]');
      if (sortTh) {
        const col = sortTh.dataset.col;
        if (this.sortCol === col) this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
        else { this.sortCol = col; this.sortDir = 'asc'; }
        this.load();
        return;
      }

      const clearBtn = e.target.closest('#sponsor-search-clear');
      if (clearBtn) {
        const input = document.getElementById('sponsor-search');
        if (input) input.value = '';
        this.search = '';
        clearBtn.style.display = 'none';
        this.load();
        return;
      }

      const mainRow = e.target.closest('.sponsor-main-row');
      if (mainRow && !e.target.closest('button, select, input, textarea')) {
        const id = parseInt(mainRow.dataset.sponsorId);
        this.expandedId = this.expandedId === id ? null : id;
        this.render();
        return;
      }

      const saveBtn = e.target.closest('.sponsor-save-btn');
      if (saveBtn) { this.saveForm(saveBtn.closest('.sponsor-edit-form')); return; }

      const deleteBtn = e.target.closest('.sponsor-delete-btn');
      if (deleteBtn) {
        const id = deleteBtn.closest('.sponsor-edit-form').dataset.sponsorId;
        if (id) this.deleteSponsor(id);
        return;
      }

      const removeBtn = e.target.closest('.row-remove');
      if (removeBtn) { this.removeRow(removeBtn); return; }

      const orderAdd = e.target.closest('.order-add');
      if (orderAdd) { this.addRow('order', orderAdd.closest('.sponsor-edit-form')); return; }

      const noteAdd = e.target.closest('.note-add');
      if (noteAdd) { this.addRow('note', noteAdd.closest('.sponsor-edit-form')); return; }

      const articleAdd = e.target.closest('.article-add');
      if (articleAdd) { this.addRow('article', articleAdd.closest('.sponsor-edit-form')); return; }

      const contactAdd = e.target.closest('.contact-add');
      if (contactAdd) { this.addRow('contact', contactAdd.closest('.sponsor-edit-form')); return; }
    });

    container.addEventListener('change', (e) => {
      const statusFilter = e.target.closest('#sponsor-status-filter');
      if (statusFilter) {
        this.status = statusFilter.value;
        this.load();
        return;
      }
      const typeSelect = e.target.closest('.sponsor-type-select');
      if (typeSelect) {
        this.applyTypeVisibility(typeSelect.closest('.sponsor-edit-form'));
      }
    });

    container.addEventListener('input', (e) => {
      const search = e.target.closest('#sponsor-search');
      if (!search) return;
      clearTimeout(this._searchTimer);
      const clearBtn = document.getElementById('sponsor-search-clear');
      this._searchTimer = setTimeout(() => {
        this.search = search.value.trim();
        if (clearBtn) clearBtn.style.display = this.search ? '' : 'none';
        this.load();
      }, 300);
    });

    // Add modal
    const modal = document.getElementById('sponsor-modal');
    if (modal) {
      const close = () => this.closeModal();
      document.getElementById('sponsor-modal-close').addEventListener('click', close);
      document.getElementById('sponsor-modal-cancel').addEventListener('click', close);
      modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
      document.getElementById('sponsor-modal-save').addEventListener('click', () => {
        this.saveForm(document.getElementById('sponsor-form-body'));
      });
      document.getElementById('sponsor-form-body').addEventListener('change', (e) => {
        const typeSelect = e.target.closest('.sponsor-type-select');
        if (typeSelect) this.applyTypeVisibility(typeSelect.closest('.sponsor-edit-form'));
      });
    }
  },

  esc(str) {
    if (!str && str !== 0) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },
};
