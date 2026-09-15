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

  entityTypes() {
    return (APP.entityTypes || []).filter(et => et.is_active == 1);
  },

  entityTypeById(id) {
    return (APP.entityTypes || []).find(et => String(et.id) === String(id)) || null;
  },

  typeName() {
    const et = this.entityTypeById(this.type);
    return et ? et.name : 'Sponsor';
  },

  typeNamePlural() {
    const et = this.entityTypeById(this.type);
    return et ? et.name_plural : 'Sponsors';
  },

  singularFor(type) {
    const et = this.entityTypeById(type);
    return et ? et.name : 'Sponsor';
  },

  kindsForType(type) {
    const et = this.entityTypeById(type);
    return et && Array.isArray(et.track_kinds) ? et.track_kinds : [];
  },

  findKindById(kindId) {
    for (const et of (APP.entityTypes || [])) {
      if (!Array.isArray(et.track_kinds)) continue;
      const k = et.track_kinds.find(k => String(k.id) === String(kindId));
      if (k) return k;
    }
    return null;
  },

  catalogById(catalogId) {
    return (APP.catalogs || []).find(c => String(c.id) === String(catalogId)) || null;
  },

  catalogOptionsHtml(catalogId, sponsorType, selectedId) {
    const catalog = this.catalogById(catalogId);
    if (!catalog) return '<option value="">—</option>';
    const types = (catalog.options || []).filter(o => o.is_active == 1 &&
      (!o.sponsor_types || !o.sponsor_types.length || o.sponsor_types.includes(parseInt(sponsorType))))
      .map(o => `<option value="${o.id}"${String(o.id) === String(selectedId) ? ' selected' : ''}>${this.esc(o.name)}</option>`)
      .join('');
    return '<option value="">—</option>' + types;
  },

  async load() {
    try {
      this.data = await API.getSponsors({ entity_type_id: this.type, status: this.status, search: this.search });
      this.render();
    } catch (e) {
      const c = document.getElementById('sponsors-view');
      if (c) c.innerHTML = '<div class="sponsor-empty">Failed to load ' + this.typeNamePlural() + ': ' + this.esc(e.message) + '</div>';
    }
  },

  switchType(type) {
    this.type = type;
    this.expandedId = null;
    this._tabs = {};
    sessionStorage.setItem('sponsor-type', String(this.type));
    this.load();
  },

  render() {
    const container = document.getElementById('sponsors-view');
    if (!container) return;

    const types = this.entityTypes();
    const typeName = this.typeName();
    let html = '<div class="sponsors-toolbar">';
    html += '<div class="sponsor-type-tabs">';
    for (const et of types) {
      html += `<button class="tab-btn${this.type == et.id ? ' active' : ''}" data-sponsor-type="${et.id}">${this.esc(et.name_plural)}</button>`;
    }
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

    const et = this.entityTypeById(this.type);
    const fees = et && et.fees ? et.fees : [];
    const kinds = this.kindsForType(this.type);

    const sortClass = (col) => this.sortCol === col ? ` class="sort-${this.sortDir}"` : '';
    html += '<table class="data-table sponsor-table">';
    html += '<thead><tr>';
    html += '<th style="width:24px"></th>';
    html += `<th data-col="name"${sortClass('name')}>Company</th>`;
    html += `<th data-col="contact"${sortClass('contact')}>Contact</th>`;
    html += '<th>Emails</th>';
    html += `<th data-col="status"${sortClass('status')}>Status</th>`;
    for (const fee of fees) html += `<th data-col="fee-${fee.id}">${this.esc(fee.name)}</th>`;
    for (const k of kinds) html += `<th data-col="rec-${k.id}"${sortClass('rec-' + k.id)}>${this.esc(k.name_plural)}</th>`;
    html += '</tr></thead><tbody>';

    const colCount = 5 + fees.length + kinds.length;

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
        }
        else if (this.sortCol && this.sortCol.indexOf('rec-') === 0) {
          const kindId = parseInt(this.sortCol.slice(4));
          va = (a.records || {})[kindId] || 0; vb = (b.records || {})[kindId] || 0;
        }
        else if (this.sortCol && this.sortCol.indexOf('fee-') === 0) {
          const feeId = parseInt(this.sortCol.slice(4));
          va = ((a.fees || {})[feeId] || '').toLowerCase();
          vb = ((b.fees || {})[feeId] || '').toLowerCase();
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
      const statusColor = APP.sponsorStatusColor(statusSlug);
      const companyName = s.name || s.contact_name || '-';
      const multiHint = (parseInt(s.contact_count, 10) || 1) > 1 ? ` <span class="sponsor-contact-count">(${s.contact_count} contacts)</span>` : '';
      html += `<tr class="sponsor-main-row" data-sponsor-id="${s.sponsor_id}">`;
      html += `<td class="sponsor-toggle">${expanded ? '&#9660;' : '&#9654;'}</td>`;
      html += `<td class="sponsor-name-cell"><strong>${this.esc(companyName)}</strong>${multiHint}</td>`;
      html += `<td>${this.esc(s.contact_name || '-')}</td>`;
      html += `<td class="sponsor-emails">${this.esc(s.emails || '')}</td>`;
      html += `<td><span class="sponsor-status${statusColor ? ' status-pill' : ' status-' + statusSlug}"${statusColor ? ` style="--pill-color:${statusColor};--pill-text:${APP.contrastText(statusColor)}"` : ''}>${this.esc(s.status || 'Pending')}</span></td>`;
      for (const fee of fees) {
        const val = (s.fees || {})[fee.id];
        html += `<td>${this.esc(val || '-')}</td>`;
      }
      for (const k of kinds) {
        html += `<td>${(s.records || {})[k.id] || 0}</td>`;
      }
      html += '</tr>';
      if (expanded) {
        html += `<tr class="sponsor-detail-row" data-sponsor-id="${s.sponsor_id}"><td colspan="${colCount}"><div class="sponsor-detail-body"><div class="sponsor-loading">Loading...</div></div></td></tr>`;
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

  feesMap(s) {
    const map = {};
    if (Array.isArray(s.fees)) {
      for (const f of s.fees) map[f.fee_type_id] = f.value || '';
    } else if (s.fees && typeof s.fees === 'object') {
      for (const k in s.fees) map[k] = s.fees[k] || '';
    }
    return map;
  },

  feeFieldsHtmlForType(entityTypeId, valueMap, isNew) {
    const et = this.entityTypeById(entityTypeId);
    if (!et || et.category !== 'fee') return '';
    return (et.fees || []).map(f => {
      let v = valueMap && f.id in valueMap ? (valueMap[f.id] || '') : '';
      if (v === '' && isNew && f.default_value) v = f.default_value;
      return `<div class="form-group">
        <label>${this.esc(f.name)}</label>
        <input type="text" class="sponsor-fee-input" data-fee-id="${f.id}" value="${this.esc(v)}">
      </div>`;
    }).join('');
  },

  extractCurrentFees(root) {
    const map = {};
    root.querySelectorAll('.sponsor-fee-input').forEach(inp => {
      map[inp.dataset.feeId] = inp.value;
    });
    return map;
  },

  fieldInputHtml(kind, field, value, isLinked, sponsorType, isNew) {
    const key = field.field_key;
    const ro = isLinked && field.sync_from ? ' readonly' : '';
    const roTitle = isLinked && field.sync_from ? ` title="Synced from the linked ${t('project_singular')}"` : '';
    const esc = this.esc.bind(this);
    switch (field.field_type) {
      case 'date':
        const val = value || (isNew && !ro ? todayStr() : '');
        return `<input type="date" class="kind-field" data-field-key="${key}" value="${esc(val)}"${ro}${roTitle}>`;
      case 'textarea':
        return `<textarea rows="2" class="kind-field" data-field-key="${key}"${ro}${roTitle}>${esc(value || '')}</textarea>`;
      case 'select': {
        let opts = [];
        if (Array.isArray(field.options)) opts = field.options.filter(Boolean).map(o => ({ v: o, l: o }));
        else if (typeof field.options === 'string') {
          const s = field.options.trim();
          if (s.startsWith('[')) {
            try { opts = (JSON.parse(s) || []).filter(Boolean).map(o => ({ v: o, l: o })); } catch (e) { opts = []; }
          } else {
            opts = s.split(/\r?\n/).map(o => o.trim()).filter(Boolean).map(o => ({ v: o, l: o }));
          }
        }
        return `<select class="kind-field" data-field-key="${key}">
          <option value="">—</option>
          ${opts.map(o => `<option value="${esc(o.v)}"${String(o.v) === String(value == null ? '' : value) ? ' selected' : ''}>${esc(o.l)}</option>`).join('')}
        </select>${ro ? '' : ''}`;
      }
      case 'catalog': {
        const catalogId = field.catalog_id || '';
        return `<select class="kind-field catalog-select" data-field-key="${key}" data-catalog-id="${catalogId}">
          ${this.catalogOptionsHtml(catalogId, sponsorType, value)}
        </select>`;
      }
      case 'number':
        return `<input type="number" step="any" class="kind-field" data-field-key="${key}" value="${esc(value || '')}"${ro}${roTitle}>`;
      case 'url':
        return `<input type="url" class="kind-field" data-field-key="${key}" value="${esc(value || '')}"${ro}${roTitle}>`;
      default:
        return `<input type="text" class="kind-field" data-field-key="${key}" value="${esc(value == null ? '' : value)}"${ro}${roTitle}>`;
    }
  },

  kindRowHtml(kind, rec, sponsorType) {
    rec = rec || {};
    const data = rec.data || {};
    const isLinked = !!rec.project_id;
    const fields = kind.fields || [];
    const colCount = fields.length + (kind.link_to_project == 1 ? 1 : 0) + 1;
    let html = `<tr class="kind-row"${rec.id ? ` data-record-id="${rec.id}"` : ''}${rec.project_id ? ` data-project-id="${rec.project_id}"` : ''}>`;
    for (const f of fields) {
      html += `<td>${this.fieldInputHtml(kind, f, data[f.field_key], isLinked, sponsorType, !rec.id)}</td>`;
    }
    if (kind.link_to_project == 1) {
      html += `<td class="src-col">${isLinked
        ? `<span class="sponsor-linked-badge" title="Linked from a ${t('project_singular')} — auto fields sync from it">&#8635; ${this.esc(rec.project_title || t('project_singular'))}</span>`
        : '—'}</td>`;
    }
    html += `<td><button type="button" class="row-remove" data-remove-kind="record" data-kind-id="${kind.id}" title="Remove row">&times;</button></td>`;
    html += '</tr>';
    return { html, colCount };
  },

  kindSectionHtml(kind, records, sponsorType) {
    const rows = (records && records[kind.id]) || [];
    const fields = kind.fields || [];
    const rowCount = fields.length + (kind.link_to_project == 1 ? 1 : 0) + 1;

    let header = '<thead><tr>';
    for (const f of fields) {
      header += `<th>${this.esc(f.label)}${f.sync_from ? ` <span class="hint-sync" title="Auto-filled from the linked ${t('project_singular')}">auto</span>` : ''}</th>`;
    }
    if (kind.link_to_project == 1) header += '<th class="src-col">' + t('project_singular') + '</th>';
    header += '<th style="width:24px"></th></tr></thead>';

    let bodyRows = '';
    for (const rec of rows) {
      const { html } = this.kindRowHtml(kind, rec, sponsorType);
      bodyRows += html;
    }
    if (!bodyRows) {
      bodyRows = `<tr class="kind-row"><td colspan="${rowCount}" class="no-rows">No ${kind.name_plural.toLowerCase()} yet.</td></tr>`;
    }

    return `
      <div class="sponsor-section sponsor-kind-section" data-kind-id="${kind.id}">
        <div class="sponsor-section-head">
          <h4>${this.esc(kind.name_plural)}</h4>
          <button type="button" class="btn btn-ghost btn-sm kind-add" data-kind-id="${kind.id}">+ Add ${kind.name_singular}</button>
        </div>
        <table class="inner-data-table kind-table">
          ${header}
          <tbody class="kind-rows">
            ${bodyRows}
          </tbody>
        </table>
        <button type="button" class="btn btn-ghost btn-sm kind-add" data-kind-id="${kind.id}">+ Add ${kind.name_singular}</button>
        <input type="hidden" class="deleted-ids" data-kind="record" data-kind-id="${kind.id}">
      </div>`;
  },

  editFormHtml(s, tabbed) {
    const isNew = !s.id;
    const entityTypeId = s.entity_type_id != null ? parseInt(s.entity_type_id) : this.type;
    const contactRows = (s.contacts && s.contacts.length ? s.contacts : [null]).map(c => this.contactRowHtml(c)).join('');
    const noteRows = (s.notes || []).map(n => this.noteRowHtml(n)).join('');

    const kindBlocks = this.kindsForType(entityTypeId).map(k =>
      this.kindSectionHtml(k, s.kind_records, entityTypeId)
    ).join('');

    const typeOptions = this.entityTypes().map(et =>
      `<option value="${et.id}"${parseInt(entityTypeId) === parseInt(et.id) ? ' selected' : ''}>${this.esc(et.name)}</option>`
    ).join('');

    const feeValueMap = this.feesMap(s);

    const fieldsHtml = `
        <div class="sponsor-fields-grid">
          <div class="form-group">
            <label>Company</label>
            <input name="sponsor-name" value="${this.esc(s.name || '')}" placeholder="Optional — blank means the contact is the company">
          </div>
          <div class="form-group">
            <label>${t('entity_type_singular')}</label>
            <select name="sponsor-type" class="sponsor-type-select">
              ${typeOptions}
            </select>
          </div>
          <div class="sponsor-fee-fields">
            ${this.feeFieldsHtmlForType(entityTypeId, feeValueMap, !s.id)}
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
          <div class="sponsor-section-head">
            <h4>Contacts <span class="section-required">*</span></h4>
            <button type="button" class="btn btn-ghost btn-sm contact-add">+ Add Contact</button>
          </div>
          <div class="contact-rows">
            ${contactRows}
          </div>
          <button type="button" class="btn btn-ghost btn-sm contact-add">+ Add Contact</button>
          <input type="hidden" class="deleted-ids" data-kind="contacts">
        </div>`;

    const noteHtml = `
        <div class="sponsor-section sponsor-note-section">
          <div class="sponsor-section-head">
            <h4>Notes Log</h4>
            <button type="button" class="btn btn-ghost btn-sm note-add">+ Add Note</button>
          </div>
          <div class="sponsor-note-rows note-rows">
            ${noteRows || '<div class="no-rows">No notes yet.</div>'}
          </div>
          <button type="button" class="btn btn-ghost btn-sm note-add">+ Add Note</button>
          <input type="hidden" class="deleted-ids" data-kind="notes">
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
        ${kindBlocks}
        ${noteHtml}
        ${actionsHtml}
      </div>`;
    }

    const activeTab = this._tabs[s.id] || 'details';
    const tabBtn = (name, label, cls) =>
      `<button type="button" class="tab-btn${cls || ''}${activeTab === name ? ' active' : ''}" data-sp-tab="${name}">${label}</button>`;
    const pane = (name, inner, extraCls, extraAttrs = '') =>
      `<div class="tab-content sponsor-pane${extraCls || ''}${activeTab === name ? ' active' : ''}" data-sp-pane="${name}"${extraAttrs}>${inner}</div>`;

    const kindTabs = this.kindsForType(entityTypeId).map(k =>
      tabBtn('kind-' + k.id, this.esc(k.name_plural), ' sponsor-kind-tab')
    ).join('');
    const kindPanes = this.kindsForType(entityTypeId).map(k =>
      pane('kind-' + k.id, this.kindSectionHtml(k, s.kind_records, entityTypeId), ' sponsor-kind-block sponsor-kind-pane', ` data-kind-id="${k.id}"`)
    ).join('');

    return `
      <div class="sponsor-edit-form" data-sponsor-id="${s.id || ''}">
        <div class="tabs sponsor-tabs" role="tablist">
          ${tabBtn('details', 'Details')}
          ${kindTabs}
          ${tabBtn('notes', 'Notes')}
        </div>
        ${pane('details', fieldsHtml + contactsHtml)}
        ${kindPanes}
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

  noteRowHtml(n) {
    n = n || {};
    const date = n.note_date || (n.id ? '' : todayStr());
    return `<div class="note-row"${n.id ? ` data-note-id="${n.id}"` : ''}>
      <input name="note-date" type="date" class="note-date" value="${this.esc(date)}">
      <input name="note-content" class="note-content" value="${this.esc(n.note_content || '')}">
      <button type="button" class="row-remove" data-remove-kind="note">&times;</button>
    </div>`;
  },

  currentSponsorType(root) {
    const select = root.querySelector('.sponsor-type-select');
    return select && select.value ? parseInt(select.value) : this.type;
  },

  refreshCatalogOptions(root) {
    const sponsorType = this.currentSponsorType(root);
    root.querySelectorAll('.catalog-select').forEach(sel => {
      const catalogId = parseInt(sel.dataset.catalogId);
      const prev = sel.value;
      sel.innerHTML = this.catalogOptionsHtml(catalogId, sponsorType, prev);
    });
  },

  applyTypeVisibility(root) {
    const select = root.querySelector('.sponsor-type-select');
    if (!select) return;
    const id = select.value ? parseInt(select.value) : this.type;
    const et = this.entityTypeById(id);
    const wantsFeeFields = !!(et && et.category === 'fee');
    const validKinds = this.kindsForType(id);
    const validSet = new Set(validKinds.map(k => String(k.id)));

    const feeWrap = root.querySelector('.sponsor-fee-fields');
    if (feeWrap) {
      const form = root.closest('.sponsor-edit-form');
      const isNew = !(form && form.dataset.sponsorId);
      feeWrap.innerHTML = wantsFeeFields ? this.feeFieldsHtmlForType(id, this.extractCurrentFees(root), isNew) : '';
    }

    root.querySelectorAll('.sponsor-kind-block, .sponsor-kind-section').forEach(block => {
      block.style.display = validSet.has(String(block.dataset.kindId)) ? '' : 'none';
    });
    root.querySelectorAll('.sponsor-kind-tab').forEach(btn => {
      btn.style.display = validSet.has(String(btn.dataset.spTab.slice(5))) ? '' : 'none';
    });

    const activeBtn = root.querySelector('.sponsor-tabs .tab-btn.active');
    if (activeBtn && activeBtn.style.display === 'none') {
      const firstVisible = [...root.querySelectorAll('.sponsor-tabs .tab-btn')].find(b => b.style.display !== 'none');
      this.switchTab(root, firstVisible ? firstVisible.dataset.spTab : 'details');
    }

    this.refreshCatalogOptions(root);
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
      entity_type_id: parseInt(val('select[name="sponsor-type"]')) || null,
      contacts: [],
      delete_contacts: [],
      notes: [],
      delete_notes: [],
      kind_records: [],
      delete_kind_records: [],
      fees: [],
    };

    root.querySelectorAll('.sponsor-fee-input').forEach(input => {
      payload.fees.push({ fee_type_id: parseInt(input.dataset.feeId), value: input.value.trim() });
    });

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

    root.querySelectorAll('.sponsor-kind-block, .sponsor-kind-section').forEach(block => {
      const kindId = parseInt(block.dataset.kindId);
      if (block.style.display === 'none') return;

      block.querySelectorAll('.kind-row').forEach(row => {
        if (row.classList.contains('no-rows')) return;
        const item = { track_kind_id: kindId, data: {} };
        row.querySelectorAll('[data-field-key]').forEach(inp => {
          const v = inp.value;
          item.data[inp.dataset.fieldKey] = v !== '' ? v : null;
        });
        if (row.dataset.recordId) item.id = parseInt(row.dataset.recordId);
        if (row.dataset.projectId) item.project_id = parseInt(row.dataset.projectId);

        const hasValue = Object.values(item.data).some(x => x !== null && x !== '');
        if (!hasValue && !item.id && !item.project_id) return;
        payload.kind_records.push(item);
      });
    });

    // Delete IDs are collected from every block, hidden or not
    root.querySelectorAll('.deleted-ids[data-kind="record"]').forEach(hidden => {
      const ids = hidden.value.split(',').map(s => s.trim()).filter(Boolean).map(Number);
      payload.delete_kind_records.push(...ids);
    });
    root.querySelectorAll('.deleted-ids').forEach(hidden => {
      if (hidden.dataset.kind === 'record') return;
      const ids = hidden.value.split(',').map(s => s.trim()).filter(Boolean).map(Number);
      if (hidden.dataset.kind === 'contacts') payload.delete_contacts = ids;
      else if (hidden.dataset.kind === 'notes') payload.delete_notes = ids;
    });

    payload.delete_kind_records = [...new Set(payload.delete_kind_records)];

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
        APP.toast(this.singularFor(payload.entity_type_id) + ' updated', 'success');
      } else {
        await API.createSponsor(payload);
        APP.toast(this.singularFor(payload.entity_type_id) + ' created', 'success');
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
    if (!await APP.confirm('Delete "' + name + '"? This will remove all of its contacts, emails, notes, fees and kind records.', { okText: 'Delete', okClass: 'btn-danger' })) return;
    try {
      await API.deleteSponsor(id);
      APP.toast(this.singularFor(s ? s.entity_type_id : this.type) + ' deleted', 'success');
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
    body.innerHTML = this.editFormHtml({ entity_type_id: this.type });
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
    else if (kind === 'record') { row = btn.closest('.kind-row'); idAttr = 'recordId'; }
    if (!row) return;

    const form = row.closest('.sponsor-edit-form');
    if (form && row.dataset[idAttr]) {
      const block = row.closest('[data-kind-id]');
      const hidden = block ? block.querySelector('.deleted-ids[data-kind="record"]') : null;
      if (hidden) {
        const ids = hidden.value ? hidden.value.split(',').filter(Boolean) : [];
        ids.push(row.dataset[idAttr]);
        hidden.value = ids.join(',');
      }
    }
    row.remove();
    const container = row.parentElement;
    if (container && !container.querySelector(kind === 'contact' ? '.contact-row' : (kind === 'note' ? '.note-row' : '.kind-row'))) {
      if (kind === 'contact') {
        container.insertAdjacentHTML('beforeend', this.contactRowHtml(null));
      } else if (kind === 'note') {
        container.insertAdjacentHTML('beforeend', '<div class="no-rows">No notes yet.</div>');
      } else {
        const block = container.closest('.sponsor-kind-section');
        const fields = block ? ((this.findKindById(parseInt(block.dataset.kindId)) || {}).fields || []) : [];
        const colCount = fields.length + 1 + 1;
        container.insertAdjacentHTML('beforeend', `<tr class="kind-row"><td colspan="${colCount}" class="no-rows">No items yet.</td></tr>`);
      }
    }
  },

  addRow(kind, root) {
    const html = kind === 'note' ? this.noteRowHtml(null) : this.contactRowHtml(null);
    const tbody = root.querySelector(kind === 'note' ? '.note-rows' : '.contact-rows');
    if (!tbody) return;
    const placeholder = tbody.querySelector('.no-rows');
    if (placeholder) placeholder.remove();
    const atTop = kind === 'note';
    tbody.insertAdjacentHTML(atTop ? 'afterbegin' : 'beforeend', html);
    const inputs = (atTop ? tbody.firstElementChild : tbody.lastElementChild).querySelectorAll('input, select, textarea');
    if (inputs.length) { inputs[0].focus(); inputs[0].scrollIntoView({ block: 'nearest' }); }
  },

  addKindRow(kindId, root) {
    const kind = this.findKindById(kindId);
    if (!kind) return;
    const block = root.querySelector(`.sponsor-kind-block[data-kind-id="${kindId}"], .sponsor-kind-section[data-kind-id="${kindId}"]`);
    if (!block) return;
    const tbody = block.querySelector('.kind-rows');
    if (!tbody) return;
    const placeholder = tbody.querySelector('.no-rows');
    if (placeholder) placeholder.remove();
    const { html } = this.kindRowHtml(kind, null, this.currentSponsorType(root));
    tbody.insertAdjacentHTML('afterbegin', html);
    const inputs = tbody.firstElementChild.querySelectorAll('input, select, textarea');
    if (inputs.length) { inputs[0].focus(); inputs[0].scrollIntoView({ block: 'nearest' }); }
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

      const kindAdd = e.target.closest('.kind-add');
      if (kindAdd) { this.addKindRow(parseInt(kindAdd.dataset.kindId), kindAdd.closest('.sponsor-edit-form')); return; }

      const noteAdd = e.target.closest('.note-add');
      if (noteAdd) { this.addRow('note', noteAdd.closest('.sponsor-edit-form')); return; }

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
      document.getElementById('sponsor-form-body').addEventListener('click', (e) => {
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
        const kindAdd = e.target.closest('.kind-add');
        if (kindAdd) { this.addKindRow(parseInt(kindAdd.dataset.kindId), kindAdd.closest('.sponsor-edit-form')); return; }
        const noteAdd = e.target.closest('.note-add');
        if (noteAdd) { this.addRow('note', noteAdd.closest('.sponsor-edit-form')); return; }
        const contactAdd = e.target.closest('.contact-add');
        if (contactAdd) { this.addRow('contact', contactAdd.closest('.sponsor-edit-form')); return; }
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
    return d.innerHTML.replace(/"/g, '&quot;');
  },
};