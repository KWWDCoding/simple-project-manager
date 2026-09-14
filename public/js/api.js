const API = {
  base: 'api/',

  async request(method, endpoint, data = null) {
    const opts = {
      method,
      headers: { 'Content-Type': 'application/json' },
    };
    if (data && (method === 'POST' || method === 'PUT' || method === 'PATCH')) {
      opts.body = JSON.stringify(data);
    }
    try {
      const res = await fetch(this.base + endpoint, opts);
      const resClone = res.clone();
      let json;
      try {
        json = await res.json();
      } catch (parseError) {
        const text = await resClone.text();
        throw new Error(endpoint + ' returned non-JSON (' + res.status + '): ' + text.slice(0, 200));
      }
      if (!json.success) throw new Error(json.error || 'Request failed');
      return json.data;
    } catch (e) {
      if (e.message === 'Unauthorized' && !document.getElementById('login-screen')?.style.display?.includes('block')) {
        window.location.reload();
      }
      throw e;
    }
  },

  get(endpoint) { return this.request('GET', endpoint); },
  post(endpoint, data) { return this.request('POST', endpoint, data); },
  put(endpoint, data) { return this.request('PUT', endpoint, data); },
  patch(endpoint, data) { return this.request('PATCH', endpoint, data); },
  del(endpoint) { return this.request('DELETE', endpoint); },

  // Specific endpoints
  login(username, password) { return this.post('auth.php', { username, password }); },
  logout() { return this.request('DELETE', 'auth.php'); },
  checkSession() { return this.get('auth.php'); },

  requestPasswordReset(email) { return this.post('reset_password.php', { email }); },
  validateResetToken(token) { return this.get('reset_password.php?token=' + encodeURIComponent(token)); },
  completePasswordReset(token, password, confirm) {
    return this.put('reset_password.php', { token, password, confirm });
  },

  validateSetupToken(token) { return this.get('setup_account.php?token=' + encodeURIComponent(token)); },
  completeSetup(token, password, confirm, display_name) {
    return this.put('setup_account.php', { token, password, confirm, display_name });
  },

  getProjects(filters = {}) {
    const params = new URLSearchParams();
    if (filters.company_id) params.set('company_id', filters.company_id);
    if (filters.type_id) params.set('type_id', filters.type_id);
    if (filters.status_id) params.set('status_id', filters.status_id);
    if (filters.search) params.set('search', filters.search);
    const qs = params.toString();
    return this.get('projects.php' + (qs ? '?' + qs : ''));
  },

  getProject(id) { return this.get('projects.php?id=' + id); },
  createProject(data) { return this.post('projects.php', data); },
  updateProject(id, data) { return this.put('projects.php?id=' + id, data); },
  deleteProject(id) { return this.del('projects.php?id=' + id); },

  getCompanies() { return this.get('companies.php'); },
  getTypes() { return this.get('types.php'); },
  getStatuses() { return this.get('statuses.php'); },
  createStatus(data) { return this.post('statuses.php', data); },
  updateStatus(id, data) { return this.put('statuses.php?id=' + id, data); },
  deleteStatus(id, moveTo) { return this.del('statuses.php?id=' + id + (moveTo ? '&move_to=' + moveTo : '')); },
  reorderStatuses(order) { return this.put('statuses.php', { order }); },
  getTypeStatuses() { return this.get('type_statuses.php'); },
  addTypeStatus(data) { return this.post('type_statuses.php', data); },
  removeTypeStatus(typeId, statusId) { return this.del('type_statuses.php?type_id=' + typeId + '&status_id=' + statusId); },
  reorderTypePipelines(typeId, order) { return this.put('type_statuses.php?type_id=' + typeId, { order }); },
  getUsers() { return this.get('users.php'); },
  createUser(data) { return this.post('users.php', data); },
  updateUser(id, data) { return this.put('users.php?id=' + id, data); },
  deleteUser(id) { return this.del('users.php?id=' + id); },
  updateUserCompanies(userId, companyIds) { return this.put('users.php?id=' + userId, { company_ids: companyIds }); },
  updateCompanyUsers(companyId, userIds) { return this.put('companies.php?id=' + companyId, { company_user_ids: userIds }); },
  getTerms() { return this.get('terms.php'); },
  updateTerms(terms) { return this.put('terms.php', { terms }); },

  getMailSettings() { return this.get('save_mail_settings.php'); },
  saveMailSettings(data) { return this.put('save_mail_settings.php', data); },
  sendTestEmail(to, data) {
    return this.post('save_mail_settings.php', { ...data, action: 'test', to });
  },

  updateProfile(data) { return this.put('auth.php', data); },

  getUserPrefs() { return this.get('user_preferences.php'); },
  saveUserPrefs(prefs) { return this.put('user_preferences.php', { prefs }); },

  // Parts
  getProjectParts(projectId) { return this.get('project_parts.php?project_id=' + projectId); },
  createProjectPart(data) { return this.post('project_parts.php', data); },
  updateProjectPart(id, data) { return this.put('project_parts.php?id=' + id, data); },
  deleteProjectPart(id) { return this.del('project_parts.php?id=' + id); },

  // Sponsors / Contributors
  getSponsors(filters = {}) {
    const params = new URLSearchParams();
    if (filters.type !== undefined && filters.type !== '') params.set('type', filters.type);
    if (filters.status) params.set('status', filters.status);
    if (filters.search) params.set('search', filters.search);
    const qs = params.toString();
    return this.get('sponsors.php' + (qs ? '?' + qs : ''));
  },
  getSponsor(id) { return this.get('sponsors.php?id=' + id); },
  createSponsor(data) { return this.post('sponsors.php', data); },
  updateSponsor(id, data) { return this.put('sponsors.php?id=' + id, data); },
  deleteSponsor(id) { return this.del('sponsors.php?id=' + id); },

  // Messages
  getMessages(box = 'inbox') { return this.get('messages.php?box=' + box); },
  getUnreadCount() { return this.get('messages.php?box=unread_count'); },
  sendMessage(data) { return this.post('messages.php', data); },
  markRead(id) { return this.patch('messages.php?id=' + id, { is_read: true }); },
  deleteMessage(id) { return this.del('messages.php?id=' + id); },

  // Updates
  checkForUpdates() { return this.get('update_check.php'); },

  // Backup
  exportBackup() {
    window.location.href = this.base + 'backup.php';
  },

  // Upgrade
  getUpgradeStatus() { return this.get('upgrade.php?action=status'); },
  getLatestRelease() { return this.get('upgrade.php'); },
  upgradeBackup() { return this.post('upgrade.php', { action: 'backup' }); },
  upgradeMigrate() { return this.post('upgrade.php', { action: 'migrate' }); },
  upgradeFull() { return this.post('upgrade.php', { action: 'upgrade' }); },
  async importBackup(sqlContent) {
    const res = await fetch(this.base + 'backup.php', {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain' },
      body: sqlContent,
    });
    const resClone = res.clone();
    let json;
    try {
      json = await res.json();
    } catch (parseError) {
      const text = await resClone.text();
      throw new Error('Import returned non-JSON (' + res.status + '): ' + text.slice(0, 200));
    }
    if (!json.success) throw new Error(json.error || 'Import failed');
    return json.data;
  },
};
