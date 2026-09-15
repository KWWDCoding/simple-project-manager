const APP = {
  user: null,
  companies: [],
  types: [],
  statuses: [],
  catalogs: [],
  trackKinds: [],
  projects: [],
  filters: { company_id: '', type_id: '', status_id: '', search: '' },
  currentView: 'kanban',
  loading: false,
  typeStatuses: [],
  typePipelines: {},
  kanbanTypeId: null,
  _typeSortables: [],
  _partsProjectId: null,
  _activityOffset: 0,
  _activityTotal: 0,
  userPrefs: { new_project_shortcut: 'alt+n' },

  async init() {
    // Apply saved dark mode theme immediately
    const savedTheme = localStorage.getItem('theme') || 'light';
    this._applyTheme(savedTheme);

    // Set footer year
    const footerYear = document.getElementById('footer-year');
    if (footerYear) footerYear.textContent = new Date().getFullYear();
    document.getElementById('dark-toggle').addEventListener('click', () => {
      const current = document.documentElement.getAttribute('data-theme');
      const next = current === 'dark' ? 'light' : 'dark';
      this._applyTheme(next);
      localStorage.setItem('theme', next);
    });

    // Always bind login listeners (needed before auth check)
    document.getElementById('login-btn').addEventListener('click', () => this.handleLogin());
    document.getElementById('login-password').addEventListener('keydown', e => {
      if (e.key === 'Enter') this.handleLogin();
    });

    // Password reset listeners
    document.getElementById('forgot-password-link').addEventListener('click', e => {
      e.preventDefault();
      this.showResetRequest();
    });
    document.getElementById('back-to-login-link').addEventListener('click', () => {
      this.showLoginForm();
    });
    document.getElementById('back-to-login-after-reset').addEventListener('click', () => {
      this.showLoginForm();
    });
    document.getElementById('reset-request-btn').addEventListener('click', () => this.sendResetLink());
    document.getElementById('reset-email').addEventListener('keydown', e => {
      if (e.key === 'Enter') this.sendResetLink();
    });
    document.getElementById('reset-password-btn').addEventListener('click', () => this.submitResetPassword());
    document.getElementById('reset-password-confirm').addEventListener('keydown', e => {
      if (e.key === 'Enter') this.submitResetPassword();
    });

    // Account setup listeners
    document.getElementById('setup-btn').addEventListener('click', () => this.submitSetup());
    document.getElementById('setup-confirm').addEventListener('keydown', e => {
      if (e.key === 'Enter') this.submitSetup();
    });

    // Load custom terms (no auth needed for app_name on login page)
    try {
      const terms = await API.getTerms();
      TERMS = { ...DEFAULT_TERMS, ...terms };
    } catch (e) {
      TERMS = { ...DEFAULT_TERMS };
    }
    document.getElementById('filter-search').placeholder = 'Search ' + t('project_plural') + '...';
    applyTerms();

    // Check for password reset token
    const params = new URLSearchParams(location.search);
    const resetToken = params.get('reset');
    const setupToken = params.get('setup');
    if (resetToken || setupToken) {
      document.getElementById('login-screen').style.display = '';
    }
    if (resetToken) {
      this.showResetForm(resetToken);
      return;
    }
    if (setupToken) {
      this.showSetupForm(setupToken);
      return;
    }

    // Check auth
    try {
      this.user = await API.checkSession();
    } catch (e) {
      this.showLogin();
      return;
    }

    if (!this.user) {
      this.showLogin();
      return;
    }

    this.hideLogin();
    applyTerms(); // re-apply now that main-app is visible

    // Load user preferences
    try {
      const prefs = await API.getUserPrefs();
      this.userPrefs = { new_project_shortcut: 'alt+n', days_between_parts: 7, ...prefs };
    } catch (e) {
      this.userPrefs = { new_project_shortcut: 'alt+n', days_between_parts: 7 };
    }

    // Load reference data
    await this.loadReferenceData();

    // Restore kanban type tab, default to All
    this.kanbanTypeId = sessionStorage.getItem('kanban-type-id');
    if (this.kanbanTypeId === null) {
      this.kanbanTypeId = '';
    }
    this.filters.type_id = this.kanbanTypeId;

    // Set role flags before listeners and rendering
    this.isSuperAdmin = this.user.role === 'super_admin';
    this.isRegularAdmin = this.user.role === 'admin';
    this.canEdit = this.user.role !== 'viewer';

    // Set up event listeners
    this.setupListeners();

    // Restore sponsors view type and initialize its events
    SponsorsView.type = this.resolveSponsorType(sessionStorage.getItem('sponsor-type'));
    SponsorsView.initEvents();

    // Load projects and render
    await this.refresh();

    // Handle view switching + hash-based initial view
    this.bindViewButtons();
    this.bindAdminTabs();
    this.applyHashView();

    // Show admin button and hide add button if needed
    if (!this.canEdit) {
      document.getElementById('add-project-btn').style.display = 'none';
    }
    if (this.isSuperAdmin || this.isRegularAdmin) {
      document.getElementById('admin-btn').style.display = '';
    }

    // No-access state for non-super_admin users with no company assignments
    if (!this.isSuperAdmin && (!this.user.company_ids || this.user.company_ids.length === 0)) {
      document.getElementById('kanban-view').innerHTML = '<div class="no-access-message"><p>You are not assigned to any ' + t('company_plural').toLowerCase() + '.</p><p><a href="#" class="msg-link" data-msg-subject="Access Request">Contact your administrator to request access</a></p></div>';
      document.getElementById('kanban-view').classList.add('no-access-active');
      document.getElementById('filters-bar').style.display = 'none';
      document.getElementById('view-nav').style.display = 'none';
      document.getElementById('add-project-btn').style.display = 'none';
      document.querySelector('.msg-link').addEventListener('click', (e) => {
        e.preventDefault();
        this.openMessages(e.target.dataset.msgSubject);
      });
      return;
    }

    // Background update check for super_admin (fire-and-forget)
    if (this.isSuperAdmin) {
      API.checkForUpdates().catch(() => {});
    }
  },

  showLogin() {
    document.getElementById('login-screen').style.display = '';
    document.getElementById('main-app').style.display = 'none';
  },

  hideLogin() {
    document.getElementById('login-screen').style.display = 'none';
    document.getElementById('main-app').style.display = '';
    const rb = document.getElementById('role-badge');
    rb.textContent = this.user.role.replace('_', ' ');
    rb.className = 'role-badge role-' + this.user.role;
    document.getElementById('user-display').textContent = this.user.display_name;
    document.getElementById('messages-btn').style.display = '';
    this.startUnreadPolling();
  },

  showLoginForm() {
    document.getElementById('login-error').textContent = '';
    document.getElementById('login-error').style.color = '';
    document.getElementById('reset-request-error').textContent = '';
    document.getElementById('forgot-password-link').style.display = '';
    document.getElementById('login-form-section').style.display = '';
    document.getElementById('reset-request-section').style.display = 'none';
    document.getElementById('reset-password-section').style.display = 'none';
    document.getElementById('reset-success-section').style.display = 'none';
    document.getElementById('setup-account-section').style.display = 'none';
  },

  showResetRequest() {
    document.getElementById('login-error').textContent = '';
    document.getElementById('login-error').style.color = '';
    document.getElementById('reset-request-error').textContent = '';
    document.getElementById('reset-email').value = document.getElementById('login-username').value;
    document.getElementById('login-form-section').style.display = 'none';
    document.getElementById('reset-request-section').style.display = '';
    document.getElementById('reset-password-section').style.display = 'none';
    document.getElementById('reset-success-section').style.display = 'none';
    document.getElementById('reset-email').focus();
  },

  async sendResetLink() {
    const email = document.getElementById('reset-email').value.trim();
    const errorEl = document.getElementById('reset-request-error');
    if (!email || !email.includes('@')) { errorEl.textContent = 'Please enter a valid email'; return; }
    errorEl.textContent = '';
    document.getElementById('reset-request-btn').disabled = true;
    document.getElementById('reset-request-btn').textContent = 'Sending...';
    try {
      await API.requestPasswordReset(email);
      this.showLoginForm();
      document.getElementById('login-error').textContent = 'If that email is registered, a reset link has been sent.';
    } catch (e) {
      errorEl.textContent = e.message || 'Failed to send reset link';
    }
    document.getElementById('reset-request-btn').disabled = false;
    document.getElementById('reset-request-btn').textContent = 'Send Reset Link';
  },

  async showResetForm(token) {
    this.showLogin();
    document.getElementById('login-form-section').style.display = 'none';
    document.getElementById('reset-request-section').style.display = 'none';
    document.getElementById('reset-password-section').style.display = 'none';
    document.getElementById('reset-success-section').style.display = 'none';
    try {
      const result = await API.validateResetToken(token);
      document.getElementById('reset-password-desc').textContent = 'Set a new password for ' + result.email;
      this._resetToken = token;
      document.getElementById('reset-password-section').style.display = '';
      document.getElementById('reset-password-new').focus();
    } catch (e) {
      document.getElementById('login-error').textContent = e.message || 'Invalid or expired reset link. Please request a new one.';
      document.getElementById('login-form-section').style.display = '';
    }
  },

  async submitResetPassword() {
    const password = document.getElementById('reset-password-new').value;
    const confirm = document.getElementById('reset-password-confirm').value;
    const errorEl = document.getElementById('reset-password-error');
    if (!this._resetToken) { errorEl.textContent = 'Session expired. Please request a new reset link.'; return; }
    if (password.length < 4) { errorEl.textContent = 'Password must be at least 4 characters'; return; }
    if (password !== confirm) { errorEl.textContent = 'Passwords do not match'; return; }
    errorEl.textContent = '';
    document.getElementById('reset-password-btn').disabled = true;
    document.getElementById('reset-password-btn').textContent = 'Resetting...';
    try {
      await API.completePasswordReset(this._resetToken, password, confirm);
      this._resetToken = null;
      document.getElementById('reset-password-section').style.display = 'none';
      document.getElementById('reset-success-section').style.display = '';
      // Clean URL
      history.replaceState({}, '', location.pathname);
    } catch (e) {
      errorEl.textContent = e.message || 'Failed to reset password';
    }
    document.getElementById('reset-password-btn').disabled = false;
    document.getElementById('reset-password-btn').textContent = 'Reset Password';
  },

  async showSetupForm(token) {
    this.showLogin();
    document.getElementById('login-form-section').style.display = 'none';
    document.getElementById('reset-request-section').style.display = 'none';
    document.getElementById('reset-password-section').style.display = 'none';
    document.getElementById('reset-success-section').style.display = 'none';
    document.getElementById('setup-account-section').style.display = 'none';
    try {
      const result = await API.validateSetupToken(token);
      document.getElementById('setup-account-desc').textContent = 'Complete your account setup for ' + result.email;
      this._setupToken = token;
      document.getElementById('setup-account-section').style.display = '';
      document.getElementById('setup-display-name').focus();
    } catch (e) {
      document.getElementById('login-error').textContent = e.message || 'Invalid or expired setup link. Contact your admin.';
      document.getElementById('login-form-section').style.display = '';
    }
  },

  async submitSetup() {
    const displayName = document.getElementById('setup-display-name').value.trim();
    const password = document.getElementById('setup-password').value;
    const confirm = document.getElementById('setup-confirm').value;
    const errorEl = document.getElementById('setup-error');
    if (!displayName) { errorEl.textContent = 'Display name is required'; return; }
    if (password.length < 4) { errorEl.textContent = 'Password must be at least 4 characters'; return; }
    if (password !== confirm) { errorEl.textContent = 'Passwords do not match'; return; }
    errorEl.textContent = '';
    document.getElementById('setup-btn').disabled = true;
    document.getElementById('setup-btn').textContent = 'Setting up...';
    try {
      await API.completeSetup(this._setupToken, password, confirm, displayName);
      this._setupToken = null;
      document.getElementById('setup-account-section').style.display = 'none';
      document.getElementById('login-form-section').style.display = '';
      document.getElementById('login-error').textContent = 'Account set up successfully! Please sign in.';
      history.replaceState({}, '', location.pathname);
    } catch (e) {
      errorEl.textContent = e.message || 'Failed to complete setup';
    }
    document.getElementById('setup-btn').disabled = false;
    document.getElementById('setup-btn').textContent = 'Complete Setup';
  },

  async loadReferenceData() {
    try {
      [this.companies, this.types, this.statuses, this.typeStatuses, this.catalogs, this.trackKinds, this.sponsorStatuses, this.entityTypes] = await Promise.all([
        API.getCompanies(),
        API.getTypes(),
        API.getStatuses(),
        API.getTypeStatuses(),
        API.getCatalogs(),
        API.getTrackKinds(),
        API.getSponsorStatuses(),
        API.getEntityTypes(),
      ]);
      this.sponsors = this.buildSponsorRecords(await API.getSponsors());
      this.buildSponsorStatusMap();

      // Build type pipelines map
      this.typePipelines = {};
      for (const ts of this.typeStatuses) {
        if (!this.typePipelines[ts.type_id]) this.typePipelines[ts.type_id] = [];
        this.typePipelines[ts.type_id].push({ id: ts.status_id, name: ts.status_name, color: ts.status_color, sort_order: ts.sort_order });
      }
      for (const typeId in this.typePipelines) {
        this.typePipelines[typeId].sort((a, b) => a.sort_order - b.sort_order);
      }

      // Populate filter dropdowns
      this.populateSelect('filter-company', this.companies, 'id', 'name', 'All ' + t('company_plural'));
      this.populateSelect('filter-type', this.types.filter(t => t.is_active != 0), 'id', 'name', 'All ' + t('type_plural'));
      this.populateSelect('filter-status', this.statuses, 'id', 'name', 'All ' + t('status_plural'));

      // Restore hide-completed checkbox
      if (localStorage.getItem('hide-completed') === 'true') {
        document.getElementById('filter-hide-completed').checked = true;
      }

      // Populate project form dropdowns
      this.populateSelect('project-company', this.companies, 'id', 'name', 'None');
      this.populateSelect('project-type', this.types, 'id', 'name');
      this.populateSelect('project-status', this.statuses, 'id', 'name');
      this.initSponsorPicker();
    } catch (e) {
      this.toast('Failed to load data: ' + e.message, 'error');
    }
  },

  initSponsorPicker() {
    this.sponsorPicker = {
      type: this.resetSponsorType(),
      query: '',
      selected: null,
      focus: -1,
      open: false,
    };
    this.renderSponsorPickerTypeTabs();
    this.renderSponsorList();
    this.setupSponsorPicker();
  },

  resetSponsorType() {
    const types = (this.entityTypes || []).filter(et => et.is_active == 1);
    return types.length ? parseInt(types[0].id) : 0;
  },

  resolveSponsorType(val) {
    const types = (this.entityTypes || []).filter(et => et.is_active == 1);
    if (val != null && types.some(et => String(et.id) === String(val))) return parseInt(val);
    return types.length ? parseInt(types[0].id) : 0;
  },

  renderSponsorPickerTypeTabs() {
    const container = document.getElementById('sponsor-picker-types');
    if (!container) return;
    const st = this.sponsorPicker;
    if (!(this.entityTypes || []).some(et => et.is_active == 1 && String(et.id) === String(st.type))) {
      st.type = this.resetSponsorType();
      st.selected = null;
    }
    container.innerHTML = (this.entityTypes || []).filter(et => et.is_active == 1).map(et =>
      `<button type="button" class="sp-type-tab${String(et.id) === String(st.type) ? ' active' : ''}" data-sp-type="${et.id}" role="tab">${this.esc(et.name)}</button>`
    ).join('');
    this.updateSponsorPickerHint();
  },

  sponsorDisplayName(s) {
    if (!s) return '';
    const first = (s.contacts && s.contacts.length && s.contacts[0].contact_name) || '';
    return s.name || first;
  },

  buildSponsorRecords(rows) {
    const map = new Map();
    for (const r of rows || []) {
      let rec = map.get(r.sponsor_id);
      if (!rec) {
        rec = {
          id: r.sponsor_id,
          name: r.name || null,
          type: r.entity_type_id,
          blacklisted: r.blacklisted,
          contact_count: r.contact_count || 0,
          contacts: [],
        };
        map.set(r.sponsor_id, rec);
      }
      rec.contacts.push({
        contact_name: r.contact_name || '',
        status: r.status,
        emails: String(r.emails || '').split(',').map(x => x.trim()).filter(Boolean),
      });
    }
    return Array.from(map.values());
  },

  sponsorName(id) {
    return (this.sponsors || []).find(s => String(s.id) === String(id)) || null;
  },

  getSponsorList() {
    const st = this.sponsorPicker;
    const q = st.query.trim().toLowerCase();
    return (this.sponsors || []).filter(s => {
      if (s.type != st.type) return false;
      if (!q) return true;
      if ((s.name || '').toLowerCase().includes(q)) return true;
      return (s.contacts || []).some(c =>
        (c.contact_name || '').toLowerCase().includes(q) ||
        (c.emails || []).some(em => em.toLowerCase().includes(q))
      );
    });
  },

  sponsorTypeTag(type) {
    const et = (this.entityTypes || []).find(e => String(e.id) === String(type));
    return et ? et.name : 'Sponsor';
  },

  sponsorTypePlural(type) {
    const et = (this.entityTypes || []).find(e => String(e.id) === String(type));
    return et ? et.name_plural : 'Sponsors';
  },

  renderSponsorList() {
    const list = document.getElementById('sponsor-combo-list');
    if (!list) return;
    const st = this.sponsorPicker;
    const items = this.getSponsorList();
    const typeTerm = this.sponsorTypeTag(st.type);
    list.innerHTML = '';

    const noneRow = document.createElement('div');
    noneRow.className = 'sponsor-combo-item' + (!st.selected ? ' selected' : '') + (st.focus === 0 ? ' focused' : '');
    noneRow.dataset.id = '';
    noneRow.setAttribute('role', 'option');
    noneRow.setAttribute('aria-selected', !st.selected ? 'true' : 'false');
    const noneTop = document.createElement('div');
    noneTop.className = 'sp-combo-top';
    const noneName = document.createElement('span');
    noneName.className = 'sp-name';
    noneName.textContent = 'None';
    const noneTag = document.createElement('span');
    noneTag.className = 'sp-type-tag';
    noneTag.textContent = '\u2013';
    noneTop.appendChild(noneName);
    noneTop.appendChild(noneTag);
    noneRow.appendChild(noneTop);
    list.appendChild(noneRow);

    if (!items.length) {
      const empty = document.createElement('div');
      empty.className = 'sponsor-combo-empty';
      empty.textContent = 'No matching ' + this.sponsorTypePlural(st.type).toLowerCase() + ' found';
      list.appendChild(empty);
      return;
    }

    items.forEach((s, i) => {
      const rowIdx = i + 1;
      const row = document.createElement('div');
      row.className = 'sponsor-combo-item'
        + (String(s.id) === String(st.selected) ? ' selected' : '')
        + (st.focus === rowIdx ? ' focused' : '');
      row.dataset.id = s.id;
      row.setAttribute('role', 'option');
      row.setAttribute('aria-selected', String(s.id) === String(st.selected) ? 'true' : 'false');

      const top = document.createElement('div');
      top.className = 'sp-combo-top';
      const main = document.createElement('span');
      main.className = 'sp-combo-main';
      main.textContent = this.sponsorDisplayName(s);
      const tag = document.createElement('span');
      tag.className = 'sp-type-tag';
      tag.textContent = typeTerm;
      top.appendChild(main);
      top.appendChild(tag);
      row.appendChild(top);

      const first = (s.contacts && s.contacts.length) ? s.contacts[0] : null;
      const firstEmail = first && first.emails && first.emails.length ? first.emails[0] : null;
      const subParts = [];
      if ((parseInt(s.contact_count, 10) || 1) > 1 && first) subParts.push(first.contact_name + ' +' + (s.contact_count - 1) + ' more');
      else if (first) subParts.push(first.contact_name);
      if (firstEmail) subParts.push(firstEmail);
      if (subParts.length) {
        const sub = document.createElement('span');
        sub.className = 'sp-combo-sub';
        sub.textContent = subParts.join(' \u00b7 ');
        row.appendChild(sub);
      }
      list.appendChild(row);
    });
  },

  setSponsorType(type) {
    const st = this.sponsorPicker;
    st.type = type;
    document.querySelectorAll('.sp-type-tab').forEach(btn => {
      btn.classList.toggle('active', String(btn.dataset.spType) === String(type));
    });
    this.updateSponsorPickerHint();
  },

  updateSponsorPickerHint() {
    const hint = document.getElementById('sponsor-picker-hint');
    if (!hint) return;
    const st = this.sponsorPicker;
    const et = (this.entityTypes || []).find(e => String(e.id) === String(st.type));
    const label = et ? et.name : 'Sponsor';
    const kinds = (et && Array.isArray(et.track_kinds) ? et.track_kinds : []).filter(k => k.link_to_project == 1);
    hint.textContent = kinds.length
      ? `Saving this ${t('project_singular')} will record it in the selected ${label}'s ${kinds.map(k => k.name_plural).join(', ')}.`
      : `The selected ${label} type has no ${t('project_singular')}-linked kinds, so saving this ${t('project_singular')} won't create history records.`;
  },

  changeSponsorType(type) {
    this.setSponsorType(type);
    const input = document.getElementById('sponsor-search-input');
    if (input) input.value = '';
    this.sponsorPicker.query = '';
    this.sponsorPicker.focus = -1;
    this.renderSponsorList();
    this.openSponsorList();
  },

  selectSponsor(id) {
    const s = id ? this.sponsorName(id) : null;
    const st = this.sponsorPicker;
    st.selected = id ? String(id) : null;
    document.getElementById('project-sponsor').value = st.selected || '';
    const input = document.getElementById('sponsor-search-input');
    if (input) input.value = s ? this.sponsorDisplayName(s) : '';
    if (s) this.setSponsorType(s.type);
    this.closeSponsorList();
  },

  openSponsorList() {
    const list = document.getElementById('sponsor-combo-list');
    const input = document.getElementById('sponsor-search-input');
    if (!list || this.sponsorPicker.open) return;
    this.sponsorPicker.open = true;
    this.sponsorPicker.focus = -1;
    list.style.display = 'block';
    if (input) input.setAttribute('aria-expanded', 'true');
    this.renderSponsorList();
  },

  closeSponsorList() {
    const st = this.sponsorPicker;
    if (!st.open) return;
    st.open = false;
    st.focus = -1;
    const list = document.getElementById('sponsor-combo-list');
    if (list) list.style.display = 'none';
    const input = document.getElementById('sponsor-search-input');
    if (input) input.setAttribute('aria-expanded', 'false');
  },

  refreshSponsorOptions() {
    return API.getSponsors().then(data => {
      this.sponsors = this.buildSponsorRecords(data);
      const st = this.sponsorPicker;
      if (st.selected) {
        const s = this.sponsorName(st.selected);
        const input = document.getElementById('sponsor-search-input');
        if (input && s) input.value = this.sponsorDisplayName(s);
      }
      this.renderSponsorList();
    }).catch(() => {});
  },

  setupSponsorPicker() {
    if (this._sponsorPickerBound) return;
    this._sponsorPickerBound = true;
    const input = document.getElementById('sponsor-search-input');
    const list = document.getElementById('sponsor-combo-list');
    if (!input || !list) return;

    input.addEventListener('click', () => this.openSponsorList());
    input.addEventListener('focus', () => this.openSponsorList());
    input.addEventListener('input', () => {
      this.sponsorPicker.query = input.value;
      this.sponsorPicker.focus = -1;
      this.renderSponsorList();
      this.openSponsorList();
    });
    input.addEventListener('keydown', e => {
      const st = this.sponsorPicker;
      const rows = list.querySelectorAll('.sponsor-combo-item');
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (rows.length) { st.focus = Math.min(st.focus + 1, rows.length - 1); this.renderSponsorList(); }
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (rows.length) { st.focus = Math.max(st.focus - 1, 0); this.renderSponsorList(); }
      } else if (e.key === 'Enter') {
        if (st.focus >= 0 && rows[st.focus]) {
          e.preventDefault();
          this.selectSponsor(rows[st.focus].dataset.id);
        }
      } else if (e.key === 'Escape') {
        this.closeSponsorList();
        input.blur();
      }
    });

    list.addEventListener('click', e => {
      const row = e.target.closest('.sponsor-combo-item');
      if (row) this.selectSponsor(row.dataset.id);
    });

    const typeTabs = document.getElementById('sponsor-picker-types');
    if (typeTabs) {
      typeTabs.addEventListener('click', e => {
        const btn = e.target.closest('.sp-type-tab');
        if (btn) this.changeSponsorType(Number(btn.dataset.spType));
      });
    }

    const arrow = document.querySelector('.sponsor-combo-arrow');
    if (arrow) arrow.addEventListener('click', e => {
      e.stopPropagation();
      if (this.sponsorPicker.open) this.closeSponsorList();
      else this.openSponsorList();
    });

    document.addEventListener('click', e => {
      if (e.target.closest('#sponsor-picker')) return;
      this.closeSponsorList();
    });
  },

  resetSponsorPicker() {
    const st = this.sponsorPicker;
    st.query = '';
    st.focus = -1;
    st.selected = null;
    document.getElementById('project-sponsor').value = '';
    const input = document.getElementById('sponsor-search-input');
    if (input) input.value = '';
    this.setSponsorType(this.resetSponsorType());
    this.closeSponsorList();
  },

  populateSelect(id, items, valKey, labelKey, placeholder) {
    const sel = document.getElementById(id);
    if (!sel) return;
    sel.innerHTML = '';
    if (placeholder) {
      const opt = document.createElement('option');
      opt.value = '';
      opt.textContent = placeholder;
      sel.appendChild(opt);
    }
    for (const item of items) {
      const opt = document.createElement('option');
      opt.value = item[valKey];
      opt.textContent = item[labelKey];
      sel.appendChild(opt);
    }
  },

  setupListeners() {
    // Logout
    document.getElementById('logout-btn').addEventListener('click', () => this.handleLogout());

    // Profile
    document.getElementById('profile-btn').addEventListener('click', () => this.openProfile());
    document.getElementById('profile-modal-close').addEventListener('click', () => this.closeProfileModal());
    document.getElementById('profile-cancel').addEventListener('click', () => this.closeProfileModal());
    document.getElementById('profile-form').addEventListener('submit', (e) => {
      e.preventDefault();
      this.saveProfile();
    });
    document.getElementById('profile-modal').addEventListener('click', e => {
      if (e.target === e.currentTarget) this.closeProfileModal();
    });

    // Shortcut clear button
    document.getElementById('profile-shortcut-clear').addEventListener('click', () => {
      document.getElementById('profile-shortcut').value = '';
    });

    // Shortcut recording
    const shortcutInput = document.getElementById('profile-shortcut');
    shortcutInput.addEventListener('focus', function onFocus() {
      this.value = '';
      this.classList.add('recording');
      this.placeholder = 'Press keys...';
    });
    shortcutInput.addEventListener('blur', function onBlur() {
      this.classList.remove('recording');
      if (!this.value) this.placeholder = 'Click to set shortcut...';
    });
    shortcutInput.addEventListener('keydown', function onKey(e) {
      e.preventDefault();
      if (e.key === 'Escape' || e.key === 'Backspace') {
        this.value = '';
        this.classList.remove('recording');
        this.placeholder = 'Click to set shortcut...';
        this.blur();
        return;
      }
      const parts = [];
      if (e.ctrlKey) parts.push('Ctrl');
      if (e.altKey) parts.push('Alt');
      if (e.shiftKey) parts.push('Shift');
      let key = e.key;
      if (key === 'Control' || key === 'Alt' || key === 'Shift') return;
      if (key === ' ') key = 'Space';
      parts.push(key.length === 1 ? key.toUpperCase() : key);
      this.value = parts.join('+');
      this.blur();
    });

    // Password section toggle
    document.getElementById('profile-password-toggle').addEventListener('click', () => {
      const body = document.getElementById('profile-password-body');
      const toggle = document.querySelector('#profile-password-toggle .collapsible-toggle');
      const isOpen = body.style.display !== 'none';
      body.style.display = isOpen ? 'none' : '';
      toggle.textContent = isOpen ? '▶' : '▼';
    });

    // Filters
    document.getElementById('filter-company').addEventListener('change', () => this.applyFilters());
    document.getElementById('filter-type').addEventListener('change', () => this.applyFilters());
    document.getElementById('filter-status').addEventListener('change', () => this.applyFilters());
    document.getElementById('filter-hide-completed').addEventListener('change', () => {
      localStorage.setItem('hide-completed', this.checked);
      this.applyFilters();
    });

    const searchInput = document.getElementById('filter-search');
    const searchClear = document.getElementById('search-clear');
    let searchTimer;
    searchInput.addEventListener('input', () => {
      searchClear.style.display = searchInput.value ? '' : 'none';
      clearTimeout(searchTimer);
      searchTimer = setTimeout(() => this.applyFilters(), 300);
    });
    searchClear.addEventListener('click', () => {
      searchInput.value = '';
      searchClear.style.display = 'none';
      searchInput.focus();
      this.applyFilters();
    });

    // Add project
    document.getElementById('add-project-btn').addEventListener('click', () => {
      if (!this.canEdit) { this.toast('View-only mode', 'info'); return; }
      this.openNewProject();
    });

    // Modal
    document.getElementById('modal-close').addEventListener('click', () => this.closeModal());
    document.getElementById('modal-cancel').addEventListener('click', () => this.closeModal());
    document.getElementById('modal-save').addEventListener('click', () => {
      if (!this.canEdit) { this.toast('View-only mode', 'info'); return; }
      this.saveProject();
    });
    document.getElementById('modal-delete').addEventListener('click', () => {
      if (!this.canEdit) { this.toast('View-only mode', 'info'); return; }
      this.deleteProject();
    });
    document.getElementById('modal-archive').addEventListener('click', () => {
      if (!this.canEdit) { this.toast('View-only mode', 'info'); return; }
      this.toggleArchiveProject();
    });

    // Close modal on overlay click
    document.getElementById('project-modal').addEventListener('click', e => {
      if (e.target === e.currentTarget) this.closeModal();
    });

    // Parts Modal
    document.getElementById('parts-modal-close').addEventListener('click', () => this.closePartsModal());
    document.getElementById('parts-close-btn').addEventListener('click', () => this.closePartsModal());
    if (this.canEdit) {
      document.getElementById('parts-save-btn').addEventListener('click', () => this.saveParts());
      document.getElementById('parts-add-btn').addEventListener('click', () => this.addPart());
      document.getElementById('bulk-part-generate').addEventListener('click', () => this.generateBulkParts());
      document.getElementById('parts-generate-dates-btn').addEventListener('click', () => this.generateDates());
    }
    document.getElementById('parts-modal').addEventListener('click', e => {
      if (e.target === e.currentTarget) this.closePartsModal();
    });
    // Bulk-add collapse toggle
    document.getElementById('parts-modal').addEventListener('click', e => {
      const header = e.target.closest('.bulk-add-header');
      if (header) {
        const box = header.closest('.parts-bulk-add');
        box.classList.toggle('collapsed');
        header.querySelector('.bulk-add-toggle').textContent =
          box.classList.contains('collapsed') ? '▶' : '▼';
      }
    });

    // Delete / Clone part via delegation
    if (this.canEdit) {
      document.getElementById('parts-list').addEventListener('click', e => {
        const delBtn = e.target.closest('.part-delete');
        if (delBtn) this.deletePart(delBtn);
        const cloneBtn = e.target.closest('.part-clone');
        if (cloneBtn) this.clonePart(cloneBtn);
      });
      // Drag & drop part reordering
      this._initPartDragDrop();
    }

    // Admin
    document.getElementById('admin-btn').addEventListener('click', () => this.switchView('admin'));
    document.getElementById('admin-back-btn').addEventListener('click', () => this.switchView(this._prevView || 'kanban'));

    // Messages
    document.getElementById('messages-btn').addEventListener('click', () => this.openMessages());
    document.getElementById('messages-modal-close').addEventListener('click', () => this.closeMessagesModal());
    document.getElementById('messages-modal').addEventListener('click', e => {
      if (e.target === e.currentTarget) this.closeMessagesModal();
    });
    document.querySelectorAll('[data-msg-tab]').forEach(tab => {
      tab.addEventListener('click', (e) => {
        document.querySelectorAll('[data-msg-tab]').forEach(t => t.classList.remove('active'));
        document.querySelectorAll('.msg-tab-content').forEach(c => c.classList.remove('active'));
        e.target.classList.add('active');
        document.getElementById('msg-tab-' + e.target.dataset.msgTab).classList.add('active');
        if (e.target.dataset.msgTab === 'inbox') this.renderInbox();
        if (e.target.dataset.msgTab === 'sent') this.renderSent();
      });
    });

    // Close modals on Escape
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape') {
        if (document.getElementById('confirm-dialog').style.display !== 'none') {
          document.getElementById('confirm-cancel-btn').click();
        } else if (document.getElementById('messages-modal').style.display !== 'none') {
          this.closeMessagesModal();
        } else if (document.getElementById('parts-modal').style.display !== 'none') {
          this.closePartsModal();
        } else if (document.getElementById('profile-modal').style.display !== 'none') {
          this.closeProfileModal();
        } else if (document.getElementById('project-modal').style.display !== 'none') {
          this.closeModal();
        }
        return;
      }

      // Calendar arrow navigation
      if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
        const calendarView = document.getElementById('calendar-view');
        if (calendarView && calendarView.classList.contains('active')) {
          const modals = ['project-modal', 'parts-modal', 'profile-modal'];
          const anyOpen = modals.some(id => document.getElementById(id).style.display !== 'none');
          if (!anyOpen) {
            e.preventDefault();
            const btn = document.getElementById(e.key === 'ArrowLeft' ? 'cal-prev' : 'cal-next');
            if (btn) btn.click();
            return;
          }
        }
      }

      // New Project shortcut
      if (!this.canEdit) return;
      const shortcut = this.userPrefs.new_project_shortcut;
      if (!shortcut || shortcut === 'none') return;
      const parts = shortcut.toLowerCase().split('+');
      const needsCtrl = parts.includes('ctrl');
      const needsAlt = parts.includes('alt');
      const needsShift = parts.includes('shift');
      const needsKey = parts[parts.length - 1];
      if (e.ctrlKey === needsCtrl && e.altKey === needsAlt && e.shiftKey === needsShift &&
          e.key.toLowerCase() === needsKey) {
        // Only trigger when no modal is open
        const modals = ['project-modal', 'parts-modal', 'profile-modal'];
        const anyOpen = modals.some(id => document.getElementById(id).style.display !== 'none');
        if (!anyOpen) {
          e.preventDefault();
          this.openNewProject();
        }
      }
    });
  },

  async handleLogin() {
    const username = document.getElementById('login-username').value.trim();
    const password = document.getElementById('login-password').value;
    const errorEl = document.getElementById('login-error');

    if (!username || !password) {
      errorEl.textContent = 'Please enter username and password';
      return;
    }

    errorEl.textContent = '';
    errorEl.style.color = '';
    try {
      this.user = await API.login(username, password, document.getElementById('login-remember').checked);
      this.hideLogin();

      // Load user preferences
      try {
        const prefs = await API.getUserPrefs();
        this.userPrefs = { new_project_shortcut: 'alt+n', days_between_parts: 7, ...prefs };
      } catch (e) {
        this.userPrefs = { new_project_shortcut: 'alt+n', days_between_parts: 7 };
      }

      await this.loadReferenceData();

      this.isSuperAdmin = this.user.role === 'super_admin';
      this.isRegularAdmin = this.user.role === 'admin';
      this.canEdit = this.user.role !== 'viewer';

      if (this.isSuperAdmin) {
        API.checkForUpdates().catch(() => {});
      }

      // Restore kanban type tab, default to All
      this.kanbanTypeId = sessionStorage.getItem('kanban-type-id');
      if (this.kanbanTypeId === null) {
        this.kanbanTypeId = '';
      }
      this.filters.type_id = this.kanbanTypeId;

      await this.refresh();
      this.setupListeners();

      // Bind view navigation and restore sponsors view state (same as init)
      this.bindViewButtons();
      this.bindAdminTabs();
      SponsorsView.type = this.resolveSponsorType(sessionStorage.getItem('sponsor-type'));
      SponsorsView.initEvents();
      this.applyHashView();
      if (!this.canEdit) {
        document.getElementById('add-project-btn').style.display = 'none';
      }
      if (this.isSuperAdmin || this.isRegularAdmin) {
        document.getElementById('admin-btn').style.display = '';
      }

      if (!this.isSuperAdmin && (!this.user.company_ids || this.user.company_ids.length === 0)) {
        document.getElementById('kanban-view').innerHTML = '<div class="no-access-message"><p>You are not assigned to any ' + t('company_plural').toLowerCase() + '.</p><p><a href="#" class="msg-link" data-msg-subject="Access Request">Contact your administrator to request access</a></p></div>';
        document.getElementById('kanban-view').classList.add('no-access-active');
        document.getElementById('filters-bar').style.display = 'none';
        document.getElementById('view-nav').style.display = 'none';
        document.getElementById('add-project-btn').style.display = 'none';
        document.querySelector('.msg-link').addEventListener('click', (e) => {
          e.preventDefault();
          this.openMessages(e.target.dataset.msgSubject);
        });
      }
    } catch (e) {
      errorEl.textContent = e.message || 'Login failed';
    }
  },

  async handleLogout() {
    try {
      await API.logout();
    } catch (e) { /* ignore */ }
    this.user = null;
    this.showLogin();
  },

  applyFilters() {
    this.filters = {
      company_id: document.getElementById('filter-company').value,
      type_id: this.currentView === 'kanban'
        ? (this.kanbanTypeId || document.getElementById('filter-type').value)
        : document.getElementById('filter-type').value,
      status_id: document.getElementById('filter-status').value,
      search: document.getElementById('filter-search').value,
    };
    if (this.currentView === 'archive') this.filters.archived = '1';
    this.refresh();
  },

  async refresh() {
    if (this.currentView === 'sponsors') {
      SponsorsView.load();
      return;
    }
    if (this.loading) return;
    this.showLoading(true);
    try {
      const activeFilters = {};
      for (const [k, v] of Object.entries(this.filters)) {
        if (v) activeFilters[k] = v;
      }
      this.projects = await API.getProjects(activeFilters);

      // Update type filter dropdown to only show types with accessible projects (non-super_admins)
      if (!this.isSuperAdmin) {
        const typeIds = new Set(this.projects.map(p => p.project_type_id));
        this.populateSelect('filter-type', this.types.filter(tp => tp.is_active != 0 && typeIds.has(tp.id)), 'id', 'name', 'All ' + t('type_plural'));
      }

      // Attach pipeline progress to each project
      for (const p of this.projects) {
        p.stage_progress = this.calcPipelineProgress(p.status_id, p.project_type_id);
      }

      this.renderCurrentView();
      this.updateArchiveBadge();
    } catch (e) {
      this.toast('Failed to load projects: ' + e.message, 'error');
    }
    this.showLoading(false);
  },

  async refreshCalendar() {
    if (this.loading) return;
    this.showLoading(true);
    try {
      const activeFilters = {};
      for (const [k, v] of Object.entries(this.filters)) {
        if (v) activeFilters[k] = v;
      }
      this.projects = await API.getProjects(activeFilters);
      this.renderCurrentView();
    } catch (e) {
      this.toast('Failed to load projects: ' + e.message, 'error');
    }
    this.showLoading(false);
  },

  renderCurrentView() {
    let projects = this.projects;
    if (this.currentView !== 'archive' && document.getElementById('filter-hide-completed').checked) {
      projects = projects
        .filter(p => !this.isProjectCompleted(p))
        .map(p => {
          if (p.parts && p.parts.length) {
            const activeParts = p.parts.filter(part => !part.planned_publish_date || !this.isDatePassed(part.planned_publish_date));
            if (activeParts.length !== p.parts.length) {
              p = { ...p, parts: activeParts };
            }
          }
          return p;
        });
    }
    switch (this.currentView) {
      case 'kanban': Kanban.render(projects, this.filters, this.kanbanTypeId); break;
      case 'table': TableView.render(projects, this.filters); break;
      case 'calendar': CalendarView.render(projects, this.filters); break;
      case 'sponsors': SponsorsView.render(); break;
      case 'archive': ArchiveView.render(projects, this.filters); break;
      case 'admin': break;
    }
  },

  bindViewButtons() {
    document.querySelectorAll('.view-btn').forEach(btn => {
      if (btn.dataset._bound) return;
      btn.dataset._bound = '1';
      btn.addEventListener('click', () => this.switchView(btn.dataset.view));
    });
  },

  bindAdminTabs() {
    document.querySelectorAll('#admin-view .tab-btn').forEach(btn => {
      if (btn.dataset._bound) return;
      btn.dataset._bound = '1';
      btn.addEventListener('click', () => this.renderAdminTab(btn.dataset.tab));
    });
  },

  applyHashView() {
    if (!location.hash) return;
    const view = location.hash.replace('#', '');
    const allowed = ['kanban', 'table', 'calendar', 'sponsors', 'archive', 'admin'];
    if (!allowed.includes(view)) return;
    if (view === 'admin' && !(this.isSuperAdmin || this.isRegularAdmin)) return;
    this.switchView(view);
  },

  switchView(view) {
    if (view === 'admin' && !(this.isSuperAdmin || this.isRegularAdmin)) return;
    if (view === 'admin') this._prevView = this.currentView;
    this.currentView = view;
    location.hash = view;
    document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
    document.getElementById(view + '-view').classList.add('active');
    document.querySelectorAll('.view-btn').forEach(b => b.classList.toggle('active', view !== 'admin' && b.dataset.view === view));
    document.getElementById('admin-btn').classList.toggle('active', view === 'admin');

    // Sponsors view has its own toolbar/filters
    if (view === 'sponsors') {
      document.getElementById('filters-bar').style.display = 'none';
      this.refresh();
      return;
    }

    // Admin view has its own tabs
    if (view === 'admin') {
      document.getElementById('filters-bar').style.display = 'none';
      this.prepareAdminTabs();
      this.renderAdminTab(this.isSuperAdmin ? 'companies' : 'users');
      return;
    }

    document.getElementById('filters-bar').style.display = '';

    if (view === 'archive') this.filters.archived = '1';
    else delete this.filters.archived;

    // Kanban: type tabs control the filter; table/calendar use dropdown
    if (view === 'kanban') {
      if (this.kanbanTypeId === null) {
        this.kanbanTypeId = '';
        sessionStorage.setItem('kanban-type-id', '');
      }
      this.filters.type_id = this.kanbanTypeId;
      document.getElementById('filter-type').style.display = 'none';
    } else {
      this.filters.type_id = document.getElementById('filter-type').value;
      document.getElementById('filter-type').style.display = '';
    }

    this.refresh();
  },

  switchKanbanType(typeId) {
    this.kanbanTypeId = typeId;
    sessionStorage.setItem('kanban-type-id', typeId);
    this.filters.type_id = typeId;
    this.refresh();
  },

  // --- Project Modal ---
  openNewProject() {
    this.refreshSponsorOptions();
    this.resetSponsorPicker();
    document.getElementById('modal-title').textContent = 'New ' + t('project_singular');
    document.getElementById('project-id').value = '';
    document.getElementById('project-title').value = '';
    document.getElementById('project-company').value = '';
    document.getElementById('project-type').value = this.types[0]?.id || '';
    const ideaStatus = this.getStatusBySlug('idea');
    document.getElementById('project-status').value = ideaStatus ? ideaStatus.id : (this.statuses[0]?.id || '');
    document.getElementById('project-date').value = todayStr();
    document.getElementById('project-date-group').style.display = '';
    document.getElementById('project-notes').value = '';
    document.getElementById('modal-delete').style.display = 'none';
    document.getElementById('modal-archive').style.display = 'none';
    document.getElementById('project-modal').style.display = '';
    document.getElementById('project-title').focus();
  },

  async openProject(id) {
    this.showLoading(true);
    try {
      const p = await API.getProject(id);
      document.getElementById('modal-title').textContent = 'Edit ' + t('project_singular');
      document.getElementById('project-id').value = p.id;
      document.getElementById('project-title').value = p.title;
      document.getElementById('project-company').value = p.company_id || '';
      document.getElementById('project-type').value = p.project_type_id;
      document.getElementById('project-status').value = p.status_id;
      document.getElementById('project-date').value = p.planned_publish_date || '';
      document.getElementById('project-date-group').style.display = (p.parts && p.parts.length) ? 'none' : '';
      document.getElementById('project-notes').value = p.notes || '';
      document.getElementById('project-sponsor').value = p.sponsor_id || '';
      const sid = p.sponsor_id || '';
      if (sid) await this.refreshSponsorOptions();
      const sp = sid ? this.sponsorName(sid) : null;
      this.sponsorPicker.query = '';
      this.sponsorPicker.focus = -1;
      this.sponsorPicker.selected = sid ? String(sid) : null;
      const searchInput = document.getElementById('sponsor-search-input');
      if (searchInput) searchInput.value = sp ? this.sponsorDisplayName(sp) : '';
      this.setSponsorType(sp ? sp.type : this.resetSponsorType());
      this.closeSponsorList();

      document.getElementById('modal-delete').style.display = this.canEdit ? '' : 'none';
      const archiveBtn = document.getElementById('modal-archive');
      archiveBtn.style.display = this.canEdit ? '' : 'none';
      archiveBtn.textContent = p.archived_at ? t('restore') : t('view_archive');
      document.getElementById('project-modal').style.display = '';
    } catch (e) {
      this.toast('Failed to load project: ' + e.message, 'error');
    }
    this.showLoading(false);
  },

  async saveProject() {
    const id = document.getElementById('project-id').value;
    const title = document.getElementById('project-title').value.trim();
    if (!title) {
      this.toast('Title is required', 'error');
      return;
    }

    const dateGroup = document.getElementById('project-date-group');
    const ideaStatus = this.getStatusBySlug('idea');
    const data = {
      title,
      company_id: document.getElementById('project-company').value || null,
      project_type_id: document.getElementById('project-type').value,
      status_id: document.getElementById('project-status').value || ideaStatus?.id || 1,
      planned_publish_date: dateGroup.style.display !== 'none' ? (document.getElementById('project-date').value || null) : null,
      notes: document.getElementById('project-notes').value || null,
      sponsor_id: document.getElementById('project-sponsor').value || null,
    };

    try {
      if (id) {
        const updated = await API.updateProject(id, data);
        this.toast(t('project_singular') + ' updated', 'success');
        this.closeModal();
        if (this.currentView === 'archive' && !this.isProjectCompleted(updated)) {
          this.applyProjectRemoval(id, 'restored');
        } else {
          await this.refresh();
        }
      } else {
        await API.createProject(data);
        this.toast(t('project_singular') + ' created', 'success');
        this.closeModal();
        await this.refresh();
      }
    } catch (e) {
      this.toast('Failed to save: ' + e.message, 'error');
    }
  },

  async deleteProject() {
    const id = document.getElementById('project-id').value;
    if (!id) return;
    if (!await this.confirm('Are you sure you want to delete this ' + t('project_singular').toLowerCase() + '?', { okText: 'Delete', okClass: 'btn-danger' })) return;

    try {
      await API.deleteProject(id);
      this.toast(t('project_singular') + ' deleted', 'success');
      this.closeModal();
      await this.refresh();
    } catch (e) {
      this.toast('Failed to delete: ' + e.message, 'error');
    }
  },

  async toggleArchiveProject() {
    const id = document.getElementById('project-id').value;
    if (!id) return;
    const isRestore = document.getElementById('modal-archive').textContent === t('restore');
    const verb = (isRestore ? t('restore') : t('view_archive')).toLowerCase();
    if (!await this.confirm((isRestore ? 'Restore this ' : 'Archive this ') + t('project_singular').toLowerCase() + '?', { okText: isRestore ? t('restore') : t('view_archive') })) return;
    try {
      if (isRestore) {
        await API.restoreProject(id);
        this.toast(t('project_singular') + ' restored', 'success');
      } else {
        await API.archiveProject(id);
        this.toast(t('project_singular') + ' archived', 'success');
      }
      this.closeModal();
      this.applyProjectRemoval(id, isRestore ? 'restored' : 'archived');
    } catch (e) {
      this.toast('Failed to ' + verb + ': ' + e.message, 'error');
    }
  },

  async updateArchiveBadge() {
    try {
      const n = await API.getArchivedCount();
      const el = document.getElementById('archive-count');
      if (el) {
        el.textContent = n;
        el.style.display = n > 0 ? '' : 'none';
      }
    } catch (e) { /* ignore */ }
  },

  _adjustArchiveBadge(delta) {
    const el = document.getElementById('archive-count');
    if (!el) return;
    const cur = parseInt(el.textContent || '0', 10) || 0;
    const next = Math.max(0, cur + delta);
    el.textContent = next;
    el.style.display = next > 0 ? '' : 'none';
  },

  applyProjectRemoval(projectId, kind) {
    this.projects = this.projects.filter(p => p.id != projectId);
    this._adjustArchiveBadge(kind === 'archived' ? 1 : -1);
    switch (this.currentView) {
      case 'kanban':
        Kanban.removeCard(projectId);
        break;
      case 'table':
        document.querySelectorAll('#table-view [data-project-id="' + projectId + '"]').forEach(el => el.remove());
        TableView._expanded.delete(projectId);
        break;
      case 'calendar':
        CalendarView.removeProject(projectId);
        break;
      case 'archive':
        ArchiveView.removeRow(projectId);
        break;
    }
  },

  closeModal() {
    document.getElementById('project-modal').style.display = 'none';
  },

  // --- Parts Modal ---
  async openPartsModal(projectId) {
    if (!this.canEdit) {
      this.toast('View-only mode. You do not have permission to edit.', 'info');
      return;
    }
    this._partsProjectId = projectId;
    const project = this.projects.find(p => p.id == projectId);
    document.getElementById('parts-modal-title').textContent = (project ? project.title : t('project_singular')) + ' — ' + t('part_plural');
    await this.renderParts();
    document.getElementById('parts-modal').style.display = '';
  },

  async renderParts() {
    const container = document.getElementById('parts-list');
    try {
      const parts = await API.getProjectParts(this._partsProjectId);
      if (!parts.length) {
        container.innerHTML = '<p style="color:var(--text-secondary);padding:12px 0">No ' + t('part_plural').toLowerCase() + ' yet. Click "Add ' + t('part_singular') + '" to create one.</p>';
        return;
      }
      container.innerHTML = this._partsHeaderHtml() + parts.map(p => this._partRowHtml({
        partId: p.id, title: p.title, date: p.planned_publish_date
      })).join('');
    } catch (e) {
      container.innerHTML = '<p style="color:var(--danger)">Failed to load ' + t('part_plural').toLowerCase() + '.</p>';
    }
  },

  _partsHeaderHtml() {
    return '<div class="parts-header"><span class="parts-header-reorder"></span><span class="parts-header-title">' + this.esc(t('part_singular')) + '</span><span class="parts-header-date">' + this.esc(t('part_date_label')) + '</span><span class="parts-header-action"></span></div>';
  },

  _partRowHtml(data) {
    const escapedTitle = this.esc(data.title || '');
    const placeholder = this.esc(data.placeholder || t('part_singular') + ' title');
    const dateVal = data.date || (data.partId ? '' : todayStr());
    const dateLabel = this.esc(t('part_date_label'));
    const partIdAttr = data.partId ? ` data-part-id="${data.partId}"` : '';
    return `<div class="part-row"${partIdAttr}>
      <span class="part-drag-handle" draggable="true">⠿</span>
      <input type="text" class="part-title-input" value="${escapedTitle}" placeholder="${placeholder}">
      <span class="tooltip"><button class="part-clone btn btn-sm" type="button">⧉</button><span class="tooltiptext">Clone</span></span>
      <span class="tooltip"><input type="date" class="part-date-input" value="${dateVal}"><span class="tooltiptext">${dateLabel}</span></span>
      <span class="tooltip"><button class="part-delete btn btn-danger btn-sm" type="button">&times;</button><span class="tooltiptext">Delete</span></span>
    </div>`;
  },

  addPart() {
    const container = document.getElementById('parts-list');
    const placeholder = container.querySelector('p');
    if (placeholder) container.innerHTML = this._partsHeaderHtml();
    container.insertAdjacentHTML('beforeend', this._partRowHtml({ placeholder: t('part_singular') + ' title' }));
    const inputs = container.querySelectorAll('.part-title-input');
    inputs[inputs.length - 1].focus();
  },

  generateBulkParts() {
    const count = Math.min(parseInt(document.getElementById('bulk-part-count').value) || 1, 52);
    const start = parseInt(document.getElementById('bulk-part-start').value) || 1;
    if (count < 1) return;

    const container = document.getElementById('parts-list');
    const placeholder = container.querySelector('p');
    if (placeholder) container.innerHTML = this._partsHeaderHtml();

    const term = t('part_singular');
    for (let i = 0; i < count; i++) {
      const num = start + i;
      container.insertAdjacentHTML('beforeend', this._partRowHtml({
        title: term + ' ' + num,
        placeholder: term + ' title'
      }));
    }
  },

  generateDates() {
    const daysBetween = parseInt(this.userPrefs.days_between_parts) || 7;
    const rows = document.querySelectorAll('#parts-list .part-row');
    if (rows.length < 2) { this.toast('Need at least 2 parts to generate dates', 'error'); return; }

    let seedDate = null;
    for (const row of rows) {
      const input = row.querySelector('.part-date-input');
      if (!seedDate) {
        if (!input.value) { this.toast('Enter a date on the first part first', 'error'); return; }
        seedDate = input.value;
        continue;
      }
      const d = new Date(seedDate + 'T00:00:00');
      d.setDate(d.getDate() + daysBetween);
      const yyyy = d.getFullYear();
      const mm = String(d.getMonth() + 1).padStart(2, '0');
      const dd = String(d.getDate()).padStart(2, '0');
      input.value = `${yyyy}-${mm}-${dd}`;
      seedDate = input.value;
    }
    this.toast('Dates generated', 'success');
  },

  clonePart(btn) {
    const row = btn.closest('.part-row');
    if (!row) return;
    const title = row.querySelector('.part-title-input').value;
    const date = row.querySelector('.part-date-input').value;

    const html = this._partRowHtml({ title, date, placeholder: t('part_singular') + ' title' });
    row.insertAdjacentHTML('afterend', html);
    row.nextElementSibling.querySelector('.part-title-input').focus();
  },

  async deletePart(btn) {
    const row = btn.closest('.part-row');
    if (!row) return;
    const hasId = row.dataset.partId;
    if (hasId && !await this.confirm('Delete this ' + t('part_singular').toLowerCase() + '?', { okText: 'Delete', okClass: 'btn-danger' })) return;
    if (hasId) {
      row.dataset.removed = '1';
      row.style.display = 'none';
    } else {
      row.remove();
    }
  },

  _initPartDragDrop() {
    const container = document.getElementById('parts-list');
    let draggedRow = null;

    container.addEventListener('dragstart', e => {
      const handle = e.target.closest('.part-drag-handle');
      if (!handle) return;
      draggedRow = handle.closest('.part-row');
      if (!draggedRow) return;
      draggedRow.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', '');
    });

    container.addEventListener('dragover', e => {
      const row = e.target.closest('.part-row');
      if (!row || row === draggedRow) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';

      container.querySelectorAll('.part-row.drag-before, .part-row.drag-after').forEach(r => {
        r.classList.remove('drag-before', 'drag-after');
      });

      const rect = row.getBoundingClientRect();
      const y = e.clientY - rect.top;
      row.classList.add(y < rect.height / 2 ? 'drag-before' : 'drag-after');
    });

    container.addEventListener('dragleave', e => {
      const row = e.target.closest('.part-row');
      if (row) row.classList.remove('drag-before', 'drag-after');
    });

    container.addEventListener('drop', e => {
      e.preventDefault();
      if (!draggedRow) return;
      const targetRow = e.target.closest('.part-row');
      if (!targetRow || targetRow === draggedRow) return;

      const rect = targetRow.getBoundingClientRect();
      const y = e.clientY - rect.top;
      if (y < rect.height / 2) {
        targetRow.parentNode.insertBefore(draggedRow, targetRow);
      } else {
        targetRow.parentNode.insertBefore(draggedRow, targetRow.nextSibling);
      }

      targetRow.classList.remove('drag-before', 'drag-after');
    });

    container.addEventListener('dragend', () => {
      container.querySelectorAll('.part-row').forEach(r => r.classList.remove('dragging', 'drag-before', 'drag-after'));
      draggedRow = null;
    });
  },

  async saveParts() {
    const rows = document.querySelectorAll('#parts-list .part-row');
    const saves = [];
    rows.forEach((row, index) => {
      if (row.dataset.removed) {
        if (row.dataset.partId) {
          saves.push(API.deleteProjectPart(row.dataset.partId));
        }
        return;
      }
      const title = row.querySelector('.part-title-input').value.trim();
      if (!title) return;
      const date = row.querySelector('.part-date-input').value || null;
      const sortOrder = index + 1;
      if (row.dataset.partId) {
        saves.push(API.updateProjectPart(row.dataset.partId, { title, planned_publish_date: date, sort_order: sortOrder }));
      } else {
        saves.push(API.createProjectPart({ project_id: this._partsProjectId, title, planned_publish_date: date, sort_order: sortOrder }));
      }
    });
    if (!saves.length) { this.toast('Nothing to save', 'info'); return; }
    try {
      await Promise.all(saves);
      this.toast(t('part_plural') + ' saved', 'success');
      await this.renderParts();
      this.refresh();
    } catch (e) {
      this.toast('Failed to save parts: ' + e.message, 'error');
    }
  },

  closePartsModal() {
    document.getElementById('parts-modal').style.display = 'none';
    this._partsProjectId = null;
  },

  // --- Profile Modal ---
  openProfile() {
    if (!this.user) return;
    document.getElementById('profile-email').value = this.user.username;
    document.getElementById('profile-display').value = this.user.display_name;
    document.getElementById('profile-new-password').value = '';
    document.getElementById('profile-confirm-password').value = '';
    document.getElementById('profile-current-password').value = '';
    const shortcut = this.userPrefs.new_project_shortcut;
    document.getElementById('profile-shortcut').value = shortcut && shortcut !== 'none' ? this._formatShortcut(shortcut) : '';
    document.getElementById('profile-days-between').value = this.userPrefs.days_between_parts || 7;
    // Reset password section to collapsed
    document.getElementById('profile-password-body').style.display = 'none';
    document.querySelector('#profile-password-toggle .collapsible-toggle').textContent = '▶';
    document.getElementById('profile-modal').style.display = '';
    document.getElementById('profile-email').focus();
  },

  closeProfileModal() {
    document.getElementById('profile-modal').style.display = 'none';
  },

  async saveProfile() {
    const email = document.getElementById('profile-email').value.trim();
    const display = document.getElementById('profile-display').value.trim();
    const newPass = document.getElementById('profile-new-password').value;
    const confirmPass = document.getElementById('profile-confirm-password').value;
    const currentPass = document.getElementById('profile-current-password').value;

    if (newPass && newPass.length < 4) { this.toast('New password must be at least 4 characters', 'error'); return; }
    if (newPass && newPass !== confirmPass) { this.toast('New passwords do not match', 'error'); return; }

    const data = { email, display_name: display };
    if (newPass) {
      if (!currentPass) { this.toast('Current password is required to change your password', 'error'); return; }
      data.new_password = newPass;
      data.current_password = currentPass;
    }

    try {
      const result = await API.updateProfile(data);
      this.user.username = result.username;
      this.user.display_name = result.display_name;
      document.getElementById('user-display').textContent = result.display_name;

      // Save preferences
      const shortcutRaw = document.getElementById('profile-shortcut').value.trim();
      const shortcut = shortcutRaw ? this._parseShortcut(shortcutRaw) : 'none';
      this.userPrefs.new_project_shortcut = shortcut;
      const daysBetween = Math.min(365, Math.max(1, parseInt(document.getElementById('profile-days-between').value) || 7));
      this.userPrefs.days_between_parts = daysBetween;
      await API.saveUserPrefs({ new_project_shortcut: shortcut, days_between_parts: daysBetween });

      this.toast('Profile updated', 'success');
      this.closeProfileModal();
    } catch (e) {
      this.toast(e.message, 'error');
    }
  },

  // --- Admin ---
  prepareAdminTabs() {
    const superAdminTabs = ['companies', 'types', 'statuses', 'terminology', 'email', 'updates', 'backup'];
    document.querySelectorAll('#admin-view .tab-btn').forEach(btn => {
      btn.style.display = (this.isSuperAdmin || !superAdminTabs.includes(btn.dataset.tab)) ? '' : 'none';
    });
  },

  async renderAdminTab(tab) {
    document.querySelectorAll('#admin-view .tab-btn').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
    document.querySelectorAll('#admin-view .tab-content').forEach(t => t.classList.remove('active'));
    const el = document.getElementById('tab-' + tab);
    if (!el) return;
    el.classList.add('active');

    switch (tab) {
      case 'companies': this.renderAdminCompanies(el); break;
      case 'types': this.renderAdminTypes(el); break;
      case 'users': this.renderAdminUsers(el); break;
      case 'statuses': this.renderAdminStatuses(el); break;
      case 'sponsor-statuses': this.renderAdminSponsorStatuses(el); break;
      case 'track-kinds': this.renderAdminTrackKinds(el); break;
      case 'catalogs': this.renderAdminCatalogs(el); break;
      case 'entity-types': this.renderAdminEntityTypes(el); break;
      case 'terminology': this.renderAdminTerminology(el); break;
      case 'email': this.renderAdminEmail(el); break;
      case 'activity': this.renderAdminActivity(el); break;
      case 'updates': this.renderAdminUpdates(el); break;
      case 'backup': this.renderAdminBackup(el); break;
    }
  },

  async renderAdminCompanies(el) {
    let companies, users;
    try {
      [companies, users] = await Promise.all([API.getCompanies(), API.getUsers()]);
    } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }

    const nonSuperAdmins = users.filter(u => u.role !== 'super_admin');
    const editors = users.filter(u => u.role === 'editor');
    const viewers = users.filter(u => u.role === 'viewer');

    let html = '<div class="admin-list">' +
      companies.map(c => {
        const assignedIds = (c.company_user_ids ?? []).map(Number);
        return `
        <div class="admin-company-item" data-company-id="${c.id}">
          <div class="admin-item">
            <span class="item-name"><span class="company-dot" style="background:${this.esc(c.color)};width:10px;height:10px;display:inline-block;border-radius:50%;margin-right:8px;"></span>${this.esc(c.name)}</span>
            <div class="item-actions">
              <button class="edit" data-id="${c.id}" data-name="${this.esc(c.name)}" data-color="${this.esc(c.color)}">Edit</button>
              <button class="delete" data-id="${c.id}">Delete</button>
            </div>
          </div>
          <div class="company-users-section">
            <div class="company-users-header">
              <span class="company-users-label">Users with access</span>
              <button class="btn btn-ghost btn-sm company-users-toggle" data-company-id="${c.id}">▼</button>
            </div>
            <div class="company-users-body" id="company-users-${c.id}" style="display:none">
              <select multiple class="company-user-select" data-company-id="${c.id}">
                ${nonSuperAdmins.map(u => `<option value="${u.id}" ${assignedIds.includes(Number(u.id)) ? 'selected' : ''}>${this.esc(u.display_name || u.email)} (${u.role})</option>`).join('')}
              </select>
              <div class="company-users-actions">
                <button class="btn btn-ghost btn-sm company-users-save" data-company-id="${c.id}">Save Users</button>
              </div>
            </div>
          </div>
        </div>`;
      }).join('') + '</div>';

    html += `<div class="admin-add-form">
      <div class="form-group"><input type="text" id="new-company-name" placeholder="Name"></div>
      <div class="form-group"><input type="color" id="new-company-color" value="#32cd32"></div>
      <div class="form-group" style="display:flex;gap:10px;align-items:center">
        <label style="display:flex;align-items:center;gap:4px;font-size:12px;white-space:nowrap;cursor:pointer"><input type="checkbox" id="add-all-editors"> Assign all Editors</label>
        <label style="display:flex;align-items:center;gap:4px;font-size:12px;white-space:nowrap;cursor:pointer"><input type="checkbox" id="add-all-viewers"> Assign all Viewers</label>
      </div>
      <button id="add-company-btn" class="btn btn-primary btn-sm">Add</button>
    </div>`;
    el.innerHTML = html;

    el.querySelector('#add-company-btn').addEventListener('click', async () => {
      const name = el.querySelector('#new-company-name').value.trim();
      if (!name) return;
      const assignEditors = el.querySelector('#add-all-editors').checked;
      const assignViewers = el.querySelector('#add-all-viewers').checked;
      try {
        const newCompany = await API.post('companies.php', { name, color: el.querySelector('#new-company-color').value });
        if (assignEditors || assignViewers) {
          const rolesToAssign = [];
          if (assignEditors) rolesToAssign.push('editor');
          if (assignViewers) rolesToAssign.push('viewer');
          const userIds = nonSuperAdmins.filter(u => rolesToAssign.includes(u.role)).map(u => u.id);
          if (userIds.length) {
            await API.updateCompanyUsers(newCompany.id, userIds);
          }
        }
        this.toast(t('company_singular') + ' added', 'success');
        this.renderAdminCompanies(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    el.querySelectorAll('.company-users-toggle').forEach(btn => {
      btn.addEventListener('click', () => {
        const body = el.querySelector('#company-users-' + btn.dataset.companyId);
        if (body.style.display === 'none') {
          body.style.display = '';
          btn.textContent = '▲';
        } else {
          body.style.display = 'none';
          btn.textContent = '▼';
        }
      });
    });

    el.querySelectorAll('.company-users-save').forEach(btn => {
      btn.addEventListener('click', async () => {
        const companyId = btn.dataset.companyId;
        const select = el.querySelector('.company-user-select[data-company-id="' + companyId + '"]');
        const selectedIds = Array.from(select.selectedOptions).map(o => Number(o.value));
        try {
          await API.updateCompanyUsers(companyId, selectedIds);
          this.toast('Users updated', 'success');
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        if (!await this.confirm('Delete this ' + t('company_singular').toLowerCase() + '?', { okText: 'Delete', okClass: 'btn-danger' })) return;
        try {
          await API.del('companies.php?id=' + btn.dataset.id);
          this.toast('Deleted', 'success');
          this.renderAdminCompanies(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.edit').forEach(btn => {
      btn.addEventListener('click', async () => {
        const item = btn.closest('.admin-item');
        const currentName = btn.dataset.name;
        const currentColor = btn.dataset.color;
        item.innerHTML = `
          <span class="item-name" style="display:flex;gap:8px;align-items:center;flex:1">
            <input type="color" class="edit-color" value="${currentColor}" style="width:36px;height:30px;padding:2px;border:1px solid var(--border);border-radius:4px;cursor:pointer;">
            <input type="text" class="edit-name" value="${currentName}" style="flex:1;padding:6px 10px;border:1px solid var(--border);border-radius:6px;font-size:14px;">
          </span>
          <div class="item-actions" style="display:flex;gap:4px;">
            <button class="save-edit" style="padding:4px 10px;font-size:12px;background:var(--primary);color:#fff;border:1px solid var(--primary);border-radius:4px;cursor:pointer;">Save</button>
            <button class="cancel-edit" style="padding:4px 10px;font-size:12px;background:transparent;color:var(--text-secondary);border:1px solid var(--border);border-radius:4px;cursor:pointer;">Cancel</button>
          </div>
        `;

        item.querySelector('.save-edit').addEventListener('click', async () => {
          const name = item.querySelector('.edit-name').value.trim();
          if (!name) { this.toast('Name is required', 'error'); return; }
          try {
            await API.put('companies.php?id=' + btn.dataset.id, { name, color: item.querySelector('.edit-color').value });
            this.toast('Updated', 'success');
            this.renderAdminCompanies(el);
          } catch (e) { this.toast(e.message, 'error'); }
        });

        item.querySelector('.cancel-edit').addEventListener('click', () => {
          this.renderAdminCompanies(el);
        });
      });
    });
  },

  async renderAdminStatuses(el) {
    let statuses;
    try { statuses = await API.getStatuses(); } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }
    let html = '<div class="admin-list" id="status-admin-list">' +
      statuses.map(s => `
        <div class="admin-item" data-status-id="${s.id}" data-active="${s.is_active}">
          <span class="item-name status-name">${this.esc(s.name)}</span>
          <input type="color" class="status-color-picker" data-id="${s.id}" value="${s.color || '#6b7280'}">
          <label class="toggle-switch${s.is_active == 1 ? ' active' : ''}" data-id="${s.id}">
            <span class="toggle-slider"></span>
            <span class="toggle-label">${s.is_active == 1 ? 'Active' : 'Inactive'}</span>
          </label>
          <div class="item-actions">
            <button class="edit" data-id="${s.id}" data-name="${this.esc(s.name)}">Edit</button>
            <button class="delete" data-id="${s.id}">Delete</button>
          </div>
        </div>
      `).join('') + '</div>';
    html += `<div class="admin-add-form">
      <div class="form-group"><input type="text" id="new-status-name" placeholder="Status name"></div>
      <button id="add-status-btn" class="btn btn-primary btn-sm">Add</button>
    </div>`;
    el.innerHTML = html;

    // Add
    el.querySelector('#add-status-btn').addEventListener('click', async () => {
      const name = el.querySelector('#new-status-name').value.trim();
      if (!name) return;
      try {
        await API.createStatus({ name });
        this.toast('Status added', 'success');
        await this._refreshStatusData();
        this.renderAdminStatuses(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    // Edit - inline rename
    el.querySelectorAll('.edit').forEach(btn => {
      btn.addEventListener('click', async () => {
        const item = btn.closest('.admin-item');
        const nameSpan = item.querySelector('.status-name');
        const currentName = nameSpan.textContent;
        nameSpan.innerHTML = `<input type="text" class="edit-name-inline" value="${this.esc(currentName)}" style="padding:4px 8px;border:1px solid var(--border);border-radius:4px;font-size:14px;width:180px;">`;
        const input = nameSpan.querySelector('.edit-name-inline');
        input.focus();
        input.select();

        const save = async () => {
          const newName = input.value.trim();
          if (!newName || newName === currentName) { this.renderAdminStatuses(el); return; }
          try {
            await API.updateStatus(btn.dataset.id, { name: newName });
            this.toast('Updated', 'success');
            await this._refreshStatusData();
            this.renderAdminStatuses(el);
          } catch (e) { this.toast(e.message, 'error'); }
        };

        input.addEventListener('blur', save);
        input.addEventListener('keydown', (e) => {
          if (e.key === 'Enter') { input.blur(); }
          if (e.key === 'Escape') { this.renderAdminStatuses(el); }
        });
      });
    });

    // Color picker
    el.querySelectorAll('.status-color-picker').forEach(picker => {
      picker.addEventListener('change', async () => {
        const id = picker.dataset.id;
        try {
          await API.updateStatus(id, { color: picker.value });
          this.toast('Color updated', 'success');
          await this._refreshStatusData();
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    // Toggle active/inactive
    el.querySelectorAll('.toggle-switch').forEach(toggle => {
      toggle.addEventListener('click', async () => {
        const id = toggle.dataset.id;
        const becomingActive = !toggle.classList.contains('active');

        if (!becomingActive) {
          try {
            const res = await API.get('projects.php?status_id=' + id + '&limit=0');
            const count = Array.isArray(res) ? res.length : 0;
            if (count > 0 && !await this.confirm(`Disabling will hide ${count} project(s) until re-enabled. Continue?`, { okText: 'Disable', okClass: 'btn-danger' })) return;
          } catch (e) {}
        }

        try {
          await API.updateStatus(id, { is_active: becomingActive ? 1 : 0 });
          await this._refreshStatusData();
          this.renderAdminStatuses(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    // Delete
    el.querySelectorAll('.delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        const id = btn.dataset.id;
        const name = btn.closest('.admin-item').querySelector('.status-name').textContent.trim();

        // Check for projects in this status
        let projectCount = 0;
        try {
          const res = await API.get('projects.php?status_id=' + id + '&limit=0');
          projectCount = Array.isArray(res) ? res.length : 0;
        } catch (e) {}

        let moveTo = null;
        if (projectCount > 0) {
          moveTo = await this.confirm(
            `"${name}" has ${projectCount} project(s). Where should they be moved?`,
            {
              title: 'Delete Status',
              okText: 'Delete & Move',
              okClass: 'btn-danger',
              choices: [
                { label: 'Move to previous status', value: 'prev' },
                { label: 'Move to next status', value: 'next' },
              ],
            }
          );
          if (!moveTo) return;
        } else {
          if (!await this.confirm(`Delete "${name}"?`, { okText: 'Delete', okClass: 'btn-danger' })) return;
        }

        try {
          await API.deleteStatus(id, moveTo);
          this.toast('Deleted', 'success');
          await this._refreshStatusData();
          this.renderAdminStatuses(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    const list = el.querySelector('#status-admin-list');
    if (list && typeof Sortable !== 'undefined') {
      Sortable.create(list, {
        animation: 150,
        handle: '.status-name',
        ghostClass: 'sortable-ghost',
        onEnd: async () => {
          const order = Array.from(list.querySelectorAll('.admin-item')).map(i => i.dataset.statusId);
          try { await API.reorderStatuses(order); await this._refreshStatusData(); }
          catch (e) { this.toast(e.message, 'error'); }
        },
      });
    }

  },

  async renderAdminSponsorStatuses(el) {
    let statuses;
    try { statuses = await API.getSponsorStatuses(); } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }
    let html = '<div class="admin-list">' +
      statuses.map(s => `
        <div class="admin-item" data-sponsor-status-id="${s.id}">
          <span class="item-name">${this.esc(s.name)}</span>
          <input type="color" class="sponsor-status-color-picker" data-id="${s.id}" value="${s.color || '#6b7280'}">
        </div>
      `).join('') + '</div>';
    el.innerHTML = html;

    // Color picker
    el.querySelectorAll('.sponsor-status-color-picker').forEach(picker => {
      picker.addEventListener('change', async () => {
        const id = picker.dataset.id;
        try {
          await API.updateSponsorStatus(id, { color: picker.value });
          this.toast('Color updated', 'success');
          await this._refreshStatusData();
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });
  },

  async refreshCatalogs() {
    this.catalogs = await API.getCatalogs();
  },

  async refreshTrackKinds() {
    this.trackKinds = await API.getTrackKinds();
  },

  async renderAdminCatalogs(el) {
    let catalogs;
    try { catalogs = await API.getCatalogs(); } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }
    this.catalogs = catalogs;

    let html = '<div class="admin-list" id="catalogs-admin-list">';
    for (const cat of catalogs) {
      html += `
        <div class="catalog-item" data-catalog-id="${cat.id}" data-active="${cat.is_active}">
          <div class="admin-item catalog-header">
            <span class="item-name catalog-name">${this.esc(cat.name)}</span>
            <span class="catalog-meta">${cat.options.length} option${cat.options.length === 1 ? '' : 's'}${cat.field_count ? ` · used by ${cat.field_count} field${cat.field_count === 1 ? '' : 's'}` : ''}</span>
            <label class="toggle-switch${cat.is_active == 1 ? ' active' : ''}" data-id="${cat.id}">
              <span class="toggle-slider"></span>
              <span class="toggle-label">${cat.is_active == 1 ? 'Active' : 'Inactive'}</span>
            </label>
            <div class="item-actions">
              <button class="edit" data-id="${cat.id}">Edit</button>
              <button class="delete" data-id="${cat.id}">Delete</button>
            </div>
          </div>
          <div class="catalog-options">
            ${cat.options.length ? cat.options.map(o => `
              <div class="catalog-option" data-option-id="${o.id}">
                <div class="catalog-option-main">
                  <span class="catalog-option-name">${this.esc(o.name)}</span>
                  <button class="btn btn-ghost btn-sm option-toggle" title="Toggle active">${o.is_active == 1 ? 'Active' : 'Inactive'}</button>
                  <button class="row-remove option-remove" title="Remove option">&times;</button>
                </div>
                <div class="catalog-option-types">
                  ${(this.entityTypes || []).map(et =>
                    `<label class="order-type-check"><input type="checkbox" class="option-sp-type" data-sp-type="${et.id}"${(o.sponsor_types || []).map(String).includes(String(et.id)) ? ' checked' : ''}> ${this.esc(et.name)}</label>`
                  ).join('')}
                </div>
              </div>`).join('') : '<div class="no-rows">No options yet.</div>'}
          </div>
          <div class="catalog-add-option">
            <input type="text" class="new-option-name" placeholder="New option name e.g. Link">
            <button type="button" class="btn btn-ghost btn-sm add-option" data-catalog-id="${cat.id}">+ Add Option</button>
          </div>
        </div>`;
    }
    html += '</div>';
    html += `<div class="admin-add-section">
      <h4 class="admin-add-title">Add New ${t('catalog_singular')}</h4>
      <p class="admin-add-desc">A ${t('catalog_singular')} groups named options (e.g. order types) that record fields can link to.</p>
      <div class="admin-add-form">
      <div class="form-group"><input type="text" id="new-catalog-name" placeholder="${t('catalog_singular')} name e.g. Order Types"></div>
      <button id="add-catalog-btn" class="btn btn-primary btn-sm">Add</button>
      </div>
    </div>`;
    el.innerHTML = html;

    const inlineRename = (nameEl, save) => {
      const current = nameEl.textContent;
      nameEl.innerHTML = `<input type="text" class="edit-name-inline" value="${this.esc(current)}" style="padding:4px 8px;border:1px solid var(--border);border-radius:4px;font-size:14px;width:220px;">`;
      const input = nameEl.querySelector('.edit-name-inline');
      input.focus();
      input.select();
      const finish = async () => {
        const name = input.value.trim();
        if (!name || name === current) { this.renderAdminCatalogs(el); return; }
        try { await save(name); this.toast('Updated', 'success'); this.renderAdminCatalogs(el); }
        catch (e) { this.toast(e.message, 'error'); }
      };
      input.addEventListener('blur', finish);
      input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') input.blur();
        if (e.key === 'Escape') this.renderAdminCatalogs(el);
      });
    };

    el.querySelector('#add-catalog-btn').addEventListener('click', async () => {
      const name = el.querySelector('#new-catalog-name').value.trim();
      if (!name) return;
      try {
        await API.createCatalog({ name });
        this.toast(`${t('catalog_singular')} added`, 'success');
        await this.refreshCatalogs();
        this.renderAdminCatalogs(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    el.querySelectorAll('.add-option').forEach(btn => {
      btn.addEventListener('click', async () => {
        const catId = btn.dataset.catalogId;
        const input = btn.closest('.catalog-add-option').querySelector('.new-option-name');
        const name = input.value.trim();
        if (!name) return;
        input.value = '';
        try {
          await API.createCatalogOption(catId, { name });
          this.toast('Option added', 'success');
          await this.refreshCatalogs();
          [this.entityTypes] = [await API.getEntityTypes()];
          this.renderAdminCatalogs(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.catalog-header .edit').forEach(btn => {
      btn.addEventListener('click', () => {
        const nameEl = btn.closest('.admin-item').querySelector('.catalog-name');
        inlineRename(nameEl, (name) => API.updateCatalog(btn.dataset.id, { name }));
      });
    });

    el.querySelectorAll('.catalog-header .delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        const cat = this.catalogs.find(c => String(c.id) === btn.dataset.id);
        if (!cat) return;
        const extra = cat.field_count ? ` Note: it is used by ${cat.field_count} field(s) and deleting it will leave those fields without options.` : '';
        if (!await this.confirm(`Delete ${t('catalog_singular')} "${cat.name}" and all of its options?${extra}`, { okText: 'Delete', okClass: 'btn-danger' })) return;
        try {
          await API.deleteCatalog(btn.dataset.id);
          this.toast('Deleted', 'success');
          await this.refreshCatalogs();
          this.renderAdminCatalogs(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.catalog-header .toggle-switch').forEach(toggle => {
      toggle.addEventListener('click', async () => {
        const id = toggle.dataset.id;
        const becomingActive = !toggle.classList.contains('active');
        try {
          await API.updateCatalog(id, { is_active: becomingActive ? 1 : 0 });
          this.toast('Updated', 'success');
          await this.refreshCatalogs();
          this.renderAdminCatalogs(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.catalog-option .option-remove').forEach(btn => {
      btn.addEventListener('click', async () => {
        const id = btn.closest('.catalog-option').dataset.optionId;
        if (!await this.confirm('Remove this option?', { okText: 'Remove', okClass: 'btn-danger' })) return;
        try {
          await API.deleteCatalogOption(id);
          this.toast('Removed', 'success');
          await this.refreshCatalogs();
          this.renderAdminCatalogs(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.catalog-option .option-toggle').forEach(btn => {
      btn.addEventListener('click', async () => {
        const option = btn.closest('.catalog-option');
        const id = option.dataset.optionId;
        const isActive = option.querySelector('.option-toggle').textContent.trim() === 'Inactive' ? 1 : 0;
        try {
          await API.updateCatalogOption(id, { is_active: isActive });
          this.toast('Updated', 'success');
          await this.refreshCatalogs();
          this.renderAdminCatalogs(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.catalog-option .option-sp-type').forEach(cb => {
      cb.addEventListener('change', async () => {
        const option = cb.closest('.catalog-option');
        const id = option.dataset.optionId;
        const sponsorTypes = Array.from(option.querySelectorAll('.option-sp-type'))
          .filter(i => i.checked).map(i => parseInt(i.dataset.spType));
        try {
          await API.updateCatalogOption(id, { sponsor_types: sponsorTypes });
          this.toast('Updated', 'success');
          await this.refreshCatalogs();
        } catch (e) { this.toast(e.message, 'error'); this.renderAdminCatalogs(el); }
      });
    });

    const list = el.querySelector('#catalogs-admin-list');
    if (list && typeof Sortable !== 'undefined') {
      Sortable.create(list, {
        animation: 150,
        handle: '.catalog-name',
        ghostClass: 'sortable-ghost',
        onEnd: async () => {
          const order = Array.from(list.querySelectorAll('.catalog-item')).map(i => i.dataset.catalogId);
          try { await API.reorderCatalogs(order); await this.refreshCatalogs(); } catch (e) { this.toast(e.message, 'error'); }
        },
      });
      list.querySelectorAll('.catalog-options').forEach(optionsEl => {
        Sortable.create(optionsEl, {
          animation: 150,
          handle: '.catalog-option-name',
          ghostClass: 'sortable-ghost',
          onEnd: async () => {
            const catId = optionsEl.closest('.catalog-item').dataset.catalogId;
            const order = Array.from(optionsEl.querySelectorAll('.catalog-option')).map(i => i.dataset.optionId);
            try { await API.reorderCatalogOptions(catId, order); await this.refreshCatalogs(); } catch (e) { this.toast(e.message, 'error'); }
          },
        });
      });
    }
  },

  async renderAdminTrackKinds(el) {
    let kinds;
    try { kinds = await API.getTrackKinds(); } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }
    this.trackKinds = kinds;

    let html = '<div class="admin-list" id="track-kinds-admin-list">';
    for (const k of kinds) {
      const fieldSummary = (k.fields || []).map(f => f.label).join(', ');
      html += `
        <div class="track-kind-item" data-track-kind-id="${k.id}">
          <div class="admin-item">
            <span class="item-name track-kind-name">${this.esc(k.name_singular)}<small class="entity-type-plural">${this.esc(k.name_plural)}</small></span>
            <span class="entity-type-badge${k.link_to_project == 1 ? ' entity-type-tracks-both' : ''}">${k.link_to_project == 1 ? `Links to ${t('project_singular')}` : `No ${t('project_singular')} link`}</span>
            <span class="entity-type-summary">${k.record_count} record${k.record_count === 1 ? '' : 's'} · ${k.entity_type_count} type${k.entity_type_count === 1 ? '' : 's'}</span>
            <span class="track-kind-fields">${fieldSummary ? this.esc(fieldSummary) : '<em>no fields</em>'}</span>
            <label class="toggle-switch${k.is_active == 1 ? ' active' : ''}" data-id="${k.id}">
              <span class="toggle-slider"></span>
              <span class="toggle-label">${k.is_active == 1 ? 'Active' : 'Inactive'}</span>
            </label>
            <div class="item-actions">
              <button class="edit" data-id="${k.id}">Edit</button>
              <button class="delete" data-id="${k.id}">Delete</button>
            </div>
          </div>
          <div class="track-kind-edit-body" style="display:none"></div>
        </div>`;
    }
    html += '</div>';
    html += `
    <div class="admin-add-section">
      <h4 class="admin-add-title">Add New ${t('track_kind_singular')}</h4>
      <p class="admin-add-desc">Create a ${t('track_kind_singular')} (e.g. orders, articles) that ${t('entity_type_plural')} can then assign to their entities.</p>
      <div class="admin-add-form">
        <div class="form-group">
          <label>Name (singular)</label>
          <input type="text" id="new-track-kind-name" placeholder="e.g. Order">
        </div>
        <div class="form-group">
          <label>Name (plural)</label>
          <input type="text" id="new-track-kind-plural" placeholder="e.g. Orders">
        </div>
        <button id="add-track-kind-btn" class="btn btn-primary btn-sm">Add</button>
      </div>
      <div class="admin-add-options">
        <label class="order-type-check"><input type="checkbox" id="new-track-kind-link"> ${`Linked to ${t('project_plural')}`}</label>
        <p class="admin-add-hint">Each record points to one ${t('project_singular')} and unlocks the "Auto-fill from ${t('project_singular')}" field option, plus a ${t('project_singular')} column on records.</p>
      </div>
    </div>`;
    el.innerHTML = html;

    el.querySelector('#add-track-kind-btn').addEventListener('click', async () => {
      const name = el.querySelector('#new-track-kind-name').value.trim();
      if (!name) { this.toast('Name is required', 'error'); return; }
      const plural = el.querySelector('#new-track-kind-plural').value.trim();
      const link = el.querySelector('#new-track-kind-link').checked ? 1 : 0;
      try {
        await API.createTrackKind({ name_singular: name, name_plural: plural || name + 's', link_to_project: link });
        this.toast(`${t('track_kind_singular')} added`, 'success');
        await this.refreshTrackKinds();
        this.renderAdminTrackKinds(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    el.querySelectorAll('.track-kind-item .edit').forEach(btn => {
      btn.addEventListener('click', () => {
        const item = btn.closest('.track-kind-item');
        const body = item.querySelector('.track-kind-edit-body');
        const kind = kinds.find(x => String(x.id) === btn.dataset.id);
        if (!kind) return;
        const isOpen = body.style.display !== 'none';
        body.style.display = isOpen ? 'none' : '';
        if (!isOpen) {
          body.innerHTML = this.trackKindEditFormHtml(kind);
          this.bindTrackKindEditEvents(el, item, kind);
        }
      });
    });

    el.querySelectorAll('.track-kind-item .delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        const kind = kinds.find(x => String(x.id) === btn.dataset.id);
        if (!kind) return;
        if (!await this.confirm(`Delete ${t('track_kind_singular')} "${kind.name_singular}"? This will permanently delete its ${kind.record_count} record(s) and unlink it from ${t('entity_type_plural')}.`, { okText: 'Delete', okClass: 'btn-danger' })) return;
        try {
          await API.deleteTrackKind(btn.dataset.id);
          this.toast('Deleted', 'success');
          await this.refreshTrackKinds();
          this.entityTypes = await API.getEntityTypes();
          this.renderAdminTrackKinds(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.track-kind-item .toggle-switch').forEach(toggle => {
      toggle.addEventListener('click', async () => {
        const id = toggle.dataset.id;
        const becomingActive = !toggle.classList.contains('active');
        try {
          await API.updateTrackKind(id, { is_active: becomingActive ? 1 : 0 });
          this.toast('Updated', 'success');
          await this.refreshTrackKinds();
          this.renderAdminTrackKinds(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    const list = el.querySelector('#track-kinds-admin-list');
    if (list && typeof Sortable !== 'undefined') {
      Sortable.create(list, {
        animation: 150,
        handle: '.track-kind-name',
        ghostClass: 'sortable-ghost',
        onEnd: async () => {
          const order = Array.from(list.querySelectorAll('.track-kind-item')).map(i => i.dataset.trackKindId);
          try { await API.reorderTrackKinds(order); await this.refreshTrackKinds(); } catch (e) { this.toast(e.message, 'error'); }
        },
      });
    }
  },

  trackKindEditFormHtml(kind) {
    const fields = kind.fields || [];
    const fieldOptions = (f) => {
      if (f.field_type !== 'select') return '';
      const opts = Array.isArray(f.options) ? f.options.join('\n') : (typeof f.options === 'string' && f.options.startsWith('[') ? (() => { try { return JSON.parse(f.options).join('\n'); } catch (e) { return f.options; } })() : (typeof f.options === 'string' ? f.options : ''));
      return `<div class="form-group tk-field-options"><label>Options (one per line)</label><textarea class="tk-field-options-input" rows="3">${this.esc(opts)}</textarea></div>`;
    };
    const catalogSel = (f) => {
      if (f.field_type !== 'catalog') return '';
      const cats = (this.catalogs || []).filter(c => c.is_active == 1)
        .map(c => `<option value="${c.id}"${String(c.id) === String(f.catalog_id) ? ' selected' : ''}>${this.esc(c.name)}</option>`).join('');
      return `<div class="form-group tk-field-catalog"><label>${t('catalog_singular')}</label><select class="tk-field-catalog-input">${cats}</select></div>`;
    };
    const syncSel = (f) => {
      if (kind.link_to_project != 1) return '';
      const vals = [['', 'Not synced'], ['project_title', `${t('project_singular')} title`], ['project_notes', `${t('project_singular')} notes`], ['project_publish_date', 'Planned publish date']];
      const opts = vals.map(([v, l]) => `<option value="${v}"${(f.sync_from || '') === v ? ' selected' : ''}>${l}</option>`).join('');
      return `<div class="form-group tk-field-sync"><label>Auto-fill from ${t('project_singular')}</label><select class="tk-field-sync-input">${opts}</select></div>`;
    };
    return `
      <div class="track-kind-edit-form">
        <div class="form-row">
          <div class="form-group"><label>Name (singular)</label><input type="text" class="tk-name" value="${this.esc(kind.name_singular)}"></div>
          <div class="form-group"><label>Name (plural)</label><input type="text" class="tk-plural" value="${this.esc(kind.name_plural)}"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="order-type-check"><input type="checkbox" class="tk-link"${kind.link_to_project == 1 ? ' checked' : ''}> ${`Linked to ${t('project_plural')}`}</label></div>
          <div class="form-group"><label class="order-type-check"><input type="checkbox" class="tk-active"${kind.is_active == 1 ? ' checked' : ''}> Active</label></div>
        </div>
        <div class="form-group">
          <label>Fields</label>
          <p class="form-section-desc">Shown as columns on every record of this kind. "Auto-fill from ${t('project_singular')}" keeps the value in sync with the linked ${t('project_singular')}.</p>
          <div class="tk-field-rows">
            ${fields.map(f => `
              <div class="tk-field-row" data-field-id="${f.id}">
                <input type="text" class="tk-field-label" placeholder="Field label" value="${this.esc(f.label)}">
                <select class="tk-field-type">
                  ${['text','date','textarea','url','number','select','catalog'].map(t => `<option value="${t}"${f.field_type === t ? ' selected' : ''}>${t}</option>`).join('')}
                </select>
                <button type="button" class="row-remove tk-field-remove">&times;</button>
                <div class="tk-field-extras">${fieldOptions(f)}${catalogSel(f)}${syncSel(f)}</div>
              </div>`).join('')}
          </div>
          <button type="button" class="btn btn-ghost btn-sm tk-field-add">+ Add Field</button>
        </div>
        <div class="admin-item-actions">
          <button type="button" class="btn btn-primary btn-sm track-kind-save">Save</button>
          <button type="button" class="btn btn-ghost btn-sm track-kind-cancel">Cancel</button>
        </div>
      </div>`;
  },

  bindTrackKindEditEvents(el, item, kind) {
    const body = item.querySelector('.track-kind-edit-body');
    if (!body) return;

    const renderFieldExtras = (row) => {
      const extras = row.querySelector('.tk-field-extras');
      const type = row.querySelector('.tk-field-type').value;
      extras.innerHTML = '';
      if (type === 'select') {
        extras.innerHTML = '<div class="form-group tk-field-options"><label>Options (one per line)</label><textarea class="tk-field-options-input" rows="3"></textarea></div>';
      } else if (type === 'catalog') {
        const cats = (this.catalogs || []).filter(c => c.is_active == 1)
          .map(c => `<option value="${c.id}">${this.esc(c.name)}</option>`).join('');
        extras.innerHTML = `<div class="form-group tk-field-catalog"><label>${t('catalog_singular')}</label><select class="tk-field-catalog-input">${cats}</select></div>`;
      } else if (type === 'text' && body.querySelector('.tk-link')?.checked) {
        const vals = [['', 'Not synced'], ['project_title', `${t('project_singular')} title`], ['project_notes', `${t('project_singular')} notes`], ['project_publish_date', 'Planned publish date']];
        const opts = vals.map(([v, l]) => `<option value="${v}">${l}</option>`).join('');
        extras.innerHTML = `<div class="form-group tk-field-sync"><label>Auto-fill from ${t('project_singular')}</label><select class="tk-field-sync-input">${opts}</select></div>`;
      }
    };

    const addFieldRow = () => {
      const rows = body.querySelector('.tk-field-rows');
      if (!rows) return;
      const div = document.createElement('div');
      div.className = 'tk-field-row';
      div.innerHTML = '<input type="text" class="tk-field-label" placeholder="Field label"><select class="tk-field-type"><option value="text">text</option><option value="date">date</option><option value="textarea">textarea</option><option value="url">url</option><option value="number">number</option><option value="select">select</option><option value="catalog">catalog</option></select><button type="button" class="row-remove tk-field-remove">&times;</button><div class="tk-field-extras"></div>';
      rows.appendChild(div);
      return div;
    };

    body.querySelector('.tk-field-add').addEventListener('click', addFieldRow);
    body.addEventListener('click', (e) => {
      const remove = e.target.closest('.tk-field-remove');
      if (remove) remove.closest('.tk-field-row').remove();
    });
    body.addEventListener('change', (e) => {
      const typeSel = e.target.closest('.tk-field-type');
      if (typeSel) renderFieldExtras(typeSel.closest('.tk-field-row'));
    });

    const cancelBtn = body.querySelector('.track-kind-cancel');
    if (cancelBtn) cancelBtn.addEventListener('click', () => {
      body.style.display = 'none';
      body.innerHTML = '';
    });

    const saveBtn = body.querySelector('.track-kind-save');
    if (!saveBtn) return;
    saveBtn.addEventListener('click', async () => {
      const name = body.querySelector('.tk-name').value.trim();
      if (!name) { this.toast('Name is required', 'error'); return; }
      const plural = body.querySelector('.tk-plural').value.trim();
      const link = body.querySelector('.tk-link').checked ? 1 : 0;
      const isActive = body.querySelector('.tk-active').checked ? 1 : 0;
      const fields = [];
      const seenLabels = new Set();
      body.querySelectorAll('.tk-field-row').forEach(row => {
        const label = row.querySelector('.tk-field-label').value.trim();
        if (!label || seenLabels.has(label)) return;
        seenLabels.add(label);
        const type = row.querySelector('.tk-field-type').value;
        const f = { label, field_type: type };
        if (row.dataset.fieldId) f.id = parseInt(row.dataset.fieldId);
        if (type === 'catalog') f.catalog_id = parseInt(row.querySelector('.tk-field-catalog-input').value) || null;
        if (type === 'select') {
          const options = row.querySelector('.tk-field-options-input').value.split(/\r?\n/).map(s => s.trim()).filter(Boolean);
          f.options = options;
        }
        const syncSel = row.querySelector('.tk-field-sync-input');
        if (syncSel && syncSel.value) f.sync_from = syncSel.value;
        fields.push(f);
      });
      try {
        await API.updateTrackKind(kind.id, { name_singular: name, name_plural: plural || name, link_to_project: link, is_active: isActive, fields });
        this.toast(`${t('track_kind_singular')} updated`, 'success');
        await this.refreshTrackKinds();
        this.entityTypes = await API.getEntityTypes();
        this.renderAdminTrackKinds(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });
  },

  async renderAdminEntityTypes(el) {
    let types;
    try { types = await API.getEntityTypes(); } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }

    let html = '<div class="admin-list" id="entity-types-admin-list">' +
      types.map(et => {
        const feeChips = (et.fees || []).map(f =>
          `<span class="entity-fee-chip">${this.esc(f.name)}</span>`).join('');
        const kindNames = (et.track_kinds || []).map(k => k.name_plural).join(', ');
        return `
        <div class="entity-type-item" data-entity-type-id="${et.id}">
          <div class="admin-item entity-type-admin-item" data-entity-type-id="${et.id}">
            <span class="item-name entity-type-name">${this.esc(et.name)}<small class="entity-type-plural">${this.esc(et.name_plural)}</small></span>
            <span class="entity-type-badge entity-type-category-${et.category}">${et.category === 'fee' ? 'Fee Paying' : 'General'}</span>
            <span class="entity-type-badge entity-type-kinds">${kindNames ? this.esc(kindNames) : 'No kinds'}</span>
            <span class="entity-type-summary">${et.entity_count} entities</span>
            ${feeChips ? `<div class="entity-type-fees">${feeChips}</div>` : ''}
            <label class="toggle-switch${et.is_active == 1 ? ' active' : ''}" data-id="${et.id}">
              <span class="toggle-slider"></span>
              <span class="toggle-label">${et.is_active == 1 ? 'Active' : 'Inactive'}</span>
            </label>
            <div class="item-actions">
              <button class="edit" data-id="${et.id}">Edit</button>
              <button class="delete" data-id="${et.id}">Delete</button>
            </div>
          </div>
          <div class="entity-type-edit-body" style="display:none"></div>
        </div>`;
      }).join('') + '</div>';

    const kindChecks = (this.trackKinds || []).map(k =>
      `<label class="order-type-check"><input type="checkbox" class="new-entity-kind-cb" data-kind-id="${k.id}"> ${this.esc(k.name_singular)} (${this.esc(k.name_plural)})</label>`
    ).join('') || `<p class="form-section-desc">No ${t('track_kind_plural')} defined yet.</p>`;

    html += `<div class="admin-add-section">
      <h4 class="admin-add-title">Add New ${t('entity_type_singular')}</h4>
      <p class="admin-add-desc">Define a ${t('entity_type_singular')} that records belong to (e.g. Sponsor) and choose which ${t('track_kind_plural')} it can use.</p>
      <div class="admin-add-form">
      <div class="form-group"><input type="text" id="new-entity-type-name" placeholder="Name (singular) e.g. Sponsor"></div>
      <div class="form-group"><input type="text" id="new-entity-type-plural" placeholder="Name (plural) e.g. Sponsors"></div>
      <div class="form-row">
        <div class="form-group">
          <select id="new-entity-type-category">
            <option value="fee">Fee Paying (shows price fields)</option>
            <option value="general" selected>General</option>
          </select>
        </div>
      </div>
      <div class="form-group">
        <label>${t('track_kind_plural')}</label>
        <p class="form-section-desc">Which ${t('track_kind_plural')} entities of this ${t('entity_type_singular')} can have.</p>
        <div class="entity-kind-checks">${kindChecks}</div>
      </div>
      <button id="add-entity-type-btn" class="btn btn-primary btn-sm">Add</button>
      </div>
    </div>`;
    el.innerHTML = html;

    el.querySelector('#add-entity-type-btn').addEventListener('click', async () => {
      const name = el.querySelector('#new-entity-type-name').value.trim();
      if (!name) { this.toast('Name is required', 'error'); return; }
      const plural = el.querySelector('#new-entity-type-plural').value.trim();
      const category = el.querySelector('#new-entity-type-category').value;
      const kindIds = Array.from(el.querySelectorAll('.new-entity-kind-cb:checked')).map(cb => parseInt(cb.dataset.kindId));
      try {
        await API.createEntityType({ name, name_plural: plural || name + 's', category, track_kind_ids: kindIds });
        this.toast(`${t('entity_type_singular')} added`, 'success');
        this.entityTypes = await API.getEntityTypes();
        this.renderSponsorPickerTypeTabs();
        this.renderAdminEntityTypes(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    el.querySelectorAll('.entity-type-admin-item .edit').forEach(btn => {
      btn.addEventListener('click', () => {
        const item = btn.closest('.entity-type-item');
        const body = item.querySelector('.entity-type-edit-body');
        const et = types.find(x => x.id == btn.dataset.id);
        if (!et) return;
        const isOpen = body.style.display !== 'none';
        body.style.display = isOpen ? 'none' : '';
        if (!isOpen) {
          body.innerHTML = this.entityTypeEditFormHtml(et);
          this.bindEntityTypeEditEvents(el, item, et);
        }
      });
    });

    el.querySelectorAll('.entity-type-admin-item .delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        const et = types.find(x => x.id == btn.dataset.id);
        if (!et) return;
        await this.deleteEntityTypeFlow(et, types, el);
      });
    });

    el.querySelectorAll('.entity-type-admin-item .toggle-switch').forEach(toggle => {
      toggle.addEventListener('click', async () => {
        const id = toggle.dataset.id;
        const becomingActive = !toggle.classList.contains('active');
        try {
          await API.updateEntityType(id, { is_active: becomingActive ? 1 : 0 });
          this.toast('Updated', 'success');
          this.entityTypes = await API.getEntityTypes();
          this.renderSponsorPickerTypeTabs();
          this.renderAdminEntityTypes(el);
          SponsorsView.type = this.resolveSponsorType(SponsorsView.type);
          await SponsorsView.load();
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });
  },

  entityTypeEditFormHtml(et) {
    return `
      <div class="entity-type-edit-form">
        <div class="form-row">
          <div class="form-group"><label>Name</label><input type="text" class="et-name" value="${this.esc(et.name)}"></div>
          <div class="form-group"><label>Name (plural)</label><input type="text" class="et-plural" value="${this.esc(et.name_plural)}"></div>
        </div>
        <div class="form-row">
          <div class="form-group"><label>Category</label>
            <select class="et-category">
              <option value="fee"${et.category === 'fee' ? ' selected' : ''}>Fee Paying (shows price fields)</option>
              <option value="general"${et.category === 'general' ? ' selected' : ''}>General</option>
            </select>
          </div>
        </div>
        <div class="form-group">
          <label>${t('track_kind_plural')}</label>
          <p class="form-section-desc">Which ${t('track_kind_plural')} entities of this ${t('entity_type_singular')} can have. Unchecking a ${t('track_kind_singular')} keeps existing records but they will no longer be editable here.</p>
          <div class="entity-kind-checks">
            ${(this.trackKinds || []).map(k =>
              `<label class="order-type-check"><input type="checkbox" class="et-kind-cb" data-kind-id="${k.id}"${(et.track_kinds || []).map(x => String(x.id)).includes(String(k.id)) ? ' checked' : ''}> ${this.esc(k.name_singular)} (${this.esc(k.name_plural)})</label>`
            ).join('') || `<p class="form-section-desc">No ${t('track_kind_plural')} defined yet.</p>`}
          </div>
        </div>
        <div class="form-group"><label class="entity-type-checkbox"><input type="checkbox" class="et-active"${et.is_active == 1 ? ' checked' : ''}> Active</label></div>
        <div class="form-group entity-type-fee-editor" ${et.category === 'fee' ? '' : 'style="display:none"'}>
          <label>Fee Fields</label>
          <p class="form-section-desc">Price fields shown on each entity. Set a default to pre-fill new sponsors (can be changed per sponsor).</p>
          <div class="entity-fee-rows">
            ${(et.fees || []).map(f => `<div class="entity-fee-row" data-fee-id="${f.id}"><input type="text" class="entity-fee-name" placeholder="Fee name e.g. Article Price" value="${this.esc(f.name)}"><input type="text" class="entity-fee-default" placeholder="Default price" value="${this.esc(f.default_value || '')}"><button type="button" class="row-remove entity-fee-remove">&times;</button></div>`).join('')}
          </div>
          <button type="button" class="btn btn-ghost btn-sm entity-fee-add">+ Add Field</button>
        </div>
        <div class="admin-item-actions">
          <button type="button" class="btn btn-primary btn-sm entity-type-save">Save</button>
          <button type="button" class="btn btn-ghost btn-sm entity-type-cancel">Cancel</button>
        </div>
      </div>`;
  },

  bindEntityTypeEditEvents(el, item, et) {
    const body = item.querySelector('.entity-type-edit-body');
    if (!body) return;

    const addFeeRow = () => {
      const rows = body.querySelector('.entity-fee-rows');
      if (!rows) return;
      const div = document.createElement('div');
      div.className = 'entity-fee-row';
      div.innerHTML = '<input type="text" class="entity-fee-name" placeholder="Fee name e.g. Article Price"><input type="text" class="entity-fee-default" placeholder="Default price"><button type="button" class="row-remove entity-fee-remove">&times;</button>';
      rows.appendChild(div);
    };

    const feeAdd = body.querySelector('.entity-fee-add');
    if (feeAdd) feeAdd.addEventListener('click', addFeeRow);
    body.querySelectorAll('.entity-fee-remove').forEach(btn => {
      btn.addEventListener('click', e => e.target.closest('.entity-fee-row').remove());
    });

    const catSelect = body.querySelector('.et-category');
    if (catSelect) catSelect.addEventListener('change', e => {
      const feeEditor = body.querySelector('.entity-type-fee-editor');
      if (feeEditor) feeEditor.style.display = e.target.value === 'fee' ? '' : 'none';
    });

    const cancelBtn = body.querySelector('.entity-type-cancel');
    if (cancelBtn) cancelBtn.addEventListener('click', () => {
      body.style.display = 'none';
      body.innerHTML = '';
    });

    const saveBtn = body.querySelector('.entity-type-save');
    if (!saveBtn) return;
    saveBtn.addEventListener('click', async () => {
      const name = body.querySelector('.et-name').value.trim();
      if (!name) { this.toast('Name is required', 'error'); return; }
      const plural = body.querySelector('.et-plural').value.trim();
      const category = body.querySelector('.et-category').value;
      const trackKindIds = Array.from(body.querySelectorAll('.et-kind-cb:checked')).map(cb => parseInt(cb.dataset.kindId));
      const isActive = body.querySelector('.et-active').checked ? 1 : 0;
      const feeMap = {};
      body.querySelectorAll('.entity-fee-row').forEach(r => {
        const name = r.querySelector('.entity-fee-name').value.trim();
        if (!name || feeMap[name]) return;
        const item = { name };
        if (r.dataset.feeId) item.id = parseInt(r.dataset.feeId);
        const defaultVal = r.querySelector('.entity-fee-default').value.trim();
        if (defaultVal) item.default_value = defaultVal;
        feeMap[name] = item;
      });
      const fees = Object.values(feeMap);
      try {
        await API.updateEntityType(et.id, { name, name_plural: plural || name, category, track_kind_ids: trackKindIds, is_active: isActive, fees });
        this.toast(`${t('entity_type_singular')} updated`, 'success');
        this.entityTypes = await API.getEntityTypes();
        this.renderSponsorPickerTypeTabs();
        this.renderAdminEntityTypes(el);
        SponsorsView.type = this.resolveSponsorType(SponsorsView.type);
        await SponsorsView.load();
      } catch (e) { this.toast(e.message, 'error'); }
    });
  },

  async deleteEntityTypeFlow(et, types, el) {
    const otherActive = types.filter(x => x.is_active == 1 && x.id != et.id);
    if (!et.entity_count) {
      if (!await this.confirm(`Delete ${t('entity_type_singular')} "${et.name}"? Its fee fields (if any) will also be removed.`, { title: 'Delete ' + et.name + '?', okText: 'Delete', okClass: 'btn-danger' })) return;
      await this.runDeleteEntityType(et, null, false, el);
      return;
    }
    const choices = [];
    if (otherActive.length) {
      for (const o of otherActive) {
        const note = o.category === 'general' ? ' (fee values will be cleared)' : '';
        choices.push({ value: 'move:' + o.id, label: `Move ${et.entity_count} ${et.name_plural} to ${o.name}${note}` });
      }
    }
    choices.push({ value: 'delete-records', label: `Delete all ${et.entity_count} ${et.name_plural} and their contacts, kind records and notes` });
    const choice = await this.confirm({
      title: 'Delete "' + et.name + '"?',
      message: () => `<p>${et.entity_count} ${et.name_plural} are assigned to this type. Choose what to do with them — then the type itself is deleted.</p>`,
      choices,
      okText: 'Delete',
      okClass: 'btn-danger',
    });
    if (!choice) return;
    if (choice === 'delete-records') {
      await this.runDeleteEntityType(et, null, true, el);
    } else if (choice.indexOf('move:') === 0) {
      await this.runDeleteEntityType(et, choice.slice(5), false, el);
    }
  },

  async runDeleteEntityType(et, moveTo, deleteRecords, el) {
    try {
      if (moveTo) await API.deleteEntityType(et.id, moveTo);
      else if (deleteRecords) await API.deleteEntityTypeRecords(et.id);
      else await API.deleteEntityType(et.id);
      this.toast('Deleted', 'success');
      this.entityTypes = await API.getEntityTypes();
      this.renderSponsorPickerTypeTabs();
      this.renderAdminEntityTypes(el);
      SponsorsView.type = this.resolveSponsorType(SponsorsView.type);
      await SponsorsView.load();
    } catch (e) { this.toast(e.message, 'error'); }
  },

  buildSponsorStatusMap() {
    this._sponsorStatusMap = {};
    for (const s of (this.sponsorStatuses || [])) {
      this._sponsorStatusMap[s.slug] = s.color || null;
    }
  },

  sponsorStatusColor(slug) {
    return this._sponsorStatusMap && this._sponsorStatusMap[slug] || null;
  },

  contrastText(hex) {
    if (!hex || hex.length < 7) return '#111827';
    const r = parseInt(hex.slice(1, 3), 16) / 255;
    const g = parseInt(hex.slice(3, 5), 16) / 255;
    const b = parseInt(hex.slice(5, 7), 16) / 255;
    const lum = 0.2126 * r + 0.7152 * g + 0.0722 * b;
    return lum > 0.35 ? '#111827' : '#ffffff';
  },

  async _refreshStatusData() {
    [this.statuses, this.typeStatuses, this.sponsorStatuses] = await Promise.all([
      API.getStatuses(), API.getTypeStatuses(), API.getSponsorStatuses()
    ]);
    this.buildSponsorStatusMap();
    this.typePipelines = {};
    for (const ts of this.typeStatuses) {
      if (!this.typePipelines[ts.type_id]) this.typePipelines[ts.type_id] = [];
      this.typePipelines[ts.type_id].push({ id: ts.status_id, name: ts.status_name, color: ts.status_color, sort_order: ts.sort_order });
    }
    for (const typeId in this.typePipelines) {
      this.typePipelines[typeId].sort((a, b) => a.sort_order - b.sort_order);
    }
  },

  async renderAdminTypes(el) {
    // Destroy previous sortables
    this._typeSortables.forEach(s => { try { s.destroy(); } catch (e) {} });
    this._typeSortables = [];

    let types;
    try { types = await API.getTypes(); } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }
    let html = '<div class="admin-list">';
    for (const type of types) {
      const sids = type.status_ids || [];
      html += `
        <div class="admin-item" data-type-id="${type.id}" data-active="${type.is_active}">
          <span class="item-name">
            <label class="default-type-label${type.is_default == 1 ? ' active' : ''}">
              <input type="radio" name="default-type" value="${type.id}"${type.is_default == 1 ? ' checked' : ''}>
              Default
            </label>
            <span class="type-toggle" data-id="${type.id}" role="button" tabindex="0">
              <span class="expand-icon">▶</span>
              <span class="type-name-text">${this.esc(type.name)}</span>
            </span>
          </span>
          <input type="color" class="type-color-picker" data-id="${type.id}" value="${type.color || '#6b7280'}">
          <label class="toggle-switch${type.is_active == 1 ? ' active' : ''}" data-id="${type.id}">
            <span class="toggle-slider"></span>
            <span class="toggle-label">${type.is_active == 1 ? 'Active' : 'Inactive'}</span>
          </label>
          <div class="item-actions">
            <button class="edit" data-id="${type.id}" data-name="${this.esc(type.name)}">Edit</button>
            <button class="delete" data-id="${type.id}">Delete</button>
          </div>
        </div>
        <div class="type-status-subrow" data-type-id="${type.id}" style="display:none">
          <div class="status-checklist">`;
      // Show pipeline-order items first, then remaining unchecked items
      const pipelineOrder = (this.typePipelines[type.id] || []).map(ps => ps.id);
      const checked = new Set(sids);
      const ordered = [];
      const remaining = [];
      for (const st of this.statuses) {
        if (checked.has(st.id)) ordered.push(st);
        else remaining.push(st);
      }
      ordered.sort((a, b) => pipelineOrder.indexOf(a.id) - pipelineOrder.indexOf(b.id));
      for (const st of [...ordered, ...remaining]) {
        const ch = checked.has(st.id) ? ' checked' : '';
        html += `<label class="status-chip${ch}">
          <input type="checkbox" data-type-id="${type.id}" data-status-id="${st.id}"${ch}>
          ${this.esc(st.name)}
        </label>`;
      }
      html += `</div></div>`;
    }
    html += '</div>';

    html += `<div class="admin-add-form">
      <div class="form-group"><input type="text" id="new-type-name" placeholder="${t('type_singular') + ' name'}"></div>
      <button id="add-type-btn" class="btn btn-primary btn-sm">Add</button>
    </div>`;
    el.innerHTML = html;

    el.querySelector('#add-type-btn').addEventListener('click', async () => {
      const name = el.querySelector('#new-type-name').value.trim();
      if (!name) return;
      try {
        await API.post('types.php', { name });
        this.toast(t('type_singular') + ' added', 'success');
        this.renderAdminTypes(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    // Toggle sub-row expansion
    el.querySelectorAll('.type-toggle').forEach(toggle => {
      toggle.addEventListener('click', () => {
        const id = toggle.dataset.id;
        const sub = el.querySelector(`.type-status-subrow[data-type-id="${id}"]`);
        const icon = toggle.querySelector('.expand-icon');
        const isOpen = sub.style.display !== 'none';
        sub.style.display = isOpen ? 'none' : '';
        icon.textContent = isOpen ? '▶' : '▼';
      });
    });

    // Color picker
    el.querySelectorAll('.type-color-picker').forEach(picker => {
      picker.addEventListener('change', async () => {
        const id = picker.dataset.id;
        try {
          await API.updateType(id, { color: picker.value });
          this.toast('Color updated', 'success');
          this.types = await API.getTypes();
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    // Status checkbox toggle — save immediately
    el.querySelectorAll('.status-checklist input[type="checkbox"]').forEach(cb => {
      cb.addEventListener('change', async () => {
        const typeId = cb.dataset.typeId;
        const statusId = cb.dataset.statusId;
        try {
          if (cb.checked) {
            await API.addTypeStatus({ type_id: typeId, status_id: statusId });
          } else {
            await API.removeTypeStatus(typeId, statusId);
          }
          cb.closest('.status-chip').classList.toggle('checked', cb.checked);
        } catch (e) {
          this.toast(e.message, 'error');
          cb.checked = !cb.checked;
          cb.closest('.status-chip').classList.toggle('checked', cb.checked);
        }
      });
    });

    // Default type radio
    el.querySelectorAll('input[name="default-type"]').forEach(radio => {
      radio.addEventListener('change', async () => {
        if (!radio.checked) return;
        try {
          await API.put('types.php?id=' + radio.value, { is_default: 1 });
          this.toast('Default ' + t('type_singular').toLowerCase() + ' updated', 'success');
          this.renderAdminTypes(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    // Inline rename
    el.querySelectorAll('.edit').forEach(btn => {
      btn.addEventListener('click', async () => {
        const item = btn.closest('.admin-item');
        const nameSpan = item.querySelector('.type-name-text');
        const currentName = nameSpan.textContent;
        nameSpan.innerHTML = `<input type="text" class="edit-name-inline" value="${this.esc(currentName)}" style="padding:4px 8px;border:1px solid var(--border);border-radius:4px;font-size:14px;width:180px;">`;
        const input = nameSpan.querySelector('.edit-name-inline');
        input.focus();
        input.select();

        const save = async () => {
          const newName = input.value.trim();
          if (!newName || newName === currentName) { this.renderAdminTypes(el); return; }
          try {
            await API.put('types.php?id=' + btn.dataset.id, { name: newName });
            this.toast('Updated', 'success');
            this.renderAdminTypes(el);
          } catch (e) { this.toast(e.message, 'error'); }
        };

        input.addEventListener('blur', save);
        input.addEventListener('keydown', (e) => {
          if (e.key === 'Enter') { input.blur(); }
          if (e.key === 'Escape') { this.renderAdminTypes(el); }
        });
      });
    });

    // Toggle active/inactive
    el.querySelectorAll('.toggle-switch').forEach(toggle => {
      toggle.addEventListener('click', async () => {
        const id = toggle.dataset.id;
        const becomingActive = !toggle.classList.contains('active');

        if (!becomingActive) {
          try {
            const res = await API.get('projects.php?type_id=' + id + '&limit=0');
            const count = Array.isArray(res) ? res.length : 0;
            if (count > 0 && !await this.confirm(`Disabling will hide ${count} project(s) until re-enabled. Continue?`, { okText: 'Disable', okClass: 'btn-danger' })) return;
          } catch (e) {}
        }

        try {
          await API.put('types.php?id=' + id, { is_active: becomingActive ? 1 : 0 });
          this.toast('Updated', 'success');
          this.renderAdminTypes(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    // Delete with project migration
    el.querySelectorAll('.delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        const id = parseInt(btn.dataset.id);
        const item = btn.closest('.admin-item');
        const name = item.querySelector('.type-name-text').textContent.trim();

        let projectCount = 0;
        try {
          const res = await API.get('projects.php?type_id=' + id + '&limit=0');
          projectCount = Array.isArray(res) ? res.length : 0;
        } catch (e) {}

        if (projectCount > 0) {
          const otherTypes = types.filter(t => t.id !== id);
          const moveTo = await this.confirm(
            `"${name}" has ${projectCount} project(s). Move them to another type before deleting?`,
            {
              title: 'Delete ' + t('type_singular'),
              okText: 'Delete & Move',
              okClass: 'btn-danger',
              choices: otherTypes.map(t => ({ label: t.name, value: t.id })),
            }
          );
          if (!moveTo) return;
          try {
            await API.del('types.php?id=' + id + '&move_to=' + moveTo);
            this.toast('Deleted', 'success');
            this.renderAdminTypes(el);
          } catch (e) { this.toast(e.message, 'error'); }
        } else {
          if (!await this.confirm('Delete "' + name + '"?', { okText: 'Delete', okClass: 'btn-danger' })) return;
          try {
            await API.del('types.php?id=' + id);
            this.toast('Deleted', 'success');
            this.renderAdminTypes(el);
          } catch (e) { this.toast(e.message, 'error'); }
        }
      });
    });

    // Sortable pills — drag to reorder statuses per type
    if (typeof Sortable !== 'undefined') {
      el.querySelectorAll('.type-status-subrow .status-checklist').forEach(container => {
        const subrow = container.closest('.type-status-subrow');
        const typeId = parseInt(subrow.dataset.typeId);
        const sortable = Sortable.create(container, {
          animation: 150,
          ghostClass: 'sortable-ghost',
          onEnd: async () => {
            const order = [];
            container.querySelectorAll('.status-chip').forEach(chip => {
              const cb = chip.querySelector('input[type="checkbox"]');
              if (cb) order.push(parseInt(cb.dataset.statusId));
            });
            try {
              await API.reorderTypePipelines(typeId, order);
              // Update in-memory pipeline order
              if (this.typePipelines[typeId]) {
                const sorted = this.typePipelines[typeId].sort((a, b) => order.indexOf(a.id) - order.indexOf(b.id));
                this.typePipelines[typeId] = sorted;
              }
            } catch (e) { this.toast(e.message, 'error'); }
          },
        });
        this._typeSortables.push(sortable);
      });
    }
  },
  async renderAdminUsers(el) {
    let users, companies;
    try {
      [users, companies] = await Promise.all([API.getUsers(), API.getCompanies()]);
    } catch (e) { el.innerHTML = '<p>Failed to load.</p>'; return; }

    const allRoles = ['super_admin', 'admin', 'editor', 'viewer'];
    const allowedRoles = this.isSuperAdmin ? allRoles : ['editor', 'viewer'];
    const visibleRoles = this.isSuperAdmin ? allRoles : ['editor', 'viewer'];

    const companyCheckboxesHtml = (assignedIds, inputName) => {
      return companies.map(c => {
        const checked = assignedIds.includes(Number(c.id)) ? 'checked' : '';
        return `<label class="company-checkbox-label"><input type="checkbox" name="${inputName}" value="${c.id}" ${checked}><span class="company-dot" style="background:${this.esc(c.color)}"></span>${this.esc(c.name)}</label>`;
      }).join('');
    };

    let html = '<table class="admin-user-table">' +
      '<colgroup><col class="col-display"><col class="col-role"><col class="col-companies"><col class="col-status"><col class="col-edit"><col class="col-save-resend"><col class="col-cancel"><col class="col-delete"></colgroup>' +
      '<thead><tr>' +
        '<th>Display Name</th>' +
        '<th>Role</th>' +
        '<th>Companies</th>' +
        '<th>Status</th>' +
        '<th style="width:50px"></th>' +
        '<th style="width:60px"></th>' +
        '<th style="width:60px"></th>' +
        '<th style="width:60px"></th>' +
      '</tr></thead><tbody>' +
      users.map(u => {
        if (u.role === 'system') return '';
        const statusClass = u.is_active ? 'active' : 'pending';
        const statusLabel = u.is_active ? 'Active' : 'Pending';
        const canEdit = u.id != this.user.id;
        const editBtn = canEdit ? `<button class="btn-edit-role" data-id="${u.id}" data-role="${this.esc(u.role)}">Edit</button>` : '';
        const saveBtn = canEdit ? `<button class="btn btn-primary btn-sm role-save" data-id="${u.id}" style="display:none">Save</button>` : '';
        const cancelBtn = canEdit ? `<button class="btn btn-ghost btn-sm role-cancel" style="display:none">Cancel</button>` : '';
        const resendBtn = u.is_active ? '' : `<button class="resend-setup btn btn-sm btn-ghost" data-id="${u.id}">Resend</button>`;
        const deleteBtn = u.id != this.user.id ? `<button class="delete" data-id="${u.id}">Delete</button>` : '';

        const assignedCompanyIds = (u.company_ids || []).map(Number);
        const companyBadges = u.role === 'super_admin' ? '<span class="company-badge all">All</span>' :
          companies.filter(c => assignedCompanyIds.includes(Number(c.id)))
            .map(c => `<span class="company-badge" style="border-left:3px solid ${this.esc(c.color)}">${this.esc(c.name)}</span>`)
            .join('') || '<span class="company-badge none">None</span>';

        return `
    <tr data-id="${u.id}">
      <td><span class="tooltip col-name">${this.esc(u.display_name || u.email)}<span class="tooltiptext">${this.esc(u.email)}</span></span></td>
      <td><span class="role-badge role-${u.role}">${this.esc(u.role)}</span></td>
      <td><span class="company-badges">${companyBadges}</span></td>
      <td><span class="user-status ${statusClass}">${statusLabel}</span></td>
      <td class="td-action">${editBtn}</td>
      <td class="td-action"><div class="td-action-stack">${saveBtn}${resendBtn}</div></td>
      <td class="td-action">${cancelBtn}</td>
      <td class="td-action">${deleteBtn}</td>
    </tr>
    <tr class="company-edit-row" data-user-id="${u.id}" style="display:none">
      <td colspan="8"><div class="company-checkbox-row">${companyCheckboxesHtml(assignedCompanyIds, 'company-' + u.id)}</div></td>
    </tr>`;
      }).join('') + '</tbody></table>';
    html += `<div class="admin-add-form-wrapper">
    <form class="admin-add-form" id="admin-add-user-form">
      <div class="form-group"><input type="email" id="new-user-email" placeholder="Email" required></div>
      <div class="form-group"><select id="new-user-role">${allowedRoles.map(r => `<option value="${r}">${r.charAt(0).toUpperCase() + r.slice(1).replace('_', ' ')}</option>`).join('')}</select></div>
      <div class="form-group"><button type="submit" class="btn btn-primary btn-sm">Add User</button></div>
    </form>
    <div class="company-checkbox-row" id="new-user-companies-row">${companyCheckboxesHtml([], 'new-company')}</div>
    </div>`;
    el.innerHTML = html;

    el.querySelector('#admin-add-user-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const email = el.querySelector('#new-user-email').value.trim();
      const role = el.querySelector('#new-user-role').value;
      const companyIds = Array.from(el.querySelectorAll('#new-user-companies-row input[type=checkbox]:checked')).map(cb => Number(cb.value));
      if (!email) { this.toast('Email is required', 'error'); return; }
      try {
        await API.post('users.php', { email, role, company_ids: companyIds });
        this.toast('User added. Setup email sent.', 'success');
        this.renderAdminUsers(el);
      } catch (e) { this.toast(e.message, 'error'); }
    });

    el.querySelectorAll('.btn-edit-role').forEach(btn => {
      btn.addEventListener('click', async () => {
        const row = btn.closest('tr');
        const id = btn.dataset.id;
        const currentRole = btn.dataset.role;

        const roleCell = row.querySelector('.role-badge');
        const sel = document.createElement('select');
        sel.className = 'role-edit-select';
        allowedRoles.forEach(r => {
          const opt = document.createElement('option');
          opt.value = r;
          opt.textContent = r.charAt(0).toUpperCase() + r.slice(1).replace('_', ' ');
          if (r === currentRole) opt.selected = true;
          sel.appendChild(opt);
        });
        roleCell.replaceWith(sel);

        const editRow = el.querySelector(`tr.company-edit-row[data-user-id="${id}"]`);
        if (editRow) editRow.style.display = '';

        btn.disabled = true;
        const saveBtn = row.querySelector('.role-save');
        const cancelBtn = row.querySelector('.role-cancel');
        if (saveBtn) saveBtn.style.display = '';
        if (cancelBtn) cancelBtn.style.display = '';

        saveBtn.addEventListener('click', async () => {
          const newRole = row.querySelector('.role-edit-select').value;
          const newCompanyIds = editRow ? Array.from(editRow.querySelectorAll('input[type=checkbox]:checked')).map(cb => Number(cb.value)) : [];
          try {
            await API.put('users.php?id=' + id, { role: newRole, company_ids: newCompanyIds });
            this.toast('Updated', 'success');
            this.renderAdminUsers(el);
          } catch (e) { this.toast(e.message, 'error'); }
        }, { once: true });

        cancelBtn.addEventListener('click', () => {
          this.renderAdminUsers(el);
        }, { once: true });
      });
    });

    el.querySelectorAll('.resend-setup').forEach(btn => {
      btn.addEventListener('click', async () => {
        btn.disabled = true;
        btn.textContent = 'Sending...';
        try {
          await API.put('users.php?id=' + btn.dataset.id, { resend_setup: true });
          this.toast('Setup email resent', 'success');
          this.renderAdminUsers(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });

    el.querySelectorAll('.delete').forEach(btn => {
      btn.addEventListener('click', async () => {
        if (!await this.confirm('Delete this user?', { okText: 'Delete', okClass: 'btn-danger' })) return;
        try {
          await API.del('users.php?id=' + btn.dataset.id);
          this.toast('Deleted', 'success');
          this.renderAdminUsers(el);
        } catch (e) { this.toast(e.message, 'error'); }
      });
    });
  },

  async renderAdminTerminology(el) {
    const fields = [
      { key: 'app_name', label: 'Application Name' },
      { type: 'section', label: 'Entities' },
      { key: 'project_singular', label: 'Project (singular)' },
      { key: 'project_plural', label: 'Project (plural)' },
      { key: 'part_singular', label: 'Part (singular)' },
      { key: 'part_plural', label: 'Part (plural)' },
      { key: 'company_singular', label: 'Company (singular)' },
      { key: 'company_plural', label: 'Company (plural)' },
      { key: 'type_singular', label: 'Type (singular)' },
      { key: 'type_plural', label: 'Type (plural)' },
      { key: 'status_singular', label: 'Status (singular)' },
      { key: 'status_plural', label: 'Status (plural)' },
      { key: 'stage_singular', label: 'Stage (singular)' },
      { key: 'stage_plural', label: 'Stage (plural)' },
      { type: 'section', label: 'Track Kinds & Catalogs' },
      { key: 'track_kind_singular', label: 'Track Kind (singular)' },
      { key: 'track_kind_plural', label: 'Track Kind (plural)' },
      { key: 'catalog_singular', label: 'Catalog (singular)' },
      { key: 'catalog_plural', label: 'Catalog (plural)' },
      { key: 'entity_type_singular', label: 'Entity Type (singular)' },
      { key: 'entity_type_plural', label: 'Entity Type (plural)' },
      { type: 'section', label: 'View Names' },
      { key: 'view_board', label: 'Board view' },
      { key: 'view_table', label: 'Table view' },
      { key: 'view_calendar', label: 'Calendar view' },
      { key: 'view_sponsors', label: 'Sponsors view' },
      { key: 'view_archive', label: 'Archive view' },
      { type: 'section', label: 'Display & Status' },
      { key: 'hide_completed', label: 'Hide completed toggle' },
      { key: 'project_complete', label: 'Completed badge' },
      { key: 'restore', label: 'Restore (button)' },
    ];
    let html = '<div class="terminology-form">';
    for (const f of fields) {
      if (f.type === 'section') {
        html += `<h4 class="form-section-title" style="margin-top:16px">${f.label}</h4>`;
      } else {
        html += `<div class="form-group">
          <label>${f.label}</label>
          <input type="text" class="term-input" data-term-key="${f.key}" value="${this.esc(TERMS[f.key] || '')}">
        </div>`;
      }
    }
    html += `<button id="save-terms-btn" class="btn btn-primary" style="margin-top:8px">Save Terminology</button></div>`;
    el.innerHTML = html;

    el.querySelector('#save-terms-btn').addEventListener('click', async () => {
      const terms = {};
      el.querySelectorAll('.term-input').forEach(input => {
        terms[input.dataset.termKey] = input.value.trim();
      });
      try {
        const updated = await API.updateTerms(terms);
        TERMS = { ...DEFAULT_TERMS, ...updated };
        applyTerms();
        this.toast('Terminology updated', 'success');
        // Refresh current view to apply new labels
        this.refresh();
      } catch (e) {
        this.toast(e.message, 'error');
      }
    });
  },

  async renderAdminEmail(el) {
    let settings;
    try {
      settings = await API.getMailSettings();
    } catch (e) {
      el.innerHTML = '<p>Failed to load mail settings.</p>';
      return;
    }

    el.innerHTML = `
      <div class="email-settings-form">
        <div class="form-row">
          <div class="form-group">
            <label for="email-host">SMTP Host</label>
            <input type="text" id="email-host" value="${this.esc(settings.smtp_host)}" placeholder="e.g. smtp.gmail.com">
          </div>
          <div class="form-group">
            <label for="email-port">Port</label>
            <input type="number" id="email-port" value="${this.esc(settings.smtp_port || '587')}" min="1" max="65535">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label for="email-user">Username</label>
            <input type="text" id="email-user" value="${this.esc(settings.smtp_user)}" placeholder="SMTP username">
          </div>
          <div class="form-group">
            <label for="email-pass">Password</label>
            <input type="password" id="email-pass" value="${this.esc(settings.smtp_pass)}">
            <label style="font-size:12px;margin-top:4px;display:flex;align-items:center;gap:4px;cursor:pointer">
              <input type="checkbox" id="email-pass-toggle"> Show password
            </label>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group" style="flex:0.6">
            <label for="email-encrypt">Encryption</label>
            <select id="email-encrypt">
              <option value="tls"${settings.smtp_encrypt === 'tls' ? ' selected' : ''}>TLS</option>
              <option value="ssl"${settings.smtp_encrypt === 'ssl' ? ' selected' : ''}>SSL</option>
              <option value=""${settings.smtp_encrypt === '' ? ' selected' : ''}>None</option>
            </select>
          </div>
          <div class="form-group">
            <label for="email-from">From Address</label>
            <input type="email" id="email-from" value="${this.esc(settings.mail_from)}" placeholder="noreply@...">
          </div>
          <div class="form-group">
            <label for="email-from-name">From Name</label>
            <input type="text" id="email-from-name" value="${this.esc(settings.mail_from_name)}" placeholder="Your Name">
          </div>
        </div>
        <div class="form-row" style="align-items:end">
          <div class="form-group">
            <label for="email-test-to">Test Recipient</label>
            <input type="email" id="email-test-to" placeholder="admin@example.com">
          </div>
        </div>
        <div class="form-actions" style="margin-top:12px;display:flex;gap:8px;align-items:center">
          <button id="email-save-btn" class="btn btn-primary">Save Settings</button>
          <button id="email-test-btn" class="btn btn-accent">Save & Send Test</button>
          <span id="email-status" style="flex:1;text-align:right;font-size:12px"></span>
        </div>
      </div>`;

    el.querySelector('#email-pass-toggle').addEventListener('change', function () {
      const pass = el.querySelector('#email-pass');
      pass.type = this.checked ? 'text' : 'password';
    });

    el.querySelector('#email-save-btn').addEventListener('click', async () => {
      const data = this._gatherMailSettings(el);
      const statusEl = el.querySelector('#email-status');
      statusEl.textContent = '';
      try {
        await API.saveMailSettings(data);
        this.toast('Mail settings saved', 'success');
      } catch (e) {
        this.toast(e.message, 'error');
      }
    });

    el.querySelector('#email-test-btn').addEventListener('click', async () => {
      const to = el.querySelector('#email-test-to').value.trim();
      if (!to) { this.toast('Enter a test recipient email', 'error'); return; }
      const data = this._gatherMailSettings(el);
      const statusEl = el.querySelector('#email-status');
      statusEl.textContent = 'Sending test email...';
      statusEl.style.color = 'var(--text-secondary)';
      try {
        const result = await API.sendTestEmail(to, data);
        this.toast(result.message, 'success');
        statusEl.textContent = '✓ ' + result.message;
        statusEl.style.color = 'var(--success)';
      } catch (e) {
        this.toast(e.message, 'error');
        statusEl.textContent = '✗ ' + e.message;
        statusEl.style.color = 'var(--danger)';
      }
    });
  },

  _gatherMailSettings(el) {
    return {
      smtp_host: el.querySelector('#email-host').value.trim(),
      smtp_port: el.querySelector('#email-port').value.trim(),
      smtp_user: el.querySelector('#email-user').value.trim(),
      smtp_pass: el.querySelector('#email-pass').value,
      smtp_encrypt: el.querySelector('#email-encrypt').value,
      mail_from: el.querySelector('#email-from').value.trim(),
      mail_from_name: el.querySelector('#email-from-name').value.trim(),
    };
  },

  async renderAdminActivity(el) {
    this._activityOffset = 0;
    el.innerHTML = '<div class="activity-list" id="activity-list"><div class="text-muted" style="padding:20px;text-align:center">Loading...</div></div>';
    await this._loadActivity(el, 0);
  },

  async _loadActivity(el, offset) {
    try {
      const res = await API.get('activity.php?limit=50&offset=' + offset);
      const data = res.data || res;
      const entries = data.entries || [];
      this._activityTotal = data.total || 0;
      this._activityOffset = offset + entries.length;

      const container = el.querySelector('#activity-list') || el;
      if (offset === 0) container.innerHTML = '';

      if (!entries.length && offset === 0) {
        container.innerHTML = '<div class="text-muted" style="padding:40px;text-align:center">No activity recorded yet</div>';
        return;
      }

      for (const entry of entries) {
        container.insertAdjacentHTML('beforeend', this._activityEntryHtml(entry));
      }

      // Load more button
      const existingMore = container.querySelector('.activity-load-more');
      if (existingMore) existingMore.remove();
      if (this._activityOffset < this._activityTotal) {
        container.insertAdjacentHTML('beforeend',
          '<div class="activity-load-more"><button class="btn btn-ghost btn-sm activity-more-btn">Load more (' + (this._activityTotal - this._activityOffset) + ' remaining)</button></div>');
        container.querySelector('.activity-more-btn').addEventListener('click', () => {
          this._loadActivity(el, this._activityOffset);
        });
      }

      // Bind delete buttons
      if (this.isSuperAdmin) {
        container.querySelectorAll('.activity-delete-btn').forEach(btn => {
          btn.addEventListener('click', async () => {
            if (!await this.confirm('Delete this activity entry?', { okText: 'Delete', okClass: 'btn-danger' })) return;
            try {
              await API.del('activity.php?id=' + btn.dataset.id);
              btn.closest('.activity-entry').remove();
              this.toast('Activity entry deleted', 'success');
            } catch (e) { this.toast(e.message, 'error'); }
          });
        });
      }
    } catch (e) {
      el.innerHTML = '<div class="text-muted" style="padding:20px;text-align:center">Failed to load activity</div>';
    }
  },

  _activityEntryHtml(entry) {
    const desc = this._activityDescription(entry);
    const time = new Date(entry.created_at).toLocaleString();
    const deleteBtn = this.isSuperAdmin
      ? '<button class="activity-delete-btn" data-id="' + entry.id + '" title="Delete">&times;</button>'
      : '';
    return `<div class="activity-entry">
      <span class="activity-timestamp">${time}</span>
      <span class="activity-desc">${desc}</span>
      ${deleteBtn}
    </div>`;
  },

  _activityDescription(entry) {
    const user = this.esc(entry.user_name || 'Unknown');
    const name = this.esc(entry.entity_name);
    const roleBadge = `<span class="msg-role role-${entry.user_role}">${entry.user_role}</span>`;
    const typeLabel = { project: t('project_singular'), part: t('part_singular'), stage: t('stage_singular'), sponsor: 'Sponsor', user: 'User' }[entry.entity_type] || entry.entity_type;

    switch (entry.action) {
      case 'created':
        if (entry.entity_type === 'user') {
          const role = entry.changes?.role || '';
          return `${user} ${roleBadge} created user ${name} with role <span class="role-badge role-${role}">${role}</span>`;
        }
        return `${user} ${roleBadge} created ${typeLabel} ${name}`;
      case 'deleted':
        return `${user} ${roleBadge} deleted ${typeLabel} ${name}`;
      case 'completed':
        return `${user} ${roleBadge} completed ${typeLabel} ${name} on ${this.esc(entry.changes?.project || t('project_singular'))}`;
      case 'auto-finalized': {
        const c = (entry.changes && entry.changes.status_id) || {};
        return `${user} ${roleBadge} auto-finalized ${typeLabel} ${name}${c.old_label !== undefined
          ? `: Status from "${this.esc(c.old_label || '(none)')}" to "${this.esc(c.new_label || '(none)')}"`
          : ''}`;
      }
      case 'archived':
        return `${user} ${roleBadge} archived ${typeLabel} ${name}`;
      case 'restored':
        return `${user} ${roleBadge} restored ${typeLabel} ${name} to the status flow`;
      case 'updated': {
        const fields = Object.keys(entry.changes || {}).filter(k => k !== 'project');
        const parts = fields.map(f => {
          const c = entry.changes[f];
          const label = { title: 'Title', company_id: 'Company', project_type_id: 'Type', status_id: 'Status', planned_publish_date: 'Date', notes: 'Notes' }[f] || f;
          if (c.old_label !== undefined) {
            return `${label} from "${this.esc(c.old_label || '(none)')}" to "${this.esc(c.new_label || '(none)')}"`;
          }
          const oldVal = c.old || '(empty)';
          const newVal = c.new || '(empty)';
          return `${label} from "${this.esc(oldVal)}" to "${this.esc(newVal)}"`;
        });
        const projectContext = entry.changes?.project ? ` on ${this.esc(entry.changes.project)}` : '';
        return `${user} ${roleBadge} updated ${typeLabel} ${name}: ${parts.join(', ')}${projectContext}`;
      }
      default:
        return `${user} ${roleBadge} ${entry.action} ${typeLabel} ${name}`;
    }
  },
  _formatShortcut(combo) {
    if (!combo || combo === 'none') return '';
    return combo.split('+').map(p => p === 'ctrl' ? 'Ctrl' : p === 'alt' ? 'Alt' : p === 'shift' ? 'Shift' : p.toUpperCase()).join('+');
  },
  _parseShortcut(text) {
    const parts = text.split('+').map(p => p.trim().toLowerCase());
    const mods = [];
    let key = '';
    for (const p of parts) {
      if (p === 'ctrl' || p === 'control') mods.push('ctrl');
      else if (p === 'alt') mods.push('alt');
      else if (p === 'shift') mods.push('shift');
      else key = p;
    }
    if (!key) return 'none';
    return [...mods, key].join('+');
  },

  // --- Utilities ---
  showLoading(v) {
    this.loading = v;
    document.getElementById('loading-overlay').style.display = v ? '' : 'none';
  },

  _applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    const btn = document.getElementById('dark-toggle');
    if (btn) btn.innerHTML = theme === 'dark' ? '&#9789;' : '&#9788;';
  },

  toast(msg, type = 'info') {
    const el = document.createElement('div');
    el.className = 'toast ' + type;
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(() => { el.remove(); }, 3000);
  },

  confirm(message, options = {}) {
    return new Promise((resolve) => {
      const dialog = document.getElementById('confirm-dialog');
      const titleEl = document.getElementById('confirm-title');
      const msgEl = document.getElementById('confirm-message');
      const choicesEl = document.getElementById('confirm-choices');
      const okBtn = document.getElementById('confirm-ok-btn');
      const cancelBtn = document.getElementById('confirm-cancel-btn');
      const closeBtn = document.getElementById('confirm-close');

      if (typeof message === 'object' && message !== null) {
        Object.assign(options, message);
        message = message.message || '';
      }
      titleEl.textContent = options.title || 'Confirm';
      if (typeof message === 'function') {
        msgEl.innerHTML = message();
      } else {
        msgEl.textContent = message;
      }

      if (options.choices && options.choices.length) {
        choicesEl.style.display = '';
        choicesEl.innerHTML = options.choices.map((c, i) =>
          `<label><input type="radio" name="confirm-choice" value="${c.value}"${i === 0 ? ' checked' : ''}><span>${c.label}</span></label>`
        ).join('');
      } else {
        choicesEl.style.display = 'none';
        choicesEl.innerHTML = '';
      }

      okBtn.textContent = options.okText || 'OK';
      okBtn.className = 'btn ' + (options.okClass || 'btn-primary');

      const cleanup = () => {
        dialog.style.display = 'none';
        okBtn.removeEventListener('click', onOk);
        cancelBtn.removeEventListener('click', onCancel);
        closeBtn.removeEventListener('click', onCancel);
        dialog.removeEventListener('click', onOverlay);
      };

      const onOk = () => {
        cleanup();
        if (options.choices && options.choices.length) {
          const selected = choicesEl.querySelector('input[name="confirm-choice"]:checked');
          resolve(selected ? selected.value : null);
        } else {
          resolve(true);
        }
      };

      const onCancel = () => {
        cleanup();
        resolve(null);
      };

      const onOverlay = (e) => {
        if (e.target === e.currentTarget) onCancel();
      };

      okBtn.addEventListener('click', onOk);
      cancelBtn.addEventListener('click', onCancel);
      closeBtn.addEventListener('click', onCancel);
      dialog.addEventListener('click', onOverlay);

      dialog.style.display = '';
      okBtn.focus();
    });
  },

  calcPipelineProgress(statusId, typeId) {
    const pipeline = this.typePipelines[typeId];
    if (!pipeline || pipeline.length <= 1) return 0;
    const idx = pipeline.findIndex(s => s.id == statusId);
    return idx === -1 ? 0 : Math.round((idx / (pipeline.length - 1)) * 100);
  },

  getStatusBySlug(slug) {
    return this.statuses.find(s => s.slug === slug);
  },

  isProjectCompleted(p) {
    const parts = p.parts;
    if (parts && parts.length) {
      return parts.length > 0 && parts.every(part => part.planned_publish_date && this.isDatePassed(part.planned_publish_date));
    }
    return !!p.planned_publish_date && this.isDatePassed(p.planned_publish_date);
  },

  isDatePassed(dateStr) {
    if (!dateStr) return false;
    const d = new Date(dateStr + 'T23:59:59');
    return d < new Date();
  },

  esc(str) {
    if (!str) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },

  // ── Messaging ──────────────────────────────────────────────────────────────

  _unreadTimer: null,

  startUnreadPolling() {
    this.pollUnread();
    if (this._unreadTimer) clearInterval(this._unreadTimer);
    this._unreadTimer = setInterval(() => this.pollUnread(), 30000);
  },

  async pollUnread() {
    try {
      const res = await API.getUnreadCount();
      const btn = document.getElementById('messages-btn');
      if (res.unread_count > 0) {
        btn.classList.add('has-unread');
      } else {
        btn.classList.remove('has-unread');
      }
    } catch (e) { /* ignore */ }
  },

  async renderAdminUpdates(el) {
    el.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-muted)">Checking for updates...</div>';
    try {
      const data = await API.checkForUpdates();
      const prefs = await API.getUserPrefs();
      const disabled = prefs.update_notifications_disabled === '1';
      let html = '<div class="admin-list" style="padding:8px 0">';
      html += '<div style="margin-bottom:20px">';
      html += '<div style="display:flex;align-items:center;gap:12px;margin-bottom:8px">';
      html += '<span style="font-weight:600">Current version:</span> <code style="background:var(--bg-secondary);padding:2px 8px;border-radius:4px">' + this.esc(data.current_version) + '</code>';
      if (data.latest_version) {
        html += '<span style="font-weight:600">Latest version:</span> <code style="background:var(--bg-secondary);padding:2px 8px;border-radius:4px">' + this.esc(data.latest_version) + '</code>';
      }
      html += '</div>';

      // Pending migrations
      if (data.pending_migrations && data.pending_migrations.length > 0) {
        html += '<div style="background:#fef3c7;border:1px solid #fbbf24;border-radius:6px;padding:10px 14px;margin:8px 0;font-size:13px;color:#92400e">';
        html += '<strong>' + data.pending_migrations.length + ' pending database migration(s).</strong> Run them from the upgrade tool or visit <code>upgrade.php</code>.';
        html += '</div>';
      }

      if (data.has_update) {
        html += '<div style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:6px;padding:12px 16px;margin:12px 0">';
        html += '<strong style="color:var(--primary)">Update available!</strong>';
        if (data.release_notes) {
          const notes = data.release_notes.length > 500 ? data.release_notes.slice(0, 500) + '...' : data.release_notes;
          html += '<pre style="margin:8px 0 12px;white-space:pre-wrap;font-size:13px;color:var(--text)">' + this.esc(notes) + '</pre>';
        }
        html += '<div style="display:flex;gap:8px;flex-wrap:wrap">';
        html += '<button id="upgrade-now-btn" class="btn btn-primary btn-sm">Upgrade Now</button>';
        if (data.release_url) {
          html += '<a href="' + this.esc(data.release_url) + '" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">View on GitHub</a>';
        }
        html += '</div>';
        html += '</div>';
      } else {
        html += '<div style="color:var(--text-muted);padding:12px 0">You are running the latest version.</div>';
      }
      html += '</div>';
      html += '<div style="display:flex;align-items:center;gap:8px">';
      html += '<label class="filter-toggle" style="font-size:13px">';
      html += '<input type="checkbox" id="updates-disable-notifications" ' + (disabled ? 'checked' : '') + '>';
      html += '<span>Disable update notifications on login</span>';
      html += '</label>';
      html += '</div>';
      html += '</div>';
      el.innerHTML = html;

      el.querySelector('#updates-disable-notifications').addEventListener('change', async (e) => {
        try {
          await API.saveUserPrefs({ update_notifications_disabled: e.target.checked ? '1' : '0' });
          this.toast('Preference saved');
        } catch (err) {
          this.toast('Failed to save preference', 'error');
        }
      });

      const upgradeBtn = el.querySelector('#upgrade-now-btn');
      if (upgradeBtn) {
        upgradeBtn.addEventListener('click', () => this.startUpgrade(el, data));
      }
    } catch (e) {
      el.innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-muted)">Failed to check for updates. Please try again later.</div>';
    }
  },

  async startUpgrade(el, updateData) {
    const confirmed = await this.confirm({
      title: 'Upgrade Application',
      message: 'This will back up your database, download the latest release from GitHub, apply database migrations, and update all code files.\n\nYour settings (api/user_config.php) will NOT be affected.\n\nProceed with upgrade to v' + (updateData.latest_version || '?') + '?',
      okText: 'Upgrade Now',
      okClass: 'btn-primary',
    });
    if (!confirmed) return;

    const log = [];
    const addLog = (msg, ok) => log.push({ msg, ok });
    const renderLog = () => {
      let h = '<div style="max-height:300px;overflow-y:auto;font-size:13px;font-family:monospace;padding:4px 0">';
      for (const entry of log) {
        const icon = entry.ok === true ? '<span style="color:var(--success)">&#10003;</span>'
                   : entry.ok === false ? '<span style="color:var(--error)">&#10007;</span>'
                   : '<span style="color:var(--text-muted)">&#8987;</span>';
        h += '<div style="padding:3px 0">' + icon + ' ' + this.esc(entry.msg) + '</div>';
      }
      h += '</div>';
      return h;
    };

    this.confirm({
      title: 'Upgrading...',
      message: () => '<div id="upgrade-progress">' + renderLog() + '</div>',
      okText: 'Close',
      okClass: 'btn-ghost',
    });

    const progEl = document.getElementById('upgrade-progress');

    const updateUI = () => { if (progEl) progEl.innerHTML = renderLog(); };

    const sleep = (ms) => new Promise(r => setTimeout(r, ms));

    try {
      // Step 1: Backup
      addLog('Backing up database...', null);
      updateUI();
      try {
        const backup = await API.upgradeBackup();
        addLog('Backup saved: ' + backup.file, true);
      } catch (e) {
        addLog('Backup failed: ' + (e.message || 'Unknown error'), false);
        updateUI();
        this.toast('Upgrade stopped: backup failed', 'error');
        return;
      }
      updateUI();
      await sleep(300);

      // Step 2: Full upgrade (download + extract + copy + migrate)
      addLog('Downloading release from GitHub...', null);
      updateUI();
      try {
        const result = await API.upgradeFull();
        const d = result;

        if (d.details.download && d.details.download.ok) {
          addLog('Downloaded ' + (d.details.download.bytes / 1024).toFixed(0) + ' KB', true);
        } else if (d.details.download) {
          addLog('Download failed: ' + d.details.download.error, false);
          updateUI();
          this.toast('Upgrade failed during download', 'error');
          return;
        }

        if (d.details.copy && d.details.copy.ok) {
          addLog('Copied ' + d.details.copy.copied + ' files (' + d.details.copy.skipped + ' skipped)', true);
        } else if (d.details.copy) {
          addLog('File copy failed: ' + d.details.copy.error, false);
          updateUI();
          this.toast('Upgrade failed during file copy', 'error');
          return;
        }

        if (d.details.migrate && d.details.migrate.results) {
          for (const r of d.details.migrate.results) {
            addLog('Migration: ' + r.file, r.ok);
          }
        }

        addLog('Upgrade complete! v' + d.start_version + ' \u2192 v' + d.end_version, true);
        updateUI();
        this.toast('Upgrade complete!', 'success');

        // Reload after a short delay so user sees the success
        setTimeout(() => location.reload(), 2000);
      } catch (e) {
        addLog('Upgrade failed: ' + (e.message || 'Unknown error'), false);
        updateUI();
        this.toast('Upgrade failed', 'error');
      }
    } catch (e) {
      addLog('Unexpected error: ' + e.message, false);
      updateUI();
      this.toast('Upgrade failed', 'error');
    }
  },

  async renderAdminBackup(el) {
    let html = '<div style="padding:20px 0">';

    html += '<div style="margin-bottom:32px">';
    html += '<h3 style="margin:0 0 8px">Export Backup</h3>';
    html += '<p style="color:var(--text-muted);font-size:13px;margin:0 0 16px">Download a complete SQL backup of the entire database. Treat this file as sensitive.</p>';
    html += '<button id="backup-export-btn" class="btn btn-primary btn-sm">Download Backup</button>';
    html += '</div>';

    html += '<div style="border-top:1px solid var(--border);padding-top:24px">';
    html += '<h3 style="margin:0 0 8px">Import Backup</h3>';
    html += '<p style="color:var(--text-muted);font-size:13px;margin:0 0 8px">Restore from a SQL backup file. This will <strong>overwrite all existing data</strong>. This action cannot be undone. <strong>You will be logged out after import.</strong></p>';
    html += '<div style="display:flex;align-items:center;gap:12px">';
    html += '<input type="file" id="backup-file-input" accept=".sql" style="font-size:13px">';
    html += '<button id="backup-import-btn" class="btn btn-danger btn-sm" disabled>Import Backup</button>';
    html += '</div>';
    html += '</div>';

    html += '</div>';
    el.innerHTML = html;

    const fileInput = el.querySelector('#backup-file-input');
    const importBtn = el.querySelector('#backup-import-btn');
    const exportBtn = el.querySelector('#backup-export-btn');

    let sqlContent = null;

    fileInput.addEventListener('change', (e) => {
      const file = e.target.files[0];
      if (!file) { importBtn.disabled = true; return; }
      const reader = new FileReader();
      reader.onload = (ev) => {
        sqlContent = ev.target.result;
        importBtn.disabled = false;
      };
      reader.readAsText(file);
    });

    exportBtn.addEventListener('click', () => {
      API.exportBackup();
    });

    importBtn.addEventListener('click', async () => {
      if (!sqlContent) return;
      const ok = await this.confirm(
        'This will overwrite ALL existing data with the backup file. This cannot be undone. Continue?',
        { title: 'Import Backup', okText: 'Import', okClass: 'btn-primary' }
      );
      if (!ok) return;

      importBtn.disabled = true;
      importBtn.textContent = 'Importing...';

      try {
        await API.importBackup(sqlContent);
        if (this._unreadTimer) { clearInterval(this._unreadTimer); this._unreadTimer = null; }
        await API.logout();
        this.showLogin();
        const errEl = document.getElementById('login-error');
        errEl.textContent = 'Backup imported successfully. Please log in with the credentials from the imported database.';
        errEl.style.color = 'var(--success)';
      } catch (e) {
        this.toast('Import failed: ' + e.message, 'error');
        importBtn.disabled = false;
        importBtn.textContent = 'Import Backup';
      }
    });
  },

  async openMessages(presetSubject) {
    document.getElementById('messages-modal').style.display = '';
    document.querySelectorAll('[data-msg-tab]').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.msg-tab-content').forEach(c => c.classList.remove('active'));
    await this.renderCompose();
    if (presetSubject) {
      document.getElementById('msg-subject').value = presetSubject;
    }
    // Show compose tab first if preset, otherwise inbox
    const tabName = presetSubject ? 'compose' : 'inbox';
    document.querySelector(`[data-msg-tab="${tabName}"]`).classList.add('active');
    document.getElementById('msg-tab-' + tabName).classList.add('active');
    if (tabName === 'inbox') await this.renderInbox();
    this.pollUnread();
  },

  closeMessagesModal() {
    document.getElementById('messages-modal').style.display = 'none';
    this.pollUnread();
  },

  async renderInbox() {
    const container = document.getElementById('msg-tab-inbox');
    container.innerHTML = '<div class="text-muted" style="padding:20px;text-align:center">Loading...</div>';
    try {
      const messages = await API.getMessages('inbox');
      if (!messages.length) {
        container.innerHTML = '<div class="text-muted" style="padding:40px;text-align:center">No messages</div>';
        return;
      }
      container.innerHTML = messages.map(m => {
        const isSystem = m.sender_role === 'system';
        const senderDisplay = isSystem ? 'System' : this.esc(m.sender_name);
        const roleBadge = isSystem ? '' : `<span class="msg-role role-${m.sender_role}">${m.sender_role}</span>`;
        return `
        <div class="msg-item ${m.is_read ? '' : 'msg-unread'}" data-id="${m.id}">
          <button class="msg-delete-btn" data-del="${m.id}" title="Delete">&times;</button>
          <div class="msg-item-header">
            <span class="msg-sender">${senderDisplay} ${roleBadge}</span>
            <span class="msg-time">${new Date(m.created_at).toLocaleString()}</span>
          </div>
          <div class="msg-subject">${this.esc(m.subject)}</div>
          <div class="msg-preview">${isSystem ? this.esc(m.body.replace(/<[^>]*>/g, '')).substring(0, 120) : this.esc(m.body).substring(0, 120)}${m.body.length > 120 ? '...' : ''}</div>
        </div>`;
      }).join('');
      container.querySelectorAll('.msg-item').forEach(el => {
        el.addEventListener('click', (e) => {
          if (e.target.closest('.msg-delete-btn')) return;
          this.viewMessage(el.dataset.id, 'inbox');
        });
      });
      container.querySelectorAll('.msg-delete-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
          e.stopPropagation();
          const ok = await this.confirm({ title: 'Delete Message', message: 'Are you sure?', okText: 'Delete', danger: true });
          if (ok) {
            await API.deleteMessage(btn.dataset.del);
            this.toast('Message deleted');
            this.renderInbox();
            this.pollUnread();
          }
        });
      });
    } catch (e) {
      container.innerHTML = '<div class="text-muted" style="padding:20px;text-align:center">Failed to load messages</div>';
    }
  },

  async renderSent() {
    const container = document.getElementById('msg-tab-sent');
    container.innerHTML = '<div class="text-muted" style="padding:20px;text-align:center">Loading...</div>';
    try {
      const messages = await API.getMessages('sent');
      if (!messages.length) {
        container.innerHTML = '<div class="text-muted" style="padding:40px;text-align:center">No sent messages</div>';
        return;
      }
      container.innerHTML = messages.map(m => `
        <div class="msg-item" data-id="${m.id}">
          <button class="msg-delete-btn" data-del="${m.id}" title="Delete">&times;</button>
          <div class="msg-item-header">
            <span class="msg-sender">To: ${this.esc(m.recipient_name)} <span class="msg-role role-${m.recipient_role}">${m.recipient_role}</span></span>
            <span class="msg-time">${new Date(m.created_at).toLocaleString()}</span>
          </div>
          <div class="msg-subject">${this.esc(m.subject)}</div>
          <div class="msg-preview">${this.esc(m.body).substring(0, 120)}${m.body.length > 120 ? '...' : ''}</div>
        </div>
      `).join('');
      container.querySelectorAll('.msg-item').forEach(el => {
        el.addEventListener('click', (e) => {
          if (e.target.closest('.msg-delete-btn')) return;
          this.viewMessage(el.dataset.id, 'sent');
        });
      });
      container.querySelectorAll('.msg-delete-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
          e.stopPropagation();
          const ok = await this.confirm({ title: 'Delete Message', message: 'Are you sure?', okText: 'Delete', danger: true });
          if (ok) {
            await API.deleteMessage(btn.dataset.del);
            this.toast('Message deleted');
            this.renderSent();
            this.pollUnread();
          }
        });
      });
    } catch (e) {
      container.innerHTML = '<div class="text-muted" style="padding:20px;text-align:center">Failed to load messages</div>';
    }
  },

  async viewMessage(id, box) {
    try {
      const messages = await API.getMessages(box);
      const msg = messages.find(m => m.id == id);
      if (!msg) return;
      if (box === 'inbox' && !msg.is_read) {
        await API.markRead(id);
        this.pollUnread();
      }
      const name = box === 'inbox' ? (msg.sender_role === 'system' ? 'System' : msg.sender_name) : msg.recipient_name;
      const role = box === 'inbox' ? msg.sender_role : msg.recipient_role;
      const roleBadge = role === 'system' ? '' : `<span class="msg-role role-${role}">${role}</span>`;
      const container = document.getElementById('msg-tab-' + box);
      container.innerHTML = `
        <div class="msg-view">
          <div class="msg-view-header">
            <button class="btn btn-ghost btn-sm msg-back-btn" onclick="APP.render${box === 'inbox' ? 'Inbox' : 'Sent'}()">← Back</button>
            <button class="btn btn-ghost btn-sm msg-delete-btn" data-id="${id}">Delete</button>
          </div>
          <div class="msg-view-meta">
            <div><strong>${box === 'inbox' ? 'From' : 'To'}:</strong> ${this.esc(name)} ${roleBadge}</div>
            <div><strong>Date:</strong> ${new Date(msg.created_at).toLocaleString()}</div>
          </div>
          <div class="msg-view-subject">${this.esc(msg.subject)}</div>
          <div class="msg-view-body">${msg.sender_role === 'system' ? msg.body.replace(/\n/g, '<br>') : this.esc(msg.body)}</div>
        </div>
      `;
      container.querySelector('.msg-delete-btn').addEventListener('click', async (e) => {
        const ok = await this.confirm({ title: 'Delete Message', message: 'Are you sure?', okText: 'Delete', danger: true });
        if (ok) {
          await API.deleteMessage(id);
          this.toast('Message deleted');
          this.renderInbox();
          this.pollUnread();
        }
      });
    } catch (e) {
      this.toast('Failed to load message', 'error');
    }
  },

  async renderCompose() {
    const container = document.getElementById('msg-tab-compose');
    let recipients = [];
    try {
      recipients = await API.getMessages('recipients');
    } catch (e) { /* ignore */ }

    container.innerHTML = `
      <form id="msg-compose-form" class="msg-compose">
        <div class="form-group">
          <label for="msg-to">To</label>
          <select id="msg-to" required class="form-control">
            <option value="">Select recipient...</option>
            ${recipients.map(u => `<option value="${u.id}">${this.esc(u.display_name)} (${u.role})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label for="msg-subject">Subject</label>
          <input id="msg-subject" type="text" required class="form-control" maxlength="200" placeholder="Subject">
        </div>
        <div class="form-group">
          <label for="msg-body">Message</label>
          <textarea id="msg-body" required class="form-control" rows="8" placeholder="Type your message..."></textarea>
        </div>
        <div class="form-actions">
          <button type="submit" class="btn btn-primary">Send Message</button>
        </div>
      </form>
    `;
    container.querySelector('#msg-compose-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const toUserId = parseInt(document.getElementById('msg-to').value);
      const subject = document.getElementById('msg-subject').value.trim();
      const body = document.getElementById('msg-body').value.trim();
      if (!toUserId || !subject || !body) return;
      try {
        await API.sendMessage({ to_user_id: toUserId, subject, body });
        this.toast('Message sent');
        document.getElementById('msg-compose-form').reset();
        // Switch to sent tab
        document.querySelectorAll('[data-msg-tab]').forEach(t => t.classList.remove('active'));
        document.querySelectorAll('.msg-tab-content').forEach(c => c.classList.remove('active'));
        document.querySelector('[data-msg-tab="sent"]').classList.add('active');
        document.getElementById('msg-tab-sent').classList.add('active');
        await this.renderSent();
      } catch (e) {
        this.toast(e.message || 'Failed to send message', 'error');
      }
    });
  },
};

// Start
document.addEventListener('DOMContentLoaded', () => APP.init());
