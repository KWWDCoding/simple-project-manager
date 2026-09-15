const ArchiveView = {
  sortCol: null,
  sortDir: 'asc',

  render(projects, filters) {
    const container = document.getElementById('archive-view');
    let html = `<div class="archive-page-header">
        <h2>${t('view_archive')} <span class="archive-count-ghost" id="archive-view-count"></span></h2>
      </div>
      <table class="data-table">
      <thead><tr>
        <th data-col="title">Title</th>
        <th data-col="company">${t('company_singular')}</th>
        <th data-col="type">${t('type_singular')}</th>
        <th data-col="status">${t('status_singular')}</th>
        <th data-col="archived_on">Archived on</th>
        <th style="width:110px"></th>
      </tr></thead><tbody>`;

    let sorted = [...projects];
    if (this.sortCol) {
      sorted.sort((a, b) => {
        let va = a[this.sortCol === 'company' ? 'company_name' : this.sortCol === 'type' ? 'type_name' : this.sortCol === 'status' ? 'status_name' : this.sortCol === 'archived_on' ? 'archived_at' : 'title'] || '';
        let vb = b[this.sortCol === 'company' ? 'company_name' : this.sortCol === 'type' ? 'type_name' : this.sortCol === 'status' ? 'status_name' : this.sortCol === 'archived_on' ? 'archived_at' : 'title'] || '';
        if (this.sortCol === 'archived_on') { va = va || ''; vb = vb || ''; }
        else { va = String(va).toLowerCase(); vb = String(vb).toLowerCase(); }
        if (va < vb) return this.sortDir === 'asc' ? -1 : 1;
        if (va > vb) return this.sortDir === 'asc' ? 1 : -1;
        return 0;
      });
    }

    for (const p of sorted) {
      const companyColor = p.company_color || '#32cd32';
      const typePill = p.type_color
        ? `<span class="status-pill" style="--pill-color:${p.type_color};--pill-text:${APP.contrastText(p.type_color)}">${this.esc(p.type_name || '')}</span>`
        : this.esc(p.type_name || '');
      const statusPill = p.status_color
        ? `<span class="status-pill" style="--pill-color:${p.status_color};--pill-text:${APP.contrastText(p.status_color)}">${this.esc(p.status_name || '')}</span>`
        : this.esc(p.status_name || '');
      const archivedOn = p.archived_at ? new Date(p.archived_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-';
      html += `<tr data-project-id="${p.id}" class="archive-row">
        <td><strong>${this.esc(p.title)}</strong>${p.sponsor_name ? `<div class="sponsor-badge table-sponsor" title="${p.sponsor_type_name || 'Sponsor'}">${this.esc(p.sponsor_name)}</div>` : ''}</td>
        <td>${p.company_name ? `<span class="table-company"><span class="company-dot" style="background:${companyColor}"></span>${this.esc(p.company_name)}</span>` : '-'}</td>
        <td>${typePill}</td>
        <td>${statusPill}</td>
        <td style="font-size:12px;color:var(--text-secondary)">${archivedOn}</td>
        <td>${APP.canEdit ? `<button class="btn btn-ghost btn-sm restore-btn" data-project-id="${p.id}">${t('restore')}</button>` : ''}</td>
      </tr>`;
    }

    html += '</tbody></table>';
    container.innerHTML = html;

    const countEl = document.getElementById('archive-view-count');
    if (countEl) countEl.textContent = projects.length;

    container.querySelectorAll('th[data-col]').forEach(th => {
      th.addEventListener('click', () => {
        const col = th.dataset.col;
        if (this.sortCol === col) this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
        else { this.sortCol = col; this.sortDir = 'asc'; }
        container.querySelectorAll('th').forEach(h => h.classList.remove('sort-asc', 'sort-desc'));
        th.classList.add(this.sortDir === 'asc' ? 'sort-asc' : 'sort-desc');
        this.render(projects, filters);
      });
    });

    container.querySelectorAll('tr.archive-row').forEach(row => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('.restore-btn')) return;
        if (!APP.canEdit) return;
        APP.openProject(parseInt(row.dataset.projectId));
      });
    });

    container.querySelectorAll('.restore-btn').forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!APP.canEdit) return;
        const id = parseInt(btn.dataset.projectId);
        if (!await APP.confirm('Restore this ' + t('project_singular').toLowerCase() + ' to the status flow?', { okText: t('restore') })) return;
        try {
          await API.restoreProject(id);
          APP.toast(t('project_singular') + ' restored', 'success');
          APP.applyProjectRemoval(id, 'restored');
        } catch (err) {
          APP.toast('Failed to restore: ' + err.message, 'error');
        }
      });
    });
  },

  removeRow(projectId) {
    const row = document.querySelector('#archive-view tr.archive-row[data-project-id="' + projectId + '"]');
    if (row) row.remove();
    const countEl = document.getElementById('archive-view-count');
    if (countEl) countEl.textContent = APP.projects.length;
  },

  esc(str) {
    if (!str) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },
};