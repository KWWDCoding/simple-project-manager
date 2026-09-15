const Kanban = {
  sortables: [],
  _dropTargetId: null,

  render(projects, filters, typeId) {
    const container = document.getElementById('kanban-view');
    this.destroy();

    const types = APP.types;
    const statuses = APP.statuses;

    // Determine pipeline statuses based on typeId
    let pipelineStatuses;
    if (typeId && APP.typePipelines[typeId]) {
      pipelineStatuses = APP.typePipelines[typeId].map(ps => {
        const s = statuses.find(st => st.id == ps.id);
        return s || { id: ps.id, name: ps.name };
      });
    } else {
      // No type selected — show all active statuses in the main status order
      pipelineStatuses = statuses
        .filter(s => s.is_active != 0)
        .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || (a.id - b.id));
    }

    const state = this.loadState();

    // Type tabs — non-super_admins only see types with accessible projects
    const typesWithProjects = APP.isSuperAdmin ? null : new Set(projects.map(p => p.project_type_id));
    let html = '<div class="kanban-type-tabs">';
    const isAll = !typeId || typeId === '';
    html += `<button class="kanban-type-tab${isAll ? ' active' : ''}" data-type-id="">All</button>`;
    for (const t of types) {
      if (t.is_active == 0 && t.id != typeId) continue;
      if (typesWithProjects && !typesWithProjects.has(t.id)) continue;
      const active = t.id == typeId;
      html += `<button class="kanban-type-tab${active ? ' active' : ''}" data-type-id="${t.id}">${this.esc(t.name)}</button>`;
    }
    html += '</div>';

    // Board
    html += '<div class="kanban-board">';
    for (const status of pipelineStatuses) {
      const statusProjects = projects.filter(p => p.status_id == status.id);
      const collapsed = this.isCollapsed(state, status.id, statusProjects.length);
      html += `
        <div class="kanban-column${collapsed ? ' collapsed' : ''}" data-status-id="${status.id}">
          <div class="column-cards" data-status-id="${status.id}">
            <div class="column-header">
              <span class="column-toggle">${collapsed ? '▶' : '▼'}</span>
              ${status.color ? `<span class="column-status-dot" style="--pill-color:${status.color}"></span>` : ''}
              <span class="column-name">${this.esc(status.name)}</span>
              <span class="column-count">${statusProjects.length}</span>
            </div>
            ${statusProjects.map(p => this.cardHtml(p)).join('')}
          </div>
        </div>`;
    }
    html += '</div>';
    container.innerHTML = html;

    this.initTypeTabs();
    this.initSortable();
    this.initToggle();
    this.initCardClicks();
  },

  isCollapsed(state, statusId, projectCount) {
    const id = String(statusId);
    if (state.manuallyExpanded.includes(id)) return false;
    if (state.manuallyCollapsed.includes(id)) return true;
    return projectCount === 0;
  },

  toggleColumn(statusId) {
    const state = this.loadState();
    const id = String(statusId);
    const column = document.querySelector(`.kanban-column[data-status-id="${statusId}"]`);
    if (!column) return;

    const currentlyCollapsed = column.classList.contains('collapsed');

    state.manuallyCollapsed = state.manuallyCollapsed.filter(s => s !== id);
    state.manuallyExpanded = state.manuallyExpanded.filter(s => s !== id);
    if (currentlyCollapsed) {
      state.manuallyExpanded.push(id);
    } else {
      state.manuallyCollapsed.push(id);
    }
    this.saveState(state);

    column.classList.toggle('collapsed');
    const toggle = column.querySelector('.column-toggle');
    if (toggle) toggle.textContent = currentlyCollapsed ? '▼' : '▶';
  },

  removeCard(projectId) {
    const card = document.querySelector('#kanban-view .project-card[data-project-id="' + projectId + '"]');
    if (!card) return;
    const colCards = card.closest('.column-cards');
    card.remove();
    if (!colCards) return;
    const column = colCards.closest('.kanban-column');
    if (!column) return;
    const countEl = column.querySelector('.column-count');
    if (!countEl) return;
    const next = Math.max(0, (parseInt(countEl.textContent || '0', 10) || 0) - 1);
    countEl.textContent = next;
    if (next === 0) {
      const state = this.loadState();
      if (!state.manuallyExpanded.includes(String(column.dataset.statusId))) {
        column.classList.add('collapsed');
        const toggle = column.querySelector('.column-toggle');
        if (toggle) toggle.textContent = '▶';
      }
    }
  },

  autoExpand(statusId) {
    const state = this.loadState();
    const id = String(statusId);
    const column = document.querySelector(`.kanban-column[data-status-id="${statusId}"]`);
    if (!column || !column.classList.contains('collapsed')) return;

    state.manuallyCollapsed = state.manuallyCollapsed.filter(s => s !== id);
    state.manuallyExpanded = state.manuallyExpanded.filter(s => s !== id);
    this.saveState(state);

    column.classList.remove('collapsed');
    column.classList.remove('column-drop-target');
    if (this._dropTargetId === id) this._dropTargetId = null;
    const toggle = column.querySelector('.column-toggle');
    if (toggle) toggle.textContent = '▼';
  },

  _clearDropTarget() {
    if (this._dropTargetId) {
      const prev = document.querySelector(`.kanban-column[data-status-id="${this._dropTargetId}"]`);
      if (prev) prev.classList.remove('column-drop-target');
      this._dropTargetId = null;
    }
  },

  initTypeTabs() {
    const container = document.getElementById('kanban-view');
    if (!container) return;
    container.addEventListener('click', (e) => {
      const tab = e.target.closest('.kanban-type-tab');
      if (!tab) return;
      const typeId = tab.dataset.typeId;
      APP.switchKanbanType(typeId);
    });
  },

  initToggle() {
    const board = document.querySelector('.kanban-board');
    if (!board) return;
    board.addEventListener('click', (e) => {
      const header = e.target.closest('.column-header');
      if (!header) return;
      const column = header.closest('.kanban-column');
      if (!column) return;
      this.toggleColumn(parseInt(column.dataset.statusId));
    });
  },

  initCardClicks() {
    const container = document.getElementById('kanban-view');
    container.addEventListener('click', (e) => {
      const editIcon = e.target.closest('.card-edit-icon');
      if (editIcon) {
        if (!APP.canEdit) return;
        const card = editIcon.closest('.project-card');
        if (card) APP.openProject(parseInt(card.dataset.projectId));
        return;
      }
      const partsIcon = e.target.closest('.card-parts-icon');
      if (partsIcon) {
        if (!APP.canEdit) return;
        const card = partsIcon.closest('.project-card');
        if (card) APP.openPartsModal(parseInt(card.dataset.projectId));
        return;
      }
      const archiveIcon = e.target.closest('.card-archive-icon');
      if (archiveIcon) {
        if (!APP.canEdit) return;
        const card = archiveIcon.closest('.project-card');
        if (card) this.archiveCard(parseInt(card.dataset.projectId));
        return;
      }
    });
  },

  loadState() {
    try {
      const raw = localStorage.getItem('kanban-collapsed');
      if (raw) return JSON.parse(raw);
    } catch {}
    return { manuallyCollapsed: [], manuallyExpanded: [] };
  },

  saveState(state) {
    localStorage.setItem('kanban-collapsed', JSON.stringify(state));
  },

  cardHtml(p) {
    const companyColor = p.company_color || '#32cd32';
    const dateStr = p.planned_publish_date ? new Date(p.planned_publish_date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : '';
    const completed = APP.isProjectCompleted(p);
    const editIcons = APP.canEdit ? `
          <span class="tooltip">
            <img src="public/img/edit.png" class="card-edit-icon icon-img" alt="Edit">
            <span class="tooltiptext">Edit ${t('project_singular')}</span>
          </span>
          <span class="tooltip">
            <img src="public/img/${p.parts && p.parts.length > 0 ? 'has-parts' : 'parts'}.png" class="card-parts-icon icon-img" alt="${t('part_plural')}">
            <span class="tooltiptext">Edit ${t('part_plural')}</span>
          </span>
          <span class="tooltip">
            <svg class="icon-img card-archive-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true">
              <g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M5 8h14l1.5 12h-17L5 8z"/>
                <path d="M8 8V6a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                <path d="M9 14h6"/>
              </g>
            </svg>
            <span class="tooltiptext">${t('view_archive')}</span>
          </span>` : '';
    return `
      <div class="project-card${completed ? ' completed' : ''}" data-project-id="${p.id}" style="--company-color:${companyColor}" draggable="false">
        <div class="card-title-row">
          <div class="card-title">${this.esc(p.title)}</div>
          ${completed ? `<span class="complete-badge">${t('project_complete')}</span>` : ''}
          ${editIcons}
        </div>
        <div class="card-meta">
          ${p.company_name ? `<span class="card-company"><span class="company-dot" style="background:${companyColor}"></span>${this.esc(p.company_name)}</span>` : ''}
          ${p.sponsor_name ? `<span class="sponsor-badge" title="${p.sponsor_type_name || 'Sponsor'}">${this.esc(p.sponsor_name)}</span>` : ''}
          <span class="card-type${p.type_color ? ' status-pill' : ''}"${p.type_color ? ` style="--pill-color:${p.type_color};--pill-text:${APP.contrastText(p.type_color)}"` : ''}>${this.esc(p.type_name || '')}</span>
        </div>
        ${dateStr ? `<div class="card-publish-date">${dateStr}</div>` : ''}
        <div class="card-stage-progress">
          <div class="progress-fill" style="width:${p.stage_progress || 0}%"></div>
        </div>
      </div>`;
  },

  initSortable() {
    if (!APP.canEdit) return;
    document.querySelectorAll('.column-cards').forEach(el => {
      const sortable = Sortable.create(el, {
        group: 'kanban',
        filter: '.column-header',
        preventOnFilter: false,
        animation: 150,
        ghostClass: 'sortable-ghost',
        chosenClass: 'sortable-chosen',
        onMove: (evt) => {
          if (evt.related && evt.related.classList.contains('column-header') && !evt.willInsertAfter) return false;
          const targetCol = evt.to.closest('.kanban-column');
          if (targetCol && targetCol.classList.contains('collapsed')) {
            const id = targetCol.dataset.statusId;
            if (this._dropTargetId !== id) {
              this._clearDropTarget();
              this._dropTargetId = id;
              targetCol.classList.add('column-drop-target');
            }
            this.autoExpand(parseInt(id));
          } else {
            this._clearDropTarget();
          }
        },
        onEnd: async (evt) => {
          this._clearDropTarget();
          const hdr = evt.to.querySelector('.column-header');
          if (hdr && evt.to.children[0] !== hdr) evt.to.insertBefore(hdr, evt.to.children[0]);
          const projectId = evt.item.dataset.projectId;
          const newStatusId = evt.to.dataset.statusId;
          const sortPosition = Math.max(0, evt.newIndex - 1);

          const items = evt.to.querySelectorAll('.project-card');
          try {
            await API.updateProject(projectId, {
              status_id: parseInt(newStatusId),
              sort_position: sortPosition,
            });
            for (let i = 0; i < items.length; i++) {
              const pid = items[i].dataset.projectId;
              if (pid != projectId) {
                await API.updateProject(pid, { sort_position: i });
              }
            }
            for (let i = 0; i < evt.from.children.length && evt.from !== evt.to; i++) {
              const pid = evt.from.children[i]?.dataset.projectId;
              if (pid) await API.updateProject(pid, { sort_position: i });
            }
            APP.refresh();
          } catch (e) {
            APP.toast('Failed to move project: ' + e.message, 'error');
            APP.refresh();
          }
        },
      });
      this.sortables.push(sortable);
    });
  },

  async archiveCard(projectId) {
    if (!await APP.confirm('Archive this ' + t('project_singular').toLowerCase() + '?', { okText: t('view_archive') })) return;
    try {
      await API.archiveProject(projectId);
      APP.toast(t('project_singular') + ' archived', 'success');
      APP.applyProjectRemoval(projectId, 'archived');
    } catch (e) {
      APP.toast('Failed to archive: ' + e.message, 'error');
    }
  },

  destroy() {
    this.sortables.forEach(s => s.destroy());
    this.sortables = [];
  },

  esc(str) {
    if (!str) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },
};
