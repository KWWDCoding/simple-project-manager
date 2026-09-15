const TableView = {
  sortCol: null,
  sortDir: 'asc',
  _expanded: new Set(),

  render(projects, filters) {
    const container = document.getElementById('table-view');
    let html = `<table class="data-table">
      <thead><tr>
        <th style="width:24px;padding:0"></th>
        <th data-col="title">Title</th>
        <th data-col="company">${t('company_singular')}</th>
        <th data-col="type">${t('type_singular')}</th>
        <th data-col="status">${t('status_singular')}</th>
        <th data-col="stages" style="width:150px">Progress</th>
        <th data-col="date">Publish Date</th>
      </tr></thead><tbody>`;

    // Sort
    let sorted = [...projects];
    if (this.sortCol) {
      sorted.sort((a, b) => {
        let va = a[this.sortCol === 'company' ? 'company_name' : this.sortCol === 'type' ? 'type_name' : this.sortCol === 'status' ? 'status_name' : this.sortCol === 'stages' ? 'stage_progress' : this.sortCol === 'date' ? 'planned_publish_date' : 'title'] || '';
        let vb = b[this.sortCol === 'company' ? 'company_name' : this.sortCol === 'type' ? 'type_name' : this.sortCol === 'status' ? 'status_name' : this.sortCol === 'stages' ? 'stage_progress' : this.sortCol === 'date' ? 'planned_publish_date' : 'title'] || '';
        if (this.sortCol === 'stages' || this.sortCol === 'date') {
          va = va || '';
          vb = vb || '';
        } else {
          va = String(va).toLowerCase();
          vb = String(vb).toLowerCase();
        }
        if (va < vb) return this.sortDir === 'asc' ? -1 : 1;
        if (va > vb) return this.sortDir === 'asc' ? 1 : -1;
        return 0;
      });
    }

    for (const p of sorted) {
      const hasParts = p.parts && p.parts.length;
      const expanded = this._expanded.has(p.id);
      const companyColor = p.company_color || '#32cd32';
      const progress = p.stage_progress || 0;
      const dateStr = p.planned_publish_date ? new Date(p.planned_publish_date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
      const projectCompleted = APP.isProjectCompleted(p);
      html += `<tr data-project-id="${p.id}" class="project-main-row${projectCompleted ? ' completed' : ''}">
        <td class="table-expand-toggle${hasParts ? '' : ' no-parts'}">${hasParts ? (expanded ? '&#9660;' : '&#9654;') : ''}</td>
        <td><strong>${this.esc(p.title)}</strong>${projectCompleted ? ` <span class="complete-badge">${t('project_complete')}</span>` : ''}${p.sponsor_name ? `<div class="sponsor-badge table-sponsor" title="${p.sponsor_type_name || 'Sponsor'}">${this.esc(p.sponsor_name)}</div>` : ''}</td>
        <td>${p.company_name ? `<span class="table-company"><span class="company-dot" style="background:${companyColor}"></span>${this.esc(p.company_name)}</span>` : '-'}</td>
        <td><span class="table-type${p.type_color ? ' status-pill' : ''}"${p.type_color ? ` style="--pill-color:${p.type_color};--pill-text:${APP.contrastText(p.type_color)}"` : ''}>${this.esc(p.type_name || '')}</span></td>
        <td><span class="table-status${p.status_color ? ' status-pill' : ''}"${p.status_color ? ` style="--pill-color:${p.status_color};--pill-text:${APP.contrastText(p.status_color)}"` : ''}>${this.esc(p.status_name || '')}</span></td>
        <td class="table-stage-progress">
          <span class="tooltip">
            <div class="table-stage-bar"><div class="fill" style="width:${progress}%"></div></div>
            <span class="tooltiptext">${progress}%</span>
          </span>
        </td>
        <td style="font-size:12px;color:var(--text-secondary)">${dateStr || '-'}</td>
      </tr>`;
      if (hasParts && expanded) {
        for (const part of p.parts) {
          const partCompleted = part.planned_publish_date && APP.isDatePassed(part.planned_publish_date);
          html += `<tr class="table-part-row${partCompleted ? ' completed' : ''}" data-project-id="${p.id}">
            <td></td>
            <td class="part-title-cell">${this.esc(part.title)}</td>
            <td colspan="2" style="font-size:12px;color:var(--text-secondary)">—</td>
            <td colspan="2" style="font-size:12px;color:var(--text-secondary)">${p.status_name || ''}</td>
            <td style="font-size:12px;color:var(--text-secondary)">${part.planned_publish_date ? new Date(part.planned_publish_date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '-'}</td>
          </tr>`;
        }
      }
    }

    html += '</tbody></table>';
    container.innerHTML = html;

    // Sort on header click
    container.querySelectorAll('th[data-col]').forEach(th => {
      th.addEventListener('click', () => {
        const col = th.dataset.col;
        if (this.sortCol === col) this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
        else { this.sortCol = col; this.sortDir = 'asc'; }
        this._expanded.clear();
        container.querySelectorAll('th').forEach(h => h.classList.remove('sort-asc', 'sort-desc'));
        th.classList.add(this.sortDir === 'asc' ? 'sort-asc' : 'sort-desc');
        this.render(projects, filters);
      });
    });

    // Toggle expand
    container.querySelectorAll('.table-expand-toggle:not(.no-parts)').forEach(td => {
      td.addEventListener('click', (e) => {
        e.stopPropagation();
        const row = td.closest('tr');
        const id = parseInt(row.dataset.projectId);
        if (this._expanded.has(id)) this._expanded.delete(id);
        else this._expanded.add(id);
        this.render(projects, filters);
      });
    });

    // Row click opens project
    container.querySelectorAll('tr.project-main-row').forEach(row => {
      row.addEventListener('click', (e) => {
        if (e.target.closest('.table-expand-toggle')) return;
        if (!APP.canEdit) return;
        APP.openProject(parseInt(row.dataset.projectId));
      });
    });

    // Part title click opens parts modal
    container.querySelectorAll('.part-title-cell').forEach(td => {
      td.addEventListener('click', () => {
        if (!APP.canEdit) return;
        const row = td.closest('tr');
        APP.openPartsModal(parseInt(row.dataset.projectId));
      });
    });
  },

  esc(str) {
    if (!str) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },
};
